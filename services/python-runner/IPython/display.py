"""Show a picture from a notebook cell.

`display(img)` in a cell puts `img` into that cell's output. Only pictures are
supported: the notebook panel renders an image and plain text, so anything else
raises a TypeError naming what happened rather than being accepted and silently
dropped. The kernel installs the sink that receives each picture; without a
kernel (a plain `python` run) there is no cell to show it in and display()
raises.

Pictures are collected in call order, so a cell that shows two images gets them
in the order it showed them. Open matplotlib figures are flushed first, which
keeps `plt.plot(...)` followed by `display(img)` in the right order.
"""

from PIL import Image as _Image

_SINK = None
_BEFORE = None


def _set_sink(sink):
    """Where a picture goes. Called once by the kernel that owns this cell."""
    global _SINK
    _SINK = sink


def _set_before(callback):
    """Run before each display, so pending figures keep their order."""
    global _BEFORE
    _BEFORE = callback


def _png(value):
    """The PNG bytes an object shows itself as, or None."""
    if isinstance(value, _Image.Image):
        import io
        buffer = io.BytesIO()
        value.save(buffer, format='PNG')
        return buffer.getvalue()
    method = getattr(value, '_repr_png_', None)
    if not callable(method):
        return None
    data = method()
    return bytes(data) if isinstance(data, (bytes, bytearray)) else None


def display(*objects):
    """Show each object in this cell's output. Returns None, like IPython."""
    for value in objects:
        if _BEFORE is not None:
            _BEFORE()
        data = _png(value)
        if data is None:
            raise TypeError('display() in this workspace shows images only; got '
                            + type(value).__name__ + '. Save it to a file instead.')
        if _SINK is None:
            raise RuntimeError('display() needs a notebook kernel; run this in a cell.')
        _SINK(data)
