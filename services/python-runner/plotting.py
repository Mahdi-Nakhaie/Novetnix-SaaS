import runpy
import sys
from pathlib import Path

# Figures a run leaves open are written under the workspace's own chart folder,
# so they are found again by the Charts gallery long after the run's output pane
# is gone. A project that saves its own chart keeps its own path; this only
# decides where an unsaved figure lands.
CHART_DIR = 'outputs/charts'


def save_figures():
    pyplot = sys.modules.get('matplotlib.pyplot')
    if pyplot is None:
        return
    root = Path.cwd() / CHART_DIR
    index = 1
    for number in pyplot.get_fignums():
        figure = pyplot.figure(number)
        if not figure.axes:
            continue
        root.mkdir(parents=True, exist_ok=True)
        while (root / f'figure-{index}.png').exists():
            index += 1
        figure.savefig(root / f'figure-{index}.png', format='png', dpi=100)
        index += 1


def run(entry):
    sys.argv = [entry]
    try:
        runpy.run_path(entry, run_name='__main__')
    finally:
        save_figures()


if __name__ == '__main__':
    run(sys.argv[1])
