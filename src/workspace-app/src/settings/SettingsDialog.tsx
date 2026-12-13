import { useEffect, useState } from 'react';
import Alert from '@mui/material/Alert';
import Checkbox from '@mui/material/Checkbox';
import FormControlLabel from '@mui/material/FormControlLabel';
import MenuItem from '@mui/material/MenuItem';
import TextField from '@mui/material/TextField';
import Typography from '@mui/material/Typography';
import { FormDialog } from '../shared/components';
import { FONT_SIZES, FLAGS, TAB_SIZES, type EditorSettings } from './api';
import { useSettings } from './SettingsProvider';
import './settings.css';

/**
 * The settings dialog.
 *
 * It offers only what the account's plan grants and the server accepts. Every
 * save goes to `workspace/editor-settings`; what the dialog shows afterwards is
 * the answer the server gave, not the value it hoped to send. A refusal keeps
 * the previous values and says why.
 *
 * Layout is not here on purpose: panel widths and which panels are open belong
 * to this browser, and they already persist under `nvws.layout.v1`. The dialog
 * says so instead of offering a second, conflicting place to change them.
 */

export interface SettingsDialogProps {
  readonly open: boolean;
  readonly onClose: () => void;
  /** False when the plan does not include advanced editor settings. */
  readonly available: boolean;
}

export function SettingsDialog({ open, onClose, available }: SettingsDialogProps) {
  const { settings, saving, error, update, clearError } = useSettings();
  const [draft, setDraft] = useState<EditorSettings>(settings);

  // Each opening starts from what the account actually holds.
  useEffect(() => {
    if (open) {
      setDraft(settings);
      clearError();
    }
  }, [open, settings, clearError]);

  const submit = async (): Promise<void> => {
    const saved = await update(draft);
    if (saved) onClose();
  };

  return (
    <FormDialog
      open={open}
      onClose={onClose}
      title="تنظیمات ویرایشگر"
      description={
        available
          ? 'این تنظیمات روی حساب شما ذخیره می‌شوند و در هر مرورگری همان‌ها بارگذاری می‌شوند.'
          : 'تنظیمات پیشرفتهٔ ویرایشگر در پلن فعلی حساب شما فعال نیست؛ مقادیر فعلی نمایش داده می‌شوند.'
      }
      submitLabel="ذخیره"
      pending={saving}
      submitDisabled={!available}
      error={error}
      onSubmit={() => void submit()}
      maxWidth="sm"
    >
      <div className="nvset">
        <div className="nvset__row">
          <TextField
            select
            size="small"
            label="اندازهٔ قلم کد"
            value={String(draft.font_size)}
            onChange={(event) => setDraft({ ...draft, font_size: Number(event.target.value) })}
            disabled={!available || saving}
            fullWidth
          >
            {FONT_SIZES.map((size) => (
              <MenuItem key={size} value={String(size)}>
                {size.toLocaleString('fa-IR')} پیکسل
              </MenuItem>
            ))}
          </TextField>
          <TextField
            select
            size="small"
            label="اندازهٔ Tab"
            value={String(draft.tab_size)}
            onChange={(event) => setDraft({ ...draft, tab_size: Number(event.target.value) })}
            disabled={!available || saving}
            fullWidth
          >
            {TAB_SIZES.map((size) => (
              <MenuItem key={size} value={String(size)}>
                {size.toLocaleString('fa-IR')} فاصله
              </MenuItem>
            ))}
          </TextField>
        </div>

        <div className="nvset__flags">
          {FLAGS.map((flag) => (
            <div key={flag.key} className="nvset__flag">
              <FormControlLabel
                control={
                  <Checkbox
                    size="small"
                    checked={draft[flag.key]}
                    onChange={(event) => setDraft({ ...draft, [flag.key]: event.target.checked })}
                    disabled={!available || saving}
                  />
                }
                label={flag.label}
              />
              <Typography component="p" variant="caption" color="text.secondary" className="nvset__hint">
                {flag.hint}
              </Typography>
            </div>
          ))}
        </div>

        <Alert severity="info" variant="outlined">
          چیدمان میزکار — عرض نوار کناری، ارتفاع پنل پایین و پنل باز — مخصوص همین مرورگر است و جداگانه ذخیره می‌شود؛
          با تغییر دستگاه، تنظیمات حساب دست‌نخورده می‌ماند.
        </Alert>
      </div>
    </FormDialog>
  );
}
