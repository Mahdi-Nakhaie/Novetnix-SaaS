import Box from '@mui/material/Box';
import Divider from '@mui/material/Divider';
import Menu from '@mui/material/Menu';
import MenuItem from '@mui/material/MenuItem';
import Typography from '@mui/material/Typography';
import { READ_ONLY_HINT, type ItemRights } from './permissions';
import type { SortMode } from './tree';

/**
 * The two menus.
 *
 * Both are MUI `Menu`, which is what makes them usable the way the task asks:
 * Escape closes, the arrows walk the items, focus returns to whatever opened the
 * menu, and a long menu is pulled back inside the window instead of hanging off
 * the edge. Re-implementing that per panel is how menus end up keyboard-hostile.
 */

export interface FileMenuProps {
  readonly anchor: { readonly x: number; readonly y: number } | null;
  readonly path: string | null;
  readonly isFolder: boolean;
  readonly rights: ItemRights | null;
  readonly onClose: () => void;
  readonly onOpen: () => void;
  readonly onNewFile: () => void;
  readonly onNewFolder: () => void;
  /** The file's download link; a plain anchor, so the browser owns the save. */
  readonly downloadHref: string | null;
  readonly onRename: () => void;
  readonly onMove: () => void;
  readonly onDelete: () => void;
  readonly onCopyPath: () => void;
}

export function FileMenu({
  anchor,
  path,
  isFolder,
  rights,
  onClose,
  onOpen,
  onNewFile,
  onNewFolder,
  downloadHref,
  onRename,
  onMove,
  onDelete,
  onCopyPath,
}: FileMenuProps) {
  const open = anchor !== null && path !== null;
  return (
    <Menu
      open={open}
      onClose={onClose}
      anchorReference="anchorPosition"
      anchorPosition={anchor === null ? undefined : { top: anchor.y, left: anchor.x }}
      // The tree row is the logical opener; MUI returns focus to it when the
      // menu closes, which is what keeps a keyboard reader in place.
      slotProps={{ list: { 'aria-label': path === null ? 'عملیات فایل' : `عملیات ${path}`, dense: true } }}
    >
      <MenuItem onClick={onOpen}>باز کردن</MenuItem>
      <Divider />
      {isFolder && (
        <MenuItem onClick={onNewFile} disabled={rights?.canCreateInside === false}>
          فایل جدید در این پوشه
        </MenuItem>
      )}
      {isFolder && (
        <MenuItem onClick={onNewFolder} disabled={rights?.canCreateInside === false}>
          پوشهٔ جدید در این پوشه
        </MenuItem>
      )}
      {!isFolder && (
        <MenuItem
          component="a"
          href={downloadHref ?? undefined}
          disabled={rights?.canDownload === false || downloadHref === null}
        >
          دانلود فایل
        </MenuItem>
      )}
      <Divider />
      <MenuItem onClick={onRename} disabled={rights?.canRename === false}>
        تغییر نام
      </MenuItem>
      <MenuItem onClick={onMove} disabled={rights?.canMove === false}>
        انتقال…
      </MenuItem>
      <MenuItem onClick={onDelete} disabled={rights?.canDelete === false} sx={{ color: 'error.main' }}>
        حذف
      </MenuItem>
      <Divider />
      <MenuItem onClick={onCopyPath}>کپی مسیر</MenuItem>
      {rights?.readOnly === true && (
        <Box sx={{ paddingInline: 2, paddingBlock: 1, maxWidth: 240 }} role="note">
          <Typography variant="caption" color="text.secondary">
            {READ_ONLY_HINT}
          </Typography>
        </Box>
      )}
    </Menu>
  );
}

export interface ProjectMenuProps {
  readonly anchor: HTMLElement | null;
  readonly sortMode: SortMode;
  readonly busy: boolean;
  readonly onClose: () => void;
  readonly onRenameProject: () => void;
  readonly onArchiveProject: () => void;
  readonly onRefresh: () => void;
  readonly onSort: (mode: SortMode) => void;
  /** The legacy editor for this project; a plain link, not a callback. */
  readonly legacyHref: string;
}

export function ProjectMenu({
  anchor,
  sortMode,
  busy,
  onClose,
  onRenameProject,
  onArchiveProject,
  onRefresh,
  onSort,
  legacyHref,
}: ProjectMenuProps) {
  return (
    <Menu open={anchor !== null} onClose={onClose} anchorEl={anchor} slotProps={{ list: { dense: true, 'aria-label': 'عملیات پروژه' } }}>
      <MenuItem onClick={onRenameProject} disabled={busy}>
        تغییر نام پروژه
      </MenuItem>
      <MenuItem onClick={onRefresh} disabled={busy}>
        بازخوانی فهرست
      </MenuItem>
      <Divider />
      <MenuItem onClick={() => onSort('name')} selected={sortMode === 'name'}>
        {sortMode === 'name' ? '✓ ' : ''}ترتیب بر اساس نام
      </MenuItem>
      <MenuItem onClick={() => onSort('type')} selected={sortMode === 'type'}>
        {sortMode === 'type' ? '✓ ' : ''}ترتیب بر اساس نوع
      </MenuItem>
      <Divider />
      <MenuItem component="a" href={legacyHref}>
        باز کردن در میزکار فعلی
      </MenuItem>
      <Divider />
      <MenuItem onClick={onArchiveProject} disabled={busy} sx={{ color: 'error.main' }}>
        انتقال پروژه به سطل بازیافت
      </MenuItem>
    </Menu>
  );
}
