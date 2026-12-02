"""The part of IPython this workspace provides.

Only `IPython.display` exists, because a notebook cell here can show a picture
and nothing else. Importing any other IPython module fails with the normal
ImportError instead of pretending to work.
"""
