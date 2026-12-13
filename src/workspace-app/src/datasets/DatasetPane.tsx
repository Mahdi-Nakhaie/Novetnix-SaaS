import { useCallback, useEffect, useRef, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Checkbox from '@mui/material/Checkbox';
import IconButton from '@mui/material/IconButton';
import LinearProgress from '@mui/material/LinearProgress';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { useQueryClient } from '@tanstack/react-query';
import { useApiClient } from '../api/context';
import { ActionButton, EmptyState, Glyph, LoadingState, SearchField, StatePanel, useToast } from '../shared/components';
import { describeError } from '../shared/describe-error';
import { explorerKeys } from '../explorer/queries';
import {
  beginImport,
  cancelImport,
  fetchDataset,
  fetchImports,
  formatBytes,
  searchDatasets,
  stepImport,
  type DatasetDetail,
  type DatasetSummary,
  type ImportJob,
} from './api';
import './datasets.css';

/**
 * The dataset library.
 *
 * Two steps, both of them the server's: search the Hub through the backend's own
 * filtered endpoint, then open one dataset to see the files it will actually
 * accept. The library never decides compatibility — the server marks a result
 * `compatible` only after reading its listing, and a dataset that did not pass
 * is not offered at all.
 *
 * Importing is a job, not a request: `begin` answers 202 with a job, and each
 * `step` downloads one file and reports progress. The panel follows that loop
 * and stops when the job says it is done, so the reader sees the download move
 * instead of a spinner that means nothing.
 */

const MIN_QUERY = 2;

export function DatasetPane({ projectId }: { projectId: number | null }) {
  const client = useApiClient();
  const queryClient = useQueryClient();
  const toast = useToast();

  const [query, setQuery] = useState('');
  const [results, setResults] = useState<readonly DatasetSummary[]>([]);
  const [next, setNext] = useState<number | null>(null);
  const [searching, setSearching] = useState(false);
  const [searchError, setSearchError] = useState<string | null>(null);
  const [searched, setSearched] = useState(false);

  const [detail, setDetail] = useState<DatasetDetail | null>(null);
  const [detailError, setDetailError] = useState<string | null>(null);
  const [loadingDetail, setLoadingDetail] = useState(false);
  const [chosen, setChosen] = useState<ReadonlySet<string>>(() => new Set());

  const [job, setJob] = useState<ImportJob | null>(null);
  const [importing, setImporting] = useState(false);
  const [importError, setImportError] = useState<string | null>(null);
  const [recent, setRecent] = useState<readonly ImportJob[]>([]);

  const mounted = useRef(true);
  const pollTimer = useRef<number | null>(null);
  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      if (pollTimer.current !== null) window.clearTimeout(pollTimer.current);
    };
  }, []);

  const loadRecent = useCallback(async () => {
    if (projectId === null) return;
    try {
      const imports = await fetchImports(client, projectId);
      if (mounted.current) setRecent(imports);
    } catch {
      // The recent list is context, not a task: a failure to read it must not
      // replace the search the reader is using.
    }
  }, [client, projectId]);

  useEffect(() => {
    void loadRecent();
  }, [loadRecent]);

  const runSearch = useCallback(
    async (text: string, offset: number, append: boolean) => {
      if (projectId === null) return;
      const trimmed = text.trim();
      if (trimmed.length < MIN_QUERY) {
        setSearchError(`برای جست‌وجو دست‌کم ${MIN_QUERY.toLocaleString('fa-IR')} نویسه بنویسید.`);
        return;
      }
      setSearching(true);
      setSearchError(null);
      try {
        const page = await searchDatasets(client, projectId, trimmed, offset);
        if (!mounted.current) return;
        setResults((current) => (append ? [...current, ...page.datasets] : page.datasets));
        setNext(page.next);
        setSearched(true);
      } catch (error) {
        if (!mounted.current) return;
        setSearchError(describeError(error));
        if (!append) setResults([]);
      } finally {
        if (mounted.current) setSearching(false);
      }
    },
    [client, projectId],
  );

  const openDetail = useCallback(
    async (summary: DatasetSummary) => {
      if (projectId === null) return;
      setLoadingDetail(true);
      setDetailError(null);
      setChosen(new Set());
      setDetail(null);
      setImportError(null);
      setJob(null);
      try {
        const full = await fetchDataset(client, projectId, summary.id);
        if (mounted.current) setDetail(full);
      } catch (error) {
        if (mounted.current) setDetailError(describeError(error));
      } finally {
        if (mounted.current) setLoadingDetail(false);
      }
    },
    [client, projectId],
  );

  /** One step of the import loop, repeated until the job leaves "downloading". */
  const runSteps = useCallback(
    async (start: ImportJob) => {
      let current = start;
      setJob(current);
      while (current.state === 'downloading' && mounted.current) {
        await new Promise<void>((resolve) => {
          pollTimer.current = window.setTimeout(resolve, 120);
        });
        if (!mounted.current) return;
        try {
          current = await stepImport(client, projectId ?? 0, current.id);
        } catch (error) {
          if (!mounted.current) return;
          setImportError(describeError(error));
          setImporting(false);
          return;
        }
        if (!mounted.current) return;
        setJob(current);
      }
      if (!mounted.current) return;
      setImporting(false);
      if (current.state === 'succeeded') {
        toast.notify(`دیتاست به پروژه اضافه شد (${current.file_count.toLocaleString('fa-IR')} فایل).`, 'success');
        // The files land in the project, so the tree, the editor and the
        // notebook all have to see the new revision.
        queryClient.invalidateQueries({ queryKey: explorerKeys.project(projectId ?? 0) });
        void loadRecent();
      } else if (current.state === 'cancelled') {
        toast.notify('دریافت لغو شد.', 'info');
      } else {
        setImportError(current.error ?? 'دریافت دیتاست انجام نشد.');
      }
    },
    [client, projectId, queryClient, toast, loadRecent],
  );

  const startImport = async (): Promise<void> => {
    if (projectId === null || detail === null) return;
    if (chosen.size === 0) {
      setImportError('دست‌کم یک فایل انتخاب کنید.');
      return;
    }
    setImporting(true);
    setImportError(null);
    try {
      const started = await beginImport(client, projectId, detail.id, detail.revision, [...chosen]);
      await runSteps(started);
    } catch (error) {
      if (!mounted.current) return;
      setImporting(false);
      setImportError(describeError(error));
    }
  };

  const stopImport = async (): Promise<void> => {
    if (projectId === null || job === null) return;
    try {
      const stopped = await cancelImport(client, projectId, job.id);
      if (mounted.current) setJob(stopped);
    } catch (error) {
      if (mounted.current) setImportError(describeError(error));
    }
  };

  if (projectId === null) {
    return (
      <StatePanel
        icon="inbox"
        title="پروژه‌ای انتخاب نشده"
        description="دیتاست به یک پروژه اضافه می‌شود. یکی از پروژه‌های خود را باز کنید."
        compact
      />
    );
  }

  const chosenBytes = detail === null ? 0 : detail.files.filter((file) => chosen.has(file.path)).reduce((sum, file) => sum + file.size, 0);
  const overLimit = detail !== null && chosenBytes > detail.limits.import_bytes;

  return (
    <div className="nvds">
      <div className="nvds__head">
        <SearchField
          size="small"
          value={query}
          onChange={(event) => setQuery(event.target.value)}
          placeholder="جست‌وجو در دیتاست‌های Hub"
          onKeyDown={(event) => {
            if (event.key === 'Enter') void runSearch(query, 0, false);
          }}
          fullWidth
        />
        <ActionButton size="small" tone="neutral" onClick={() => void runSearch(query, 0, false)} pending={searching}>
          جست‌وجو
        </ActionButton>
      </div>

      {searchError !== null && (
        <Alert severity="warning" sx={{ borderRadius: 0 }}>
          {searchError}
        </Alert>
      )}

      <div className="nvds__body">
        {detail !== null || loadingDetail || detailError !== null ? (
          <div className="nvds__detail">
            <div className="nvds__detail-head">
              <IconButton size="small" aria-label="بازگشت به نتایج" onClick={() => {
                setDetail(null);
                setDetailError(null);
                setChosen(new Set());
                setJob(null);
                setImportError(null);
              }}>
                <Glyph name="chevron" size={16} style={{ transform: 'rotate(180deg)' }} />
              </IconButton>
              <Typography component="span" variant="subtitle2" sx={{ fontWeight: 700, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis' }} dir="ltr">
                {detail?.id ?? '…'}
              </Typography>
            </div>

            {loadingDetail && <LoadingState rows={4} compact label="در حال خواندن فهرست فایل‌های دیتاست…" />}
            {detailError !== null && <StatePanel tone="error" icon="alert" title="این دیتاست باز نشد" description={detailError} compact />}

            {detail !== null && (
              <>
                {detail.description !== '' && (
                  <Typography variant="body2" sx={{ paddingInline: 1.5, color: 'text.secondary' }}>
                    {detail.description}
                  </Typography>
                )}
                <Stack direction="row" spacing={1} sx={{ paddingInline: 1.5, flexWrap: 'wrap' }}>
                  <span className="nvds__chip">{detail.importable_files ?? detail.files.length} فایل قابل‌افزودن</span>
                  <span className="nvds__chip">{formatBytes(detail.importable_bytes ?? 0)}</span>
                  {detail.license !== null && (
                    <span className="nvds__chip" dir="ltr">
                      {typeof detail.license === 'string' ? detail.license : detail.license.join(' · ')}
                    </span>
                  )}
                </Stack>

                <div className="nvds__files" role="group" aria-label="فایل‌های قابل‌افزودن">
                  {detail.files.length === 0 ? (
                    <p className="nvds__empty">این دیتاست هیچ فایل متنی کوچکی برای افزودن ندارد.</p>
                  ) : (
                    detail.files.map((file) => {
                      const checked = chosen.has(file.path);
                      return (
                        <label key={file.path} className="nvds__file">
                          <Checkbox
                            size="small"
                            checked={checked}
                            onChange={() => {
                              setChosen((current) => {
                                const nextSet = new Set(current);
                                if (nextSet.has(file.path)) nextSet.delete(file.path);
                                else nextSet.add(file.path);
                                return nextSet;
                              });
                            }}
                            slotProps={{ input: { 'aria-label': `انتخاب ${file.path}` } }}
                          />
                          <span className="nvds__file-name" dir="ltr" title={file.path}>
                            {file.path}
                          </span>
                          <span className="nvds__file-size">{formatBytes(file.size)}</span>
                        </label>
                      );
                    })
                  )}
                </div>

                {detail.notice !== '' && <p className="nvds__notice">{detail.notice}</p>}

                {job !== null && job.state === 'downloading' && (
                  <Box sx={{ paddingInline: 1.5 }}>
                    <LinearProgress
                      variant="determinate"
                      value={job.file_count === 0 ? 0 : Math.round((job.completed_files / job.file_count) * 100)}
                    />
                    <Typography variant="caption" color="text.secondary">
                      {job.completed_files.toLocaleString('fa-IR')} از {job.file_count.toLocaleString('fa-IR')} فایل
                    </Typography>
                  </Box>
                )}

                {importError !== null && (
                  <Alert severity="error" sx={{ borderRadius: 0 }}>
                    {importError}
                  </Alert>
                )}

                <Stack direction="row" spacing={1} sx={{ padding: 1.5, flexWrap: 'wrap' }}>
                  {importing ? (
                    <ActionButton size="small" tone="danger" onClick={() => void stopImport()}>
                      لغو دریافت
                    </ActionButton>
                  ) : (
                    <ActionButton
                      size="small"
                      onClick={() => void startImport()}
                      disabled={chosen.size === 0 || overLimit}
                    >
                      افزودن به پروژه
                    </ActionButton>
                  )}
                  {overLimit && (
                    <Typography variant="caption" color="error.main" sx={{ alignSelf: 'center' }}>
                      مجموع انتخاب از سقف {formatBytes(detail.limits.import_bytes)} هر دریافت بیشتر است.
                    </Typography>
                  )}
                </Stack>
              </>
            )}
          </div>
        ) : searching && results.length === 0 ? (
          <LoadingState rows={5} compact label="در حال جست‌وجو در Hub…" />
        ) : results.length > 0 ? (
          <>
            <ul className="nvds__results">
              {results.map((dataset) => (
                <li key={dataset.id}>
                  <button type="button" className="nvds__result" onClick={() => void openDetail(dataset)}>
                    <span className="nvds__result-id" dir="ltr">
                      {dataset.id}
                    </span>
                    {dataset.description !== '' && <span className="nvds__result-desc">{dataset.description}</span>}
                    <span className="nvds__result-meta">
                      {dataset.importable_files !== undefined && (
                        <span className="nvds__chip">{dataset.importable_files.toLocaleString('fa-IR')} فایل</span>
                      )}
                      {dataset.importable_bytes !== undefined && <span className="nvds__chip">{formatBytes(dataset.importable_bytes)}</span>}
                      {dataset.formats.slice(0, 3).map((format) => (
                        <span key={format} className="nvds__chip" dir="ltr">
                          {format}
                        </span>
                      ))}
                    </span>
                  </button>
                </li>
              ))}
            </ul>
            {next !== null && (
              <Box sx={{ textAlign: 'center', paddingBlock: 1 }}>
                <ActionButton size="small" tone="quiet" onClick={() => void runSearch(query, next, true)} pending={searching}>
                  نتایج بیشتر
                </ActionButton>
              </Box>
            )}
          </>
        ) : searched ? (
          <EmptyState
            icon="search"
            title="دیتاست سازگاری پیدا نشد"
            description="فقط دیتاست‌های عمومی با فایل‌های CSV/JSON/TXT کوچک در این میزکار قابل استفاده‌اند. عبارت دیگری را امتحان کنید."
            compact
          />
        ) : (
          <>
            <EmptyState
              icon="inbox"
              title="دیتاستی برای پروژه پیدا کنید"
              description="دیتاست‌های عمومی Hub را جست‌وجو کنید؛ فقط آن‌هایی که با محدودیت‌های این میزکار سازگارند نشان داده می‌شوند."
              compact
            />
            {recent.length > 0 && (
              <div className="nvds__recent">
                <Typography variant="caption" color="text.secondary" sx={{ paddingInline: 1.5 }}>
                  دریافت‌های اخیر این پروژه
                </Typography>
                <ul className="nvds__results">
                  {recent.slice(0, 5).map((entry) => (
                    <li key={entry.id}>
                      <div className="nvds__result" data-state={entry.state}>
                        <span className="nvds__result-id" dir="ltr">
                          {entry.dataset_id}
                        </span>
                        <span className="nvds__result-meta">
                          <span className="nvds__chip">
                            {entry.state === 'succeeded'
                              ? 'افزوده شد'
                              : entry.state === 'downloading'
                                ? 'در حال دریافت'
                                : entry.state === 'cancelled'
                                  ? 'لغو شد'
                                  : 'ناموفق'}
                          </span>
                          <span className="nvds__chip" dir="ltr">
                            {entry.directory}
                          </span>
                        </span>
                      </div>
                    </li>
                  ))}
                </ul>
              </div>
            )}
          </>
        )}
      </div>
    </div>
  );
}
