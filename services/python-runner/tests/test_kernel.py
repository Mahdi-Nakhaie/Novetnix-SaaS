"""Tests for the persistent-kernel half of the runner.

Two layers are covered:

* the rules — the resource envelope of a kernel, the command that builds its
  sandbox, and the accounting that decides how many fit;
* the transport — a real `Kernel` object talking to a real `kernel.py` process,
  reached through a stand-in for the docker CLI so no daemon is needed. That is
  what proves the parts a unit test usually has to take on faith: that the
  second cell sees the first cell's variables, that an interrupt ends the cell
  but not the kernel, and that a restart really does forget everything.

Run with:

    python3 -I -m unittest discover -s services/python-runner/tests
"""

import base64
import json
import os
import stat
import sys
import tempfile
import textwrap
import time
import unittest
import uuid
from pathlib import Path

RUNNER = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(RUNNER))

import server  # noqa: E402

IMAGE = 'noventix/python-runner@sha256:' + 'a' * 64
IDENTIFIER = '0b6a0e0e-1111-4111-8111-111111111111'


class LimitsTest(unittest.TestCase):
    def test_the_runner_decides_the_kernel_envelope(self):
        limits = server.kernel_limits({'memory_mb': 4096, 'cpu_millis': 4000, 'seconds': 10})
        self.assertEqual(limits['memory_mb'], server.KERNEL_MEMORY_MB)
        self.assertEqual(limits['cpu_millis'], server.KERNEL_CPU_MILLIS)
        self.assertEqual(limits['seconds'], 10)

    def test_a_cell_time_above_the_ceiling_is_clamped(self):
        self.assertEqual(server.kernel_limits({'seconds': 86400})['seconds'], server.KERNEL_MAX_SECONDS)

    def test_a_malformed_cell_time_falls_back_to_the_ceiling(self):
        for bad in (0, -5, '10', True, None):
            with self.subTest(bad=bad):
                self.assertEqual(server.kernel_limits({'seconds': bad})['seconds'], server.KERNEL_MAX_SECONDS)


class CommandTest(unittest.TestCase):
    def test_the_kernel_sandbox_keeps_every_isolation_flag(self):
        command = ' '.join(server.kernel_command(IMAGE, 'noventix-k-' + IDENTIFIER,
                                                 server.kernel_limits({})))
        for flag in ('--runtime=runsc', '--network=none', '--read-only', '--user=65532:65532',
                     '--cap-drop=ALL', '--security-opt=no-new-privileges', '--pids-limit=96',
                     '--memory=512m', '--ulimit=core=0:0'):
            self.assertIn(flag, command)
        self.assertIn('/opt/runner/kernel.py', command)
        self.assertIn('--tmpfs=/workspace:rw,noexec,nosuid,nodev', command)

    def test_a_kernel_has_no_cumulative_cpu_ceiling(self):
        # A persistent interpreter would be killed by one after a few cells.
        self.assertNotIn('--ulimit=cpu', ' '.join(server.kernel_command(IMAGE, 'noventix-k-' + IDENTIFIER,
                                                                        server.kernel_limits({}))))

    def test_an_unpinned_image_or_foreign_name_is_refused(self):
        for image, name in ((IMAGE.split('@')[0], 'noventix-k-' + IDENTIFIER),
                            (IMAGE, 'noventix-' + IDENTIFIER),
                            (IMAGE, 'noventix-k-../../etc')):
            with self.subTest(image=image, name=name), self.assertRaises(ValueError):
                server.kernel_command(image, name, server.kernel_limits({}))


class Sandbox:
    """A stand-in for the docker CLI that runs kernel.py for real.

    It answers the four calls the runner makes — create, start -a -i, kill and
    ps — and nothing else, so a test can drive the whole Kernel transport
    without a daemon while still exercising the real protocol on stdin/stdout.
    """

    def __init__(self, root):
        self.root = Path(root)
        binary = self.root / 'bin'
        binary.mkdir(parents=True, exist_ok=True)
        self.kernel = RUNNER / 'kernel.py'
        script = binary / 'docker'
        script.write_text(textwrap.dedent('''\
            #!/bin/sh
            command=$1; shift
            case "$command" in
              create) exit 0 ;;
              start) echo $$ > "%(pids)s/$3.pid"; exec "%(python)s" -I -B "%(kernel)s" ;;
              kill) signal=${1#--signal=}; kill -"$signal" "$(cat "%(pids)s/$2.pid")" ;;
              ps) exit 0 ;;
              rm) exit 0 ;;
              *) exit 1 ;;
            esac
            ''') % {'pids': self.root, 'python': sys.executable, 'kernel': self.kernel})
        script.chmod(script.stat().st_mode | stat.S_IEXEC)
        self.bin = binary

    def __enter__(self):
        self.saved = server.DOCKER_ENV
        # The sandbox inherits DOCKER_ENV, so the stand-in root has to travel
        # the same way the real container's environment does.
        server.DOCKER_ENV = {'PATH': str(self.bin) + ':/usr/bin:/bin',
                             'NOVENTIX_KERNEL_ROOT': str(self.root / 'workspace')}
        return self

    def __exit__(self, *error):
        server.DOCKER_ENV = self.saved


