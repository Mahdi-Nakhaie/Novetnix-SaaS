import { useEffect, useMemo, useRef, useState, type ChangeEvent, type CSSProperties, type KeyboardEvent, type UIEvent } from 'react';
import type { EditorSettings } from '../settings/api';
import { countLines, gutter, indentFor, outdentFor, tokenize, type TokenClass } from './tokenize';

/**
 * The code editor.
 *
 * A `<textarea>` is the source of truth, exactly as in the legacy workspace: the
 * browser already owns selection, undo, copy/paste, the IME and the on-screen
 * keyboard, and replacing that with a custom editing surface is how an editor
 * ends up worse than the one the browser ships.
 *
 * What the textarea cannot do is colour the text, so a `<pre>` sits behind it
 * carrying the tokenized copy. The textarea's own glyphs are transparent and its
 * caret is not, so what the reader sees is the coloured layer while every key
 * still lands in the textarea. Both layers must be laid out identically — same
 * font, same padding, same wrapping — or the caret drifts from its glyphs; that
 * is the one rule this file exists to keep.
 */

const TOKEN_CLASS: Readonly<Record<TokenClass, string>> = {
  comment: 'nved-tok--comment',
  string: 'nved-tok--string',
  keyword: 'nved-tok--keyword',
  builtin: 'nved-tok--builtin',
  number: 'nved-tok--number',
  decorator: 'nved-tok--decorator',
  'bracket-1': 'nved-tok--br1',
  'bracket-2': 'nved-tok--br2',
  'bracket-3': 'nved-tok--br3',
  'bracket-4': 'nved-tok--br4',
  plain: '',
};

export interface CodeEditorProps {
  /** The text the server holds. Changing it replaces the editor's content. */
  readonly savedText: string;
  /** The text on screen; the parent owns it so a tab switch keeps the buffer. */
  readonly value: string;
  readonly onChange: (next: string) => void;
  readonly readOnly: boolean;
  /** Ctrl/Cmd+S. */
  readonly onSave: () => void;
  /** Ctrl/Cmd+F. */
  readonly onFind: () => void;
  readonly label: string;
  /**
   * The account's editor settings. They are applied here rather than in the
   * panel because both layers of the editor — the paint and the textarea —
   * must receive the same metrics, or the caret drifts from its glyphs.
   */
  readonly settings: EditorSettings;
}

