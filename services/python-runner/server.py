import base64
import concurrent.futures
import fcntl
import hashlib
import hmac
import json
import os
import re
import select
import selectors
import shutil
import sqlite3
import subprocess
import tempfile
import threading
import traceback
import time
import uuid
from http.server import BaseHTTPRequestHandler, ThreadingHTTPServer
from pathlib import Path
from urllib.parse import parse_qs, urlsplit

from policy import PACKAGES, manifest, requirements, valid_path
import sys
sys.path.insert(0, str(Path(__file__).resolve().parents[2] / 'curriculum'))
import grading

ACTIVE = ('queued', 'running', 'cancelling')
TERMINAL = ('succeeded', 'program_error', 'cancelled', 'timeout', 'output_limit',
            'artifact_limit', 'dependency_error', 'memory_limit', 'cpu_limit', 'infrastructure_error')
MAX_BODY = 7_500_000
# Finished jobs are kept for a day, but the table itself has a ceiling. Both
# limits exist: the window bounds how far back a result can be read, the
# ceiling bounds the file. A day of traffic can pass the ceiling on its own,
# so submit() prunes the oldest finished rows instead of refusing every job.
HISTORY_LIMIT = 500
HISTORY_SECONDS = 86400
DOCKER_ENV = {'PATH': '/usr/local/bin:/usr/bin:/bin', 'HOME': '/nonexistent'}


# The account's plan decides the ceilings, but the sandbox is the one that
# enforces them: a value above the host's safe maximum is clamped here, not
# trusted from the caller. `limits` is validated in submit().
MAX_MEMORY_MB = 2048
MAX_CPU_MILLIS = 2000
MAX_SECONDS = 60
MAX_CONCURRENT = 4
# The sandbox enforces the plan's wall clock itself and reports that timeout
# with the output it captured. The runner's own deadline is only a backstop for
# a container that stops responding, so it allows the sandbox a few seconds to
# write its result before the container is removed.
REPORT_GRACE_SECONDS = 5
DEFAULT_LIMITS = {'memory_mb': 512, 'cpu_millis': 1000, 'seconds': 40, 'concurrent_runs': 1}


# A plan says what one job may ask for. It says nothing about how many of those
# jobs the host can hold at the same time, and the two are different numbers: a
# 4-run Pro plan asks for 8 GB and 8 cores, while the server has 2 cores and
# under 4 GB of RAM. Admission below is what keeps the host alive; these
# defaults come from that measured capacity and an operator can raise them after
# adding hardware, without touching the plan table.
def capacity(name, default):
    raw = os.environ.get(name)
    try:
        value = int(raw) if raw is not None else default
    except ValueError:
        return default
    return value if value > 0 else default


MAX_ACTIVE_JOBS = capacity('RUNNER_MAX_ACTIVE_JOBS', 4)
MEMORY_BUDGET_MB = capacity('RUNNER_MEMORY_BUDGET_MB', 2048)
CPU_BUDGET_MILLIS = capacity('RUNNER_CPU_BUDGET_MILLIS', 2000)


class CapacityError(RuntimeError):
    """The runner cannot accept another job right now."""


class OwnerCapacityError(CapacityError):
    """This owner already holds every execution their plan allows."""


class Admission:
    """Host-side capacity gate for the sandboxes running at this moment.

    A job is admitted only while the sandboxes already running leave room for
    its own memory and CPU ceilings and the active count stays under the host
    ceiling. The reservation is released in the worker's finally block, so a
    success, a failure, a timeout and a cancellation all hand the slot back.
    """

    def __init__(self, max_active, memory_mb, cpu_millis):
        self.max_active = max_active
        self.memory_mb = memory_mb
        self.cpu_millis = cpu_millis
        self._active = {}
        self._lock = threading.Lock()

    def admit(self, identifier, limits):
        with self._lock:
            if identifier in self._active:
                return False
            if len(self._active) >= self.max_active:
                return False
            memory = sum(m for m, _ in self._active.values()) + limits['memory_mb']
            cpu = sum(c for _, c in self._active.values()) + limits['cpu_millis']
            if memory > self.memory_mb or cpu > self.cpu_millis:
                return False
            self._active[identifier] = (limits['memory_mb'], limits['cpu_millis'])
            return True

    def release(self, identifier):
        with self._lock:
            self._active.pop(identifier, None)


def job_limits(payload):
    raw = payload.get('limits')
    if raw is None:
        return dict(DEFAULT_LIMITS)
    if type(raw) is not dict or set(raw) != set(DEFAULT_LIMITS):
        raise ValueError('Invalid resource limits.')
    for key, value in raw.items():
        if type(value) is not int or value <= 0:
            raise ValueError('Invalid resource limits.')
    return {'memory_mb': min(raw['memory_mb'], MAX_MEMORY_MB),
            'cpu_millis': min(raw['cpu_millis'], MAX_CPU_MILLIS),
            'seconds': min(raw['seconds'], MAX_SECONDS),
            'concurrent_runs': min(raw['concurrent_runs'], MAX_CONCURRENT)}


def docker_command(image, container, limits=None):
    if not re.fullmatch(r'[A-Za-z0-9./:_-]+@sha256:[a-f0-9]{64}', image):
        raise ValueError('A reviewed image pinned by sha256 digest is required.')
    if not re.fullmatch(r'noventix-[a-f0-9-]{36}', container):
        raise ValueError('Invalid container name.')
    limits = limits or DEFAULT_LIMITS
    memory = str(int(limits['memory_mb'])) + 'm'
    cpus = ('%g' % (limits['cpu_millis'] / 1000.0))
    cpu_seconds = max(1, int(limits['seconds'])) * limits['cpu_millis'] // 1000
    return ['docker', 'create', '--pull=never', '--name', container, '--runtime=runsc', '--network=none',
            '--read-only', '--user=65532:65532', '--cap-drop=ALL',
            '--security-opt=no-new-privileges', '--pids-limit=64',
            '--memory=' + memory, '--memory-swap=' + memory, '--cpus=' + cpus, '--cgroupns=private',
            '--ulimit=core=0:0', '--ulimit=nofile=64:64', '--ulimit=cpu=%d:%d' % (cpu_seconds, cpu_seconds + 1),
            '--tmpfs=/workspace:rw,noexec,nosuid,nodev,size=16m,uid=65532,gid=65532,mode=0700',
            '--tmpfs=/tmp:rw,noexec,nosuid,nodev,size=16m,uid=65532,gid=65532,mode=0700',
            '--workdir=/workspace', '--log-driver=none', '-i', image,
            'python', '-I', '-B', '/opt/runner/bootstrap.py']