def boot_files():
    return {'main.py': {'kind': 'file', 'data': 'eCA9IDUwMA=='}}  # x = 500


class KernelTransportTest(unittest.TestCase):
    def setUp(self):
        self.work = tempfile.TemporaryDirectory()
        self.sandbox = Sandbox(self.work.name).__enter__()

    def tearDown(self):
        self.sandbox.__exit__()
        self.work.cleanup()

    def kernel(self, identifier=IDENTIFIER, owner=7):
        kernel = server.Kernel(identifier, owner, server.kernel_limits({}))
        kernel.start(IMAGE, boot_files())
        self.addCleanup(kernel.stop)
        return kernel

    def run_cell(self, kernel, code, token=None, seconds=10):
        # Every cell needs its own token: a repeated one would read the earlier
        # cell's stored result instead of running this one.
        token = token or str(uuid.uuid4())
        kernel.run(token, code, seconds)
        deadline = time.monotonic() + seconds + 10
        while time.monotonic() < deadline:
            outcome = kernel.result(token)
            if outcome['state'] == 'done':
                return outcome['result']
            time.sleep(0.05)
        self.fail('the cell never finished')

    def test_a_cell_meets_the_variables_the_one_before_it_created(self):
        kernel = self.kernel()
        self.run_cell(kernel, 'x = 100\nname = "Noventix"')
        result = self.run_cell(kernel, 'y = 200\nprint(x + y)\nprint(name)')
        self.assertEqual(result['stdout'], '300\nNoventix\n')
        self.assertEqual(result['status'], 'ok')

    def test_a_function_and_an_import_survive_between_cells(self):
        kernel = self.kernel()
        self.run_cell(kernel, 'def calculate(a, b):\n    return a * b')
        self.assertEqual(self.run_cell(kernel, 'calculate(100, 200)')['result'], '20000')
        self.run_cell(kernel, 'import math')
        self.assertEqual(self.run_cell(kernel, 'math.sqrt(144)')['result'], '12.0')

    def test_the_project_file_is_present_at_boot(self):
        kernel = self.kernel()
        # The project lands in the sandbox's own folder, the way a normal run
        # gets it; the notebook imports it rather than finding it predefined.
        self.assertEqual(self.run_cell(kernel, 'import main\nmain.x')['result'], '500')

    def test_a_pillow_image_is_shown_as_a_picture(self):
        kernel = self.kernel()
        result = self.run_cell(kernel, 'from PIL import Image\nImage.new("RGB", (12, 8), "red")')
        self.assertEqual(result['status'], 'ok')
        self.assertIsNone(result['result'])
        self.assertEqual(len(result['images']), 1)
        self.assertEqual(base64.b64decode(result['images'][0]['data'])[:8], b'\x89PNG\r\n\x1a\n')

    def test_display_puts_each_picture_in_the_cell_output(self):
        kernel = self.kernel()
        result = self.run_cell(kernel, 'from PIL import Image\n'
                                       'from IPython.display import display\n'
                                       'display(Image.new("RGB", (4, 4), "blue"))\n'
                                       'display(Image.new("RGB", (4, 4), "green"))')
        self.assertEqual(result['status'], 'ok')
        self.assertEqual([image['name'] for image in result['images']], ['display-1.png', 'display-2.png'])

    def test_display_refuses_what_the_panel_cannot_show(self):
        kernel = self.kernel()
        result = self.run_cell(kernel, 'from IPython.display import display\ndisplay("text")')
        self.assertEqual(result['status'], 'error')
        self.assertIn('shows images only', result['error'])

    def test_a_python_error_is_reported_with_its_traceback(self):
        kernel = self.kernel()
        result = self.run_cell(kernel, '1/0')
        self.assertEqual(result['status'], 'error')
        self.assertIn('ZeroDivisionError', result['error'])
        self.assertIn('<cell>', result['error'])
        self.assertNotIn('kernel.py', result['error'])

    def test_the_kernel_survives_an_error(self):
        kernel = self.kernel()
        self.run_cell(kernel, 'x = 1')
        self.run_cell(kernel, 'raise ValueError("boom")')
        self.assertEqual(self.run_cell(kernel, 'x + 1')['result'], '2')

    def test_a_cell_that_never_ends_is_stopped_by_its_deadline(self):
        kernel = self.kernel()
        started = time.monotonic()
        result = self.run_cell(kernel, 'while True: pass', seconds=2)
        self.assertEqual(result['status'], 'timeout')
        self.assertLess(time.monotonic() - started, 15)
        self.assertEqual(self.run_cell(kernel, '1 + 1')['result'], '2')

    def test_an_interrupt_ends_the_cell_and_keeps_the_kernel(self):
        kernel = self.kernel()
        self.run_cell(kernel, 'x = 7')
        token = '2b2b2b2b-2222-4222-8222-222222222222'
        kernel.run(token, 'while True:\n    pass', 30)
        time.sleep(0.5)
        kernel.interrupt()
        deadline = time.monotonic() + 10
        while time.monotonic() < deadline:
            outcome = kernel.result(token)
            if outcome['state'] == 'done':
                break
            time.sleep(0.05)
        self.assertEqual(outcome['result']['status'], 'interrupted')
        # The cell ends first and the kernel returns to idle; the interrupt
        # itself never leaves it stuck in 'interrupted'.
        while time.monotonic() < deadline and kernel.state != 'idle':
            time.sleep(0.05)
        self.assertEqual(kernel.state, 'idle')
        self.assertEqual(self.run_cell(kernel, 'x')['result'], '7')

    def test_a_restart_forgets_the_old_namespace(self):
        kernel = self.kernel()
        self.run_cell(kernel, 'secret = "kept"')
        kernel.restart(IMAGE, boot_files())
        result = self.run_cell(kernel, 'secret')
        self.assertEqual(result['status'], 'error')
        self.assertIn('NameError', result['error'])
        self.assertEqual(kernel.execution_count, 1)

    def test_two_cells_at_once_are_refused(self):
        kernel = self.kernel()
        token = '3c3c3c3c-3333-4333-8333-333333333333'
        kernel.run(token, 'import time\nwhile True: time.sleep(0.05)', 5)
        with self.assertRaises(server.KernelBusy):
            kernel.run('4d4d4d4d-4444-4444-8444-444444444444', '1', 5)
        kernel.interrupt()

    def test_output_beyond_the_cap_is_marked_not_cut_silently(self):
        kernel = self.kernel()
        result = self.run_cell(kernel, 'print("x" * 100000)')
        self.assertTrue(result['truncated'])
        self.assertEqual(len(result['stdout']), 65536)

    def test_stopping_ends_the_interpreter(self):
        kernel = server.Kernel('9e9e9e9e-9999-4999-8999-999999999999', 7, server.kernel_limits({}))
        kernel.start(IMAGE, boot_files())
        process = kernel.process
        self.assertIsNone(process.poll())
        kernel.stop()
        self.assertIsNotNone(process.poll())
        self.assertEqual(kernel.state, 'stopped')
        self.assertIsNone(kernel.process)


