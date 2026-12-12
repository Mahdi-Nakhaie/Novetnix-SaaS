import type { FileEntry, ProjectSnapshot } from './types';
import { isReadOnly } from './tree';

/**
 * What the interface may offer, derived from what the server already said.
 *
 * This module decides nothing about permissions. The backend is the authority
 * for every one of them, and it re-checks ownership, revision, path safety, file
 * type, size and plan on every request. What lives here is the narrower
 * question a UI has to answer before it draws a menu: *which of the operations
 * the server would refuse should not even be shown?*
 *
 * The rule for including an operation is evidence, not caution:
 *
 *  - dataset-backed paths: `ws_op()` refuses rename, move and delete on them by
 *    name, so those are not offered. It does *not* refuse a download, so
 *    download stays.
 *  - a read-only plan state: `ws_plan_status()` marks an account over a ceiling,
 *    but the file endpoints do not consult that flag. So it is reported to the
 *    reader as a notice and no operation is hidden on account of it — hiding a
 *    delete the server would accept is how a reader gets stuck over quota.
 */

export interface ItemRights {
  /** Backed by an imported dataset: the server will refuse a rename or delete. */
  readonly readOnly: boolean;
  readonly canRename: boolean;
  readonly canDelete: boolean;
  readonly canMove: boolean;
  /** Only files can be downloaded; a folder has no single byte stream. */
  readonly canDownload: boolean;
  /** Only folders hold new entries. */
  readonly canCreateInside: boolean;
}

export function itemRights(path: string, entry: FileEntry | undefined, datasetPaths: ReadonlySet<string>): ItemRights {
  const readOnly = isReadOnly(path, datasetPaths);
  const isFolder = entry?.kind === 'directory';
  return {
    readOnly,
    canRename: !readOnly,
    canDelete: !readOnly,
    canMove: !readOnly,
    canDownload: !isFolder,
    canCreateInside: isFolder && !readOnly,
  };
}

export interface QuotaNotice {
  readonly over: boolean;
  /** The server's own list of what is over its ceiling. */
  readonly subjects: readonly string[];
  readonly message: string | null;
}

const SUBJECT_LABELS: Readonly<Record<string, string>> = {
  projects: 'تعداد پروژه‌های فعال',
  storage: 'فضای ذخیره‌سازی',
  versions: 'حجم تاریخچهٔ نسخه‌ها',
};

/**
 * The account is over a ceiling the plan sets.
 *
 * It is reported, not enforced: the sentence names what is over so the reader
 * knows what to reduce, and the file operations stay available because the
 * server — not this notice — decides whether a particular one fits.
 */
export function quotaNotice(snapshot: ProjectSnapshot | undefined): QuotaNotice {
  const status = snapshot?.plan_status;
  const subjects = Array.isArray(status?.must_reduce) ? status.must_reduce : [];
  const over = status?.read_only === true || subjects.length > 0;
  if (!over) return { over: false, subjects: [], message: null };
  const named = subjects.map((subject) => SUBJECT_LABELS[subject] ?? subject);
  const message =
    named.length === 0
      ? 'مصرف حساب شما از سقف پلن فعلی گذشته است. با حذف فایل‌های اضافی یا ارتقای پلن، سقف را آزاد کنید.'
      : `مصرف حساب شما از سقف پلن در ${named.join(' و ')} گذشته است. با حذف فایل‌های اضافی یا ارتقای پلن، سقف را آزاد کنید.`;
  return { over: true, subjects, message };
}

/** The sentence a read-only row explains itself with. */
export const READ_ONLY_HINT = 'این فایل از مجموعه‌داده آمده و فقط‌خواندنی است؛ تغییر نام، جابه‌جایی و حذف برای آن انجام نمی‌شود.';

/**
 * Whether a drop would be a no-op or a cycle.
 *
 * Purely a client-side affordance: dropping a folder into itself, or into one
 * of its own descendants, is refused here so the reader gets an immediate
 * answer instead of a round trip. The server refuses the same moves again
 * (`ws_op_apply()`: "پوشه را نمی‌توان داخل خودش منتقل کرد").
 */
export function canDropInto(source: string, targetFolder: string): boolean {
  if (source === '' || source === targetFolder) return false;
  if (targetFolder === '') return true;
  if (source.startsWith(`${targetFolder}/`)) return false;
  return !targetFolder.startsWith(`${source}/`);
}