class CleanupFailure(RuntimeError):
    pass


def remove_container(name):
    # Every way of failing here means the same thing: it is not known whether
    # the sandbox is gone. A Docker CLI error or timeout is therefore cleanup
    # failure, not a user fault, and must pause the runner like any other
    # unconfirmed removal.
    try:
        existing = subprocess.check_output(['docker', 'ps', '-a', '--filter', 'name=^/' + name + '$', '--format', '{{.Names}}'], env=DOCKER_ENV, timeout=10).decode().strip()
        if not existing:
            return
        if existing != name:
            raise CleanupFailure('Unexpected sandbox identity.')
        completed = subprocess.run(['docker', 'rm', '-f', name], env=DOCKER_ENV,
                                   stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=15)
        if completed.returncode:
            raise CleanupFailure('Sandbox cleanup failed; execution must stop.')
    except (OSError, subprocess.SubprocessError) as error:
        raise CleanupFailure('Sandbox cleanup could not be confirmed.') from error


# A stopped command never reaches the end of bootstrap.py, so it never writes its
# result and the runner would have nothing to report. The output it had already
# written is still inside the running container, so it is read out before the
# container is removed: stopping a command keeps the lines it produced instead of
# clearing the screen. The sandbox writes the bytes itself, so this reads two
# fixed files and trusts nothing the program printed.
MAX_SALVAGE = 65536


# The output files live on a tmpfs mounted inside the sandbox, and `docker cp`
# resolves a path against the container's root filesystem on the host, where
# that mount does not exist. A stop would therefore report no output at all
# even though the program had printed. `docker exec` runs inside the sandbox
# mount namespace, so it is the only reader that sees the file; the program
# used is the same interpreter the sandbox already has.
SALVAGE_READER = "import sys;sys.stdout.write(open('/tmp/%s','rb').read().decode('utf-8','replace'))"


def salvage(name):
    output = {'stdout': '', 'stderr': ''}
    for stream in ('stdout', 'stderr'):
        try:
            data = subprocess.check_output(['docker', 'exec', name, '/usr/local/bin/python3', '-c', SALVAGE_READER % stream],
                                           env=DOCKER_ENV, stderr=subprocess.PIPE, timeout=10)
            output[stream] = data[:MAX_SALVAGE].decode('utf-8', 'replace')
        except subprocess.CalledProcessError as error:
            # The daemon's own message is the only evidence of why the sandbox
            # could not be read, so it goes to the service log rather than being
            # dropped; the stop itself is still reported.
            print('salvage ' + stream + ': ' + error.stderr.decode('utf-8', 'replace')[:400].strip(), file=sys.stderr)
        except (OSError, subprocess.SubprocessError):
            # Nothing written yet, or the container is already gone: the stop is
            # still reported, only without those lines.
            pass
    return output


def execute(job, image, cancelled):
    files = manifest(job['files'])
    try:
        requirements(files)
    except ValueError as error:
        return {'state': 'dependency_error', 'stdout': '', 'stderr': str(error), 'files': {}}
    limits = job_limits(job)
    wall_clock = limits['seconds']
    name = 'noventix-' + job['id']
    command = docker_command(image, name, limits)
    output = bytearray()
    state = None
    started = time.monotonic()

    def elapsed():
        # Whatever ended the run, the slot was held this long, so the cost is
        # reported even when the sandbox never produced a result.
        return {'elapsed_seconds': max(1, min(int(time.monotonic() - started), wall_clock)), 'peak_memory_bytes': 0, 'cpu_millis': 0}
    try:
        subprocess.run(command, stdin=subprocess.DEVNULL, stdout=subprocess.DEVNULL,
                       stderr=subprocess.DEVNULL, env=DOCKER_ENV, timeout=10, check=True)
        process = subprocess.Popen(['docker', 'start', '-a', '-i', name], stdin=subprocess.PIPE, stdout=subprocess.PIPE,
                                   stderr=subprocess.STDOUT, env=DOCKER_ENV)
    except Exception as error:
        try:
            remove_container(name)
        except Exception as cleanup_error:
            raise CleanupFailure('Sandbox startup cleanup could not be confirmed.') from cleanup_error
        raise CleanupFailure('Sandbox startup failed; runner paused for inspection.') from error
    # A separate writer avoids blocking timeout/cancellation while Docker consumes stdin.
    def feed():
        try:
            process.stdin.write(json.dumps({'files': files, 'entrypoint': job['entrypoint'], 'seconds': wall_clock}).encode())
            process.stdin.close()
        except (BrokenPipeError, OSError):
            pass
    writer = threading.Thread(target=feed, daemon=True)
    writer.start()
    try:
        with selectors.DefaultSelector() as selector:
            selector.register(process.stdout, selectors.EVENT_READ)
            while True:
                if cancelled():
                    state = 'cancelled'; break
                if time.monotonic() - started > wall_clock + REPORT_GRACE_SECONDS:
                    state = 'timeout'; break
                ready = selector.select(0.1)
                if ready:
                    chunk = os.read(process.stdout.fileno(), 65536)
                    if not chunk:
                        break
                    output.extend(chunk)
                    if len(output) > 8_388_608:
                        state = 'output_limit'; break
                elif process.poll() is not None:
                    continue
        if not state:
            try:
                oom = subprocess.check_output(['docker', 'inspect', '--format', '{{.State.OOMKilled}}', name], env=DOCKER_ENV, timeout=5).strip() == b'true'
                if oom:
                    return {'state': 'memory_limit', 'stdout': '', 'stderr': 'Sandbox memory limit exceeded.', 'files': {}, 'usage': elapsed()}
                result = json.loads(output)
                if process.wait(timeout=3) != 0 or result.get('state') not in TERMINAL:
                    raise ValueError('Invalid sandbox result.')
                result['files'] = manifest(result.get('files', {}))
                for field in ('stdout', 'stderr'):
                    if not isinstance(result.get(field), str) or len(result[field].encode()) > 196608:
                        raise ValueError('Invalid sandbox output.')
                # Usage figures are measured by the sandbox; anything malformed
                # is dropped rather than trusted, and the wall clock is the
                # fallback the backend can always rely on.
                usage = result.get('usage') if isinstance(result.get('usage'), dict) else {}
                result['usage'] = {key: int(usage.get(key, 0)) if isinstance(usage.get(key), int) and 0 <= usage[key] <= 86_400_000 else 0
                                   for key in ('elapsed_seconds', 'peak_memory_bytes', 'cpu_millis')}
                result['usage']['elapsed_seconds'] = result['usage']['elapsed_seconds'] or min(int(time.monotonic() - started), wall_clock)
                return result
            except (ValueError, TypeError, subprocess.TimeoutExpired):
                # Empty or malformed output means the child died before it could
                # report (e.g. killed by the pids ceiling). That is the user's
                # program hitting a sandbox limit, never a runner fault, so it is
                # reported as program_error instead of pausing the service.
                state = 'program_error'
        if state == 'program_error':
            return {'state': state, 'stdout': bytes(output[:65536]).decode('utf-8', 'replace'), 'stderr': 'Sandbox terminated the program (it may have exceeded the process, memory or output limit).', 'files': {}, 'usage': elapsed()}
        if state == 'cancelled':
            partial = salvage(name)
            return {'state': state, 'stdout': partial['stdout'], 'stderr': partial['stderr'], 'files': {}, 'usage': elapsed()}
        return {'state': state, 'stdout': '', 'stderr': 'Sandbox stopped: ' + state, 'files': {}, 'usage': elapsed()}
    finally:
        try:
            remove_container(name)
        except Exception as error:
            raise CleanupFailure('Sandbox cleanup could not be confirmed.') from error
        finally:
            if process.poll() is None:
                process.kill()
            process.wait(timeout=5)
            writer.join(timeout=1)
            process.stdout.close()