export function CodeEditor({ savedText, value, onChange, readOnly, onSave, onFind, label, settings }: CodeEditorProps) {
  const areaRef = useRef<HTMLTextAreaElement | null>(null);
  const paintRef = useRef<HTMLPreElement | null>(null);
  const gutterRef = useRef<HTMLPreElement | null>(null);
  const [caretLine, setCaretLine] = useState(0);
  const tabSize = settings.tab_size;

  // The paint is derived, not stored: the same text always produces the same
  // tokens, so a keystroke re-tokenizes once and nothing else has to be kept in
  // step with the textarea.
  const tokens = useMemo(() => tokenize(value, { brackets: settings.bracket_colors }), [value, settings.bracket_colors]);
  const lines = useMemo(() => gutter(countLines(value)), [value]);

  // A new document (another tab, or a reload from the server) moves the caret
  // to the start: leaving it where the previous file's offset happened to land
  // would put it in the middle of unrelated code.
  useEffect(() => {
    const area = areaRef.current;
    if (area === null) return;
    if (area.value !== value) {
      area.value = value;
      area.scrollTop = 0;
      area.scrollLeft = 0;
    }
  }, [value, savedText]);

  // The current line is read from the textarea itself: the browser owns the
  // caret, so this follows every move without re-implementing selection.
  const trackCaret = (): void => {
    const area = areaRef.current;
    if (area === null) return;
    const line = area.value.slice(0, area.selectionStart).split('\n').length - 1;
    setCaretLine((current) => (current === line ? current : line));
  };

  const syncScroll = (event: UIEvent<HTMLTextAreaElement>): void => {
    const area = event.currentTarget;
    const paint = paintRef.current;
    const numbers = gutterRef.current;
    if (paint !== null) {
      paint.style.transform = `translate(${-area.scrollLeft}px, ${-area.scrollTop}px)`;
    }
    if (numbers !== null) numbers.style.transform = `translateY(${-area.scrollTop}px)`;
  };

  const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>): void => {
    const modifier = event.ctrlKey || event.metaKey;
    if (modifier && (event.key === 's' || event.key === 'S')) {
      event.preventDefault();
      onSave();
      return;
    }
    if (modifier && (event.key === 'f' || event.key === 'F')) {
      event.preventDefault();
      onFind();
      return;
    }
    const area = event.currentTarget;
    // Tab indents instead of moving focus. The editor is the one place where
    // Tab means indentation, and leaving it is what Escape and the toolbar are
    // for; the alternative is a file that cannot be indented at all.
    if (event.key === 'Tab' && !readOnly && !modifier) {
      event.preventDefault();
      const start = area.selectionStart;
      const end = area.selectionEnd;
      if (start === end && !event.shiftKey) {
        const next = indentFor(value, start, tabSize);
        onChange(next.text);
        queueCaret(next.caret);
        return;
      }
      if (start === end && event.shiftKey) {
        const next = outdentFor(value, start, tabSize);
        onChange(next.text);
        queueCaret(next.caret);
        return;
      }
      // A selection is indented line by line, and outdented the same way.
      const before = value.slice(0, start);
      const lineStart = before.lastIndexOf('\n') + 1;
      const selected = value.slice(lineStart, end);
      const rows = selected.split('\n');
      const shifted = rows
        .map((row) => (event.shiftKey ? row.replace(new RegExp(`^ {1,${tabSize}}`), '') : ' '.repeat(tabSize) + row))
        .join('\n');
      onChange(value.slice(0, lineStart) + shifted + value.slice(end));
      queueCaret(start);
      return;
    }
    if (event.key === 'Escape') {
      // Escape leaves the editor so the surrounding keyboard shortcuts work
      // again; a reader who is typing never has to reach for the mouse.
      area.blur();
    }
  };

  /** Moves the caret after React has painted the new text. */
  const queueCaret = (caret: number): void => {
    window.requestAnimationFrame(() => {
      const area = areaRef.current;
      if (area === null) return;
      area.selectionStart = caret;
      area.selectionEnd = caret;
    });
  };

  const onInput = (event: ChangeEvent<HTMLTextAreaElement>): void => {
    onChange(event.target.value);
  };

  // A space drawn as a middle dot is the only way a `<pre>` can show
  // whitespace; the textarea underneath still holds the real characters, so
  // copying and saving are unaffected.
  const paintText = (text: string): string => (settings.whitespace ? text.replace(/ /g, '·') : text);

  const metrics = {
    '--nved-size': `${settings.font_size}px`,
    '--nved-line': `${Math.round(settings.font_size * 1.55)}px`,
    '--nved-tab': String(tabSize),
    '--nved-line-index': String(caretLine),
  } as CSSProperties;

  return (
    <div
      className="nved"
      style={metrics}
      data-readonly={readOnly ? 'true' : 'false'}
      data-wrap={settings.word_wrap ? 'true' : 'false'}
      data-line-highlight={settings.line_highlight ? 'true' : 'false'}
    >
      <pre className="nved__gutter" aria-hidden="true">
        <span ref={gutterRef} className="nved__gutter-inner">
          {lines.join('\n')}
        </span>
      </pre>
      <div className="nved__surface">
        <pre className="nved__paint" aria-hidden="true">
          <span ref={paintRef} className="nved__paint-inner">
            <span className="nved__active-line" aria-hidden="true" />
            {tokens.map((token, index) =>
              token.cls === 'plain' ? (
                paintText(token.text)
              ) : (
                <span key={index} className={TOKEN_CLASS[token.cls]}>
                  {paintText(token.text)}
                </span>
              ),
            )}
            {/* A trailing zero-width space gives both layers the same row count:
                a textarea draws a file's final newline as an empty row and a
                `<pre>` drops it, and the mismatch is what used to put the caret
                one line above its glyphs. */}
            {'​'}
          </span>
        </pre>
        <textarea
          ref={areaRef}
          className="nved__area"
          value={value}
          onChange={onInput}
          onScroll={syncScroll}
          onKeyDown={onKeyDown}
          onSelect={trackCaret}
          readOnly={readOnly}
          spellCheck={false}
          autoCapitalize="off"
          autoComplete="off"
          autoCorrect="off"
          wrap={settings.word_wrap ? 'soft' : 'off'}
          dir="ltr"
          aria-label={label}
          aria-readonly={readOnly}
        />
      </div>
    </div>
  );
}
