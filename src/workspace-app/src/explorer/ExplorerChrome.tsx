import { useRef, type ChangeEvent } from 'react';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { Glyph } from '../shared/components';

/**
 * The three fixed rows around the tree: what the panel is attached to, what it
 * can do, and what is currently selected.
 *
 * Every tooltip here uses `describeChild`: the control already carries its own
 * `aria-label`, and a tooltip that replaced it would both rename the button for
 * assistive technology and put the label on the wrapper instead of the button.
 *
 * They are presentational on purpose. Every one of them takes a callback and
 * holds no state, so the panel owns the one piece of state it needs — which
 * dialog is open — and these rows cannot drift into a second copy of it.
 */

export interface ExplorerProjectBarProps {
  readonly title: string;
  readonly revision: number | null;
  readonly onOpenMenu: (anchor: HTMLElement) => void;
}

export function ExplorerProjectBar({ title, revision, onOpenMenu }: ExplorerProjectBarProps) {
  return (
    <div className="nvex__head">
      <Typography component="span" variant="caption" sx={{ color: 'text.secondary', flex: '0 0 auto' }}>
        پروژه
      </Typography>
      {/* The title is the server's own string; it is truncated rather than
          wrapped, so a long name cannot make the panel taller than its row. */}
      <Typography component="span" variant="subtitle2" className="nvex__title" title={title} sx={{ fontWeight: 700 }}>
        {title}
      </Typography>
      {revision !== null && (
        <Typography component="span" variant="caption" sx={{ color: 'text.secondary', flex: '0 0 auto' }}>
          نسخهٔ {revision.toLocaleString('fa-IR')}
        </Typography>
      )}
      <Tooltip title="عملیات بیشتر پروژه" describeChild>
        <IconButton size="small" aria-label="عملیات بیشتر پروژه" aria-haspopup="menu" onClick={(event) => onOpenMenu(event.currentTarget)}>
          <Glyph name="more" size={18} />
        </IconButton>
      </Tooltip>
    </div>
  );
}

export interface ExplorerToolbarProps {
  readonly busy: boolean;
  readonly onNewFile: () => void;
  readonly onNewFolder: () => void;
  readonly onUpload: (files: readonly File[]) => void;
  readonly onRefresh: () => void;
}

export function ExplorerToolbar({ busy, onNewFile, onNewFolder, onUpload, onRefresh }: ExplorerToolbarProps) {
  const inputRef = useRef<HTMLInputElement | null>(null);

  const onFilesChosen = (event: ChangeEvent<HTMLInputElement>): void => {
    const chosen = Array.from(event.target.files ?? []);
    // The input is reset before the upload starts, so choosing the same file
    // twice in a row still fires a change event.
    event.target.value = '';
    if (chosen.length > 0) onUpload(chosen);
  };

  return (
    <div className="nvex__tools" role="toolbar" aria-label="ابزارهای فایل">
      <Tooltip title="فایل جدید" describeChild>
        <span>
          <IconButton size="small" aria-label="فایل جدید" onClick={onNewFile} disabled={busy}>
            <Glyph name="plus" size={18} />
          </IconButton>
        </span>
      </Tooltip>
      <Tooltip title="پوشهٔ جدید" describeChild>
        <span>
          <IconButton size="small" aria-label="پوشهٔ جدید" onClick={onNewFolder} disabled={busy}>
            <Glyph name="folder" size={18} />
          </IconButton>
        </span>
      </Tooltip>
      <Tooltip title="بارگذاری فایل" describeChild>
        <span>
          <IconButton size="small" aria-label="بارگذاری فایل" onClick={() => inputRef.current?.click()} disabled={busy}>
            <Glyph name="upload" size={18} />
          </IconButton>
        </span>
      </Tooltip>
      <Tooltip title="تازه‌سازی فهرست" describeChild>
        <span>
          <IconButton size="small" aria-label="تازه‌سازی فهرست" onClick={onRefresh} disabled={busy}>
            <Glyph name="refresh" size={18} />
          </IconButton>
        </span>
      </Tooltip>
      {/* No `accept`: the server owns the list of file types it will store, and a
          second copy here would be a copy that goes stale the day it changes. */}
      <input ref={inputRef} type="file" multiple hidden data-nvex-upload onChange={onFilesChosen} />
      <Stack sx={{ marginInlineStart: 'auto' }}>
        {busy && (
          <Typography component="span" variant="caption" color="text.secondary" role="status">
            در حال ذخیره…
          </Typography>
        )}
      </Stack>
    </div>
  );
}

export interface ExplorerFootProps {
  readonly fileCount: number;
  readonly selected: string | null;
}

export function ExplorerFoot({ fileCount, selected }: ExplorerFootProps) {
  return (
    <div className="nvex__foot">
      <span>{fileCount.toLocaleString('fa-IR')} فایل</span>
      {selected !== null && (
        <>
          <span aria-hidden="true">·</span>
          <span className="nvex__selected" title={selected}>
            {selected}
          </span>
        </>
      )}
    </div>
  );
}