# --- Persistent kernels ------------------------------------------------------
#
# A notebook cell has to meet the interpreter the previous cell ran in, so a
# kernel cannot be the one-shot job above: it is a sandbox that stays up. A
# sandbox that stays up is also a reservation that stays held, so kernels get
# their own small budget, their own admission and an idle timeout — a notebook
# left open by a learner who walked away must not hold memory until the host
# runs out of it.
#
# The kernel's resource envelope is decided here, not by the caller: unlike a
# run, whose limits come from the account's plan, there is one kernel shape and
# the backend can only ask for a shorter cell time.

KERNEL_MEMORY_MB = 512
KERNEL_CPU_MILLIS = 1000
KERNEL_MAX_SECONDS = 60
KERNEL_START_SECONDS = 40
# The sandbox enforces the cell deadline itself and reports the timeout with the
# output it captured; this grace is only for a sandbox that stopped answering.
KERNEL_GRACE_SECONDS = 5
KERNEL_INTERRUPT_SECONDS = 5
KERNEL_RESULTS = 8
MAX_KERNELS = capacity('RUNNER_MAX_KERNELS', 2)
KERNEL_MEMORY_BUDGET_MB = capacity('RUNNER_KERNEL_MEMORY_BUDGET_MB', 1024)
KERNEL_IDLE_SECONDS = capacity('RUNNER_KERNEL_IDLE_SECONDS', 900)


class KernelBusy(RuntimeError):
    """A cell is already running in this kernel."""


class KernelUnavailable(RuntimeError):
    """The sandbox did not answer; it is no longer usable."""


def kernel_limits(payload):
    raw = payload.get('seconds')
    seconds = raw if type(raw) is int and 0 < raw <= KERNEL_MAX_SECONDS else KERNEL_MAX_SECONDS
    return {'memory_mb': KERNEL_MEMORY_MB, 'cpu_millis': KERNEL_CPU_MILLIS,
            'seconds': seconds, 'concurrent_runs': 1}


def kernel_command(image, name, limits):
    if not re.fullmatch(r'[A-Za-z0-9./:_-]+@sha256:[a-f0-9]{64}', image):
        raise ValueError('A reviewed image pinned by sha256 digest is required.')
    if not re.fullmatch(r'noventix-k-[a-f0-9-]{36}', name):
        raise ValueError('Invalid kernel name.')
    memory = str(int(limits['memory_mb'])) + 'm'
    cpus = '%g' % (limits['cpu_millis'] / 1000.0)
    # No RLIMIT_CPU here: a kernel is one long-lived process, so a cumulative
    # CPU ceiling would kill it after the third or fourth cell. A cell's time is
    # bounded by the kernel's own timer, and the container's --cpus bounds the
    # rate, so the host stays within the plan's shape either way.
    return ['docker', 'create', '--pull=never', '--name', name, '--runtime=runsc', '--network=none',
            '--read-only', '--user=65532:65532', '--cap-drop=ALL',
            '--security-opt=no-new-privileges', '--pids-limit=96',
            '--memory=' + memory, '--memory-swap=' + memory, '--cpus=' + cpus, '--cgroupns=private',
            '--ulimit=core=0:0', '--ulimit=nofile=64:64',
            '--tmpfs=/workspace:rw,noexec,nosuid,nodev,size=32m,uid=65532,gid=65532,mode=0700',
            '--tmpfs=/tmp:rw,noexec,nosuid,nodev,size=32m,uid=65532,gid=65532,mode=0700',
            '-e', 'MPLBACKEND=Agg', '-e', 'MPLCONFIGDIR=/tmp/matplotlib',
            '-e', 'OPENBLAS_NUM_THREADS=1', '-e', 'OMP_NUM_THREADS=1', '-e', 'HOME=/tmp',
            '--workdir=/workspace', '--log-driver=none', '-i', image,
            'python', '-I', '-B', '/opt/runner/kernel.py']


