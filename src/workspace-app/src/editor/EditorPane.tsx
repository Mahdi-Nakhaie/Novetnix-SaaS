import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import TextField from '@mui/material/TextField';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { useQueryClient } from '@tanstack/react-query';
import { useMutation } from '@tanstack/react-query';
import { useApiClient } from '../api/context';
import { isApiError } from '../api/errors';
import { ActionButton, EmptyState, Glyph, LoadingState, StatePanel, useToast } from '../shared/components';
import { describeError } from '../shared/describe-error';
import { explorerKeys, useProjectSnapshot } from '../explorer/queries';
import type { ProjectSnapshot } from '../explorer/types';
import { useDocuments } from '../workspace/documents';
import { useRun } from '../workspace/run-controller';
import { useSettings } from '../settings/SettingsProvider';
import { CodeEditor } from './CodeEditor';
import { decodeText, saveManifest, withFileText } from './api';
import './editor.css';

/**
 * The editor surface.
 *
 * It draws whatever document the shared layer says is active, and it is the
 * only place that edits one. Saving sends the project's own manifest with the
 * edited file replaced — the backend's contract — and the revision it sends is
 * the one the server last returned; this component never adds to it.
 *
 * A conflict is not resolved here. The server says the tab is behind, the panel
 * says so, and the reader chooses to reload. Overwriting with the local copy
 * would be the lost update the revision exists to prevent.
 */

const BINARY_EXTENSIONS = new Set(['png', 'pkl', 'joblib', 'npy', 'npz']);
const LANGUAGE_LABELS: Readonly<Record<string, string>> = {
  py: 'Python',
  ipynb: 'Notebook',
  md: 'Markdown',
  json: 'JSON',
  csv: 'CSV',
  txt: 'Text',
  png: 'Image',
};

export interface EditorPaneProps {
  readonly projectId: number | null;
}

function extensionOf(path: string): string {
  const name = path.slice(path.lastIndexOf('/') + 1);
  const dot = name.lastIndexOf('.');
  return dot <= 0 ? '' : name.slice(dot + 1).toLowerCase();
}

function isBinary(path: string): boolean {
  return BINARY_EXTENSIONS.has(extensionOf(path));
}

