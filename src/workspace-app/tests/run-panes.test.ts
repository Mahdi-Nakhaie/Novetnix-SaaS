import assert from 'node:assert/strict';
import test from 'node:test';
import { parseProblems } from '../src/workspace/RunPanes';

/**
 * Reading a traceback.
 *
 * The Problems pane may only report what Python's own traceback says: the file
 * and line of a frame, and the exception line. A line number that the run did
 * not name is exactly the kind of confident wrong answer this parser avoids.
 */

test('a traceback yields its file, line and exception', () => {
  const stderr = [
    'Traceback (most recent call last):',
    '  File "/workspace/main.py", line 7, in <module>',
    '    print(undefined_name)',
    'NameError: name \'undefined_name\' is not defined',
  ].join('\n');
  const problems = parseProblems(stderr);
  assert.equal(problems.length, 1);
  assert.equal(problems[0]?.file, '/workspace/main.py');
  assert.equal(problems[0]?.line, 7);
  assert.match(problems[0]?.message ?? '', /NameError/);
});

test('several frames keep the exception and the last frame it named', () => {
  const stderr = [
    'Traceback (most recent call last):',
    '  File "a.py", line 2, in <module>',
    '    f()',
    '  File "b.py", line 9, in f',
    '    raise ValueError("no")',
    'ValueError: no',
  ].join('\n');
  const problems = parseProblems(stderr);
  assert.equal(problems.length, 1);
  assert.equal(problems[0]?.file, 'b.py');
  assert.equal(problems[0]?.line, 9);
});

test('a message with no frame keeps its text and no line', () => {
  const problems = parseProblems('SyntaxError: invalid syntax');
  assert.equal(problems.length, 1);
  assert.equal(problems[0]?.file, null);
  assert.equal(problems[0]?.line, null);
});

test('ordinary output is not turned into a problem', () => {
  assert.deepEqual(parseProblems('hello\nworld\n'), []);
  assert.deepEqual(parseProblems(''), []);
});

test('a warning is reported like an error, because it is what the run said', () => {
  const problems = parseProblems('UserWarning: deprecated');
  assert.equal(problems.length, 1);
  assert.match(problems[0]?.message ?? '', /UserWarning/);
});