class Kernel:
    """One sandbox holding one interpreter for one notebook.

    Only one cell runs at a time: the lock is what stops two overlapping
    requests from interleaving their code in a shared namespace and returning
    each other's output. Execution is asynchronous because a cell can take the
    full wall clock, and the backend — and through it the browser — must stay
    able to ask what happened and to interrupt.
    """

    def __init__(self, identifier, owner, limits):
        self.id = identifier
        self.owner = owner
        self.limits = limits
        self.name = 'noventix-k-' + identifier
        self.state = 'starting'
        self.error = ''
        self.execution_count = 0
        self.last_used = time.monotonic()
        self.process = None
        self._lock = threading.Lock()
        self._buffer = bytearray()
        self._results = {}
        self._order = []
        self._results_lock = threading.Lock()

    def info(self):
        return {'id': self.id, 'state': self.state, 'execution_count': self.execution_count,
                'seconds': self.limits['seconds'], 'error': self.error}

    # --- transport ---------------------------------------------------------

    def _send(self, message):
        if self.process is None or self.process.poll() is not None:
            raise KernelUnavailable('The kernel is not running.')
        try:
            self.process.stdin.write(json.dumps(message, ensure_ascii=False).encode() + b'\n')
            self.process.stdin.flush()
        except (BrokenPipeError, OSError) as error:
            raise KernelUnavailable('The kernel closed its channel.') from error

    def _read(self, deadline):
        # The reply is one line, but it can be far longer than a pipe read, so
        # chunks are collected until the newline that ends it. Anything already
        # buffered past that newline belongs to the next reply and is kept.
        end = time.monotonic() + deadline
        fd = self.process.stdout.fileno()
        while True:
            newline = self._buffer.find(b'\n')
            if newline >= 0:
                line = bytes(self._buffer[:newline])
                del self._buffer[:newline + 1]
                return json.loads(line)
            remaining = end - time.monotonic()
            if remaining <= 0:
                raise KernelUnavailable('The kernel did not answer in time.')
            try:
                ready, _, _ = select.select([fd], [], [], min(remaining, 0.5))
            except (OSError, ValueError) as error:
                raise KernelUnavailable('The kernel channel closed.') from error
            if not ready:
                if self.process.poll() is not None:
                    raise KernelUnavailable('The kernel stopped.')
                continue
            try:
                chunk = os.read(fd, 65536)
            except OSError as error:
                raise KernelUnavailable('The kernel channel closed.') from error
            if not chunk:
                raise KernelUnavailable('The kernel stopped.')
            self._buffer.extend(chunk)

    def signal(self, name):
        subprocess.run(['docker', 'kill', '--signal=' + name, self.name], env=DOCKER_ENV,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, timeout=10)

    # --- lifecycle ---------------------------------------------------------

    def start(self, image, files):
        subprocess.run(kernel_command(image, self.name, self.limits), stdin=subprocess.DEVNULL,
                       stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, env=DOCKER_ENV,
                       timeout=15, check=True)
        self.process = subprocess.Popen(['docker', 'start', '-a', '-i', self.name], stdin=subprocess.PIPE,
                                        stdout=subprocess.PIPE, stderr=subprocess.STDOUT, env=DOCKER_ENV)
        self._buffer = bytearray()
        self._send({'op': 'boot', 'files': manifest(files)})
        ready = self._read(KERNEL_START_SECONDS)
        if ready.get('op') != 'ready':
            raise KernelUnavailable('The kernel did not report ready: ' + str(ready.get('error') or 'unknown reason'))
        self.execution_count = int(ready.get('execution_count') or 0)
        self.state = 'idle'
        self.error = ''
        self.last_used = time.monotonic()

    def stop(self):
        # A graceful shutdown lets the interpreter exit on its own; if a cell is
        # running, or it does not answer, the container is removed directly, so
        # no interpreter survives a shutdown either way.
        if self._lock.acquire(timeout=1):
            try:
                if self.process is not None and self.process.poll() is None:
                    try:
                        self._send({'op': 'shutdown'})
                        self._read(KERNEL_INTERRUPT_SECONDS)
                    except (KernelUnavailable, OSError, ValueError):
                        pass
            finally:
                self._lock.release()
        try:
            remove_container(self.name)
        except Exception:
            pass
        if self.process is not None:
            try:
                self.process.kill()
            except OSError:
                pass
            try:
                self.process.wait(timeout=5)
            except subprocess.TimeoutExpired:
                pass
            try:
                self.process.stdout.close()
            except OSError:
                pass
        self.process = None
        self.state = 'stopped'

    def restart(self, image, files):
        self.stop()
        with self._results_lock:
            self._results, self._order = {}, []
        self.state = 'starting'
        self.start(image, files)
        return self.info()

    # --- execution ---------------------------------------------------------

    def run(self, token, code, seconds):
        if not self._lock.acquire(blocking=False):
            raise KernelBusy('A cell is already running in this kernel.')
        if self.state not in ('idle', 'interrupted'):
            self._lock.release()
            raise KernelUnavailable('The kernel is not ready.')
        self.state = 'busy'
        self.last_used = time.monotonic()
        threading.Thread(target=self._work, args=(token, code, seconds), daemon=True).start()
        return {'token': token, 'state': 'running'}

    def _work(self, token, code, seconds):
        result = None
        final_state = 'error'
        try:
            self._send({'op': 'execute', 'id': token, 'code': code, 'seconds': seconds})
            reply = self._read(seconds + KERNEL_GRACE_SECONDS)
            self.execution_count = int(reply.get('execution_count') or self.execution_count)
            result = {'status': reply.get('status') if reply.get('status') in
                      ('ok', 'error', 'timeout', 'interrupted') else 'error',
                      'stdout': str(reply.get('stdout') or ''),
                      'stderr': str(reply.get('stderr') or ''),
                      'error': str(reply.get('error') or ''),
                      'result': reply.get('result'),
                      'images': [item for item in (reply.get('images') or [])
                                 if isinstance(item, dict) and isinstance(item.get('data'), str)],
                      'truncated': bool(reply.get('truncated')),
                      'execution_count': self.execution_count}
            final_state = 'idle'
        except KernelUnavailable as error:
            # The sandbox stopped answering. Keeping it would hand a broken
            # interpreter to the next cell, so it is removed and reported as an
            # error the learner can fix by restarting the kernel.
            self.error = str(error)
            final_state = 'error'
            try:
                self.signal('KILL')
                remove_container(self.name)
            except Exception:
                pass
            result = {'status': 'error', 'stdout': '', 'stderr': '',
                      'error': 'Kernel پاسخ نداد و متوقف شد؛ برای ادامه آن را دوباره راه‌اندازی کنید.',
                      'result': None, 'images': [], 'truncated': False,
                      'execution_count': self.execution_count}
        finally:
            # The result and the new state are published together, under the
            # lock the poller reads through: a caller never sees a finished
            # result beside a kernel that still claims to be busy. The cell
            # lock is released last, so the next cell cannot start before that.
            self._remember(token, result, final_state)
            self.last_used = time.monotonic()
            self._lock.release()

    def _remember(self, token, result, state):
        with self._results_lock:
            if result is not None:
                self._results[token] = result
                self._order.append(token)
                while len(self._order) > KERNEL_RESULTS:
                    self._results.pop(self._order.pop(0), None)
            self.state = state

    def result(self, token):
        with self._results_lock:
            entry = self._results.get(token)
            state = self.state
        if entry is None:
            # Either the cell is still running or its result has aged out; the
            # caller distinguishes the two by the kernel's own state. An
            # interrupted kernel is still finishing the cell it was told to
            # stop, so its answer is not ready yet either.
            if state in ('busy', 'interrupted'):
                return {'state': 'running'}
            raise LookupError('No such cell result.')
        return {'state': 'done', 'result': entry}

    def interrupt(self):
        if self.state != 'busy':
            return self.info()
        self.signal('INT')
        # The cell may have finished while the signal was on its way; a late
        # interrupt must not put a finished kernel back into 'interrupted'.
        with self._results_lock:
            if self.state == 'busy':
                self.state = 'interrupted'
        return self.info()


