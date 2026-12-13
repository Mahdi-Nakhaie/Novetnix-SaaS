import type { ApiClient } from '../api/client';

/**
 * The dataset library.
 *
 * The backend already owns every rule that decides what can be imported: which
 * Hub datasets are public, which of their files are small enough text tables,
 * how much the account may hold, and how a download is resumable. This module
 * only speaks that contract — it never decides compatibility itself, and it
 * never offers a file the importer would refuse.
 */

export interface DatasetSummary {
  readonly id: string;
  readonly description: string;
  readonly source: string;
  readonly formats: readonly string[];
  readonly license: string | readonly string[] | null;
  readonly access: string;
  /** Set by the server only for a dataset whose listing passed its own check. */
  readonly compatible?: boolean;
  readonly importable_files?: number;
  readonly importable_bytes?: number;
  readonly approximate_bytes?: number | null;
}

export interface DatasetFile {
  readonly path: string;
  readonly size: number;
  readonly hash: string;
  readonly algorithm: string;
}

export interface DatasetDetail extends DatasetSummary {
  readonly revision: string;
  readonly files: readonly DatasetFile[];
  readonly limits: {
    readonly file_bytes: number;
    readonly import_bytes: number;
    readonly files: number;
    readonly seconds: number;
  };
  readonly notice: string;
}

export type ImportState = 'downloading' | 'succeeded' | 'failed' | 'cancelled';

export interface ImportJob {
  readonly id: string;
  readonly project_id: number;
  readonly dataset_id: string;
  readonly revision: string;
  readonly state: ImportState | string;
  readonly bytes: number;
  readonly completed_files: number;
  readonly file_count: number;
  readonly error: string | null;
  readonly metadata: Readonly<Record<string, unknown>>;
  /** The folder the files land in, as the server names it. */
  readonly directory: string;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function str(source: Record<string, unknown>, key: string, fallback = ''): string {
  const value = source[key];
  return typeof value === 'string' ? value : fallback;
}

function num(source: Record<string, unknown>, key: string): number | undefined {
  const value = source[key];
  return typeof value === 'number' && Number.isFinite(value) ? value : undefined;
}

function stringList(value: unknown): readonly string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string') : [];
}

function readSummary(raw: Record<string, unknown>): DatasetSummary {
  const license = raw['license'];
  return {
    id: str(raw, 'id'),
    description: str(raw, 'description'),
    source: str(raw, 'source'),
    formats: stringList(raw['formats']),
    license: typeof license === 'string' ? license : Array.isArray(license) ? stringList(license) : null,
    access: str(raw, 'access', 'unavailable'),
    ...(raw['compatible'] === true ? { compatible: true } : {}),
    ...(num(raw, 'importable_files') !== undefined ? { importable_files: num(raw, 'importable_files') } : {}),
    ...(num(raw, 'importable_bytes') !== undefined ? { importable_bytes: num(raw, 'importable_bytes') } : {}),
    approximate_bytes: typeof raw['approximate_bytes'] === 'number' ? raw['approximate_bytes'] : null,
  };
}

export interface SearchPage {
  readonly datasets: readonly DatasetSummary[];
  readonly next: number | null;
}

/** `GET workspace/datasets-search` — the Hub's own results, filtered by the server. */
export async function searchDatasets(client: ApiClient, projectId: number, query: string, offset = 0, signal?: AbortSignal): Promise<SearchPage> {
  const payload = await client.get<unknown>('/workspace/datasets-search', {
    signal,
    query: { id: projectId, q: query, offset },
  });
  const raw = asRecord(payload);
  if (raw === null) throw new Error('پاسخ جست‌وجوی دیتاست قابل خواندن نبود.');
  const rows = Array.isArray(raw['datasets']) ? raw['datasets'] : [];
  const datasets = rows.flatMap((row): DatasetSummary[] => {
    const record = asRecord(row);
    return record === null ? [] : [readSummary(record)];
  });
  return { datasets, next: typeof raw['next'] === 'number' ? raw['next'] : null };
}

