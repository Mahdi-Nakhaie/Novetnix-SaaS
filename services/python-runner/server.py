import base64
import concurrent.futures
import fcntl
import hashlib
import hmac
import json
import os
import re
import selectors
import sqlite3
import subprocess
import threading
import time
import uuid
from http.server import BaseHTTPRequestHandler, HTTPServer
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
        if not valid_path(entry) or not entry.endswith('.py') or files.get(entry, {}).get('kind') != 'file':
            raise ValueError('Invalid entrypoint.')
        dataset_paths = payload.get('dataset_paths', [])
        if not isinstance(dataset_paths, list) or len(dataset_paths) > 100 or any(not isinstance(p, str) or not re.fullmatch(r'datasets/[a-f0-9]{32}/.+', p) or p not in files for p in dataset_paths):
            raise ValueError('Invalid dataset references.')
        limits = job_limits(payload)
        normalized = {'owner': owner, 'request_id': key, 'files': files, 'entrypoint': entry, 'dataset_paths': dataset_paths, 'limits': limits}
        if 'assessment' in payload:
            spec = payload['assessment']
            if not isinstance(spec, dict) or spec.get('key') not in {p['key'] for p in grading.definitions()} or spec.get('version') != grading.version() or entry != 'main.py' or dataset_paths:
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
            db.execute("DELETE FROM jobs WHERE created<? AND state NOT IN ('queued','running','cancelling')", (now - 86400,))
            if db.execute('SELECT COUNT(*) FROM jobs').fetchone()[0] >= 500:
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
                # measured usage is kept and only the state is replaced.
                result = {'state': 'cancelled', 'stdout': '', 'stderr': '', 'files': {}, 'usage': result.get('usage', {})}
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
            if self.command == 'GET' and path.path == '/health':
                self.reply(200, {**self.server.runtime, 'isolation': 'gvisor', 'gpu': False}); return
            if self.command == 'POST' and path.path == '/jobs':
                length = int(self.headers.get('Content-Length', '0'))
                if length < 1 or length > MAX_BODY:
                    raise ValueError('Invalid request size.')
                raw = self.rfile.read(length)
                if len(raw) != length:
                    raise ValueError('Incomplete request.')
                payload = json.loads(raw)
                if not isinstance(payload, dict):
                    raise ValueError('Invalid request.')
                self.reply(202, self.server.queue.submit(payload)); return
            match = re.fullmatch(r'/jobs/([a-f0-9-]{36})', path.path)
            if match and self.command in ('GET', 'DELETE'):
                owner = int(parse_qs(path.query).get('owner', ['0'])[0])
                method = self.server.queue.cancel if self.command == 'DELETE' else self.server.queue.state
                self.reply(200, method(match[1], owner)); return
            self.reply(404, {'error': 'Not found'})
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
    # One worker per slot the host can actually hold. The workers share one
    # queue: claim() hands each job to exactly one of them, and admission keeps
    # their sandboxes inside the measured memory and CPU budget.
    with concurrent.futures.ThreadPoolExecutor(max_workers=queue.admission.max_active) as pool:
        for _ in range(queue.admission.max_active):
            pool.submit(worker, queue, image, stop)
        server = HTTPServer(('127.0.0.1', int(os.environ.get('RUNNER_PORT', '8091'))), Handler)
        server.queue, server.token, server.stop, server.runtime = queue, token, stop, runtime
        try:
            server.serve_forever()
        finally:
            stop.set()
            server.server_close()


if __name__ == '__main__':
    main()