class Kernels:
    """The running kernels, and the host budget that decides how many fit."""

    def __init__(self, image):
        self.image = image
        self.max_kernels = MAX_KERNELS
        self.memory_mb = KERNEL_MEMORY_BUDGET_MB
        self._kernels = {}
        self._lock = threading.Lock()

    def create(self, identifier, owner, limits, files):
        with self._lock:
            existing = self._kernels.get(identifier)
            if existing is not None:
                if existing.owner != owner:
                    raise LookupError('Not found')
                # A kernel that is still booting is the one this request asked
                # for: returning it keeps the boot in progress instead of
                # replacing it mid-start, which would leave the first container
                # running but untracked. Only a kernel that has stopped or
                # failed is replaced.
                if existing.state in ('starting', 'idle', 'busy', 'interrupted'):
                    return existing
                self._kernels.pop(identifier, None)
            if len(self._kernels) >= self.max_kernels:
                raise CapacityError('Kernel capacity reached.')
            reserved = sum(kernel.limits['memory_mb'] for kernel in self._kernels.values())
            if reserved + limits['memory_mb'] > self.memory_mb:
                raise CapacityError('Kernel memory budget reached.')
            kernel = Kernel(identifier, owner, limits)
            self._kernels[identifier] = kernel
        try:
            kernel.start(self.image, files)
        except Exception:
            with self._lock:
                self._kernels.pop(identifier, None)
            kernel.stop()
            raise
        return kernel

    def get(self, identifier, owner):
        with self._lock:
            kernel = self._kernels.get(identifier)
        if kernel is None or kernel.owner != owner:
            raise LookupError('Not found')
        return kernel

    def remove(self, identifier, owner):
        kernel = self.get(identifier, owner)
        with self._lock:
            self._kernels.pop(identifier, None)
        kernel.stop()
        return kernel.info()

    def reap(self):
        # An idle kernel is a reservation nobody is using. Stopping it frees the
        # slot for the next learner instead of waiting for the host to fill up.
        now = time.monotonic()
        with self._lock:
            stale = [(identifier, kernel) for identifier, kernel in self._kernels.items()
                     if kernel.state == 'idle' and now - kernel.last_used >= KERNEL_IDLE_SECONDS]
        for identifier, kernel in stale:
            with self._lock:
                self._kernels.pop(identifier, None)
            try:
                kernel.stop()
            except Exception:
                pass

    def count(self):
        with self._lock:
            return len(self._kernels)

    def shutdown_all(self):
        with self._lock:
            running = list(self._kernels.values())
            self._kernels.clear()
        for kernel in running:
            try:
                kernel.stop()
            except Exception:
                pass


def kernel_reaper(kernels, stop):
    while not stop.wait(30):
        try:
            kernels.reap()
        except Exception:
            # One bad kernel must not stop the reaper for every other one; the
            # next pass tries again.
            continue


