import type { ReactNode } from 'react';

/**
 * The notebook's markdown cells.
 *
 * A notebook's prose is written by the reader, so it is parsed here and turned
 * into React elements — never into HTML. The supported subset is the one the
 * legacy reader draws: headings, lists, fenced code, and inline code, bold,
 * italic and links. Anything else stays text, which is the safe default: an
 * unsupported construct is shown as written instead of being silently dropped.
 */

export type MarkdownBlock =
  | { readonly kind: 'heading'; readonly level: number; readonly spans: readonly Span[] }
  | { readonly kind: 'paragraph'; readonly spans: readonly Span[] }
  | { readonly kind: 'list'; readonly items: readonly (readonly Span[])[] }
  | { readonly kind: 'code'; readonly text: string };

export type Span =
  | { readonly kind: 'text'; readonly text: string }
  | { readonly kind: 'code'; readonly text: string }
  | { readonly kind: 'strong'; readonly text: string }
  | { readonly kind: 'em'; readonly text: string }
  | { readonly kind: 'link'; readonly text: string; readonly href: string };

/** Only the schemes a reader can safely follow are kept as links. */
function safeHref(raw: string): string | null {
  const value = raw.trim();
  if (/^https?:\/\//i.test(value)) return value;
  if (/^mailto:/i.test(value)) return value;
  // A relative link inside the project is meaningful only to a page that can
  // resolve it; the workspace has no such route, so it stays plain text.
  return null;
}

export function parseInline(text: string): readonly Span[] {
  const spans: Span[] = [];
  const pattern = /(`[^`\n]+`)|(\*\*[^*\n]+\*\*)|(\[[^\]\n]*\]\([^)\s]+\))|(\*[^*\n]+\*)/g;
  let index = 0;
  for (const match of text.matchAll(pattern)) {
    const at = match.index ?? 0;
    if (at > index) spans.push({ kind: 'text', text: text.slice(index, at) });
    const token = match[0];
    if (token.startsWith('`')) {
      spans.push({ kind: 'code', text: token.slice(1, -1) });
    } else if (token.startsWith('**')) {
      spans.push({ kind: 'strong', text: token.slice(2, -2) });
    } else if (token.startsWith('[')) {
      const link = /^\[([^\]]*)\]\(([^)\s]+)\)$/.exec(token);
      const href = link === null ? null : safeHref(link[2] ?? '');
      if (link !== null && href !== null) spans.push({ kind: 'link', text: link[1] ?? '', href });
      // A link the page cannot safely follow is shown exactly as it was typed.
      else spans.push({ kind: 'text', text: token });
    } else {
      spans.push({ kind: 'em', text: token.slice(1, -1) });
    }
    index = at + token.length;
  }
  if (index < text.length) spans.push({ kind: 'text', text: text.slice(index) });
  return spans;
}

export function parseMarkdown(source: string): readonly MarkdownBlock[] {
  const blocks: MarkdownBlock[] = [];
  const lines = source.split('\n');
  let list: Span[][] | null = null;
  let fence = false;
  let code: string[] = [];

  const flushList = (): void => {
    if (list !== null && list.length > 0) blocks.push({ kind: 'list', items: list });
    list = null;
  };

  for (const line of lines) {
    if (fence) {
      if (line.trim().startsWith('```')) {
        blocks.push({ kind: 'code', text: code.join('\n') });
        fence = false;
        code = [];
      } else {
        code.push(line);
      }
      continue;
    }
    if (line.trim().startsWith('```')) {
      flushList();
      fence = true;
      code = [];
      continue;
    }
    const heading = /^(#{1,6})\s+(.*)$/.exec(line);
    if (heading !== null) {
      flushList();
      blocks.push({ kind: 'heading', level: Math.min(6, (heading[1] ?? '').length), spans: parseInline(heading[2] ?? '') });
      continue;
    }
    const item = /^\s*[-*]\s+(.*)$/.exec(line);
    if (item !== null) {
      if (list === null) list = [];
      list.push([...parseInline(item[1] ?? '')]);
      continue;
    }
    if (line.trim() === '') {
      flushList();
      continue;
    }
    flushList();
    blocks.push({ kind: 'paragraph', spans: parseInline(line) });
  }
  // A fence that never closed is still the reader's code: showing it is better
  // than dropping everything after the opening marker.
  if (fence) blocks.push({ kind: 'code', text: code.join('\n') });
  flushList();
  return blocks;
}

function renderSpans(spans: readonly Span[], keyPrefix: string): ReactNode[] {
  return spans.map((span, index) => {
    const key = `${keyPrefix}-${index}`;
    switch (span.kind) {
      case 'text':
        return <span key={key}>{span.text}</span>;
      case 'code':
        return (
          <code key={key} className="nvnb-md__code">
            {span.text}
          </code>
        );
      case 'strong':
        return <strong key={key}>{span.text}</strong>;
      case 'em':
        return <em key={key}>{span.text}</em>;
      case 'link':
        return (
          <a key={key} href={span.href} target="_blank" rel="noopener noreferrer">
            {span.text}
          </a>
        );
    }
  });
}

/** The blocks as elements. Empty prose says so instead of rendering nothing. */
export function renderMarkdown(source: string): ReactNode {
  const blocks = parseMarkdown(source);
  if (blocks.length === 0) return <p className="nvnb-md__empty">سلول متن خالی است.</p>;
  return blocks.map((block, index) => {
    const key = `b-${index}`;
    switch (block.kind) {
      case 'heading': {
        // h1 and h2 inside a cell would outrank the panel's own heading, so the
        // levels are shifted into the cell's range.
        const Tag = (`h${Math.min(6, block.level + 2)}`) as 'h3';
        return <Tag key={key} className="nvnb-md__heading">{renderSpans(block.spans, key)}</Tag>;
      }
      case 'paragraph':
        return <p key={key} className="nvnb-md__paragraph">{renderSpans(block.spans, key)}</p>;
      case 'list':
        return (
          <ul key={key} className="nvnb-md__list">
            {block.items.map((item, itemIndex) => (
              <li key={`${key}-${itemIndex}`}>{renderSpans(item, `${key}-${itemIndex}`)}</li>
            ))}
          </ul>
        );
      case 'code':
        return (
          <pre key={key} className="nvnb-md__pre">
            <code>{block.text}</code>
          </pre>
        );
    }
  });
}
