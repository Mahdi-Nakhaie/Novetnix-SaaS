import { useCallback, useMemo, useState } from 'react';
import Alert from '@mui/material/Alert';
import Stack from '@mui/material/Stack';
import { ActionButton, ConfirmDialog, EmptyState, ErrorState, LoadingState, StatePanel, useToast } from '../shared/components';
import { describeError } from '../shared/describe-error';
import { isApiError } from '../api/errors';
import { downloadUrl, legacyEditorUrl } from './api';
import { DeleteDialog, MoveDialog, NameDialog, type NameMode } from './FileDialogs';
import { ExplorerFoot, ExplorerProjectBar, ExplorerToolbar } from './ExplorerChrome';
import { FileMenu, ProjectMenu } from './ExplorerMenus';
import { FileTree, type MenuAnchor } from './FileTree';
import { itemRights, quotaNotice } from './permissions';
import { useExplorerMutations, useProjectSnapshot } from './queries';
import { useDocuments } from '../workspace/documents';
import { baseName, buildTree, descendantCount, folderPaths, isUnder, joinPath, parentPath, type SortMode } from './tree';
import './explorer.css';

/**
 * The file explorer.
 *
 * It owns one piece of state that is not the server's — which dialog is open —
 * and everything else it draws comes from the project the server returned. The
 * revision it sends with a write is the one that answer carried; this component
 * never adds to it.
 *
 * Nothing here validates a path, a size or a file type. Those are the server's
 * rules, it applies them to every request, and it answers with a sentence the
 * reader can act on. A second copy of them in the browser would be a copy that
 * can disagree with the one that actually decides.
 */

type DialogState =
  | { readonly kind: 'create'; readonly mode: 'file' | 'folder'; readonly parent: string }
  | { readonly kind: 'rename'; readonly path: string }
  | { readonly kind: 'delete'; readonly path: string }
  | { readonly kind: 'move'; readonly path: string }
  | { readonly kind: 'rename-project' }
  | { readonly kind: 'archive' };

export interface ExplorerPanelProps {
  /** The project this shell is attached to, or null when the page carried none. */
  readonly projectId: number | null;
}

