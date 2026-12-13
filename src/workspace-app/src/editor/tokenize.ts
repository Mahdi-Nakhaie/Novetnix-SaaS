/**
 * The editor's syntax colouring, as data.
 *
 * The legacy workspace paints code with a hand-written tokenizer over a
 * `<textarea>`: comments, strings, numbers, keywords and decorators, plus a
 * `<pre>` layer that carries the colours. There is no editor library in this
 * project to reuse, and adding one would be a second engine with its own bundle
 * cost and its own behaviour to reconcile — so the same tokenizer is ported
 * here, with one change that matters: it returns tokens instead of an HTML
 * string. Nothing is assembled with `innerHTML`, so the text can never be read
 * as markup, whatever the reader types.
 *
 * The tokenizer never changes the text. It classifies it, and the textarea
 * underneath stays the single source of truth for what is in the file.
 */

export type TokenClass =
  | 'comment'
  | 'string'
  | 'keyword'
  | 'builtin'
  | 'number'
  | 'decorator'
  | 'bracket-1'
  | 'bracket-2'
  | 'bracket-3'
  | 'bracket-4'
  | 'plain';

export interface Token {
  readonly text: string;
  readonly cls: TokenClass;
}

const KEYWORDS = new Set(
  'False None True and as assert async await break class continue def del elif else except finally for from global if import in is lambda nonlocal not or pass raise return try while with yield match case'.split(
    ' ',
  ),
);

const BUILTINS = new Set(
  'print len range str int float bool list dict set tuple sum min max abs round sorted enumerate zip map filter open input type isinstance super object repr format any all'.split(
    ' ',
  ),
);

export interface TokenizeOptions {
  /** Paint bracket pairs in four rotating colours. */
  readonly brackets?: boolean;
}

/**
 * Splits the source into coloured runs.
 *
 * Consecutive plain characters are merged into one token: a 2,000-line file
 * would otherwise produce one element per character, and the overlay would be
 * slower than the textarea it sits behind.
 */
export function tokenize(source: string, options: TokenizeOptions = {}): readonly Token[] {
  const tokens: Token[] = [];
  const push = (text: string, cls: TokenClass): void => {
    if (text === '') return;
    const last = tokens[tokens.length - 1];
    // Adjacent plain runs are one run; a coloured run is never merged, because
    // its class is the point.
    if (cls === 'plain' && last !== undefined && last.cls === 'plain') {
      tokens[tokens.length - 1] = { text: last.text + text, cls: 'plain' };
      return;
    }
    tokens.push({ text, cls });
  };

  let index = 0;
  let depth = 0;
  while (index < source.length) {
    const rest = source.slice(index);

    const decorator = /^@[A-Za-z_][\w.]*/.exec(rest);
    if (decorator !== null) {
      push(decorator[0], 'decorator');
      index += decorator[0].length;
      continue;
    }

    const comment = /^#[^\n]*/.exec(rest);
    if (comment !== null) {
      push(comment[0], 'comment');
      index += comment[0].length;
      continue;
    }

    const string = /^(?:[rRbBuUfF]{0,2})("""[\s\S]*?"""|'''[\s\S]*?'''|"(?:[^"\\\n]|\\.)*"|'(?:[^'\\\n]|\\.)*')/.exec(rest);
    if (string !== null) {
      push(string[0], 'string');
      index += string[0].length;
      continue;
    }

    // A quote that never closes is still a string the reader is typing. It is
    // coloured to the end of the line so the editor does not flicker between
    // "string" and "plain" on every keystroke; the text itself is untouched.
    const openString = /^[rRbBuUfF]{0,2}["'][^\n]*/.exec(rest);
    if (openString !== null) {
      push(openString[0], 'string');
      index += openString[0].length;
      continue;
    }

    const word = /^[A-Za-z_]\w*/.exec(rest);
    if (word !== null) {
      const value = word[0];
      push(value, KEYWORDS.has(value) ? 'keyword' : BUILTINS.has(value) ? 'builtin' : 'plain');
      index += value.length;
      continue;
    }

    const number = /^(?:0[xXbBoO][0-9a-fA-F_]+|\d[\d_]*(?:\.\d[\d_]*)?(?:[eE][+-]?\d+)?)/.exec(rest);
    if (number !== null) {
      push(number[0], 'number');
      index += number[0].length;
      continue;
    }

    const char = source[index] ?? '';
    if (options.brackets === true) {
      if ('([{'.includes(char)) {
        push(char, bracketClass(depth));
        depth += 1;
        index += 1;
        continue;
      }
      if (')]}'.includes(char)) {
        depth = Math.max(0, depth - 1);
        push(char, bracketClass(depth));
        index += 1;
        continue;
      }
    }

    push(char, 'plain');
    index += 1;
  }
  return tokens;
}

function bracketClass(depth: number): TokenClass {
  // The legacy palette rotates through four bracket colours; the modulo is what
  // makes nesting readable at a glance.
  switch (depth % 4) {
    case 1:
      return 'bracket-2';
    case 2:
      return 'bracket-3';
    case 3:
      return 'bracket-4';
    default:
      return 'bracket-1';
  }
}

/** Line numbers as the gutter prints them, for a file of `lines` rows. */
export function gutter(lines: number): readonly number[] {
  return Array.from({ length: Math.max(1, lines) }, (_, index) => index + 1);
}

export function countLines(text: string): number {
  return text.split('\n').length;
}

/**
 * The indentation one Tab press inserts at the caret.
 *
 * Spaces, not a tab character: the project's files are read by Python, by the
 * diff view and by the terminal, and a tab width that differs between them
 * would misalign the same file in three places.
 */
export function indentFor(text: string, start: number, size: number): { readonly text: string; readonly caret: number } {
  const lineStart = text.lastIndexOf('\n', Math.max(0, start - 1)) + 1;
  const before = text.slice(lineStart, start);
  // A caret inside leading whitespace completes the indent to the next stop
  // instead of adding a whole unit on top of a partial one.
  const spaces = /^ *$/.test(before) ? size - (before.length % size) : size;
  const insert = ' '.repeat(spaces);
  return {
    text: text.slice(0, start) + insert + text.slice(start),
    caret: start + spaces,
  };
}

/**
 * Outdent: removes up to one indent unit of leading spaces from the caret's
 * line, and reports where the caret lands so the caller can keep it in place.
 */
export function outdentFor(text: string, start: number, size: number): { readonly text: string; readonly caret: number } {
  const lineStart = text.lastIndexOf('\n', Math.max(0, start - 1)) + 1;
  let removable = 0;
  while (removable < size && text[lineStart + removable] === ' ') removable += 1;
  if (removable === 0) return { text, caret: start };
  return {
    text: text.slice(0, lineStart) + text.slice(lineStart + removable),
    caret: Math.max(lineStart, start - removable),
  };
}
