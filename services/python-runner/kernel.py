"""The persistent Python kernel that runs inside one isolated sandbox.

The runner starts this file as the sandbox's entrypoint and talks to it with
one JSON document per line: requests on stdin, one reply on stdout per request.
Unlike bootstrap.py — which executes one program and exits — this process stays
alive, so every cell a learner runs meets the same namespace, the same imports
and the same objects as the cell before it. That shared namespace is the whole
point of a notebook, and it is also why this file must never be reachable from
outside the sandbox: the container is the isolation boundary, exactly as it is
for a normal run.

stdout is used for user output during a cell, so the protocol gets its own
duplicated descriptors first. A cell that prints, reassigns sys.stdout or
crashes the interpreter's traceback machinery cannot corrupt the channel the
runner is waiting on.
"""

import ast
import base64
import io
import json
import os
import platform
import signal
import sys
import traceback
from pathlib import Path

# The image installs this file beside policy.py under /opt/runner; resolving the
# sibling directory keeps the same import working when the file is exercised
# straight from a checkout. The project's own folder is never on this path, so a
# project file called policy.py cannot shadow the runner's.
sys.path.insert(0, str(Path(__file__).resolve().parent))
from policy import manifest  # noqa: E402

# The whole output of one cell is capped, not each stream: a cell that floods
# two streams has still flooded the notebook. The figure cap keeps one
# plt.show() from turning a cell result into megabytes of base64.
MAX_OUTPUT = 65536
MAX_IMAGES = 3
MAX_IMAGE_BYTES = 524288
CELL_FILE = '<cell>'


class CellTimeout(Exception):
    """The cell used its whole wall clock."""


class Capture(io.TextIOBase):
    """A text sink with a hard ceiling and a flag the caller can report."""

    def __init__(self, limit):
        self.parts = []
        self.size = 0
        self.limit = limit
        self.truncated = False

    def write(self, text):
        if not isinstance(text, str):
            text = str(text)
        room = self.limit - self.size
        if room <= 0:
            if text:
                self.truncated = True
            return len(text)
        chunk = text[:room]
        if len(chunk) < len(text):
            self.truncated = True
        self.parts.append(chunk)
        self.size += len(chunk)
        return len(text)

    def writable(self):
        return True

    def flush(self):
        pass

    def value(self):
        return ''.join(self.parts)


# The protocol lives on its own descriptors. Everything the cell does through
# sys.stdout/sys.stderr afterwards is captured per execution and restored
# before the reply is written.
_stdout, _stderr = sys.stdout, sys.stderr
PROTOCOL_OUT = os.fdopen(os.dup(1), 'w', encoding='utf-8', newline='\n')
PROTOCOL_IN = os.fdopen(os.dup(0), 'r', encoding='utf-8')

STATE = {
    'scope': {'__name__': '__main__', '__doc__': None, '__package__': None},
    'busy': False,
    'interrupted': False,
    'execution_count': 0,
    # Pictures a cell asked for with display(), in the order it asked. A figure
    # left open by matplotlib joins the same list when the cell ends, so the
    # notebook shows the pictures in the order the cell produced them.
    'displays': [],
}

def _store_display(data):
    """Add one picture to this cell's output, up to the cell's image budget."""
    if len(STATE['displays']) >= MAX_IMAGES:
        return
    STATE['displays'].append({'name': 'display-' + str(len(STATE['displays']) + 1) + '.png',
                              'data': base64.b64encode(data).decode('ascii')})


try:  # the image ships this compatibility module beside the kernel
    from IPython import display as _ipython_display
    _ipython_display._set_before(lambda: _flush_figures(STATE['displays']))
    _ipython_display._set_sink(_store_display)
except ImportError:  # pragma: no cover - a checkout without the module
    _ipython_display = None