class Queue:
    def __init__(self, path, admission=None):
        self.path = str(path)
        self.admission = admission or Admission(MAX_ACTIVE_JOBS, MEMORY_BUDGET_MB, CPU_BUDGET_MILLIS)
        self.inputs = Path(self.path + '.inputs')
        if self.inputs.is_symlink():
            raise ValueError('Input storage must not be a symlink.')
        self.inputs.mkdir(mode=0o700, exist_ok=True)
        with self.connect() as db:
            db.execute('PRAGMA journal_mode=WAL')
            db.execute('CREATE TABLE IF NOT EXISTS jobs (id TEXT PRIMARY KEY, owner INTEGER NOT NULL, request_id TEXT NOT NULL, fingerprint TEXT NOT NULL, state TEXT NOT NULL, payload TEXT NOT NULL, result TEXT, created REAL NOT NULL, UNIQUE(owner,request_id))')
            # The plan sets the per-owner number of simultaneous runs, so the
            # database no longer caps every owner at one. submit() enforces it.
            db.execute('DROP INDEX IF EXISTS one_active_owner')

    def connect(self):
        db = sqlite3.connect(self.path, timeout=10)
        db.row_factory = sqlite3.Row
        return db

    def submit(self, payload):
        owner = payload.get('owner')
        key = payload.get('request_id')
        if type(owner) is not int or owner <= 0 or not isinstance(key, str) or not re.fullmatch(r'p[1-9][0-9]*-[a-f0-9-]{36}', key):
            raise ValueError('Invalid owner/request ID.')
        files = manifest(payload.get('files'))
        entry = payload.get('entrypoint')
        if not valid_path(entry) or files.get(entry, {}).get('kind') != 'file':
            raise ValueError('Invalid entrypoint.')
        dataset_paths = payload.get('dataset_paths', [])
        if not isinstance(dataset_paths, list) or len(dataset_paths) > 100 or any(not isinstance(p, str) or not re.fullmatch(r'datasets/[a-f0-9]{32}/.+', p) or p not in files for p in dataset_paths):
            raise ValueError('Invalid dataset references.')
        limits = job_limits(payload)
        spec = payload.get('assessment')
        definition = None
        if isinstance(spec, dict):
            definition = next((item for item in grading.definitions() if item['key'] == spec.get('key')), None)
        notebook = (definition.get('starter_notebook') or {}).get('path') if definition else None
        # A notebook is executed by the grader, which reads its cells, so it is
        # a valid entry only for the assessment of the project that declares it;
        # a plain run still needs a script the sandbox can start. A project
        # created before its subject moved to a notebook has no notebook file
        # and is graded on main.py, exactly as it was.
        has_notebook = isinstance(notebook, str) and bool(notebook) and files.get(notebook, {}).get('kind') == 'file'
        graded = notebook if has_notebook else 'main.py'
        allowed = {'main.py'}
        if has_notebook:
            allowed.add(notebook)
        if not entry.endswith('.py') and entry not in allowed:
            raise ValueError('Invalid entrypoint.')
        normalized = {'owner': owner, 'request_id': key, 'files': files, 'entrypoint': entry, 'dataset_paths': dataset_paths, 'limits': limits}
        if 'assessment' in payload:
            if definition is None or spec.get('version') != grading.version() or entry != graded or dataset_paths:
                raise ValueError('Invalid assessment definition/version.')
            normalized['assessment'] = {'key': spec['key'], 'version': spec['version']}
        encoded = json.dumps(normalized, sort_keys=True)
        fingerprint = hashlib.sha256(encoded.encode()).hexdigest()
        with self.connect() as db:
            db.execute('BEGIN IMMEDIATE')
            existing = db.execute('SELECT * FROM jobs WHERE owner=? AND request_id=?', (owner, key)).fetchone()
            if existing:
                if existing['fingerprint'] != fingerprint:
                    raise ValueError('Request ID already used for another snapshot.')
                return {'id': existing['id'], 'state': existing['state']}
            now = time.time()
            db.execute("DELETE FROM jobs WHERE created<? AND state NOT IN ('queued','running','cancelling')", (now - HISTORY_SECONDS,))
            # The age window is not a bound on its own: a busy day fills the
            # table inside 24 hours, and refusing here would keep the terminal
            # down until old records aged out. The oldest finished rows make
            # room for the new job instead; a job still in flight is never
            # removed, so a table of active jobs still refuses honestly.
            count = db.execute('SELECT COUNT(*) FROM jobs').fetchone()[0]
            if count >= HISTORY_LIMIT:
                db.execute("DELETE FROM jobs WHERE id IN (SELECT id FROM jobs WHERE state NOT IN ('queued','running','cancelling') ORDER BY created LIMIT ?)", (count - HISTORY_LIMIT + 1,))
                if db.execute('SELECT COUNT(*) FROM jobs').fetchone()[0] >= HISTORY_LIMIT:
                    raise CapacityError('History capacity reached.')
            if db.execute("SELECT COUNT(*) FROM jobs WHERE state IN ('queued','running','cancelling')").fetchone()[0] >= 32:
                raise CapacityError('Queue is full.')
            # The per-owner ceiling is the plan's number of simultaneous
            # runs, sent with the job and clamped in job_limits().
            if db.execute("SELECT COUNT(*) FROM jobs WHERE owner=? AND state IN ('queued','running','cancelling')", (owner,)).fetchone()[0] >= limits['concurrent_runs']:
                raise OwnerCapacityError('An execution is already active for this owner.')
            identifier = str(uuid.uuid4())
            input_path = self.inputs / (identifier + '.json')
            with input_path.open('xb') as stream:
                os.chmod(input_path, 0o600)
                stream.write(encoded.encode())
            reference = json.dumps({'spooled': True, 'sha256': fingerprint})
            try:
                db.execute('INSERT INTO jobs VALUES (?,?,?,?,?,?,?,?)',
                           (identifier, owner, key, fingerprint, 'queued', reference, None, now))
            except Exception:
                input_path.unlink(missing_ok=True)
                raise
        return {'id': identifier, 'state': 'queued'}

    def state(self, identifier, owner):
        with self.connect() as db:
            row = db.execute('SELECT * FROM jobs WHERE id=? AND owner=?', (identifier, owner)).fetchone()
        if not row:
            raise LookupError('Run not found.')
        result = json.loads(row['result']) if row['result'] else {}
        return {**result, 'id': row['id'], 'state': row['state']}

    def cancel(self, identifier, owner):
        with self.connect() as db:
            db.execute("UPDATE jobs SET state=CASE WHEN state='queued' THEN 'cancelled' ELSE 'cancelling' END WHERE id=? AND owner=? AND state IN ('queued','running')", (identifier, owner))
        state = self.state(identifier, owner)
        if state['state'] == 'cancelled':
            self.remove_input(identifier)
            with self.connect() as db:
                db.execute("UPDATE jobs SET payload='{}' WHERE id=? AND owner=?", (identifier, owner))
        return state

    def remove_input(self, identifier):
        if not re.fullmatch(r'[a-f0-9-]{36}', identifier):
            raise ValueError('Invalid input identity.')
        (self.inputs / (identifier + '.json')).unlink(missing_ok=True)

    def claim(self):
        # The job is admitted and recorded as running in the same step, so two
        # workers can never both pass on the last slot and no job can be
        # executed twice. A payload that cannot be read is closed as a runner
        # fault instead of being claimed and failing later in the sandbox.
        with self.connect() as db:
            db.execute('BEGIN IMMEDIATE')
            rows = db.execute("SELECT * FROM jobs WHERE state='queued' ORDER BY created LIMIT 32").fetchall()
            if not rows:
                return None
            for row in rows:
                try:
                    payload = self.payload(row)
                except (OSError, ValueError, KeyError, TypeError):
                    db.execute("UPDATE jobs SET state='infrastructure_error',payload='{}' WHERE id=?", (row['id'],))
                    self.remove_input(row['id'])
                    continue
                # A job that does not fit yet stays queued and is retried when a
                # slot is released. The scan skips it instead of stopping, so one
                # large job at the head cannot block smaller jobs behind it; the
                # queue order is still respected among the jobs that fit.
                if not self.admission.admit(row['id'], job_limits(payload)):
                    continue
                if db.execute("UPDATE jobs SET state='running' WHERE id=? AND state='queued'", (row['id'],)).rowcount != 1:
                    self.admission.release(row['id'])
                    continue
                return {**payload, 'id': row['id']}
        return None

    def payload(self, row):
        payload = json.loads(row['payload'])
        if payload.get('spooled'):
            input_path = self.inputs / (row['id'] + '.json')
            if input_path.is_symlink() or input_path.stat().st_size > MAX_BODY:
                raise ValueError('Invalid input storage.')
            raw = input_path.read_bytes()
            if not hmac.compare_digest(hashlib.sha256(raw).hexdigest(), payload['sha256']):
                raise ValueError('Input checksum mismatch.')
            payload = json.loads(raw)
        return payload

    def finish(self, job, result):
        # The queue only ever stores a terminal state. A result whose state is
        # missing or outside the known set would leave the job unrecoverable for
        # every poller, so it is recorded as a runner fault instead.
        if not isinstance(result, dict) or result.get('state') not in TERMINAL:
            result = {'state': 'infrastructure_error', 'stdout': '', 'stderr': 'Runner could not determine the final state.', 'files': {}}
        if job.get('dataset_paths') and isinstance(result.get('files'), dict):
            result = {**result, 'files': {p: f for p, f in result['files'].items() if not p.startswith('datasets/')}}
        with self.connect() as db:
            row = db.execute('SELECT state FROM jobs WHERE id=?', (job['id'],)).fetchone()
            if row and row['state'] == 'cancelling':
                # The run still held its slot until it was cancelled, so the
                # measured usage is kept and only the state is replaced. What the
                # program printed before it was stopped is kept as well: a stop
                # must not erase the output the reader already saw.
                result = {'state': 'cancelled',
                          'stdout': str(result.get('stdout') or '')[:65536],
                          'stderr': str(result.get('stderr') or '')[:65536],
                          'files': {}, 'usage': result.get('usage', {})}
            db.execute('UPDATE jobs SET state=?,result=?,payload=? WHERE id=?',
                       (result['state'], json.dumps(result), '{}', job['id']))
        self.remove_input(job['id'])

    def fail(self, identifier):
        # Used only when finish() itself raised: the job still holds the
        # 'running' state and would otherwise never reach a terminal one. The
        # state guard keeps a result that was already written untouched.
        with self.connect() as db:
            db.execute("UPDATE jobs SET state='infrastructure_error',result=?,payload='{}' WHERE id=? AND state='running'",
                       (json.dumps({'state': 'infrastructure_error', 'stdout': '', 'stderr': 'Runner could not record the result.', 'files': {}}), identifier))
        self.remove_input(identifier)


