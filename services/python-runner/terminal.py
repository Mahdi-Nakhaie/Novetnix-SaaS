import ast
import fnmatch
import importlib.metadata
import os
import pathlib
import runpy
import shlex
import shutil
import subprocess
import sys

# The sandbox captures this program's output in a file rather than a terminal,
# so Python would block-buffer it and a long command would show nothing until it
# finished. Flushing each line makes the output arrive as it is produced, which
# is also what lets a stopped command keep the lines it already printed (the
# runner reads the sandbox's own output file before removing it).
for _stream in (sys.stdout, sys.stderr):
    try:
        _stream.reconfigure(line_buffering=True)
    except (AttributeError, ValueError):
        pass

# The terminal program is injected into the project as noventix_terminal.py and
# runs from there, where policy.py does not exist; inside the image it does. The
# fallback mirrors policy.EXTENSIONS so `touch` refuses a file the workspace
# could not save back either way.
try:
    from policy import EXTENSIONS
except ImportError:  # injected into a project, not imported from the image
    EXTENSIONS = {'py', 'ipynb', 'txt', 'csv', 'json', 'md', 'png', 'jpg', 'jpeg',
                  'webp', 'bmp', 'joblib', 'pkl', 'npy', 'npz'}

# The terminal is a Python prompt inside the sandbox, not a Linux shell. A line
# is first matched against the small set of helper commands below; anything else
# is handed to a fresh Python interpreter. Nothing here reaches a host shell:
# helpers are implemented in this file, and Python runs as a child process with
# `-I -B`, inside the container the runner already isolated.
HELPERS = {'python', 'python3', 'pip', 'ls', 'dir', 'cat', 'type', 'pwd', 'cd', 'help',
           'mkdir', 'touch', 'cp', 'mv', 'head', 'tail', 'tree', 'find', 'grep', 'wc'}

# Verbs a shell would have and this terminal deliberately does not. Naming them
# turns "NameError: name 'rm' is not defined" into a sentence that says what to
# use instead. The file commands that *are* supported are in HELPERS above.
SHELL_ONLY = {
    'rmdir', 'rm', 'ln', 'chmod', 'chown', 'sed', 'awk', 'sort', 'uniq', 'echo',
    'export', 'unset', 'source', 'env', 'which', 'whereis', 'ps', 'kill', 'pkill',
    'df', 'du', 'free', 'top', 'curl', 'wget', 'git', 'sudo', 'su', 'apt', 'apt-get',
    'docker', 'bash', 'sh', 'zsh', 'node', 'npm', 'yarn', 'conda', 'tar', 'zip',
    'unzip', 'ssh', 'scp', 'nano', 'vim', 'vi', 'make', 'gcc', 'history', 'exit',
}

# Shell operators are rejected only for helper commands, where they would mean
# "chain another command". Python code is free to contain any character. `*` and
# `?` are not in this set: with no shell in front of the command they are only a
# name pattern for `find -name`, never a second command.
OPERATORS = {c for c in ';&|<>`$(){}[]!~\\\n'}

# The sandbox mounts the project at /workspace and every command runs inside it.
# A command may move within that tree, never outside it: every path is resolved
# and checked against this root before it is used.
ROOT = pathlib.Path('/workspace').resolve()

# The entrypoint PHP injects for each terminal run lives in the project folder
# like any other file. It is an implementation detail, so the user-facing
# commands neither list it nor read it.
INTERNAL = 'noventix_terminal.py'