class RegistryTest(unittest.TestCase):
    def setUp(self):
        self.work = tempfile.TemporaryDirectory()
        self.sandbox = Sandbox(self.work.name).__enter__()
        self.kernels = server.Kernels(IMAGE)
        self.addCleanup(self.sandbox.__exit__)
        self.addCleanup(self.kernels.shutdown_all)
        self.addCleanup(self.work.cleanup)

    def make(self, identifier=IDENTIFIER, owner=7):
        return self.kernels.create(identifier, owner, server.kernel_limits({}), boot_files())

    def test_the_same_identity_is_the_same_kernel(self):
        self.assertIs(self.make(), self.make())

    def test_another_owner_cannot_reach_the_kernel(self):
        self.make()
        with self.assertRaises(LookupError):
            self.kernels.get(IDENTIFIER, 8)
        with self.assertRaises(LookupError):
            self.kernels.remove(IDENTIFIER, 8)
        with self.assertRaises(LookupError):
            self.kernels.create(IDENTIFIER, 8, server.kernel_limits({}), boot_files())

    def test_the_memory_budget_decides_how_many_fit(self):
        made = [self.make(IDENTIFIER)]
        for index in range(1, self.kernels.max_kernels):
            made.append(self.make('0b6a0e0e-1111-4111-8111-%012d' % index))
        with self.assertRaises(server.CapacityError):
            self.make('0b6a0e0e-1111-4111-8111-999999999999')
        self.assertEqual(self.kernels.count(), self.kernels.max_kernels)
        self.assertLessEqual(self.kernels.memory_mb, sum(k.limits['memory_mb'] for k in made))

    def test_removing_one_frees_its_slot(self):
        self.make()
        self.kernels.remove(IDENTIFIER, 7)
        self.assertEqual(self.kernels.count(), 0)
        self.assertIsNotNone(self.make())

    def test_a_failed_start_leaves_nothing_behind(self):
        with self.assertRaises(Exception):
            self.kernels.create(IDENTIFIER, 7, server.kernel_limits({}), {'../escape.txt': {'kind': 'file', 'data': ''}})
        self.assertEqual(self.kernels.count(), 0)


if __name__ == '__main__':
    unittest.main()
