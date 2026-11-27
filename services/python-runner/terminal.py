import importlib.metadata
import os
import pathlib
import runpy
import shlex
import subprocess
import sys

# Commands are parsed with normal shell quoting, so `python -c "print(1)"` sees
# `print(1)` rather than the quotes. Only the allow-listed verbs run, and shell
# operators are rejected before anything can chain two commands together.
OPERATORS = {c for c in ';&|<>`$(){}[]*?!~\\\n'}
VERBS = {'python', 'python3', 'ls', 'dir', 'cat', 'type', 'pwd', 'pip', 'cd'}

# The sandbox mounts the project at /workspace and every command runs inside it.
# A command may move within that tree, never outside it: every path is resolved
# and checked against this root before it is used.
ROOT = pathlib.Path('/workspace').resolve()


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


def dispatch(command):
    if not command.strip():
        return None
    if unquoted_operator(command):
        raise ValueError('Shell operators are not supported.')
    args = shlex.split(command)
    if not args:
        return None
    verb, *args = args
    if verb not in VERBS:
        raise ValueError('Unsupported command. Use help for available commands. Shell operators are not supported.')

    def path(value):
        candidate = (pathlib.Path.cwd() / value).resolve()
        if not candidate.is_relative_to(ROOT):
            raise ValueError('Only project-relative paths are allowed.')
        return candidate

    # `python -c` is handed to a child interpreter with the code as a single
    # argument, so the program's own exit code and stderr reach the caller.
    if verb in ('python', 'python3') and len(args) == 2 and args[0] == '-c':
        raise SystemExit(subprocess.call([sys.executable, '-I', '-B', '-c', args[1]]))

    if verb in ('python', 'python3'):
        if args and args[0].endswith('.py'):
            target = path(args[0])
            # A script runs from its own directory, as `python path/script.py`
            # does in a shell, so sibling imports and `open('data.csv')` work
            # for a multi-file project.
            os.chdir(target.parent)
            sys.path.insert(0, str(target.parent))
            sys.argv = [str(target), *args[1:]]
            runpy.run_path(str(target), run_name='__main__')
        elif args == ['--version']:
            print(sys.version.split()[0])
        elif args == ['-m', 'pip', 'list']:
            dispatch('pip list')
        else:
            raise ValueError('Use python main.py, python --version or python -c "code".')
    elif verb in ('ls', 'dir') and len(args) <= 1:
        for item in sorted(path(args[0] if args else '.').iterdir()):
            print(item.name + ('/' if item.is_dir() else ''))
    elif verb in ('cat', 'type') and len(args) == 1:
        target = path(args[0])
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
    elif verb == 'pip' and args == ['list']:
        for package in sorted(importlib.metadata.distributions(), key=lambda p: p.metadata['Name'].lower()):
            print(package.metadata['Name'] + '==' + package.version)
    elif verb == 'pip' and args and args[0] == 'install':
        raise ValueError('Packages are preinstalled; online installation is disabled in the isolated runtime. Use pip list.')
    else:
        raise ValueError('Unsupported command. Use help for available commands. Shell operators are not supported.')
    return None