export function EditorPane({ projectId }: EditorPaneProps) {
  const toast = useToast();
  const client = useApiClient();
  const queryClient = useQueryClient();
  const snapshot = useProjectSnapshot(projectId);
  const data = snapshot.data;
  const documents = useDocuments();
  const run = useRun();
  const { settings } = useSettings();
  const state = documents.state;
  const active = state.active;

  const [findOpen, setFindOpen] = useState(false);
  const [findText, setFindText] = useState('');
  const editorHost = useRef<HTMLDivElement | null>(null);

  const datasetPaths = useMemo(() => new Set(data?.dataset_paths ?? []), [data?.dataset_paths]);
  const files = data?.files;

  // The project changed under the open tabs: a file that is gone is closed when
  // it holds nothing, and kept as missing when it does.
  useEffect(() => {
    if (files !== undefined) documents.reconcile(files);
    // `documents.reconcile` is stable for the lifetime of the provider; the
    // manifest is what changes.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [files]);

  const tab = state.tabs.find((candidate) => candidate.path === active) ?? null;
  const entry = active === null ? undefined : files?.[active];
  const savedText = useMemo(() => {
    if (entry === undefined || entry.kind !== 'file' || isBinary(active ?? '')) return '';
    try {
      return decodeText(entry.data);
    } catch {
      return '';
    }
  }, [entry, active]);

  const text = active === null ? '' : (state.buffers.get(active) ?? savedText);
  const dirty = active !== null && state.dirty.has(active);
  const readOnly = active === null || datasetPaths.has(active) || tab?.missing === true;
  const language = active === null ? '' : (LANGUAGE_LABELS[extensionOf(active)] ?? extensionOf(active).toUpperCase());

  const save = useMutation<{ revision: number }, unknown, { path: string; text: string }>({
    mutationFn: ({ path, text: value }) => {
      if (projectId === null || data === undefined) throw new Error('پروژه‌ای برای ذخیره وجود ندارد.');
      const manifest = withFileText(data.files, path, value);
      return saveManifest(client, projectId, data.revision, manifest);
    },
    onSuccess: (result, variables) => {
      // The cache is updated with exactly what was sent, so the tree, the tabs
      // and a later read all describe the same revision the server now holds.
      queryClient.setQueryData<ProjectSnapshot>(explorerKeys.project(projectId ?? 0), (previous) =>
        previous === undefined
          ? previous
          : {
              ...previous,
              revision: result.revision,
              files: withFileText(previous.files, variables.path, variables.text),
            },
      );
      documents.markSaved(variables.path, variables.text);
      toast.notify('فایل ذخیره شد.', 'success');
    },
  });

  const conflict = isApiError(save.error) && save.error.kind === 'conflict';
  const saveError = save.isError ? describeError(save.error) : null;

  const saveActive = useCallback(() => {
    if (active === null || readOnly || save.isPending) return;
    if (!state.dirty.has(active)) return;
    save.mutate({ path: active, text: state.buffers.get(active) ?? savedText });
  }, [active, readOnly, save, state.dirty, state.buffers, savedText]);

  const reload = useCallback(async () => {
    const result = await snapshot.refetch();
    if (active !== null && result.data !== undefined) {
      const fresh = result.data.files[active];
      if (fresh !== undefined && fresh.kind === 'file') {
        documents.markSaved(active, decodeText(fresh.data));
        documents.reconcile(result.data.files);
      }
    }
    save.reset();
  }, [snapshot, active, documents, save]);

  // Ctrl/Cmd+S anywhere in the pane, not only inside the textarea: the find
  // field and the tabs are part of the same surface.
  useEffect(() => {
    const onKey = (event: KeyboardEvent): void => {
      if (!(event.ctrlKey || event.metaKey)) return;
      if (event.key === 's' || event.key === 'S') {
        event.preventDefault();
        saveActive();
      }
      if (event.key === 'f' || event.key === 'F') {
        event.preventDefault();
        setFindOpen(true);
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [saveActive]);

  const runActive = async (): Promise<void> => {
    if (active === null) return;
    // The runner executes what the server holds, so an unsaved edit would be
    // run as the file was before it. The save is awaited, and a refused save
    // stops the run instead of executing the old text.
    if (state.dirty.has(active)) {
      try {
        await save.mutateAsync({ path: active, text: state.buffers.get(active) ?? savedText });
      } catch {
        return;
      }
    }
    const started = await run.start(active);
    if (started) toast.notify('اجرا شروع شد؛ نتیجه در پنل پایین دیده می‌شود.', 'info');
  };

  // --- nothing open --------------------------------------------------------
  if (projectId === null) {
    return (
      <StatePanel
        icon="file"
        title="پروژه‌ای انتخاب نشده"
        description="ویرایشگر فایل‌های یک پروژه را باز می‌کند. یکی از پروژه‌های خود را انتخاب کنید."
        compact
        action={
          <ActionButton size="small" href="/dashboard/workspace">
            انتخاب پروژه
          </ActionButton>
        }
      />
    );
  }

  if (snapshot.isPending) return <LoadingState rows={8} label="در حال خواندن پروژه…" />;
  if (snapshot.isError) {
    return <StatePanel tone="error" icon="alert" title="پروژه خوانده نشد" description={describeError(snapshot.error)} compact />;
  }

  if (active === null) {
    return (
      <EmptyState
        icon="file"
        title="فایلی باز نیست"
        description="از فهرست فایل‌های پروژه یکی را انتخاب کنید تا همین‌جا باز شود."
        compact
      />
    );
  }

  if (entry === undefined) {
    return (
      <StatePanel
        icon="alert"
        tone="error"
        title="این فایل در پروژه نیست"
        description="ممکن است حذف یا جابه‌جا شده باشد. فهرست را تازه کنید و فایل را دوباره باز کنید."
        compact
        action={
          <ActionButton size="small" tone="neutral" onClick={() => void reload()}>
            تازه‌سازی فهرست
          </ActionButton>
        }
      />
    );
  }

  if (entry.kind === 'directory') {
    return (
      <StatePanel icon="folder" title="این مورد یک پوشه است" description="یک فایل را از فهرست انتخاب کنید تا محتوایش باز شود." compact />
    );
  }

  return (
    <div className="nved-pane">
      <div className="nved-toolbar" role="toolbar" aria-label="ابزارهای ویرایشگر">
        <Tooltip title="ذخیره (Ctrl+S)" describeChild>
          <span>
            <IconButton size="small" aria-label="ذخیره" onClick={saveActive} disabled={!dirty || readOnly || save.isPending}>
              <Glyph name="check" size={18} />
            </IconButton>
          </span>
        </Tooltip>
        <Tooltip title="جست‌وجو در فایل (Ctrl+F)" describeChild>
          <span>
            <IconButton size="small" aria-label="جست‌وجو در فایل" onClick={() => setFindOpen((open) => !open)}>
              <Glyph name="search" size={18} />
            </IconButton>
          </span>
        </Tooltip>
        <Tooltip title="بازخوانی از سرور" describeChild>
          <span>
            <IconButton size="small" aria-label="بازخوانی از سرور" onClick={() => void reload()} disabled={save.isPending}>
              <Glyph name="refresh" size={18} />
            </IconButton>
          </span>
        </Tooltip>
        <Tooltip title={extensionOf(active) === 'py' ? 'اجرای فایل' : 'اجرا فقط برای فایل پایتون است'} describeChild>
          <span>
            <IconButton
              size="small"
              aria-label="اجرای فایل"
              onClick={() => void runActive()}
              disabled={extensionOf(active) !== 'py' || run.active}
            >
              <Glyph name="terminal" size={18} />
            </IconButton>
          </span>
        </Tooltip>
        <Stack direction="row" spacing={1} sx={{ marginInlineStart: 'auto', alignItems: 'center', minWidth: 0 }}>
          {save.isPending && (
            <Typography variant="caption" color="text.secondary" role="status">
              در حال ذخیره…
            </Typography>
          )}
          <Typography variant="caption" color="text.secondary" sx={{ whiteSpace: 'nowrap' }}>
            {language}
          </Typography>
          <Typography variant="caption" color={dirty ? 'warning.main' : 'text.secondary'} sx={{ whiteSpace: 'nowrap' }}>
            {dirty ? 'ذخیره‌نشده' : 'ذخیره‌شده'}
          </Typography>
        </Stack>
      </div>

      {findOpen && (
        <div className="nved-find" role="search">
          <TextField
            size="small"
            placeholder="جست‌وجو در این فایل"
            value={findText}
            onChange={(event) => setFindText(event.target.value)}
            slotProps={{ htmlInput: { dir: 'ltr' } }}
            sx={{ flex: '1 1 auto', minWidth: 0 }}
            autoFocus
          />
          <ActionButton
            size="small"
            tone="neutral"
            disabled={findText === ''}
            onClick={() => selectNext(findText)}
          >
            بعدی
          </ActionButton>
          <IconButton size="small" aria-label="بستن جست‌وجو" onClick={() => setFindOpen(false)}>
            <Glyph name="close" size={16} />
          </IconButton>
        </div>
      )}

      {tab?.missing === true && (
        <Alert severity="warning" sx={{ borderRadius: 0 }}>
          این فایل دیگر در پروژه نیست، اما متن ذخیره‌نشده‌ات اینجاست. برای نگه‌داشتن آن، فایلی با همین نام بساز و ذخیره کن؛ یا این تب را ببند.
        </Alert>
      )}

      {conflict && (
        <Alert
          severity="warning"
          sx={{ borderRadius: 0 }}
          action={
            <ActionButton tone="quiet" size="small" onClick={() => void reload()}>
              بازخوانی از سرور
            </ActionButton>
          }
        >
          {saveError} نسخهٔ این تب روی سرور نوشته نشد؛ برای ادامه، نسخهٔ سرور را بازخوانی کنید.
        </Alert>
      )}

      {save.isError && !conflict && (
        <Alert severity="error" sx={{ borderRadius: 0 }} action={<ActionButton tone="quiet" size="small" onClick={() => save.reset()}>بستن</ActionButton>}>
          {saveError}
        </Alert>
      )}

      <div className="nved-body" ref={editorHost}>
        {isBinary(active) ? (
          <BinaryPreview path={active} data={entry.data} />
        ) : (
          <CodeEditor
            savedText={savedText}
            value={text}
            onChange={(next) => documents.setBuffer(active, next)}
            readOnly={readOnly}
            onSave={saveActive}
            onFind={() => setFindOpen(true)}
            label={`ویرایشگر ${active}`}
            settings={settings}
          />
        )}
      </div>

      <div className="nved-status">
        <span>{text.split('\n').length.toLocaleString('fa-IR')} خط</span>
        <span aria-hidden="true">·</span>
        <span>UTF-8</span>
        {datasetPaths.has(active) && (
          <>
            <span aria-hidden="true">·</span>
            <span>فقط‌خواندنی (مجموعه‌داده)</span>
          </>
        )}
        <span className="nved-status__path" title={active}>
          {active}
        </span>
      </div>

    </div>
  );

  /** Selects the next occurrence of the find text in the textarea. */
  function selectNext(needle: string): void {
    const area = editorHost.current?.querySelector('textarea');
    if (area === null || area === undefined) return;
    const from = area.selectionEnd;
    const at = area.value.indexOf(needle, from);
    const wrapped = at === -1 ? area.value.indexOf(needle) : at;
    if (wrapped === -1) {
      toast.notify('این متن در فایل پیدا نشد.', 'info');
      return;
    }
    area.focus();
    area.setSelectionRange(wrapped, wrapped + needle.length);
    // Scroll the match into view by its line.
    const line = area.value.slice(0, wrapped).split('\n').length - 1;
    const lineHeight = 21;
    area.scrollTop = Math.max(0, line * lineHeight - area.clientHeight / 2);
  }
}

function BinaryPreview({ path, data }: { path: string; data: string }) {
  const extension = extensionOf(path);
  if (extension === 'png') {
    return (
      <Box sx={{ padding: 2, textAlign: 'center' }}>
        <Box component="img" alt={`پیش‌نمایش ${path}`} src={`data:image/png;base64,${data}`} sx={{ maxWidth: '100%', maxHeight: '100%', objectFit: 'contain' }} />
        <Typography variant="caption" color="text.secondary" sx={{ display: 'block', marginBlockStart: 1 }}>
          تصویر ذخیره‌شدهٔ پروژه
        </Typography>
      </Box>
    );
  }
  return (
    <StatePanel
      icon="file"
      title="این فایل متنی نیست"
      description="فایل‌های باینری مثل مدل‌ها و آرایه‌ها در ویرایشگر متنی باز نمی‌شوند. برای دیدنشان از دانلود استفاده کنید."
      compact
    />
  );
}