def _on_sigint(signum, frame):
    # Docker signals PID 1; outside a cell that is not an error, so it is
    # ignored rather than turned into a KeyboardInterrupt nobody asked for.
    if STATE['busy']:
        STATE['interrupted'] = True
        raise KeyboardInterrupt


def _on_alarm(signum, frame):
    if STATE['busy']:
        raise CellTimeout


def reply(message):
    PROTOCOL_OUT.write(json.dumps(message, ensure_ascii=False) + '\n')
    PROTOCOL_OUT.flush()


def user_traceback(error):
    """The user's own frames, with this file's wrapper frames cut away."""
    frame = error.__traceback__
    while frame is not None and frame.tb_frame.f_code.co_filename != CELL_FILE:
        frame = frame.tb_next
    return ''.join(traceback.format_exception(type(error), error, frame if frame is not None else error.__traceback__))


def _flush_figures(images):
    """Append the figures a cell left open to `images`, as base64 PNGs.

    matplotlib is only inspected when the cell already imported it, so this
    never adds an import the runtime did not ask for. Every figure is closed
    afterwards, so the next cell does not inherit a picture its author has
    already seen. A figure that no longer fits the cell's image budget is left
    closed rather than reported as a missing one.
    """
    pyplot = sys.modules.get('matplotlib.pyplot')
    if pyplot is None:
        return
    try:
        for number in pyplot.get_fignums():
            if len(images) >= MAX_IMAGES:
                break
            figure = pyplot.figure(number)
            if not figure.axes:
                continue
            buffer = io.BytesIO()
            figure.savefig(buffer, format='png', dpi=100)
            data = buffer.getvalue()
            if len(data) <= MAX_IMAGE_BYTES:
                images.append({'name': 'figure-' + str(number) + '.png',
                               'data': base64.b64encode(data).decode('ascii')})
        pyplot.close('all')
    except Exception:
        # A broken backend is the cell's problem, not the kernel's: the text
        # output and the traceback still reach the learner.
        return


def collect_images():
    """Every picture the cell produced, in the order it produced them."""
    images = list(STATE['displays'])
    _flush_figures(images)
    return images[:MAX_IMAGES]


def _repr_png(value):
    """The PNG an object knows how to show itself as, or None.

    This is the protocol a notebook already uses for rich values: a Pillow
    image carries `_repr_png_`, so `img` as the last expression of a cell
    shows the picture instead of its `<PIL.Image.Image ...>` repr. The call is
    guarded because the object is the learner's own code.
    """
    method = getattr(value, '_repr_png_', None)
    if not callable(method):
        return None
    try:
        data = method()
    except Exception:
        return None
    return data if isinstance(data, (bytes, bytearray)) and 0 < len(data) <= MAX_IMAGE_BYTES else None