def worker(queue, image, stop):
    while not stop.is_set():
        try:
            job = queue.claim()
        except Exception:
            # The queue cannot be read, so no job could ever be claimed.
            # Continuing would keep accepting HTTP submissions that never run;
            # pausing makes that visible as 503 until the runner is restarted.
            stop.set()
            return
        if not job:
            stop.wait(0.2)
            continue
        # The slot is always handed back, whatever ended the job: success, a
        # sandbox fault, a timeout, a cancellation or a failure to record the
        # result. A leaked slot would shrink the runner until a restart.
        try:
            try:
                cancelled = lambda: stop.is_set() or queue.state(job['id'], job['owner'])['state'] == 'cancelling'
                result = grading.grade(job, execute, image, cancelled) if job.get('assessment') else execute(job, image, cancelled)
            except CleanupFailure:
                stop.set()
                result = {'state': 'infrastructure_error', 'stdout': '', 'stderr': 'Sandbox cleanup failed; runner paused.', 'files': {}}
            except Exception:
                # The job still ends in a terminal state, but a swallowed trace
                # makes a real fault indistinguishable from a transient one, so
                # it is written to the service log once per failure.
                traceback.print_exc()
                result = {'state': 'infrastructure_error', 'stdout': '', 'stderr': 'Runner infrastructure failed.', 'files': {}}
            try:
                queue.finish(job, result)
            except Exception:
                # One job failing to record its result must not kill the worker;
                # close it directly so it still reaches a terminal state. If even
                # that fails the queue is unusable, so pause instead of leaving
                # every later job unclaimed.
                try:
                    queue.fail(job['id'])
                except Exception:
                    stop.set()
                    return
        finally:
            queue.admission.release(job['id'])


class Handler(BaseHTTPRequestHandler):
    def log_message(self, *args):
        pass

    def handle_request(self):
        self.connection.settimeout(10)
        if not hmac.compare_digest(self.headers.get('Authorization', ''), 'Bearer ' + self.server.token):
            self.reply(401, {'error': 'Unauthorized'}); return
        if self.server.stop.is_set():
            self.reply(503, {'error': 'Runner paused after an infrastructure failure'}); return
        try:
            path = urlsplit(self.path)
            if path.path == '/health':
                self.reply(200, {**self.server.runtime, 'isolation': 'gvisor', 'gpu': False,
                                 'kernels': self.server.kernels.count()}); return
            if path.path == '/kernels' or path.path.startswith('/kernels/'):
                self.kernel_request(path); return
            if self.command == 'POST' and path.path == '/jobs':
                payload = self.body()
                self.reply(202, self.server.queue.submit(payload)); return
            match = re.fullmatch(r'/jobs/([a-f0-9-]{36})', path.path)
            if match and self.command in ('GET', 'DELETE'):
                owner = int(parse_qs(path.query).get('owner', ['0'])[0])
                method = self.server.queue.cancel if self.command == 'DELETE' else self.server.queue.state
                self.reply(200, method(match[1], owner)); return
            self.reply(404, {'error': 'Not found'})
        except (KernelBusy, KernelUnavailable) as error:
            busy = isinstance(error, KernelBusy)
            self.reply(429 if busy else 503, {'error': str(error), 'code': 'kernel_busy' if busy else 'kernel_unavailable'})
        except OwnerCapacityError as error:
            self.reply(429, {'error': str(error), 'code': 'owner_capacity'})
        except CapacityError as error:
            self.reply(429, {'error': str(error), 'code': 'capacity'})
        except LookupError:
            self.reply(404, {'error': 'Not found'})
        except (ValueError, KeyError, TypeError):
            self.reply(422, {'error': 'Invalid request'})
        except Exception:
            self.reply(503, {'error': 'Runner unavailable'})

    def body(self):
        length = int(self.headers.get('Content-Length', '0'))
        if length < 1 or length > MAX_BODY:
            raise ValueError('Invalid request size.')
        raw = self.rfile.read(length)
        if len(raw) != length:
            raise ValueError('Incomplete request.')
        payload = json.loads(raw)
        if not isinstance(payload, dict):
            raise ValueError('Invalid request.')
        return payload

    # A kernel is addressed by the identity the backend chose, and every request
    # proves the owner: an id from another account is a 404, never a response
    # about someone else's notebook or interpreter.
    def kernel_request(self, path):
        query = parse_qs(path.query)
        if path.path == '/kernels':
            if self.command != 'POST':
                raise LookupError('Not found')
            payload = self.body()
            owner = payload.get('owner')
            identifier = payload.get('kernel')
            if type(owner) is not int or owner <= 0 or not isinstance(identifier, str) \
                    or not re.fullmatch(r'[a-f0-9-]{36}', identifier):
                raise ValueError('Invalid kernel identity.')
            kernel = self.server.kernels.create(identifier, owner, kernel_limits(payload), payload.get('files') or {})
            self.reply(201, kernel.info()); return
        match = re.fullmatch(r'/kernels/([a-f0-9-]{36})(?:/(execute|interrupt|restart|cell))?', path.path)
        if not match:
            raise LookupError('Not found')
        identifier, action = match.group(1), match.group(2)
        if action is None and self.command in ('GET', 'DELETE'):
            owner = int(query.get('owner', ['0'])[0] or 0)
            if owner <= 0:
                raise ValueError('Invalid owner.')
            if self.command == 'DELETE':
                self.reply(200, self.server.kernels.remove(identifier, owner)); return
            self.reply(200, self.server.kernels.get(identifier, owner).info()); return
        if action == 'cell' and self.command == 'GET':
            owner = int(query.get('owner', ['0'])[0] or 0)
            token = query.get('token', [''])[0]
            if owner <= 0 or not re.fullmatch(r'[a-f0-9-]{36}', token or ''):
                raise ValueError('Invalid cell reference.')
            self.reply(200, self.server.kernels.get(identifier, owner).result(token)); return
        if self.command != 'POST' or action is None:
            raise LookupError('Not found')
        payload = self.body()
        owner = payload.get('owner')
        if type(owner) is not int or owner <= 0:
            raise ValueError('Invalid owner.')
        kernel = self.server.kernels.get(identifier, owner)
        if action == 'execute':
            token, code = payload.get('token'), payload.get('code')
            if not isinstance(token, str) or not re.fullmatch(r'[a-f0-9-]{36}', token):
                raise ValueError('Invalid cell reference.')
            if not isinstance(code, str) or len(code.encode()) > 200000:
                raise ValueError('Cell is too large.')
            self.reply(202, kernel.run(token, code, kernel_limits(payload)['seconds'])); return
        if action == 'interrupt':
            self.reply(200, kernel.interrupt()); return
        if action == 'restart':
            self.reply(200, kernel.restart(self.server.kernels.image, payload.get('files') or {})); return
        raise LookupError('Not found')

    do_GET = handle_request
    do_POST = handle_request
    do_DELETE = handle_request

    def reply(self, status, payload):
        data = json.dumps(payload).encode()
        self.send_response(status)
        self.send_header('Content-Type', 'application/json')
        self.send_header('Content-Length', str(len(data)))
        self.send_header('Cache-Control', 'no-store')
        self.end_headers()
        self.wfile.write(data)


