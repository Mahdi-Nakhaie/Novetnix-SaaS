import { useEffect, useRef, useState, type KeyboardEvent } from 'react';
import Alert from '@mui/material/Alert';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { ActionButton, Glyph, LoadingState, StatePanel } from '../shared/components';
import { CellOutputView } from './CellOutput';
import { renderMarkdown } from './markdown';
import type { CellType, NotebookCell } from './cells';
import { useNotebook, type SaveState } from './useNotebook';
import './notebook.css';

/**
 * The notebook surface.
 *
 * Every operation here is a request the backend already had: the cells are
 * saved through the document endpoint, a cell runs on the workspace kernel and
 * is followed by polling, and the outputs are what the runner returned. Nothing
 * is simulated — a kernel that is not running says so, and a cell that has not
 * answered shows that it is still running.
 */

const SAVE_LABEL: Readonly<Record<SaveState, string>> = {
  idle: 'ذخیره‌شده',
  dirty: 'ذخیره‌نشده',
  saving: 'در حال ذخیره…',
  saved: 'ذخیره‌شده',
  conflict: 'تعارض نسخه',
  error: 'ذخیره نشد',
};

const KERNEL_LABEL: Readonly<Record<string, string>> = {
  idle: 'آماده',
  busy: 'در حال اجرا',
  starting: 'در حال راه‌اندازی',
  stopped: 'متوقف',
  unavailable: 'در دسترس نیست',
  error: 'خطا',
  interrupted: 'متوقف‌شده',
};

