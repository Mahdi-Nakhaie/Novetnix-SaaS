import { useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import MenuItem from '@mui/material/MenuItem';
import TextField from '@mui/material/TextField';
import { ConfirmDialog, FormDialog, TechnicalField } from '../shared/components';
import { baseName, parentPath } from './tree';

/**
 * The three questions the explorer asks before it writes.
 *
 * They live together because they are one decision — "what am I about to do, to
 * what, and is that what I meant?" — and because each of them states the thing
 * it will act on by name. A confirmation that says "are you sure?" without
 * naming the file is the one a reader clicks through by reflex.
 */

export type NameMode = 'file' | 'folder' | 'rename';

export interface NameDialogProps {
  readonly open: boolean;
  readonly mode: NameMode;
  /** The folder the entry will be created in; empty at the project root. */
  readonly parent: string;
  readonly initialName: string;
  readonly pending: boolean;
  readonly error: string | null;
  readonly onClose: () => void;
  readonly onSubmit: (name: string) => void;
}

const TITLES: Readonly<Record<NameMode, string>> = {
  file: 'فایل جدید',
  folder: 'پوشهٔ جدید',
  rename: 'تغییر نام',
};

export function NameDialog({ open, mode, parent, initialName, pending, error, onClose, onSubmit }: NameDialogProps) {
  const [name, setName] = useState(initialName);

  // The field is re-seeded every time the dialog opens, so a cancelled rename
  // cannot leave its text behind for the next one.
  useEffect(() => {
    if (open) setName(initialName);
  }, [open, initialName]);

  const trimmed = name.trim();
  const location = parent === '' ? 'ریشهٔ پروژه' : `پوشهٔ ${parent}`;

  return (
    <FormDialog
      open={open}
      onClose={onClose}
      title={TITLES[mode]}
      description={
        mode === 'rename'
          ? 'نام تازه در همین محل جایگزین نام فعلی می‌شود؛ محتوای فایل تغییر نمی‌کند.'
          : `داخل ${location} ساخته می‌شود.`
      }
      submitLabel={mode === 'rename' ? 'ذخیرهٔ نام' : 'ساخت'}
      pending={pending}
      submitDisabled={trimmed === ''}
      error={error}
      onSubmit={() => onSubmit(trimmed)}
    >
      <TechnicalField
        label={mode === 'rename' ? 'نام تازه' : 'نام'}
        value={name}
        onChange={(event) => setName(event.target.value)}
        helperText={
          mode === 'file'
            ? 'پسوند نوع فایل را تعیین می‌کند؛ مثلاً main.py یا data.csv.'
            : mode === 'folder'
              ? 'نام پوشه؛ حروف لاتین، رقم، خط تیره و اسلش.'
              : 'برای انتقال هم‌زمان، می‌توانید مسیر کامل را وارد کنید.'
        }
        autoFocus
        fullWidth
        disabled={pending}
      />
    </FormDialog>
  );
}

export interface DeleteDialogProps {
  readonly open: boolean;
  readonly path: string;
  readonly isFolder: boolean;
  readonly descendants: number;
  readonly pending: boolean;
  readonly error: string | null;
  readonly onClose: () => void;
  readonly onConfirm: () => void;
}

export function DeleteDialog({ open, path, isFolder, descendants, pending, error, onClose, onConfirm }: DeleteDialogProps) {
  const label = isFolder ? 'پوشه' : 'فایل';
  return (
    <ConfirmDialog
      open={open}
      onClose={onClose}
      title={`حذف ${label}`}
      message={
        <>
          {`${label} «${path}» از پروژه حذف می‌شود`}
          {descendants > 0 ? ` همراه با ${descendants.toLocaleString('fa-IR')} مورد داخل آن` : ''}.
          {' '}
          این عمل از همین صفحه برگشت‌پذیر نیست؛ نسخهٔ پیش از تغییر در تاریخچهٔ پروژه باقی می‌ماند.
        </>
      }
      confirmLabel="حذف"
      tone="danger"
      pending={pending}
      error={error}
      onConfirm={onConfirm}
    />
  );
}

export interface MoveDialogProps {
  readonly open: boolean;
  readonly source: string;
  /** Every folder in the project, plus the root, as destination choices. */
  readonly destinations: readonly string[];
  readonly pending: boolean;
  readonly error: string | null;
  readonly onClose: () => void;
  readonly onConfirm: (target: string) => void;
}

/**
 * Moving without a mouse.
 *
 * Dragging is the fast path, but a drag is not available to a keyboard, to a
 * screen reader, or to a finger on a phone. This is the same `move` operation the
 * drop calls, offered as a list — not a second capability, just a second way to
 * reach the one the server already has.
 */
export function MoveDialog({ open, source, destinations, pending, error, onClose, onConfirm }: MoveDialogProps) {
  const [target, setTarget] = useState('');
  useEffect(() => {
    if (open) setTarget('');
  }, [open, source]);

  const name = baseName(source);
  const current = parentPath(source);

  return (
    <FormDialog
      open={open}
      onClose={onClose}
      title="انتقال"
      description={`«${name}» به کدام پوشه منتقل شود؟`}
      submitLabel="انتقال"
      pending={pending}
      submitDisabled={target === current}
      error={error}
      onSubmit={() => onConfirm(target)}
    >
      <TextField
        select
        label="پوشهٔ مقصد"
        value={target}
        onChange={(event) => setTarget(event.target.value)}
        helperText="ریشهٔ پروژه یعنی بیرون از همهٔ پوشه‌ها."
        fullWidth
        disabled={pending}
      >
        <MenuItem value="">ریشهٔ پروژه</MenuItem>
        {destinations.map((folder) => (
          <MenuItem key={folder} value={folder}>
            {folder}
          </MenuItem>
        ))}
      </TextField>
      {target === current && <Alert severity="info">این مورد همین حالا در این پوشه است.</Alert>}
    </FormDialog>
  );
}