def main():
    os.umask(0o077)
    lock = open(os.environ['RUNNER_DB'] + '.lock', 'a')
    fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
    image = os.environ['RUNNER_IMAGE']
    token = os.environ['RUNNER_TOKEN']
    if len(token) < 32:
        raise ValueError('Runner token must be at least 32 characters.')
    docker_command(image, 'noventix-' + str(uuid.uuid4()))
    info = json.loads(subprocess.check_output(['docker', 'info', '--format', '{{json .}}'], env=DOCKER_ENV, timeout=10))
    if 'runsc' not in info.get('Runtimes', {}) or str(info.get('CgroupVersion')) != '2':
        raise RuntimeError('gVisor and cgroups v2 are mandatory; no fallback is permitted.')
    # A budget smaller than one job's own ceiling would make that job wait
    # forever, so a misconfiguration stops the runner instead of stalling it.
    if MEMORY_BUDGET_MB < MAX_MEMORY_MB or CPU_BUDGET_MILLIS < MAX_CPU_MILLIS:
        raise RuntimeError('Runner capacity budget must cover the largest sandbox limit.')
    queue = Queue(os.environ['RUNNER_DB'], Admission(MAX_ACTIVE_JOBS, MEMORY_BUDGET_MB, CPU_BUDGET_MILLIS))
    with queue.connect() as db:
        interrupted = db.execute("SELECT id FROM jobs WHERE state IN ('running','cancelling')").fetchall()
        for row in interrupted:
            remove_container('noventix-' + row['id'])
            queue.remove_input(row['id'])
        db.execute("UPDATE jobs SET state='infrastructure_error',payload='{}' WHERE state IN ('running','cancelling')")
    # Kernel sandboxes from a previous process are orphaned: their registry
    # entry died with the process, so no request can ever reach them again and
    # they would hold their memory until the host was restarted.
    try:
        orphans = subprocess.check_output(['docker', 'ps', '-a', '--filter', 'name=^/noventix-k-', '--format', '{{.Names}}'],
                                          env=DOCKER_ENV, timeout=10).decode().split()
        for name in orphans:
            remove_container(name)
    except Exception:
        pass
    probe_code = ('import json,platform,importlib.metadata as m;'
                  'print(json.dumps({"python":platform.python_version(),"packages":'
                  '{n:m.version(n) for n in ' + repr(list(PACKAGES)) + '}}))')
    probe = execute({'id': str(uuid.uuid4()), 'entrypoint': 'main.py',
                     'files': {'main.py': {'kind': 'file', 'data': base64.b64encode(probe_code.encode()).decode()}}}, image, lambda: False)
    if probe['state'] != 'succeeded':
        raise RuntimeError('Sandbox startup probe failed.')
    runtime = json.loads(probe['stdout'])
    if not runtime['python'].startswith('3.12.') or runtime['packages'] != PACKAGES:
        raise RuntimeError('Sandbox image does not match the approved runtime profile.')
    stop = threading.Event()
    kernels = Kernels(image)

    class Server(ThreadingHTTPServer):
        # One request must not block the others: a polling interpreter health
        # check has to answer while a cell runs, and an interrupt has to reach
        # the kernel while the cell it would stop is still in flight.
        daemon_threads = True

    with concurrent.futures.ThreadPoolExecutor(max_workers=queue.admission.max_active) as pool:
        for _ in range(queue.admission.max_active):
            pool.submit(worker, queue, image, stop)
        threading.Thread(target=kernel_reaper, args=(kernels, stop), daemon=True).start()
        server = Server(('127.0.0.1', int(os.environ.get('RUNNER_PORT', '8091'))), Handler)
        server.queue, server.kernels, server.token, server.stop, server.runtime = queue, kernels, token, stop, runtime
        try:
            server.serve_forever()
        finally:
            stop.set()
            server.server_close()
            # A kernel outlives one request, so nothing else would stop it; the
            # runner's own exit has to take its sandboxes with it.
            kernels.shutdown_all()


if __name__ == '__main__':
    main()
