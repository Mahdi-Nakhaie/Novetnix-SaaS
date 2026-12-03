"""Show a picture from a notebook cell.

`display(fig)` in a cell puts the picture into that cell's output. Only pictures
are supported: the notebook panel renders an image and plain text, so anything
else raises a TypeError naming what happened rather than being accepted and
silently dropped. The kernel installs the sink that receives each picture;
without a kernel (a plain `python` run) there is no cell to show it in and
display() raises.

A picture is whatever knows how to show itself as one, through the protocol a
notebook already uses: an object with `_repr_png_()`. matplotlib's figure is the
usual case. There is no image library in this runtime, so no file format is
decoded here at all.

Pictures are collected in call order, so a cell that shows two images gets them
in the order it showed them. Open matplotlib figures are flushed first, which
keeps `plt.plot(...)` followed by `display(obj)` in the right order.
"""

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
    method = getattr(value, '_repr_png_', None)
    if callable(method):
        data = method()
        if isinstance(data, (bytes, bytearray)):
            return bytes(data)
    # A matplotlib figure is the other object a cell commonly shows. It is
    # drawn through its own savefig, so nothing here has to know how a picture
    # is encoded; matplotlib is only imported by the project that uses it.
    savefig = getattr(value, 'savefig', None)
    if callable(savefig):
        import io
        buffer = io.BytesIO()
        try:
            value.savefig(buffer, format='png', dpi=100)
        except Exception:
            return None
        return buffer.getvalue()
    return None


def display(*objects):
    """Show each object in this cell's output. Returns None, like IPython."""
    for value in objects:
        data = _png(value)
        if data is None:
            raise TypeError('display() in this workspace shows images only; got '
                            + type(value).__name__ + '. Save it to a file instead.')
        # A figure that is shown explicitly is cleared before the pending-figure
        # flush runs, so the same picture is not added twice: the flush skips a
        # figure with no axes left.
        if callable(getattr(value, 'savefig', None)) and callable(getattr(value, 'clf', None)):
            try:
                value.clf()
            except Exception:
                pass
        if _BEFORE is not None:
            _BEFORE()
        if _SINK is None:
            raise RuntimeError('display() needs a notebook kernel; run this in a cell.')
        _SINK(data)