export function ExplorerPanel({ projectId }: ExplorerPanelProps) {
  const toast = useToast();
  const snapshot = useProjectSnapshot(projectId);
  const data = snapshot.data;
  const mutations = useExplorerMutations(projectId, data?.revision ?? null);

  const documents = useDocuments();
  const selected = documents.state.selected;
  const [collapsed, setCollapsed] = useState<ReadonlySet<string>>(() => new Set<string>());
  const [sortMode, setSortMode] = useState<SortMode>('name');
  const [menu, setMenu] = useState<MenuAnchor | null>(null);
  const [projectMenuAnchor, setProjectMenuAnchor] = useState<HTMLElement | null>(null);
  const [dialog, setDialog] = useState<DialogState | null>(null);

  const datasetPaths = useMemo(() => new Set(data?.dataset_paths ?? []), [data?.dataset_paths]);
  const tree = useMemo(
    () => (data === undefined ? [] : buildTree(data.files, datasetPaths, sortMode)),
    [data, datasetPaths, sortMode],
  );

  const busy =
    mutations.operate.isPending || mutations.upload.isPending || mutations.rename.isPending || mutations.archive.isPending;

  /** The server's own refusal for the operation in flight, if it made one. */
  const operationError = mutations.operate.isError ? describeError(mutations.operate.error) : null;
  const conflict = isApiError(mutations.operate.error) && mutations.operate.error.kind === 'conflict';
  const quota = quotaNotice(data);
  // The project rename and the file rename share one dialog, so it reports
  // whichever of the two the server refused.
  const nameError = mutations.rename.isError ? describeError(mutations.rename.error) : operationError;

  const resetOperation = useCallback(() => {
    mutations.operate.reset();
    mutations.rename.reset();
    mutations.archive.reset();
  }, [mutations.operate, mutations.rename, mutations.archive]);

  const openDialog = (next: DialogState): void => {
    resetOperation();
    setDialog(next);
  };

  const closeDialog = (): void => {
    if (busy) return;
    setDialog(null);
    resetOperation();
  };

  const toggleFolder = useCallback((path: string): void => {
    setCollapsed((current) => {
      const next = new Set(current);
      if (next.has(path)) next.delete(path);
      else next.add(path);
      return next;
    });
  }, []);

  const activate = useCallback(
    (path: string): void => {
      const entry = data?.files[path];
      // A folder opens where it is. A file opens in the editor: that is the
      // whole point of the shared document layer — the tree and the editor are
      // two views of one selection, not two selections.
      if (entry?.kind === 'directory') {
        documents.select(path);
        toggleFolder(path);
        return;
      }
      documents.open(path);
    },
    [data?.files, documents, toggleFolder],
  );

  const submitName = async (name: string): Promise<void> => {
    if (dialog === null || data === undefined) return;
    try {
      if (dialog.kind === 'rename-project') {
        await mutations.rename.mutateAsync(name);
        toast.notify('نام پروژه ذخیره شد.', 'success');
        setDialog(null);
        return;
      }
      if (dialog.kind === 'create') {
        const path = dialog.parent === '' ? name : `${dialog.parent}/${name}`;
        await mutations.operate.mutateAsync({
          revision: data.revision,
          operation: dialog.mode,
          parent: dialog.parent,
          path: name,
        });
        if (dialog.mode === 'file') documents.open(path);
        else documents.select(path);
        // A folder that was just created opens, so the next entry can go in it.
        if (dialog.mode === 'folder') setCollapsed((current) => {
          const next = new Set(current);
          next.delete(dialog.parent);
          return next;
        });
        toast.notify(dialog.mode === 'folder' ? 'پوشه ساخته شد.' : 'فایل ساخته شد.', 'success');
        setDialog(null);
        return;
      }
      if (dialog.kind === 'rename') {
        // A rename stays in the same folder: the target is that folder joined
        // with the new name. Moving is its own operation, with its own dialog.
        const target = joinPath(parentPath(dialog.path), name);
        await mutations.operate.mutateAsync({
          revision: data.revision,
          operation: 'rename',
          path: dialog.path,
          target,
        });
        // The tab follows the file it is showing, and so does every tab under a
        // renamed folder. That is the one case the shell can know for certain;
        // a file that vanished without a rename is reconciled from the manifest.
        documents.renamePrefix(dialog.path, target);
        documents.select(target);
        toast.notify('نام ذخیره شد.', 'success');
        setDialog(null);
      }
    } catch {
      // The dialog stays open and shows the server's sentence; nothing is
      // retried and nothing is guessed.
    }
  };

  const submitDelete = async (): Promise<void> => {
    if (dialog === null || dialog.kind !== 'delete' || data === undefined) return;
    const children = descendantCount(data.files, dialog.path);
    try {
      await mutations.operate.mutateAsync({
        revision: data.revision,
        operation: 'delete',
        path: dialog.path,
        recursive: children > 0,
      });
      documents.select(null);
      toast.notify('حذف شد.', 'success');
      setDialog(null);
    } catch {
      /* the dialog keeps the server's message */
    }
  };

  const moveTo = async (source: string, folder: string): Promise<void> => {
    if (data === undefined) return;
    const name = baseName(source);
    try {
      await mutations.operate.mutateAsync({
        revision: data.revision,
        operation: 'move',
        parent: folder,
        path: source,
      });
      const destination = folder === '' ? name : `${folder}/${name}`;
      documents.renamePrefix(source, destination);
      documents.select(destination);
      toast.notify('منتقل شد.', 'success');
      setDialog(null);
    } catch (error) {
      // A drop has no dialog to keep open, so the refusal is said out loud and
      // the tree is left exactly as the server last described it.
      if (dialog === null) toast.notify(describeError(error), 'error');
    }
  };

  const submitArchive = async (): Promise<void> => {
    if (data === undefined) return;
    try {
      await mutations.archive.mutateAsync();
      toast.notify('پروژه به سطل بازیافت منتقل شد؛ بازیابی از فهرست پروژه‌ها ممکن است.', 'success');
      setDialog(null);
    } catch {
      /* the dialog keeps the server's message */
    }
  };

  const upload = async (files: readonly File[]): Promise<void> => {
    try {
      await mutations.upload.mutateAsync(files);
      toast.notify(files.length === 1 ? 'فایل بارگذاری شد.' : `${files.length.toLocaleString('fa-IR')} فایل بارگذاری شد.`, 'success');
    } catch (error) {
      toast.notify(describeError(error), 'error');
    }
  };

  const copyPath = async (path: string): Promise<void> => {
    const clipboard = navigator.clipboard;
    if (clipboard === undefined) {
      toast.notify('کپی در این مرورگر ممکن نشد؛ مسیر را دستی انتخاب کنید.', 'warning');
      return;
    }
    try {
      await clipboard.writeText(path);
      toast.notify('مسیر کپی شد.', 'success');
    } catch {
      toast.notify('کپی در این مرورگر ممکن نشد؛ مسیر را دستی انتخاب کنید.', 'warning');
    }
  };

  // --- no project ---------------------------------------------------------
  if (projectId === null) {
    return (
      <Stack sx={{ blockSize: '100%', justifyContent: 'center' }}>
        <StatePanel
          icon="folder"
          title="پروژه‌ای انتخاب نشده"
          description="این پنل فایل‌های یک پروژه را نشان می‌دهد. یکی از پروژه‌های خود را باز کنید تا فهرست فایل‌ها اینجا بیاید."
          action={
            <ActionButton size="small" href="/dashboard/workspace">
              انتخاب پروژه
            </ActionButton>
          }
          compact
        />
      </Stack>
    );
  }

  // --- archived -----------------------------------------------------------
  // Decided before the query state: archiving drops the cached project, so the
  // observer would otherwise report "loading" for a project that is no longer
  // in the active set.
  if (mutations.archive.isSuccess) {
    return (
      <Stack sx={{ blockSize: '100%', justifyContent: 'center' }}>
        <StatePanel
          icon="trash"
          title="پروژه در سطل بازیافت است"
          description="فایل‌ها و تاریخچهٔ آن حفظ شده‌اند. بازیابی از فهرست پروژه‌ها انجام می‌شود."
          action={
            <ActionButton size="small" href="/dashboard/workspace">
              فهرست پروژه‌ها
            </ActionButton>
          }
          compact
        />
      </Stack>
    );
  }

  // --- loading and failure ------------------------------------------------
  if (snapshot.isPending) {
    return (
      <div className="nvex">
        <LoadingState rows={6} compact label="در حال خواندن فایل‌های پروژه…" />
      </div>
    );
  }

  if (snapshot.isError || data === undefined) {
    return (
      <div className="nvex">
        <ErrorState
          error={snapshot.error}
          title="فهرست فایل‌ها خوانده نشد"
          onRetry={() => {
            void snapshot.refetch();
          }}
          compact
        />
      </div>
    );
  }

  const fileCount = Object.values(data.files).filter((entry) => entry.kind === 'file').length;
  const menuEntry = menu === null ? undefined : data.files[menu.path];
  const menuRights = menu === null ? null : itemRights(menu.path, menuEntry, datasetPaths);
  const deleteTarget = dialog?.kind === 'delete' ? dialog.path : null;
  const deleteIsFolder = deleteTarget === null ? false : data.files[deleteTarget]?.kind === 'directory';
  const moveSource = dialog?.kind === 'move' ? dialog.path : null;
  const destinations = folderPaths(tree).filter((folder) => moveSource === null || !isUnder(folder, moveSource));

  return (
    <div className="nvex">
      <ExplorerProjectBar
        title={data.title}
        revision={data.revision}
        onOpenMenu={(anchor) => {
          resetOperation();
          setProjectMenuAnchor(anchor);
        }}
      />
      <ExplorerToolbar
        busy={busy}
        onNewFile={() => openDialog({ kind: 'create', mode: 'file', parent: selectedFolder(selected, data.files) })}
        onNewFolder={() => openDialog({ kind: 'create', mode: 'folder', parent: selectedFolder(selected, data.files) })}
        onUpload={(files) => {
          void upload(files);
        }}
        onRefresh={() => mutations.refresh()}
      />

      {quota.message !== null && (
        <div className="nvex__notice" role="status">
          {quota.message}
        </div>
      )}

      {conflict && (
        <Alert
          severity="warning"
          sx={{ borderRadius: 0 }}
          action={
            <ActionButton tone="quiet" size="small" onClick={() => mutations.refresh()}>
              بازخوانی
            </ActionButton>
          }
        >
          {operationError}
        </Alert>
      )}

      <div className="nvex__body">
        {tree.length === 0 ? (
          <EmptyState
            title="هنوز فایلی در این پروژه نیست"
            description="اولین فایل پروژه را بسازید یا مجموعه‌ای از فایل‌ها را بارگذاری کنید."
            icon="file"
            compact
            action={
              <ActionButton size="small" onClick={() => openDialog({ kind: 'create', mode: 'file', parent: '' })}>
                ساخت فایل
              </ActionButton>
            }
          />
        ) : (
          <FileTree
            tree={tree}
            collapsed={collapsed}
            selected={selected}
            activePath={selected}
            onActivate={activate}
            onToggle={toggleFolder}
            onFocusRow={(path) => documents.select(path)}
            onOpenMenu={(anchor) => {
              resetOperation();
              setMenu(anchor);
            }}
            onMove={(source, folder) => {
              void moveTo(source, folder);
            }}
            onRefused={(message) => toast.notify(message, 'warning')}
          />
        )}
      </div>

      <ExplorerFoot fileCount={fileCount} selected={selected} />

      <FileMenu
        anchor={menu === null ? null : { x: menu.x, y: menu.y }}
        path={menu?.path ?? null}
        isFolder={menuEntry?.kind === 'directory'}
        rights={menuRights}
        onClose={() => setMenu(null)}
        onOpen={() => {
          if (menu !== null) activate(menu.path);
          setMenu(null);
        }}
        onNewFile={() => {
          if (menu !== null) openDialog({ kind: 'create', mode: 'file', parent: menu.path });
          setMenu(null);
        }}
        onNewFolder={() => {
          if (menu !== null) openDialog({ kind: 'create', mode: 'folder', parent: menu.path });
          setMenu(null);
        }}
        downloadHref={menu === null || menuEntry?.kind !== 'file' ? null : downloadUrl(data.id, menu.path)}
        onRename={() => {
          if (menu !== null) openDialog({ kind: 'rename', path: menu.path });
          setMenu(null);
        }}
        onMove={() => {
          if (menu !== null) openDialog({ kind: 'move', path: menu.path });
          setMenu(null);
        }}
        onDelete={() => {
          if (menu !== null) openDialog({ kind: 'delete', path: menu.path });
          setMenu(null);
        }}
        onCopyPath={() => {
          if (menu !== null) void copyPath(menu.path);
          setMenu(null);
        }}
      />

      <ProjectMenu
        anchor={projectMenuAnchor}
        sortMode={sortMode}
        busy={busy}
        onClose={() => setProjectMenuAnchor(null)}
        onRenameProject={() => {
          openDialog({ kind: 'rename-project' });
          setProjectMenuAnchor(null);
        }}
        onArchiveProject={() => {
          openDialog({ kind: 'archive' });
          setProjectMenuAnchor(null);
        }}
        onRefresh={() => {
          mutations.refresh();
          setProjectMenuAnchor(null);
        }}
        onSort={(mode) => {
          setSortMode(mode);
          setProjectMenuAnchor(null);
        }}
        legacyHref={legacyEditorUrl(data.id)}
      />

      <NameDialog
        open={dialog?.kind === 'create' || dialog?.kind === 'rename' || dialog?.kind === 'rename-project'}
        mode={nameMode(dialog)}
        parent={dialog?.kind === 'create' ? dialog.parent : ''}
        initialName={
          dialog?.kind === 'rename'
            ? baseName(dialog.path)
            : dialog?.kind === 'rename-project'
              ? data.title
              : ''
        }
        pending={mutations.operate.isPending || mutations.rename.isPending}
        error={nameError}
        onClose={closeDialog}
        onSubmit={(name) => {
          void submitName(name);
        }}
      />

      <DeleteDialog
        open={dialog?.kind === 'delete'}
        path={deleteTarget ?? ''}
        isFolder={deleteIsFolder}
        descendants={deleteTarget === null ? 0 : descendantCount(data.files, deleteTarget)}
        pending={mutations.operate.isPending}
        error={operationError}
        onClose={closeDialog}
        onConfirm={() => {
          void submitDelete();
        }}
      />

      <MoveDialog
        open={dialog?.kind === 'move'}
        source={moveSource ?? ''}
        destinations={destinations}
        pending={mutations.operate.isPending}
        error={operationError}
        onClose={closeDialog}
        onConfirm={(target) => {
          if (moveSource !== null) void moveTo(moveSource, target);
        }}
      />

      {/* Archiving asks the same question every other destructive action asks,
          and names the project in it: "are you sure?" with no subject is the
          dialog a reader clicks through. */}
      <ConfirmDialog
        open={dialog?.kind === 'archive'}
        onClose={closeDialog}
        title="انتقال پروژه به سطل بازیافت"
        message={`پروژهٔ «${data.title}» از فهرست پروژه‌های فعال بیرون می‌رود. فایل‌ها و تاریخچهٔ آن حفظ می‌شوند و از فهرست پروژه‌ها قابل بازیابی است.`}
        confirmLabel="انتقال به سطل بازیافت"
        tone="danger"
        pending={mutations.archive.isPending}
        error={mutations.archive.isError ? describeError(mutations.archive.error) : null}
        onConfirm={() => {
          void submitArchive();
        }}
      />
    </div>
  );
}

/** A new entry goes inside the selected folder, or beside the selected file. */
function selectedFolder(selected: string | null, files: Record<string, { readonly kind: 'file' | 'directory' }>): string {
  if (selected === null) return '';
  if (files[selected]?.kind === 'directory') return selected;
  return parentPath(selected);
}

function nameMode(dialog: DialogState | null): NameMode {
  if (dialog?.kind === 'rename' || dialog?.kind === 'rename-project') return 'rename';
  if (dialog?.kind === 'create') return dialog.mode;
  return 'file';
}
