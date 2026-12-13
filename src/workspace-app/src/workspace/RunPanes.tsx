import Typography from '@mui/material/Typography';
import { ActionButton, StatePanel } from '../shared/components';
import { runLabel } from './run';
import { useRun } from './run-controller';

/**
 * The two dock panes that report a run.
 *
 * They read the one run the workspace is following — started by the editor or
 * by a notebook — so what is shown is the server's own output, not a copy made
 * somewhere else. A pane with nothing to report says so instead of showing an
 * empty box that looks broken.
 */

export function OutputPane() {
  const run = useRun();
  const { output } = run;

  if (run.error !== null && !run.active && output.stdout === '' && output.stderr === '') {
    return (
      <StatePanel
        tone="error"
        icon="alert"
        title="اجرا انجام نشد"
        description={run.error}
        compact
        action={run.unavailable ? undefined : <ActionButton size="small" tone="neutral" onClick={run.clear}>پاک‌کردن</ActionButton>}
      />
    );
  }

  if (run.state === null) {
    return (
      <StatePanel
        icon="terminal"
        title="خروجی اجرا"
        description="برای دیدن خروجی، یک فایل پایتون را در ویرایشگر اجرا کنید یا در نوتبوک سلولی را اجرا کنید."
        compact
      />
    );
  }

  return (
    <div className="nvrun">
      <div className="nvrun__head">
        <span className="nvrun__state" data-active={run.active ? 'true' : 'false'}>
          {runLabel(run.state)}
        </span>
        {run.entrypoint !== null && <span className="nvrun__entry">{run.entrypoint}</span>}
        {output.exitCode !== null && !run.active && <span>exit {output.exitCode}</span>}
        <span style={{ marginInlineStart: 'auto' }} />
        {run.active ? (
          <ActionButton size="small" tone="danger" onClick={() => void run.cancel()} pending={run.state === 'cancelling'}>
            توقف
          </ActionButton>
        ) : (
          <ActionButton size="small" tone="quiet" onClick={run.clear}>
            پاک‌کردن
          </ActionButton>
        )}
      </div>
      {run.active && output.stdout === '' && (
        <p className="nvrun__waiting">در انتظار نتیجهٔ اجرا…</p>
      )}
      {output.stdout !== '' && <pre className="nvrun__text">{output.stdout}</pre>}
      {output.result !== null && output.result !== '' && (
        <div className="nvrun__block">
          <span className="nvrun__label">نتیجه</span>
          <pre className="nvrun__text nvrun__text--value">{output.result}</pre>
        </div>
      )}
      {output.stderr !== '' && (
        <div className="nvrun__block">
          <span className="nvrun__label">stderr</span>
          <pre className="nvrun__text nvrun__text--err">{output.stderr}</pre>
        </div>
      )}
      {output.truncated && <p className="nvrun__note">خروجی به سقف مجاز رسید و ادامهٔ آن نمایش داده نشده است.</p>}
      {output.assessment !== null && output.assessment !== undefined && <Assessment assessment={output.assessment} />}
    </div>
  );
}

function Assessment({ assessment }: { assessment: NonNullable<ReturnType<typeof useRun>['output']['assessment']> }) {
  const checks = Array.isArray(assessment.checks) ? assessment.checks : [];
  return (
    <div className="nvrun__block">
      <span className="nvrun__label">ارزیابی</span>
      <p className="nvrun__note">
        {assessment.passed === true ? 'همهٔ معیارها برقرار شدند.' : 'همهٔ معیارها برقرار نشدند.'}
      </p>
      {checks.length > 0 && (
        <ul className="nvrun__checks">
          {checks.map((check, index) => (
            <li key={`${check.name ?? 'check'}-${index}`} data-passed={check.passed === true ? 'true' : 'false'}>
              {check.passed === true ? 'موفق' : check.passed === false ? 'ناموفق' : 'اجرا نشد'} · {check.name ?? ''}
            </li>
          ))}
        </ul>
      )}
    </div>
  );
}

export interface Problem {
  readonly file: string | null;
  readonly line: number | null;
  readonly message: string;
}

/**
 * Reads a traceback into the lines a reader can act on.
 *
 * Only what Python's own traceback says is extracted — the file and line of a
 * frame, and the exception line at the end. Anything else stays out, so a
 * problem never points at a line the run did not name.
 */
export function parseProblems(stderr: string): readonly Problem[] {
  if (stderr.trim() === '') return [];
  const problems: Problem[] = [];
  const lines = stderr.split('\n');
  let frame: { file: string; line: number } | null = null;
  for (const raw of lines) {
    const line = raw.trimEnd();
    const match = /^\s*File "([^"]+)", line (\d+)/.exec(line);
    if (match !== null) {
      frame = { file: match[1] ?? '', line: Number(match[2] ?? 0) };
      continue;
    }
    const error = /^([A-Za-z_][\w.]*(?:Error|Exception|Warning|Interrupt)):?\s*(.*)$/.exec(line.trim());
    if (error !== null) {
      problems.push({ file: frame?.file ?? null, line: frame?.line ?? null, message: line.trim() });
      frame = null;
      continue;
    }
    // A source line under a frame is context for that frame, not a problem of
    // its own, and it does not clear the frame: the exception line that follows
    // belongs to the last frame the traceback named.
  }
  return problems;
}

export function ProblemsPane() {
  const run = useRun();
  const problems = parseProblems(run.output.stderr);

  if (problems.length === 0) {
    return (
      <StatePanel
        icon="check"
        title="مشکلی گزارش نشد"
        description={
          run.state === null
            ? 'پس از اجرا، خطاهای پایتون با فایل و شمارهٔ خط اینجا فهرست می‌شوند.'
            : 'آخرین اجرا خطایی گزارش نکرد.'
        }
        compact
      />
    );
  }

  return (
    <div className="nvrun">
      <div className="nvrun__head">
        <span className="nvrun__state" data-active="false">
          {problems.length.toLocaleString('fa-IR')} مورد
        </span>
      </div>
      <ul className="nvrun__problems">
        {problems.map((problem, index) => (
          <li key={`${problem.message}-${index}`} className="nvrun__problem">
            <Typography component="span" variant="caption" className="nvrun__problem-where">
              {problem.file === null ? 'بدون فایل' : problem.file}
              {problem.line === null ? '' : `:${problem.line}`}
            </Typography>
            <Typography component="span" variant="body2" className="nvrun__problem-text">
              {problem.message}
            </Typography>
          </li>
        ))}
      </ul>
    </div>
  );
}