export function NotebookPane({ projectId, path }: { projectId: number | null; path: string }) {
  const notebook = useNotebook(projectId, path);
  const [editing, setEditing] = useState<ReadonlySet<string>>(() => new Set());

  if (projectId === null) {
    return (
      <StatePanel
        icon="file"
        title="پروژه‌ای انتخاب نشده"
        description="نوتبوک به یک فایل ipynb در یک پروژه تعلق دارد. یکی از پروژه‌های خود را باز کنید."
        compact
      />
    );
  }

  if (notebook.loading) return <LoadingState rows={6} label="در حال خواندن نوتبوک…" />;

  if (notebook.loadError !== null) {
    return (
      <StatePanel
        tone="error"
        icon="alert"
        title="نوتبوک خوانده نشد"
        description={notebook.loadError}
        compact
        action={
          <ActionButton size="small" tone="neutral" onClick={() => void notebook.reload()}>
            تلاش دوباره
          </ActionButton>
        }
      />
    );
  }

  const kernelState = String(notebook.kernel.state ?? 'stopped');
  const kernelTone = kernelState === 'idle' ? 'ok' : kernelState === 'busy' ? 'busy' : kernelState === 'unavailable' || kernelState === 'error' ? 'error' : 'idle';

  const toggleEditing = (id: string, on: boolean): void => {
    setEditing((current) => {
      const next = new Set(current);
      if (on) next.add(id);
      else next.delete(id);
      return next;
    });
  };

  return (
    <div className="nvnb">
      <div className="nvnb__head">
        <Stack direction="row" spacing={1} sx={{ alignItems: 'center', minWidth: 0, flex: '1 1 auto' }}>
          <Typography component="span" variant="subtitle2" sx={{ fontWeight: 700, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }} title={path}>
            {path}
          </Typography>
          <span className="nvnb__chip" data-tone={kernelTone} title="وضعیت هستهٔ اجرا">
            هسته: {KERNEL_LABEL[kernelState] ?? kernelState}
          </span>
          <span className="nvnb__chip" data-tone={notebook.saveState === 'conflict' || notebook.saveState === 'error' ? 'error' : 'idle'}>
            {SAVE_LABEL[notebook.saveState]}
          </span>
        </Stack>
        <Stack direction="row" spacing={0.25} sx={{ alignItems: 'center', flex: '0 0 auto' }}>
          <Tooltip title="اجرای همهٔ سلول‌ها" describeChild>
            <span>
              <IconButton size="small" aria-label="اجرای همهٔ سلول‌ها" onClick={() => void notebook.runAll()} disabled={notebook.running || !notebook.canRun}>
                <Glyph name="terminal" size={18} />
              </IconButton>
            </span>
          </Tooltip>
          <Tooltip title="سلول کد جدید" describeChild>
            <span>
              <IconButton size="small" aria-label="سلول کد جدید" onClick={() => notebook.add(lastId(notebook.cells), 'code')}>
                <Glyph name="plus" size={18} />
              </IconButton>
            </span>
          </Tooltip>
          <Tooltip title="سلول متن جدید" describeChild>
            <span>
              <IconButton size="small" aria-label="سلول متن جدید" onClick={() => notebook.add(lastId(notebook.cells), 'markdown')}>
                <Glyph name="file" size={18} />
              </IconButton>
            </span>
          </Tooltip>
          <Tooltip title={notebook.running ? 'توقف اجرا' : 'توقف در دسترس نیست'} describeChild>
            <span>
              <IconButton size="small" aria-label="توقف اجرا" onClick={() => void notebook.interrupt()} disabled={!notebook.running}>
                <Glyph name="close" size={18} />
              </IconButton>
            </span>
          </Tooltip>
          <Tooltip title="راه‌اندازی دوبارهٔ هسته" describeChild>
            <span>
              <IconButton size="small" aria-label="راه‌اندازی دوبارهٔ هسته" onClick={() => void notebook.restart()} disabled={notebook.running || !notebook.canRun}>
                <Glyph name="refresh" size={18} />
              </IconButton>
            </span>
          </Tooltip>
          <Tooltip title="نوشتن فایل ipynb" describeChild>
            <span>
              <IconButton size="small" aria-label="نوشتن فایل نوتبوک" onClick={() => void notebook.writeFile()}>
                <Glyph name="check" size={18} />
              </IconButton>
            </span>
          </Tooltip>
        </Stack>
      </div>

      {notebook.saveState === 'conflict' && (
        <Alert
          severity="warning"
          sx={{ borderRadius: 0 }}
          action={
            <ActionButton tone="quiet" size="small" onClick={() => void notebook.reload()}>
              بازخوانی
            </ActionButton>
          }
        >
          {notebook.note} ذخیرهٔ خودکار متوقف شد تا کار تب دیگر بازنویسی نشود.
        </Alert>
      )}

      {!notebook.canRun && (
        <Alert severity="info" sx={{ borderRadius: 0 }}>
          اجرای کد در پلن شما فعال نیست؛ ویرایش و ذخیرهٔ سلول‌ها کار می‌کند.
        </Alert>
      )}

      {notebook.canRun && !notebook.runnerReady && (
        <Alert severity="warning" sx={{ borderRadius: 0 }}>
          موتور اجرای ایزوله در دسترس نیست؛ تا آماده‌شدن آن، ویرایش و ذخیرهٔ سلول‌ها کار می‌کند.
        </Alert>
      )}

      <div className="nvnb__body">
        {notebook.cells.length === 0 ? (
          <StatePanel
            icon="file"
            title="این نوتبوک سلولی ندارد"
            description="با دکمهٔ «سلول کد جدید» شروع کنید."
            compact
            action={
              <ActionButton size="small" onClick={() => notebook.add(null, 'code')}>
                سلول کد جدید
              </ActionButton>
            }
          />
        ) : (
          notebook.cells.map((cell, index) => (
            <Cell
              key={cell.id}
              cell={cell}
              index={index}
              total={notebook.cells.length}
              output={notebook.outputs[cell.id]}
              running={notebook.runningCell === cell.id}
              canRun={notebook.canRun && !notebook.running}
              editing={editing.has(cell.id)}
              onEditing={(on) => toggleEditing(cell.id, on)}
              onEdit={(source) => notebook.edit(cell.id, source)}
              onRun={() => void notebook.run(cell.id)}
              onDelete={() => notebook.remove(cell.id)}
              onMove={(direction) => notebook.move(cell.id, direction)}
              onRetype={(type) => notebook.retype(cell.id, type)}
              onClear={() => void notebook.clearCell(cell.id)}
            />
          ))
        )}
      </div>

      <div className="nvnb__foot" role="status" aria-live="polite">
        <span>{notebook.cells.length.toLocaleString('fa-IR')} سلول</span>
        {notebook.executionCount > 0 && (
          <>
            <span aria-hidden="true">·</span>
            <span>آخرین شمارهٔ اجرا: {notebook.executionCount.toLocaleString('fa-IR')}</span>
          </>
        )}
        {notebook.note !== null && notebook.saveState !== 'conflict' && <span className="nvnb__note">{notebook.note}</span>}
      </div>
    </div>
  );
}

function lastId(cells: readonly NotebookCell[]): string | null {
  return cells.length === 0 ? null : (cells[cells.length - 1]?.id ?? null);
}

interface CellProps {
  readonly cell: NotebookCell;
  readonly index: number;
  readonly total: number;
  readonly output: import('./api').CellOutput | undefined;
  readonly running: boolean;
  readonly canRun: boolean;
  readonly editing: boolean;
  readonly onEditing: (on: boolean) => void;
  readonly onEdit: (source: string) => void;
  readonly onRun: () => void;
  readonly onDelete: () => void;
  readonly onMove: (direction: -1 | 1) => void;
  readonly onRetype: (type: CellType) => void;
  readonly onClear: () => void;
}

