import contextlib
import io
import os
import pathlib
import subprocess
import sys
import tempfile
import unittest

sys.path.insert(0, str(pathlib.Path(__file__).resolve().parent.parent))
import terminal  # noqa: E402


class DispatchTest(unittest.TestCase):
    """A line is a helper command only when its verb is one; everything else is
    Python. These cases pin that split so a new helper cannot swallow code."""

    def setUp(self):
        self.original = terminal.run_python
        self.sources = []
        terminal.run_python = self.sources.append

    def tearDown(self):
        terminal.run_python = self.original

    def routed(self, command):
        self.sources.clear()
        terminal.dispatch(command)
        return list(self.sources)

    def test_python_code_is_python(self):
        for source in ['print("Hello NOVENTIX")', '2 + 2', 'x = 10', 'print(x)', 'import math', 'for i in range(2):\n    print(i)']:
            self.assertEqual(self.routed(source), [source], source)

    def test_helper_verbs_are_not_python(self):
        for source in ['pwd', 'ls .', 'help', 'cat data.txt', 'cd .']:
            self.sources.clear()
            try:
                with contextlib.redirect_stdout(io.StringIO()):
                    terminal.dispatch(source)
            except (ValueError, OSError):
                pass
            self.assertEqual(self.sources, [], source)

    def test_shell_only_verbs_explain_themselves(self):
        for source in ['mkdir demo', 'rm -rf /', 'echo hi', 'grep x f']:
            with self.assertRaises(ValueError) as caught:
                terminal.dispatch(source)
            self.assertIn('not a shell', str(caught.exception))
            self.assertIn('help', str(caught.exception))

    def test_helpers_reject_shell_chaining(self):
        with self.assertRaises(ValueError) as caught:
            terminal.dispatch('pwd; rm -rf /')
        self.assertIn('Shell operators', str(caught.exception))

    def test_python_may_contain_shell_characters(self):
        source = 'print(1); print(2)'
        self.assertEqual(self.routed(source), [source])


class RunnerTest(unittest.TestCase):
    """The wrapper decides output, exit code and traceback shape. It is tested
    by running it exactly as terminal.py runs it."""

    def run_source(self, source):
        return subprocess.run([sys.executable, '-I', '-B', '-c', terminal.RUNNER % source],
                              capture_output=True, text=True, timeout=30)

    def test_expression_prints_its_value(self):
        done = self.run_source('2 + 2')
        self.assertEqual((done.stdout, done.returncode), ('4\n', 0))

    def test_call_prints_only_what_it_prints(self):
        done = self.run_source('print("Hello NOVENTIX")')
        self.assertEqual((done.stdout, done.returncode), ('Hello NOVENTIX\n', 0))

    def test_assignment_is_silent_and_does_not_survive(self):
        self.assertEqual(self.run_source('x = 10').stdout, '')
        done = self.run_source('print(x)')
        self.assertEqual(done.returncode, 1)
        self.assertIn("NameError: name 'x' is not defined", done.stderr)
        self.assertNotIn('RUNNER', done.stderr)

    def test_syntax_error_is_reported_without_wrapper_frames(self):
        done = self.run_source('print(')
        self.assertEqual(done.returncode, 1)
        self.assertIn('SyntaxError', done.stderr)
        self.assertIn('File "<terminal>"', done.stderr)
        self.assertNotIn('Traceback', done.stderr)

    def test_runtime_error_keeps_the_user_frame_only(self):
        done = self.run_source('1/0')
        self.assertEqual(done.returncode, 1)
        self.assertIn('ZeroDivisionError', done.stderr)
        self.assertIn('File "<terminal>", line 1, in <module>', done.stderr)
        self.assertEqual(done.stderr.count('File "'), 1)

    def test_explicit_exit_code_is_preserved(self):
        self.assertEqual(self.run_source('import sys; sys.exit(3)').returncode, 3)

    def test_stderr_and_exit_code_reach_the_caller(self):
        done = self.run_source("import sys; sys.stderr.write('boom\\n'); sys.exit(2)")
        self.assertEqual((done.stderr, done.returncode), ('boom\n', 2))


class HelperTest(unittest.TestCase):
    """Helpers run against a real folder tree so paths, listing and the cd jail
    are exercised, not mocked."""

    def setUp(self):
        self.directory = tempfile.TemporaryDirectory()
        self.root = pathlib.Path(self.directory.name).resolve()
        (self.root / 'datasets').mkdir()
        (self.root / 'data.txt').write_text('alpha\nbeta\n')
        (self.root / 'datasets' / 'scores.csv').write_text('name,score\nada,10\n')
        (self.root / terminal.INTERNAL).write_text('# internal\n')
        self.original_root, self.original_cwd = terminal.ROOT, os.getcwd()
        terminal.ROOT = self.root
        os.chdir(self.root)

    def tearDown(self):
        terminal.ROOT = self.original_root
        os.chdir(self.original_cwd)
        self.directory.cleanup()

    def call(self, command):
        buffer = io.StringIO()
        with contextlib.redirect_stdout(buffer):
            terminal.dispatch(command)
        return buffer.getvalue()

    def test_pwd_is_absolute(self):
        self.assertEqual(self.call('pwd').strip(), str(self.root))

    def test_ls_hides_the_internal_entrypoint(self):
        listing = self.call('ls')
        self.assertIn('datasets/', listing)
        self.assertIn('data.txt', listing)
        self.assertNotIn(terminal.INTERNAL, listing)

    def test_cat_reads_a_project_file(self):
        self.assertEqual(self.call('cat data.txt'), 'alpha\nbeta\n')

    def test_cat_refuses_the_internal_entrypoint(self):
        with self.assertRaises(ValueError):
            terminal.dispatch('cat ' + terminal.INTERNAL)

    def test_cd_moves_and_returns_the_relative_path(self):
        self.assertEqual(terminal.dispatch('cd datasets'), 'datasets')
        self.assertEqual(self.call('pwd').strip(), str(self.root / 'datasets'))
        self.assertEqual(terminal.dispatch('cd ..'), '')
        self.assertEqual(self.call('pwd').strip(), str(self.root))

    def test_cd_cannot_leave_the_project(self):
        with self.assertRaises(ValueError):
            terminal.dispatch('cd ../..')
        with self.assertRaises(ValueError):
            terminal.dispatch('cat /etc/passwd')

    def test_cd_requires_one_argument(self):
        with self.assertRaises(ValueError):
            terminal.dispatch('cd')

    def test_help_documents_the_real_contract(self):
        text = self.call('help')
        for needle in ['print("Hello NOVENTIX")', 'python main.py', 'cd <dir>', 'pip list', 'NameError', 'Not available']:
            self.assertIn(needle, text)

    def test_ls_and_cat_refuse_options(self):
        with self.assertRaises(ValueError):
            terminal.dispatch('ls -l')
        with self.assertRaises(ValueError):
            terminal.dispatch('cat -n data.txt')

    def test_pip_install_is_refused(self):
        with self.assertRaises(ValueError):
            terminal.dispatch('pip install requests')


if __name__ == '__main__':
    unittest.main()