def execute(source, seconds):
    scope = STATE['scope']
    out, err = Capture(MAX_OUTPUT), Capture(MAX_OUTPUT)
    saved = sys.stdout, sys.stderr
    status, value, error_text = 'ok', None, ''
    STATE['displays'] = []
    sys.stdout, sys.stderr = out, err
    STATE['busy'], STATE['interrupted'] = True, False
    signal.setitimer(signal.ITIMER_REAL, max(0.5, float(seconds)))
    try:
        tree = ast.parse(source, CELL_FILE, 'exec')
        # A cell answers with the value of its final expression, the way a
        # notebook does: `def f(): ...` followed by `f()` shows the call's
        # result, while every earlier statement runs for its effect.
        tail = None
        body = tree.body
        if body and isinstance(body[-1], ast.Expr):
            tail, body = body[-1], body[:-1]
        if body:
            exec(compile(ast.Module(body=body, type_ignores=tree.type_ignores), CELL_FILE, 'exec'), scope)
        if tail is not None:
            result = eval(compile(ast.Expression(tail.value), CELL_FILE, 'eval'), scope)
            # A value that knows how to show itself as a picture is shown as
            # that picture, the way a notebook shows it, instead of printing
            # its repr underneath the image.
            picture = _repr_png(result)
            if picture is not None:
                _store_display(picture)
            else:
                value = None if result is None else repr(result)
    except CellTimeout:
        status = 'timeout'
        error_text = 'اجرای این سلول از سقف زمان مجاز گذشت و متوقف شد.'
    except KeyboardInterrupt:
        status = 'interrupted'
        error_text = 'اجرای این سلول به‌درخواست کاربر متوقف شد.'
    except SyntaxError as error:
        status = 'error'
        error_text = ''.join(traceback.format_exception_only(type(error), error))
    except SystemExit as error:
        # sys.exit() in a cell ends that cell, not the learner's kernel.
        status = 'error'
        error_text = 'SystemExit: ' + repr(error.code)
    except BaseException as error:  # noqa: BLE001 - the cell's failure is the result
        status = 'error'
        error_text = user_traceback(error)
    finally:
        signal.setitimer(signal.ITIMER_REAL, 0)
        sys.stdout, sys.stderr = saved
        STATE['busy'] = False
    images = collect_images() if status == 'ok' else []
    STATE['execution_count'] += 1
    return {
        'status': status,
        'stdout': out.value(),
        'stderr': err.value(),
        'error': error_text,
        'result': value,
        'images': images,
        'truncated': out.truncated or err.truncated,
        'execution_count': STATE['execution_count'],
    }


def boot(files):
    """Write the project into the sandbox exactly as a normal run would."""
    clean = manifest(files)
    root = Path(os.environ.get('NOVENTIX_KERNEL_ROOT') or '/workspace')
    root.mkdir(parents=True, exist_ok=True)
    for name, item in clean.items():
        path = root / name
        path.parent.mkdir(parents=True, exist_ok=True)
        if item['kind'] == 'directory':
            path.mkdir(exist_ok=True)
        else:
            path.write_bytes(base64.b64decode(item['data'], validate=True))
    os.chdir(root)
    if str(root) not in sys.path:
        sys.path.insert(0, str(root))


def main():
    signal.signal(signal.SIGINT, _on_sigint)
    signal.signal(signal.SIGALRM, _on_alarm)
    signal.signal(signal.SIGPIPE, signal.SIG_IGN)
    os.environ.setdefault('MPLBACKEND', 'Agg')
    os.environ.setdefault('MPLCONFIGDIR', '/tmp/matplotlib')
    os.environ.setdefault('OPENBLAS_NUM_THREADS', '1')
    os.environ.setdefault('OMP_NUM_THREADS', '1')
    for line in PROTOCOL_IN:
        line = line.strip()
        if not line:
            continue
        try:
            request = json.loads(line)
            operation = request.get('op')
            if operation == 'boot':
                try:
                    boot(request.get('files') or {})
                except Exception as error:  # noqa: BLE001 - reported, not raised
                    # A project that cannot be unpacked is the backend's answer,
                    # not a reason to leave the runner guessing: it says so and
                    # exits, and the runner tears the sandbox down.
                    reply({'op': 'fault', 'error': str(error)[:200]})
                    return 1
                reply({'op': 'ready', 'python': platform.python_version(), 'execution_count': 0})
            elif operation == 'execute':
                seconds = request.get('seconds')
                if type(seconds) is not int or seconds < 1:
                    seconds = 10
                reply({'op': 'result', 'id': request.get('id'), **execute(str(request.get('code') or ''), min(seconds, 60))})
            elif operation == 'ping':
                reply({'op': 'pong', 'busy': STATE['busy'], 'execution_count': STATE['execution_count']})
            elif operation == 'shutdown':
                reply({'op': 'bye'})
                return 0
            else:
                reply({'op': 'error', 'error': 'Unknown operation.'})
        except (ValueError, KeyError, TypeError):
            reply({'op': 'error', 'error': 'Invalid request.'})
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (BrokenPipeError, KeyboardInterrupt):
        sys.exit(0)