HELP = '''NOVENTIX Python terminal — commands

Python
  print("Hello NOVENTIX")   one line of Python runs as written
  2 + 2                     an expression prints its value (4)
  python -c "code"          the same, naming the interpreter
  python main.py            runs a project script from its own folder
  Variables do not survive between commands: every command starts a new
  interpreter, so `x = 10` followed by `print(x)` raises NameError.

Files (inside the project only)
  pwd                       print the absolute working directory
  ls [-a] [-l] [path]       list a project folder
  tree [path]               the project tree, folders first
  cd <dir>                  change this session's directory
  mkdir [-p] <dir>          create a folder (with -p, its parents too)
  touch <file>              create an empty file, or update its timestamp
  cat <file>                print a project file (1 MB limit)
  head [-n N] <file>        the first N lines (10 by default)
  tail [-n N] <file>        the last N lines
  cp <source> <target>      copy a file or a folder
  mv <source> <target>      move or rename a file or a folder
  wc <file>                 lines, words and bytes
  find [path] [-name PAT]   list project files, optionally by name pattern
  grep [-n] <text> <path>   find a line of text in files (folders included)

Runtime
  python --version          the interpreter version
  pip list                  installed packages
  pip show <package>        metadata of one installed package
  pip install <package>     refused: the sandbox has no network
  help                      this text

Not available: rm, echo, pipes (|), redirection (>), &, and running other
shells. Use Python instead — os.remove, pathlib, shutil. Every command runs in
the isolated runtime under your plan's time and memory ceiling. Files it creates
or changes are saved to the project when the command ends, exactly like the
output, so the Explorer shows them without a second step.'''


# A refused or failed command is reported the way a shell reports it: one line
# on stderr and a non-zero exit code. Letting the exception escape would print
# an interpreter traceback and hide the reason from the caller.
def terminal(command):
    try:
        directory = dispatch(command)
    except SystemExit:
        raise
    except (ValueError, OSError) as error:
        print(error, file=sys.stderr)
        raise SystemExit(2)
    # `cd` prints the directory it moved to, like a shell, so the caller can
    # show it and keep it for the next command in the same session.
    if directory is not None:
        print(display(directory))
    return directory


def unquoted_operator(command):
    quote = None
    for char in command:
        if quote:
            if char == quote:
                quote = None
            elif char == '\\' and quote == '"':
                continue
        elif char in '"\'':
            quote = char
        elif char in OPERATORS:
            return True
    return False


# The verb decides the branch, and only the verb: `cat` is a helper while
# `print(...)` and `x = 10` are Python. Trailing operator characters are stripped
# so `pwd; ls` is still recognised as a helper line that tries to chain.
def verb_of(command):
    head = command.split(maxsplit=1)[0]
    return head.rstrip(';|&<>')


# The directory is carried between commands as a workspace-relative path, so a
# session never depends on the host's absolute layout. The empty string is the
# project root, which is where every session starts.
def relative(candidate):
    candidate = candidate.resolve()
    if not candidate.is_relative_to(ROOT):
        raise ValueError('Only project-relative paths are allowed.')
    inside = candidate.relative_to(ROOT).as_posix()
    # The root itself is the empty string everywhere else in the session model,
    # so `cd /workspace` reports the same value the session started with.
    return '' if inside == '.' else inside


def display(relative_path):
    return (ROOT / relative_path).as_posix()


# Bare Python runs in a child interpreter so its exit code, stdout and stderr
# reach the caller unchanged and nothing it defines leaks into the next command.
# A single expression is evaluated and printed the way a REPL prints it, which is
# what makes `2 + 2` answer 4 instead of staying silent; statements run as a
# program. Wrapper frames are cut from a traceback, so the user sees their own
# line and never this file.
RUNNER = r'''import ast, sys, traceback
SOURCE = %r

def _report(error):
    frame = error.__traceback__
    while frame is not None and frame.tb_frame.f_code.co_filename != '<terminal>':
        frame = frame.tb_next
    sys.stderr.write(''.join(traceback.format_exception(type(error), error, frame)))
    raise SystemExit(1)

def _main(source):
    try:
        tree = ast.parse(source, '<terminal>', 'exec')
    except SyntaxError as error:
        sys.stderr.write(''.join(traceback.format_exception_only(error)))
        raise SystemExit(1)
    scope = {'__name__': '__main__', '__doc__': None, '__package__': None}
    try:
        if len(tree.body) == 1 and isinstance(tree.body[0], ast.Expr):
            value = eval(compile(ast.Expression(tree.body[0].value), '<terminal>', 'eval'), scope)
            if value is not None:
                print(repr(value))
        else:
            exec(compile(tree, '<terminal>', 'exec'), scope)
    except SystemExit:
        raise
    except BaseException as error:
        _report(error)

_main(SOURCE)
'''