/** `GET workspace/datasets-detail` — one dataset's importable file list. */
export async function fetchDataset(client: ApiClient, projectId: number, datasetId: string, signal?: AbortSignal): Promise<DatasetDetail> {
  const payload = await client.get<unknown>('/workspace/datasets-detail', {
    signal,
    query: { id: projectId, dataset: datasetId },
  });
  const raw = asRecord(payload);
  if (raw === null) throw new Error('پاسخ جزئیات دیتاست قابل خواندن نبود.');
  const revision = raw['revision'];
  if (typeof revision !== 'string') throw new Error('نسخهٔ دیتاست در پاسخ سرور نیامده است.');
  const files = Array.isArray(raw['files'])
    ? raw['files'].flatMap((row): DatasetFile[] => {
        const record = asRecord(row);
        const path = record === null ? undefined : record['path'];
        const size = record === null ? undefined : record['size'];
        if (record === null || typeof path !== 'string' || typeof size !== 'number') return [];
        return [{ path, size, hash: str(record, 'hash'), algorithm: str(record, 'algorithm') }];
      })
    : [];
  const limits = asRecord(raw['limits']);
  return {
    ...readSummary(raw),
    revision,
    files,
    limits: {
      file_bytes: typeof limits?.['file_bytes'] === 'number' ? limits['file_bytes'] : 1048576,
      import_bytes: typeof limits?.['import_bytes'] === 'number' ? limits['import_bytes'] : 2097152,
      files: typeof limits?.['files'] === 'number' ? limits['files'] : 10,
      seconds: typeof limits?.['seconds'] === 'number' ? limits['seconds'] : 120,
    },
    notice: str(raw, 'notice'),
  };
}

function readJob(value: unknown): ImportJob {
  const raw = asRecord(value);
  if (raw === null || typeof raw['id'] !== 'string') throw new Error('پاسخ وضعیت دریافت دیتاست قابل خواندن نبود.');
  return {
    id: raw['id'],
    project_id: typeof raw['project_id'] === 'number' ? raw['project_id'] : 0,
    dataset_id: str(raw, 'dataset_id'),
    revision: str(raw, 'revision'),
    state: str(raw, 'state', 'failed'),
    bytes: typeof raw['bytes'] === 'number' ? raw['bytes'] : 0,
    completed_files: typeof raw['completed_files'] === 'number' ? raw['completed_files'] : 0,
    file_count: typeof raw['file_count'] === 'number' ? raw['file_count'] : 0,
    error: typeof raw['error'] === 'string' ? raw['error'] : null,
    metadata: asRecord(raw['metadata']) ?? {},
    directory: str(raw, 'directory'),
  };
}

/**
 * `POST workspace/datasets-begin` — starts an import and answers 202 with the job.
 *
 * The server deduplicates by fingerprint, so a repeated request returns the job
 * it already made instead of starting a second download.
 */
export async function beginImport(
  client: ApiClient,
  projectId: number,
  datasetId: string,
  revision: string,
  files: readonly string[],
): Promise<ImportJob> {
  return readJob(
    await client.post<unknown>('/workspace/datasets-begin', {
      id: projectId,
      dataset: datasetId,
      dataset_revision: revision,
      selected_files: JSON.stringify(files),
    }),
  );
}

/** `POST workspace/datasets-step` — downloads the next file and reports progress. */
export async function stepImport(client: ApiClient, projectId: number, importId: string): Promise<ImportJob> {
  return readJob(await client.post<unknown>('/workspace/datasets-step', { id: projectId, import_id: importId }));
}

export async function cancelImport(client: ApiClient, projectId: number, importId: string): Promise<ImportJob> {
  return readJob(await client.post<unknown>('/workspace/datasets-cancel', { id: projectId, import_id: importId }));
}

/** `GET workspace/datasets-state` — the project's recent imports. */
export async function fetchImports(client: ApiClient, projectId: number, signal?: AbortSignal): Promise<readonly ImportJob[]> {
  const payload = await client.get<unknown>('/workspace/datasets-state', { signal, query: { id: projectId } });
  const raw = asRecord(payload);
  const rows = raw !== null && Array.isArray(raw['imports']) ? raw['imports'] : [];
  return rows.flatMap((row): ImportJob[] => {
    try {
      return [readJob(row)];
    } catch {
      return [];
    }
  });
}

export function formatBytes(bytes: number): string {
  if (!Number.isFinite(bytes) || bytes <= 0) return '۰';
  if (bytes < 1024) return `${bytes.toLocaleString('fa-IR')} بایت`;
  if (bytes < 1048576) return `${Math.round(bytes / 1024).toLocaleString('fa-IR')} کیلوبایت`;
  return `${(bytes / 1048576).toLocaleString('fa-IR', { maximumFractionDigits: 1 })} مگابایت`;
}
