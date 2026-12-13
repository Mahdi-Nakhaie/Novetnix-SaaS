/**
 * The notebook document's cell operations, as pure functions.
 *
 * The server owns the document: it validates every cell id, type and size, and
 * refuses a save whose revision is stale. These helpers only produce the next
 * list from the current one, so each edit is one value in, one value out and can
 * be tested without a browser or a kernel.
 *
 * The cell id is the key outputs are stored under, so a new cell needs a real
 * UUID — the server refuses anything else, and a reused id would attach one
 * cell's answer to another.
 */

export type CellType = 'code' | 'markdown';

export interface NotebookCell {
  readonly id: string;
  readonly type: CellType;
  readonly source: string;
}

/** The server's own ceiling; a cell larger than this is refused on save. */
export const MAX_CELL_BYTES = 32768;
export const MAX_CELLS = 200;

export function newCellId(): string {
  // `crypto.randomUUID` is available in every browser this app targets and in
  // the test runtime; the fallback exists only so an exotic embedding cannot
  // make the notebook unusable.
  const cryptoApi = globalThis.crypto;
  if (typeof cryptoApi?.randomUUID === 'function') return cryptoApi.randomUUID();
  const bytes = new Uint8Array(16);
  if (typeof cryptoApi?.getRandomValues === 'function') cryptoApi.getRandomValues(bytes);
  else for (let index = 0; index < 16; index += 1) bytes[index] = Math.floor(Math.random() * 256);
  bytes[6] = ((bytes[6] ?? 0) & 0x0f) | 0x40;
  bytes[8] = ((bytes[8] ?? 0) & 0x3f) | 0x80;
  const hex = Array.from(bytes, (byte) => byte.toString(16).padStart(2, '0')).join('');
  return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20)}`;
}

/** Whether the server would accept this document's shape. */
export function isCellId(value: string): boolean {
  return /^[a-f0-9-]{36}$/.test(value);
}

export function insertCell(
  cells: readonly NotebookCell[],
  afterId: string | null,
  type: CellType = 'code',
  source = '',
): readonly NotebookCell[] {
  if (cells.length >= MAX_CELLS) return cells;
  const cell: NotebookCell = { id: newCellId(), type, source };
  if (afterId === null) return [cell, ...cells];
  const at = cells.findIndex((candidate) => candidate.id === afterId);
  if (at === -1) return [...cells, cell];
  return [...cells.slice(0, at + 1), cell, ...cells.slice(at + 1)];
}

export function removeCell(cells: readonly NotebookCell[], id: string): readonly NotebookCell[] {
  return cells.filter((cell) => cell.id !== id);
}

/**
 * Moves a cell one position in a direction.
 *
 * A move that would leave the list is a no-op rather than an error: pressing
 * "up" on the first cell should do nothing, not report a problem.
 */
export function moveCell(cells: readonly NotebookCell[], id: string, direction: -1 | 1): readonly NotebookCell[] {
  const at = cells.findIndex((cell) => cell.id === id);
  if (at === -1) return cells;
  const to = at + direction;
  if (to < 0 || to >= cells.length) return cells;
  const next = [...cells];
  const [moved] = next.splice(at, 1);
  if (moved === undefined) return cells;
  next.splice(to, 0, moved);
  return next;
}

/**
 * Changes a cell's type.
 *
 * The source is kept: a reader who switches a code cell to markdown to explain
 * it, then back, should not lose what they wrote. The output is dropped by the
 * caller, because an answer produced by code is not an answer about prose.
 */
export function retypeCell(cells: readonly NotebookCell[], id: string, type: CellType): readonly NotebookCell[] {
  return cells.map((cell) => (cell.id === id ? { ...cell, type } : cell));
}

export function updateSource(cells: readonly NotebookCell[], id: string, source: string): readonly NotebookCell[] {
  return cells.map((cell) => (cell.id === id ? { ...cell, source } : cell));
}

/** The cells that would run for "run from here": code cells from `id` onward. */
export function runnableFrom(cells: readonly NotebookCell[], id: string): readonly string[] {
  const at = cells.findIndex((cell) => cell.id === id);
  if (at === -1) return [];
  return cells.slice(at).filter((cell) => cell.type === 'code').map((cell) => cell.id);
}

/** Whether the document differs from what the server last stored. */
export function cellsEqual(a: readonly NotebookCell[], b: readonly NotebookCell[]): boolean {
  if (a.length !== b.length) return false;
  return a.every((cell, index) => {
    const other = b[index];
    return other !== undefined && cell.id === other.id && cell.type === other.type && cell.source === other.source;
  });
}

export interface CellIssue {
  readonly index: number;
  readonly message: string;
}

/**
 * What the server would refuse, reported before the save is attempted.
 *
 * It is a convenience, not a rule: the server validates the same things and its
 * refusal is what the reader ultimately sees. Saying it here only saves a round
 * trip for a cell that is obviously too large.
 */
export function cellIssues(cells: readonly NotebookCell[]): readonly CellIssue[] {
  const issues: CellIssue[] = [];
  if (cells.length > MAX_CELLS) issues.push({ index: -1, message: `حداکثر ${MAX_CELLS} سلول در یک نوتبوک مجاز است.` });
  cells.forEach((cell, index) => {
    if (!isCellId(cell.id)) issues.push({ index, message: 'شناسهٔ این سلول معتبر نیست؛ صفحه را تازه کنید.' });
    const size = new TextEncoder().encode(cell.source).length;
    if (size > MAX_CELL_BYTES) {
      issues.push({ index, message: `متن این سلول از سقف ${Math.round(MAX_CELL_BYTES / 1024)} کیلوبایتی بیشتر است.` });
    }
  });
  return issues;
}