def run_python(source):
    # `-u` is the only flag that survives `-I`: isolated mode ignores every
    # PYTHON* variable, so a user program's output would otherwise stay in its
    # buffer until the process ended.
    raise SystemExit(subprocess.call([sys.executable, '-I', '-B', '-u', '-c', RUNNER % source], cwd=os.getcwd()))


def dispatch(command):
    if not command.strip():
        return None
    verb = verb_of(command)
    if verb in HELPERS:
        if unquoted_operator(command):
            raise ValueError('Shell operators are not supported. Run one command per line.')
        return helper(shlex.split(command))
    if verb in SHELL_ONLY:
        raise ValueError("'%s' is not available: this is a Python terminal, not a shell. Type help, or use Python such as os.makedirs() and shutil." % verb)
    # Anything that is not a helper is Python, which is what the panel promises.
    run_python(command)


# A listing, a search or a tree is a summary, not a dump: past this many lines
# the command says so and stops, so one recursive grep cannot flood the panel.
MAX_LINES = 500


def _walk(base):
    """Every file and folder under `base`, folders before files, bounded by the
    caller. Symlinks are skipped so a loop cannot run forever, and the terminal's
    own entrypoint is never listed."""
    for item in sorted(base.iterdir(), key=lambda p: (not p.is_dir(), p.name.lower())):
        if item.is_symlink():
            continue
        if item.name == INTERNAL and item.parent == ROOT:
            continue
        yield item
        if item.is_dir():
            yield from _walk(item)


def _flags(args):
    """Split leading short options from the operands: ({'a','l'}, rest)."""
    letters, rest = set(), list(args)
    while rest and rest[0].startswith('-') and rest[0] != '-':
        option = rest.pop(0)
        for letter in option[1:]:
            letters.add(letter)
    return letters, rest


