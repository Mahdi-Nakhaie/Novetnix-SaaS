"""The part of IPython this workspace provides.

Only `IPython.display` exists, because a notebook cell here can show a picture
and nothing else. Importing any other IPython module fails with the normal
ImportError instead of pretending to work.

`get_ipython()` is part of this package because matplotlib calls it while it
installs its display hook: `pyplot` asks whether it is running inside IPython,
and without the function the import itself raised AttributeError, so the first
`plt.plot(...)` in a cell failed before it could draw anything. Answering None
is the documented answer for "not in IPython", which is exactly this runtime.
"""


def get_ipython():
    """There is no interactive IPython shell in this sandbox."""
    return None


# matplotlib reads this while it installs its display hook and its canvas. A
# value at or above (8, 24) is the marker it uses to say "the IPython backend
# mapping is not needed"; below it, matplotlib imports IPython's own pylab
# tools, which this package does not have. It is a compatibility marker for
# that one check, not a claim that this is IPython.
version_info = (8, 24, 0)
