import importlib.metadata
import pathlib
import runpy
import shlex
import subprocess
import sys

# Commands are parsed with normal shell quoting, so `python -c "print(1)"` sees
# `print(1)` rather than the quotes. Only the allow-listed verbs run, and shell
# operators are rejected before anything can chain two commands together.
OPERATORS = {c for c in ';&|<>`$(){}[]*?!~\\\n'}
VERBS = {'python', 'python3', 'ls', 'dir', 'cat', 'type', 'pwd', 'pip'}


# A refused or failed command is reported the way a shell reports it: one line
# on stderr and a non-zero exit code. Letting the exception escape would print
# an interpreter traceback and hide the reason from the caller.
def terminal(command):
    try:
        dispatch(command)
    except SystemExit:
        raise
    except (ValueError, OSError) as error:
        print(error, file=sys.stderr)
        raise SystemExit(2)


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


def dispatch(command):
    if not command.strip():
        return
    if unquoted_operator(command):
        raise ValueError('Shell operators are not supported.')
    args = shlex.split(command)
    if not args:
        return
    verb, *args = args
    if verb not in VERBS:
        raise ValueError('Unsupported command. Use help for available commands. Shell operators are not supported.')
    root = pathlib.Path.cwd().resolve()

    def path(value):
        candidate = (root / value).resolve()
        if not candidate.is_relative_to(root):
            raise ValueError('Only project-relative paths are allowed.')
        return candidate

    # `python -c` is handed to a child interpreter with the code as a single
    # argument, so the program's own exit code and stderr reach the caller.
    if verb in ('python', 'python3') and len(args) == 2 and args[0] == '-c':
        raise SystemExit(subprocess.call([sys.executable, '-I', '-B', '-c', args[1]]))

    if verb in ('python', 'python3'):
        if args and args[0].endswith('.py'):
            target = path(args[0])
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
        print(target.read_text(encoding='utf-8'))
    elif verb == 'pwd' and not args:
        print('/workspace')
    elif verb == 'pip' and args == ['list']:
        for package in sorted(importlib.metadata.distributions(), key=lambda p: p.metadata['Name'].lower()):
            print(package.metadata['Name'] + '==' + package.version)
    elif verb == 'pip' and args and args[0] == 'install':
        raise ValueError('Packages are preinstalled; online installation is disabled in the isolated runtime. Use pip list.')
    else:
        raise ValueError('Unsupported command. Use help for available commands. Shell operators are not supported.')