def helper(args):
    verb, *args = args
    if verb not in HELPERS:
        raise ValueError('Unsupported command. Type help for available commands.')

    def path(value):
        candidate = (pathlib.Path.cwd() / value).resolve()
        if not candidate.is_relative_to(ROOT):
            raise ValueError('Only project-relative paths are allowed.')
        return candidate

    def internal(target):
        return target.name == INTERNAL and target.parent == ROOT

    def existing(value):
        target = path(value)
        if not target.exists():
            raise ValueError('No such file or folder: ' + value)
        if internal(target):
            raise ValueError('This file is internal to the terminal.')
        return target

    def readable(value):
        target = existing(value)
        if target.is_file() and target.stat().st_size > 1048576:
            raise ValueError('File is too large.')
        return target

    def creatable(value, folder=False):
        target = path(value)
        if internal(target):
            raise ValueError('This file is internal to the terminal.')
        if not target.parent.is_dir():
            raise ValueError('The folder above ' + value + ' does not exist; create it first.')
        if not folder and not target.is_dir() and target.suffix.lower().lstrip('.') not in EXTENSIONS:
            raise ValueError('Unsupported file type: ' + value + '. Use one of: '
                             + ', '.join(sorted(EXTENSIONS)) + '.')
        return target

    def lines_of(value):
        target = readable(value)
        if target.is_dir():
            raise ValueError('This command reads a file, not a folder: ' + value)
        text = target.read_bytes().decode('utf-8', 'replace')
        return text.splitlines()

    # The project's own entrypoints are run the way `python path/script.py` runs
    # them in a shell, so sibling imports and `open('data.csv')` work.
    if verb in ('python', 'python3') and len(args) == 2 and args[0] == '-c':
        run_python(args[1])

    if verb in ('python', 'python3'):
        if args and args[0].endswith('.py'):
            target = path(args[0])
            if target.name == INTERNAL:
                raise ValueError('This file is internal to the terminal and cannot be run.')
            os.chdir(target.parent)
            sys.path.insert(0, str(target.parent))
            sys.argv = [str(target), *args[1:]]
            runpy.run_path(str(target), run_name='__main__')
        elif args == ['--version']:
            print(sys.version.split()[0])
        elif args[:2] == ['-m', 'pip']:
            return helper(['pip', *args[2:]])
        elif args == ['-m', 'pytest']:
            raise ValueError('pytest is not installed in this runtime. Write asserts in a script and run it with python.')
        else:
            raise ValueError('Use python main.py, python --version, python -m pip list or python -c "code".')
    elif verb in ('ls', 'dir'):
        flags, operands = _flags(args)
        if flags - {'a', 'l'}:
            raise ValueError('ls takes -a (all) and -l (long) only.')
        if len(operands) > 1:
            raise ValueError('ls takes one folder.')
        folder = path(operands[0] if operands else '.')
        if not folder.is_dir():
            raise ValueError('Not a folder: ' + operands[0])
        entries = sorted(folder.iterdir(), key=lambda p: (not p.is_dir(), p.name.lower()))
        entries = [item for item in entries if not (item.name == INTERNAL and item.parent == ROOT)]
        if not flags & {'a'}:
            entries = [item for item in entries if not item.name.startswith('.')]
        for item in entries[:MAX_LINES]:
            suffix = '/' if item.is_dir() else ''
            if 'l' in flags:
                size = '-' if item.is_dir() else str(item.stat().st_size)
                print(size.rjust(9) + '  ' + item.name + suffix)
            else:
                print(item.name + suffix)
        if len(entries) > MAX_LINES:
            print('… ' + str(len(entries) - MAX_LINES) + ' more; list a folder to narrow it.')
    elif verb == 'tree' and len(args) <= 1:
        folder = path(args[0] if args else '.')
        if not folder.is_dir():
            raise ValueError('Not a folder: ' + (args[0] if args else '.'))
        print(display(relative(folder)) + '/')
        shown = 0

        def branch(current, prefix):
            nonlocal shown
            items = list(_walk(current))
            for index, item in enumerate(items):
                if shown >= MAX_LINES:
                    return
                last = index == len(items) - 1
                print(prefix + ('└── ' if last else '├── ') + item.name + ('/' if item.is_dir() else ''))
                shown += 1
                if item.is_dir():
                    branch(item, prefix + ('    ' if last else '│   '))

        branch(folder, '')
    elif verb == 'cd' and len(args) == 1:
        target = path(args[0])
        if not target.is_dir():
            raise ValueError('Not a directory: ' + args[0])
        os.chdir(target)
        return relative(target)
    elif verb == 'cd':
        raise ValueError('cd takes exactly one folder, for example: cd datasets')
    elif verb == 'pwd' and not args:
        print(display(relative(pathlib.Path.cwd())))
    elif verb == 'mkdir':
        flags, operands = _flags(args)
        if flags - {'p'}:
            raise ValueError('mkdir takes -p (create parents) only.')
        if not operands:
            raise ValueError('mkdir needs a folder name.')
        for name in operands:
            target = path(name)
            if internal(target):
                raise ValueError('This file is internal to the terminal.')
            if 'p' in flags:
                target.mkdir(parents=True, exist_ok=True)
            else:
                if target.exists():
                    raise ValueError('Already exists: ' + name)
                if not target.parent.is_dir():
                    raise ValueError('The folder above ' + name + ' does not exist; use mkdir -p.')
                target.mkdir()
    elif verb == 'touch':
        if not args:
            raise ValueError('touch needs a file name.')
        for name in args:
            target = creatable(name)
            if target.is_dir():
                raise ValueError('This is a folder: ' + name)
            target.touch()
    elif verb in ('cat', 'type') and len(args) == 1:
        if args[0].startswith('-'):
            raise ValueError('cat prints a whole file and takes no options.')
        # Datasets have no encoding guarantee, so decode defensively instead of
        # failing a legitimate CSV read on one undecodable byte.
        print(readable(args[0]).read_bytes().decode('utf-8', 'replace'), end='')
    elif verb in ('head', 'tail'):
        operands, count = list(args), 10
        if operands[:1] == ['-n']:
            if len(operands) < 3 or not operands[1].isdigit():
                raise ValueError(verb + ' -n needs a number and a file.')
            count, operands = int(operands[1]), operands[2:]
        elif operands and operands[0].startswith('-'):
            raise ValueError(verb + ' takes -n N only.')
        if len(operands) != 1:
            raise ValueError(verb + ' needs one file.')
        body = lines_of(operands[0])
        for line in body[:count] if verb == 'head' else body[-count:] if count else []:
            print(line)
    elif verb == 'wc' and len(args) == 1:
        target = readable(args[0])
        if target.is_dir():
            raise ValueError('wc reads a file, not a folder.')
        data = target.read_bytes()
        text = data.decode('utf-8', 'replace')
        print(str(len(text.splitlines())) + ' ' + str(len(text.split())) + ' ' + str(len(data)) + ' ' + args[0])
    elif verb in ('cp', 'mv') and len(args) == 2:
        source = existing(args[0])
        target = path(args[1])
        if internal(target):
            raise ValueError('This file is internal to the terminal.')
        if target.is_dir():
            target = target / source.name
        if not target.parent.is_dir():
            raise ValueError('The folder above ' + args[1] + ' does not exist.')
        if source.is_dir():
            if target.exists():
                raise ValueError('Already exists: ' + args[1])
            if verb == 'cp':
                shutil.copytree(source, target)
            else:
                shutil.move(str(source), str(target))
        elif target.exists() and verb == 'cp':
            raise ValueError('Already exists: ' + args[1] + '. Move it first or choose another name.')
        elif target.is_dir():
            raise ValueError('Cannot replace a folder with a file: ' + args[1])
        elif verb == 'cp':
            shutil.copy2(source, target)
        else:
            shutil.move(str(source), str(target))
    elif verb in ('cp', 'mv'):
        raise ValueError(verb + ' needs a source and a target.')
    elif verb == 'find':
        operands, pattern = list(args), None
        if operands and operands[0] != '-name':
            operands.pop(0)
        if operands[:1] == ['-name']:
            if len(operands) != 2:
                raise ValueError('find -name needs a pattern.')
            pattern, operands = operands[1], operands[2:]
        if operands:
            raise ValueError('find takes a folder and -name PATTERN.')
        base = path(args[0]) if args and args[0] != '-name' else path('.')
        if not base.exists():
            raise ValueError('No such folder.')
        shown = 0
        for item in ([base] if base.is_file() else _walk(base)):
            if pattern and not fnmatch.fnmatch(item.name, pattern):
                continue
            if shown >= MAX_LINES:
                print('… more results; narrow the pattern.')
                break
            print(relative(item) or '.')
            shown += 1
    elif verb == 'grep':
        operands, numbered = list(args), False
        if operands[:1] == ['-n']:
            numbered, operands = True, operands[1:]
        if operands and operands[0].startswith('-'):
            raise ValueError('grep takes -n (line numbers) only.')
        if len(operands) < 2:
            raise ValueError('grep needs a text and a file or folder.')
        needle, shown = operands[0], 0
        for name in operands[1:]:
            base = existing(name)
            for file in ([base] if base.is_file() else _walk(base)):
                if file.is_dir() or file.is_symlink() or file.stat().st_size > 1048576:
                    continue
                try:
                    text = file.read_bytes().decode('utf-8')
                except UnicodeDecodeError:
                    continue
                where = relative(file)
                for number, line in enumerate(text.splitlines(), 1):
                    if needle not in line:
                        continue
                    if shown >= MAX_LINES:
                        print('… more matches; narrow the search.')
                        return None
                    print((where + ':' + str(number) + ':' if numbered else where + ':') + line)
                    shown += 1
    elif verb == 'pip' and args == ['list']:
        for package in sorted(importlib.metadata.distributions(), key=lambda p: p.metadata['Name'].lower()):
            print(package.metadata['Name'] + '==' + package.version)
    elif verb == 'pip' and len(args) == 2 and args[0] == 'show':
        try:
            meta = importlib.metadata.metadata(args[1])
        except importlib.metadata.PackageNotFoundError:
            raise ValueError('Package not installed: ' + args[1])
        for key in ('Name', 'Version', 'Summary', 'Requires', 'Home-page', 'License'):
            value = meta.get(key)
            if value:
                print(key + ': ' + str(value))
    elif verb == 'pip' and args and args[0] == 'install':
        raise ValueError('Packages are preinstalled; online installation is disabled in the isolated runtime. Use pip list.')
    elif verb == 'help' and not args:
        print(HELP)
    else:
        raise ValueError('Unsupported command. Type help for available commands.')
    return None
