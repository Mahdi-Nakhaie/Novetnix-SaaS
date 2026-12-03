import base64
import json
import os
import resource
import signal
import stat
import subprocess
import sys
import time
from pathlib import Path

sys.path.insert(0, '/opt/runner')
from policy import EXTENSIONS, FILE_BYTES, FILE_COUNT, PROJECT_BYTES, manifest, valid_path


def child_limits():
    resource.setrlimit(resource.RLIMIT_FSIZE, (FILE_BYTES, FILE_BYTES))
    resource.setrlimit(resource.RLIMIT_CORE, (0, 0))
    resource.setrlimit(resource.RLIMIT_NOFILE, (64, 64))


# A `cd` reports where it moved by writing one small JSON file inside the
# sandbox. Only a workspace-relative directory path is accepted here; anything
# else is ignored, so a crafted file cannot move a later command outside the
# project. An empty string is the project root.
def sandbox_cwd(source=Path('/tmp/noventix-cwd')):
    try:
        data = json.loads(Path(source).read_text(encoding='utf-8'))
    except (OSError, ValueError):
        return None
    value = data.get('cwd') if isinstance(data, dict) else None
    if value == '':
        return ''
    if isinstance(value, str) and valid_path(value):
        return value
    return None


def main():
    request = json.loads(sys.stdin.buffer.read(7_500_001))
    files = manifest(request['files'])
    # The wall clock is the plan's execution ceiling, sent by the runner and
    # already clamped there. The sandbox uses it so a plan that bought 60 s is
    # not cut off at a fixed number; the runner keeps its own outer deadline.
    wall_clock = request.get('seconds')
    wall_clock = wall_clock if isinstance(wall_clock, int) and wall_clock > 0 else 25
    root = Path('/workspace')
    for name, item in files.items():
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        if item['kind'] == 'directory':
            path.mkdir(exist_ok=True)
        else:
            path.write_bytes(base64.b64decode(item['data'], validate=True))
    entry = request['entrypoint']
    if not valid_path(entry) or entry not in files or not entry.endswith('.py'):
        raise ValueError('Invalid entrypoint.')
    launcher = 'import os,runpy,sys;sys.path.insert(0,os.getcwd());runpy.run_path("/opt/runner/plotting.py",run_name="__main__")'
    started = time.monotonic()
    state = None
    with open('/tmp/stdout', 'w+b') as out, open('/tmp/stderr', 'w+b') as err:
        process = subprocess.Popen([sys.executable, '-I', '-B', '-c', launcher, entry],
                                   cwd=root, stdin=subprocess.DEVNULL, stdout=out, stderr=err,
                                   env={'PATH': '/usr/local/bin:/usr/bin', 'HOME': '/tmp',
                                        'MPLBACKEND': 'Agg', 'MPLCONFIGDIR': '/tmp/matplotlib',
                                        'OPENBLAS_NUM_THREADS': '1', 'OMP_NUM_THREADS': '1',
                                        # Output goes to a file, so Python would
                                        # block-buffer it and a long command would
                                        # show nothing until it finished. A stopped
                                        # command still keeps what it printed.
                                        'PYTHONUNBUFFERED': '1'},
                                   start_new_session=True, preexec_fn=child_limits)
        while process.poll() is None:
            if os.fstat(out.fileno()).st_size + os.fstat(err.fileno()).st_size > 131_072:
                state = 'output_limit'
            elif time.monotonic() - started > wall_clock:
                state = 'timeout'
            if state:
                try:
                    os.killpg(process.pid, signal.SIGKILL)
                except ProcessLookupError:
                    pass
                break
            try:
                process.wait(timeout=0.05)
            except subprocess.TimeoutExpired:
                pass
        process.wait()
        out.seek(0); err.seek(0)
        # One byte past the budget is read from each stream, so a program that
        # finished before the polling loop could see its output is still
        # recognised as over the limit. Reading exactly the budget made a single
        # flooded stream indistinguishable from a full one, and a large print
        # was silently cut instead of reported as output_limit.
        stdout, stderr = out.read(131_073), err.read(131_073)
        if len(stdout) + len(stderr) > 131_072:
            state = 'output_limit'
        used = resource.getrusage(resource.RUSAGE_CHILDREN)
        result = {'state': state or ('cpu_limit' if process.returncode == -signal.SIGXCPU else 'succeeded' if process.returncode == 0 else 'program_error'),
                  'stdout': stdout[:65536].decode('utf-8', 'replace'),
                  'stderr': stderr[:65536].decode('utf-8', 'replace'),
                  'exit_code': process.returncode, 'files': {},
                  # Measured, not estimated: how long the program ran and what
                  # the child process tree actually consumed. On Linux
                  # ru_maxrss is reported in kilobytes.
                  'usage': {'elapsed_seconds': int(time.monotonic() - started),
                            'peak_memory_bytes': int(used.ru_maxrss) * 1024,
                            'cpu_millis': int((used.ru_utime + used.ru_stime) * 1000)}}
        # The directory a `cd` left the session in travels with the result, so
        # the backend can keep the next command in the same place.
        directory = sandbox_cwd()
        if directory is not None:
            result['cwd'] = directory
    if state:
        return result
    total = 0
    for directory, dirs, names in os.walk(root, followlinks=False):
        dirs[:] = [d for d in dirs if not Path(directory, d).is_symlink() and not d.startswith('.') and d != '__pycache__']
        # A folder created by a command is part of the project too, so the
        # explorer shows it as soon as the command returns instead of only
        # after a file is written inside it.
        for name in dirs:
            relative = Path(directory, name).relative_to(root).as_posix()
            if valid_path(relative) and len(result['files']) < FILE_COUNT:
                result['files'][relative] = {'kind': 'directory'}
        for name in names:
            path = Path(directory, name)
            relative = path.relative_to(root).as_posix()
            if not valid_path(relative) or not stat.S_ISREG(path.lstat().st_mode):
                continue
            # The same list the request is validated against: an output in a
            # format the workspace can open is returned, anything else stays in
            # the sandbox instead of failing the whole run.
            if path.suffix.lower().lstrip('.') not in EXTENSIONS:
                continue
            fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
            with os.fdopen(fd, 'rb') as handle:
                if not stat.S_ISREG(os.fstat(handle.fileno()).st_mode):
                    continue
                raw = handle.read(FILE_BYTES + 1)
            total += len(raw)
            if len(raw) > FILE_BYTES or total > PROJECT_BYTES or len(result['files']) >= FILE_COUNT:
                result.update(state='artifact_limit', files={})
                return result
            result['files'][relative] = {'kind': 'file', 'data': base64.b64encode(raw).decode('ascii')}
    for name, item in files.items():
        if item['kind'] == 'directory' and (root / name).is_dir() and not (root / name).is_symlink():
            result['files'][name] = item
    result['files'] = manifest(result['files'])
    return result


if __name__ == '__main__':
    try:
        result = main()
    except Exception:
        # The sandbox itself failed to build or collect a result; that is an
        # infrastructure fault, not a user artifact that broke a size policy.
        result = {'state': 'infrastructure_error', 'stdout': '', 'stderr': 'Sandbox result could not be collected.', 'files': {}}
    sys.stdout.write(json.dumps(result))
