import { ApiError } from '../api/errors';

/**
 * The shapes the explorer reads from the workspace API.
 *
 * Only what this module consumes is typed, and every interface stays open at the
 * end: the backend answers with more than the explorer draws, and it will keep
 * growing. Pretending the payload is a closed set would turn every future field
 * into a TypeScript error in a file that does not care about it.
 */

/** One entry of the stored manifest: a folder, or a file as base64. */
export interface FileEntry {
  readonly kind: 'file' | 'directory';
  readonly data: string;
}

export type FileMap = Readonly<Record<string, FileEntry>>;

export interface QuotaFigures {
  readonly used?: number;
  readonly limit?: number;
}

export interface UsageSnapshot {
  readonly plan?: string;
  readonly storage?: QuotaFigures;
  readonly file?: QuotaFigures;
  readonly projects?: QuotaFigures;
  readonly [key: string]: unknown;
}

/**
 * `plan_status`, as the server computes it.
 *
 * `read_only` is advisory: it says the account is over one of its ceilings. The
 * explorer repeats that sentence to the reader, but it does not turn the flag
 * into a rule of its own — the file endpoints decide what they will accept, and
 * a UI that refused more than the server does would be inventing policy.
 */
export interface PlanStatus {
  readonly plan?: string;
  readonly read_only?: boolean;
  readonly must_reduce?: readonly string[];
  readonly [key: string]: unknown;
}

/** `GET /workspace/data?id=N` — the project as the editor sees it. */
export interface ProjectSnapshot {
  readonly id: number;
  readonly revision: number;
  readonly title: string;
  readonly files: FileMap;
  readonly dataset_paths: readonly string[];
  readonly entrypoint?: string;
  readonly project_type?: string;
  readonly created_at?: string;
  readonly updated_at?: string;
  readonly plan?: string;
  readonly plan_status?: PlanStatus;
  readonly usage?: UsageSnapshot;
  readonly projects?: { readonly open?: number; readonly limit?: number };
  readonly [key: string]: unknown;
}

/** The answer to a structural file operation: the new revision and the whole tree. */
export interface FileOperationResult {
  readonly revision: number;
  readonly files: FileMap;
}

/** `workspace/upload` answers with the revision only; the file list must be re-read. */
export interface UploadResult {
  readonly revision: number;
}

export interface RenameResult {
  readonly saved?: boolean;
  readonly title?: string;
  readonly revision?: number;
}

export interface ArchiveResult {
  readonly saved?: boolean;
  readonly archived?: boolean;
  readonly revision?: number;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function unreadable(what: string): ApiError {
  // The same class the transport layer uses, so one error sentence in the UI
  // covers both a refused request and an answer that could not be trusted.
  return new ApiError({
    message: `پاسخ سرور برای ${what} قابل خواندن نبود؛ صفحه را دوباره بارگذاری کنید.`,
    kind: 'unreadable',
    status: 200,
  });
}

function parseFileMap(value: unknown): FileMap {
  const raw = asRecord(value);
  if (raw === null) throw unreadable('فهرست فایل‌ها');
  const files: Record<string, FileEntry> = {};
  for (const [path, entry] of Object.entries(raw)) {
    const record = asRecord(entry);
    const kind = record?.['kind'];
    const data = record?.['data'];
    if (kind !== 'file' && kind !== 'directory') throw unreadable('فهرست فایل‌ها');
    // A directory carries no payload; a file always carries a base64 string,
    // which may legitimately be empty.
    if (typeof data !== 'string') throw unreadable('فهرست فایل‌ها');
    files[path] = { kind, data };
  }
  return files;
}

function parseStringList(value: unknown): readonly string[] {
  if (value === undefined || value === null) return [];
  if (!Array.isArray(value) || value.some((item) => typeof item !== 'string')) {
    throw unreadable('مسیرهای مجموعه‌داده');
  }
  return value as readonly string[];
}

/**
 * Reads the project snapshot, refusing a payload the explorer cannot draw.
 *
 * A half-valid answer is worse than none: the tree would render three of five
 * folders and the reader would conclude the project lost files. So the whole
 * shape is checked once, here, and a bad one becomes one readable error.
 */
export function readProjectSnapshot(value: unknown): ProjectSnapshot {
  const raw = asRecord(value);
  if (raw === null) throw unreadable('اطلاعات پروژه');
  const id = raw['id'];
  const revision = raw['revision'];
  const title = raw['title'];
  if (typeof id !== 'number' || !Number.isInteger(id) || id < 1) throw unreadable('اطلاعات پروژه');
  if (typeof revision !== 'number' || !Number.isInteger(revision) || revision < 0) throw unreadable('نسخهٔ پروژه');
  if (typeof title !== 'string') throw unreadable('نام پروژه');
  const planStatus = asRecord(raw['plan_status']);
  const projects = asRecord(raw['projects']);
  const usage = asRecord(raw['usage']);
  return {
    ...raw,
    id,
    revision,
    title,
    files: parseFileMap(raw['files']),
    dataset_paths: parseStringList(raw['dataset_paths']),
    ...(planStatus === null ? {} : { plan_status: planStatus as PlanStatus }),
    ...(projects === null
      ? {}
      : { projects: { open: Number(projects['open']), limit: Number(projects['limit']) } }),
    ...(usage === null ? {} : { usage: usage as UsageSnapshot }),
  };
}