function Cell({
  cell,
  index,
  total,
  output,
  running,
  canRun,
  editing,
  onEditing,
  onEdit,
  onRun,
  onDelete,
  onMove,
  onRetype,
  onClear,
}: CellProps) {
  const areaRef = useRef<HTMLTextAreaElement | null>(null);

  // A cell that grows with its text: a fixed height would hide the end of a
  // long cell behind a scrollbar inside a scroller.
  useEffect(() => {
    const area = areaRef.current;
    if (area === null) return;
    area.style.height = 'auto';
    area.style.height = `${Math.min(area.scrollHeight, 480)}px`;
  }, [cell.source, cell.type, editing]);

  const onKeyDown = (event: KeyboardEvent<HTMLTextAreaElement>): void => {
    if ((event.ctrlKey || event.metaKey) && event.key === 'Enter') {
      event.preventDefault();
      onRun();
    }
    if (event.key === 'Tab') {
      event.preventDefault();
      const area = event.currentTarget;
      const start = area.selectionStart;
      const next = `${cell.source.slice(0, start)}    ${cell.source.slice(area.selectionEnd)}`;
      onEdit(next);
      window.requestAnimationFrame(() => {
        area.selectionStart = start + 4;
        area.selectionEnd = start + 4;
      });
    }
  };

  const markdown = cell.type === 'markdown';

  return (
    <article className="nvnb-cell" data-type={cell.type} data-running={running ? 'true' : 'false'}>
      <div className="nvnb-cell__side">
        {markdown ? (
          <span className="nvnb-cell__badge" title="سلول متن">M</span>
        ) : (
          <Tooltip title="اجرای این سلول (Ctrl+Enter)" describeChild>
            <span>
              <button type="button" className="nvnb-cell__run" aria-label="اجرای این سلول" onClick={onRun} disabled={!canRun || running}>
                {running ? '…' : '▶'}
              </button>
            </span>
          </Tooltip>
        )}
      </div>

      <div className="nvnb-cell__main">
        {markdown && !editing ? (
          <div className="nvnb-cell__markdown" onClick={() => onEditing(true)} role="button" tabIndex={0} onKeyDown={(event) => {
            if (event.key === 'Enter' || event.key === ' ') {
              event.preventDefault();
              onEditing(true);
            }
          }}>
            {renderMarkdown(cell.source)}
            <span className="nvnb-cell__hint">برای ویرایش کلیک کنید</span>
          </div>
        ) : (
          <textarea
            ref={areaRef}
            className="nvnb-cell__source"
            value={cell.source}
            onChange={(event) => onEdit(event.target.value)}
            onKeyDown={onKeyDown}
            onBlur={() => {
              if (markdown) onEditing(false);
            }}
            spellCheck={false}
            autoCapitalize="off"
            autoComplete="off"
            autoCorrect="off"
            dir="ltr"
            aria-label={`متن سلول ${index + 1}`}
            placeholder={markdown ? 'متن توضیحی بنویسید…' : 'کد پایتون…'}
          />
        )}

        {!markdown && output !== undefined && <CellOutputView output={output} />}
        {running && <p className="nvnb-cell__running">در حال اجرا…</p>}
      </div>

      <div className="nvnb-cell__tools">
        <Tooltip title="بالا" describeChild>
          <span>
            <IconButton size="small" aria-label="جابه‌جایی سلول به بالا" onClick={() => onMove(-1)} disabled={index === 0}>
              <Glyph name="chevron" size={14} style={{ transform: 'rotate(-90deg)' }} />
            </IconButton>
          </span>
        </Tooltip>
        <Tooltip title="پایین" describeChild>
          <span>
            <IconButton size="small" aria-label="جابه‌جایی سلول به پایین" onClick={() => onMove(1)} disabled={index === total - 1}>
              <Glyph name="chevron" size={14} style={{ transform: 'rotate(90deg)' }} />
            </IconButton>
          </span>
        </Tooltip>
        <Tooltip title={markdown ? 'تبدیل به کد' : 'تبدیل به متن'} describeChild>
          <span>
            <IconButton size="small" aria-label={markdown ? 'تبدیل به سلول کد' : 'تبدیل به سلول متن'} onClick={() => onRetype(markdown ? 'code' : 'markdown')}>
              <Glyph name={markdown ? 'terminal' : 'file'} size={14} />
            </IconButton>
          </span>
        </Tooltip>
        {!markdown && (
          <Tooltip title="پاک‌کردن خروجی" describeChild>
            <span>
              <IconButton size="small" aria-label="پاک‌کردن خروجی این سلول" onClick={onClear} disabled={output === undefined}>
                <Glyph name="close" size={14} />
              </IconButton>
            </span>
          </Tooltip>
        )}
        <Tooltip title="حذف سلول" describeChild>
          <span>
            <IconButton size="small" aria-label="حذف این سلول" onClick={onDelete}>
              <Glyph name="trash" size={14} />
            </IconButton>
          </span>
        </Tooltip>
      </div>
    </article>
  );
}
