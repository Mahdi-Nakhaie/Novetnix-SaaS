/**
 * The server's per-request bootstrap, typed.
 *
 * PHP renders one `data-ws-bootstrap` attribute on the mount node. Everything
 * the client needs to make its first request lives there and nowhere else: no
 * global variable, no inline script, no localStorage copy. The payload carries
 * the CSRF token because a form post needs it — the same contract the legacy
 * workspace page already uses through `data-csrf`.
 */

export interface WorkspaceCapabilities {
  /** A plan level (`full`, `limited`, `none`), not a boolean: the editor is graded, not on or off. */
  readonly editor: string;
  readonly terminal: boolean;
  readonly execution: boolean;
  readonly history: boolean;
  readonly projects: number;
  readonly multi_file: boolean;
  readonly versions: boolean;
  readonly concurrency: number;
  readonly run_per_5h: number;
}

export interface EditorBundle {
  readonly plan: string;
  readonly tier: string;
  readonly features: readonly string[];
  readonly unavailable: readonly string[];
  /** The account's stored editor settings, as `workspace/editor-settings` returns them. */
  readonly settings: unknown;
}

export interface WorkspaceLimits {
  readonly file: number;
  readonly project: number;
  readonly projects: number;
}

export type WorkspaceView = 'foundation' | 'showcase' | 'shell';

export interface WorkspaceBootstrap {
  /** Which surface this page mounts: the infrastructure check or the design sheet. */
  readonly view: WorkspaceView;
  readonly projectId: number | null;
  readonly csrf: string;
  readonly nonce: string;
  readonly plan: string;
  readonly capabilities: WorkspaceCapabilities;
  readonly editor: EditorBundle;
  readonly limits: WorkspaceLimits;
  readonly assetBase: string;
}

/** Raised when the page cannot supply a usable bootstrap. */
export class BootstrapError extends Error {
  constructor(message: string) {
    super(message);
    this.name = 'BootstrapError';
  }
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value)
    ? (value as Record<string, unknown>)
    : null;
}

function readString(source: Record<string, unknown>, key: string): string {
  const value = source[key];
  if (typeof value !== 'string') throw new BootstrapError(`فیلد «${key}» در اطلاعات راه‌اندازی معتبر نیست.`);
  return value;
}

function readNumber(source: Record<string, unknown>, key: string): number {
  const value = source[key];
  if (typeof value !== 'number' || !Number.isFinite(value)) {
    throw new BootstrapError(`فیلد «${key}» در اطلاعات راه‌اندازی معتبر نیست.`);
  }
  return value;
}

function readBoolean(source: Record<string, unknown>, key: string): boolean {
  const value = source[key];
  if (typeof value !== 'boolean') throw new BootstrapError(`فیلد «${key}» در اطلاعات راه‌اندازی معتبر نیست.`);
  return value;
}

function readStringList(source: Record<string, unknown>, key: string): readonly string[] {
  const value = source[key];
  if (!Array.isArray(value) || value.some((item) => typeof item !== 'string')) {
    throw new BootstrapError(`فیلد «${key}» در اطلاعات راه‌اندازی معتبر نیست.`);
  }
  return value as readonly string[];
}

function readObject(source: Record<string, unknown>, key: string): Record<string, unknown> {
  const value = asRecord(source[key]);
  if (!value) throw new BootstrapError(`فیلد «${key}» در اطلاعات راه‌اندازی معتبر نیست.`);
  return value;
}

function parseCapabilities(raw: Record<string, unknown>): WorkspaceCapabilities {
  return {
    editor: readString(raw, 'editor'),
    terminal: readBoolean(raw, 'terminal'),
    execution: readBoolean(raw, 'execution'),
    history: readBoolean(raw, 'history'),
    projects: readNumber(raw, 'projects'),
    multi_file: readBoolean(raw, 'multi_file'),
    versions: readBoolean(raw, 'versions'),
    concurrency: readNumber(raw, 'concurrency'),
    run_per_5h: readNumber(raw, 'run_per_5h'),
  };
}

function parseEditor(raw: Record<string, unknown>): EditorBundle {
  return {
    plan: readString(raw, 'plan'),
    tier: readString(raw, 'tier'),
    features: readStringList(raw, 'features'),
    unavailable: readStringList(raw, 'unavailable'),
    // Settings are read leniently and sanitized by the client's own reader: a
    // page served by an older build simply has no settings, and the editor then
    // uses the documented defaults rather than refusing to mount.
    settings: raw['settings'] ?? null,
  };
}

function parseLimits(raw: Record<string, unknown>): WorkspaceLimits {
  return {
    file: readNumber(raw, 'file'),
    project: readNumber(raw, 'project'),
    projects: readNumber(raw, 'projects'),
  };
}

function parseView(raw: Record<string, unknown>): WorkspaceView {
  const value = raw['view'];
  if (value === 'foundation' || value === 'showcase' || value === 'shell') return value;
  throw new BootstrapError('نوع صفحه در اطلاعات راه‌اندازی معتبر نیست.');
}

function parseBootstrap(value: unknown): WorkspaceBootstrap {
  const root = asRecord(value);
  if (!root) throw new BootstrapError('اطلاعات راه‌اندازی صفحه معتبر نیست.');
  const projectId = root['projectId'];
  if (projectId !== null && (typeof projectId !== 'number' || !Number.isInteger(projectId) || projectId < 1)) {
    throw new BootstrapError('شناسهٔ پروژه در اطلاعات راه‌اندازی معتبر نیست.');
  }
  return {
    view: parseView(root),
    projectId,
    csrf: readString(root, 'csrf'),
    nonce: readString(root, 'nonce'),
    plan: readString(root, 'plan'),
    capabilities: parseCapabilities(readObject(root, 'capabilities')),
    editor: parseEditor(readObject(root, 'editor')),
    limits: parseLimits(readObject(root, 'limits')),
    assetBase: readString(root, 'assetBase'),
  };
}

/**
 * Reads the bootstrap from the mount node. Throws {@link BootstrapError} rather
 * than returning a half-filled object, so a broken payload is reported once, in
 * one place, instead of surfacing later as a confusing request failure.
 */
export function readBootstrap(root: HTMLElement): WorkspaceBootstrap {
  const raw = root.dataset['wsBootstrap'];
  if (!raw) throw new BootstrapError('اطلاعات راه‌اندازی صفحه در دسترس نیست.');
  let parsed: unknown;
  try {
    parsed = JSON.parse(raw);
  } catch {
    throw new BootstrapError('اطلاعات راه‌اندازی صفحه خوانده نشد.');
  }
  return parseBootstrap(parsed);
}
