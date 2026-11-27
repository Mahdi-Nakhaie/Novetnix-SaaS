import ast
import importlib.metadata
import os
import pathlib
import runpy
import shlex
import subprocess
import sys

# The terminal is a Python prompt inside the sandbox, not a Linux shell. A line
# is first matched against the small set of helper commands below; anything else
# is handed to a fresh Python interpreter. Nothing here reaches a host shell:
# helpers are implemented in this file, and Python runs as a child process with
# `-I -B`, inside the container the runner already isolated.
HELPERS = {'python', 'python3', 'pip', 'ls', 'dir', 'cat', 'type', 'pwd', 'cd', 'help'}

# Verbs a shell would have and this terminal deliberately does not. Naming them
# turns "NameError: name 'mkdir' is not defined" into a sentence that says what
# to use instead.
SHELL_ONLY = {
    'mkdir', 'rmdir', 'rm', 'mv', 'cp', 'touch', 'ln', 'chmod', 'chown', 'find',
    'grep', 'sed', 'awk', 'head', 'tail', 'wc', 'sort', 'uniq', 'echo', 'export',
    'unset', 'source', 'env', 'which', 'whereis', 'ps', 'kill', 'pkill', 'df',
    'du', 'free', 'top', 'curl', 'wget', 'git', 'sudo', 'su', 'apt', 'apt-get',
    'docker', 'bash', 'sh', 'zsh', 'node', 'npm', 'yarn', 'conda', 'tar', 'zip',
    'unzip', 'ssh', 'scp', 'nano', 'vim', 'vi', 'make', 'gcc', 'history', 'exit',
}

# Shell operators are rejected only for helper commands, where they would mean
# "chain another command". Python code is free to contain any character.
OPERATORS = {c for c in ';&|<>`$(){}[]*?!~\\\n'}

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
  ls [path]                 list a project folder
  cat <file>                print a project file (1 MB limit)
  cd <dir>                  change this session's directory
  pwd                       print the absolute working directory

Runtime
  pip list                  installed packages
  pip install <package>     refused: the sandbox has no network
  help                      this text

Not available: mkdir, rm, mv, cp, echo, grep, pipes (|), redirection (>), &.
Use Python instead — os.makedirs, shutil, pathlib. Each command runs in the
isolated runtime under your plan's time and memory ceiling.'''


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
    raise SystemExit(subprocess.call([sys.executable, '-I', '-B', '-c', RUNNER % source], cwd=os.getcwd()))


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


def helper(args):
    verb, *args = args
    if verb not in HELPERS:
        raise ValueError('Unsupported command. Type help for available commands.')

    def path(value):
        candidate = (pathlib.Path.cwd() / value).resolve()
        if not candidate.is_relative_to(ROOT):
            raise ValueError('Only project-relative paths are allowed.')
        return candidate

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
        elif args == ['-m', 'pip', 'list']:
            return helper(['pip', 'list'])
        else:
            raise ValueError('Use python main.py, python --version or python -c "code".')
    elif verb in ('ls', 'dir') and len(args) <= 1:
        if args and args[0].startswith('-'):
            raise ValueError('ls shows names only and takes no options; give it an optional folder.')
        for item in sorted(path(args[0] if args else '.').iterdir()):
            if item.name == INTERNAL:
                continue
            print(item.name + ('/' if item.is_dir() else ''))
    elif verb in ('cat', 'type') and len(args) == 1:
        if args[0].startswith('-'):
            raise ValueError('cat prints a whole file and takes no options.')
        target = path(args[0])
        if target.name == INTERNAL and target.parent == ROOT:
            raise ValueError('This file is internal to the terminal.')
        if target.stat().st_size > 1048576:
            raise ValueError('File is too large.')
        # Datasets have no encoding guarantee, so decode defensively instead of
        # failing a legitimate CSV read on one undecodable byte.
        print(target.read_bytes().decode('utf-8', 'replace'), end='')
    elif verb == 'pwd' and not args:
        print(display(relative(pathlib.Path.cwd())))
    elif verb == 'cd' and len(args) == 1:
        target = path(args[0])
        if not target.is_dir():
            raise ValueError('Not a directory: ' + args[0])
        os.chdir(target)
        return relative(target)
    elif verb == 'cd':
        raise ValueError('cd takes exactly one folder, for example: cd datasets')
    elif verb == 'pip' and args == ['list']:
        for package in sorted(importlib.metadata.distributions(), key=lambda p: p.metadata['Name'].lower()):
            print(package.metadata['Name'] + '==' + package.version)
    elif verb == 'pip' and args and args[0] == 'install':
        raise ValueError('Packages are preinstalled; online installation is disabled in the isolated runtime. Use pip list.')
    elif verb == 'help' and not args:
        print(HELP)
    else:
        raise ValueError('Unsupported command. Type help for available commands.')
    return None
