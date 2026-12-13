import { useMemo } from 'react';
import Typography from '@mui/material/Typography';
import { ActionButton, EmptyState, StatePanel } from '../shared/components';
import { useProjectSnapshot } from '../explorer/queries';
import { describeError } from '../shared/describe-error';
import './guide.css';

/**
 * The project guide.
 *
 * Every sentence on this panel comes from the project's own catalogue entry,
 * which the server sends with the project: the goal, the steps, the notes, the
 * expected output and the criteria the assessment will check. Nothing is
 * written here — a guide that lived in the client would describe a project the
 * server does not grade.
 *
 * A field the catalogue does not carry is not drawn at all, so a project
 * without notes shows no empty "notes" heading. Completion is reported only
 * from the server's own record, never from how far down the page a reader has
 * scrolled.
 */

interface GuideFields {
  readonly description?: string;
  readonly goal?: string;
  readonly notes?: string;
  readonly input?: string;
  readonly output?: string;
  readonly skills?: string;
  readonly level?: string;
  readonly topic?: string;
  readonly minutes?: number;
  readonly steps?: readonly string[];
  readonly datasets?: readonly string[];
  readonly prerequisites?: readonly string[];
  readonly dependencies?: readonly string[];
}

interface Challenge {
  readonly key?: string;
  readonly title?: string;
  readonly xp?: number;
  readonly criteria?: readonly { readonly id?: string; readonly order?: number; readonly title?: string }[];
  readonly completed?: boolean;
  readonly collected_xp?: number;
  readonly total_xp?: number;
  readonly guide?: GuideFields;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function strings(value: unknown): readonly string[] {
  return Array.isArray(value) ? value.filter((item): item is string => typeof item === 'string' && item.trim() !== '') : [];
}

function readChallenge(value: unknown): Challenge | null {
  const raw = asRecord(value);
  if (raw === null) return null;
  const guide = asRecord(raw['guide']);
  const criteriaRaw = Array.isArray(raw['criteria']) ? raw['criteria'] : [];
  const criteria = criteriaRaw.flatMap((row) => {
    const record = asRecord(row);
    const title = record?.['title'];
    if (typeof title !== 'string') return [];
    return [{ id: typeof record?.['id'] === 'string' ? record['id'] : undefined, order: typeof record?.['order'] === 'number' ? record['order'] : undefined, title }];
  });
  return {
    key: typeof raw['key'] === 'string' ? raw['key'] : undefined,
    title: typeof raw['title'] === 'string' ? raw['title'] : undefined,
    xp: typeof raw['xp'] === 'number' ? raw['xp'] : undefined,
    criteria,
    completed: raw['completed'] === true,
    collected_xp: typeof raw['collected_xp'] === 'number' ? raw['collected_xp'] : undefined,
    total_xp: typeof raw['total_xp'] === 'number' ? raw['total_xp'] : undefined,
    guide:
      guide === null
        ? undefined
        : {
            ...(typeof guide['description'] === 'string' ? { description: guide['description'] } : {}),
            ...(typeof guide['goal'] === 'string' ? { goal: guide['goal'] } : {}),
            ...(typeof guide['notes'] === 'string' ? { notes: guide['notes'] } : {}),
            ...(typeof guide['input'] === 'string' ? { input: guide['input'] } : {}),
            ...(typeof guide['output'] === 'string' ? { output: guide['output'] } : {}),
            ...(typeof guide['skills'] === 'string' ? { skills: guide['skills'] } : {}),
            ...(typeof guide['level'] === 'string' ? { level: guide['level'] } : {}),
            ...(typeof guide['topic'] === 'string' ? { topic: guide['topic'] } : {}),
            ...(typeof guide['minutes'] === 'number' ? { minutes: guide['minutes'] } : {}),
            ...(strings(guide['steps']).length > 0 ? { steps: strings(guide['steps']) } : {}),
            ...(strings(guide['datasets']).length > 0 ? { datasets: strings(guide['datasets']) } : {}),
            ...(strings(guide['prerequisites']).length > 0 ? { prerequisites: strings(guide['prerequisites']) } : {}),
            ...(strings(guide['dependencies']).length > 0 ? { dependencies: strings(guide['dependencies']) } : {}),
          },
  };
}

export function GuidePane({ projectId }: { projectId: number | null }) {
  const snapshot = useProjectSnapshot(projectId);
  const challenge = useMemo(() => readChallenge(snapshot.data?.['challenge']), [snapshot.data]);

  if (projectId === null) {
    return <StatePanel icon="info" title="پروژه‌ای انتخاب نشده" description="راهنما به یک پروژه تعلق دارد." compact />;
  }
  if (snapshot.isPending) return <StatePanel icon="info" title="در حال خواندن راهنما…" compact />;
  if (snapshot.isError) {
    return <StatePanel tone="error" icon="alert" title="راهنما خوانده نشد" description={describeError(snapshot.error)} compact />;
  }
  if (challenge === null) {
    return (
      <EmptyState
        icon="info"
        title="این پروژه راهنما ندارد"
        description="پروژه‌های شخصی و سندباکس‌ها راهنمای مرحله‌به‌مرحله ندارند؛ پروژه‌های آموزشی از فهرست پروژه‌ها با راهنمای کامل باز می‌شوند."
        compact
        action={
          <ActionButton size="small" tone="neutral" href="/projects">
            دیدن پروژه‌های آموزشی
          </ActionButton>
        }
      />
    );
  }

  const guide = challenge.guide ?? {};
  const steps = guide.steps ?? [];
  const criteria = challenge.criteria ?? [];

  return (
    <div className="nvgd">
      <div className="nvgd__head">
        <Typography component="h2" variant="subtitle2" sx={{ fontWeight: 700, margin: 0, minWidth: 0, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
          {challenge.title ?? 'راهنمای پروژه'}
        </Typography>
        <span className="nvgd__state" data-done={challenge.completed === true ? 'true' : 'false'}>
          {challenge.completed === true ? 'تکمیل‌شده' : 'در جریان'}
        </span>
      </div>

      <div className="nvgd__body">
        <div className="nvgd__meta">
          {guide.level !== undefined && <span className="nvgd__chip">{guide.level}</span>}
          {guide.minutes !== undefined && <span className="nvgd__chip">{guide.minutes.toLocaleString('fa-IR')} دقیقه</span>}
          {challenge.xp !== undefined && <span className="nvgd__chip">{challenge.xp.toLocaleString('fa-IR')} XP</span>}
          {guide.topic !== undefined && <span className="nvgd__chip">{guide.topic}</span>}
        </div>

        {guide.description !== undefined && <p className="nvgd__lead">{guide.description}</p>}

        {guide.goal !== undefined && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">هدف</h3>
            <p className="nvgd__text">{guide.goal}</p>
          </section>
        )}

        {steps.length > 0 && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">مراحل</h3>
            <ol className="nvgd__steps">
              {steps.map((step, index) => (
                <li key={`${index}-${step.slice(0, 24)}`} className="nvgd__step">
                  <span className="nvgd__step-index" aria-hidden="true">
                    {(index + 1).toLocaleString('fa-IR')}
                  </span>
                  <span className="nvgd__step-text">{step}</span>
                </li>
              ))}
            </ol>
          </section>
        )}

        {(guide.input !== undefined || guide.output !== undefined) && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">ورودی و خروجی</h3>
            {guide.input !== undefined && (
              <p className="nvgd__text">
                <span className="nvgd__label">ورودی</span>
                {guide.input}
              </p>
            )}
            {guide.output !== undefined && (
              <p className="nvgd__text">
                <span className="nvgd__label">خروجی</span>
                {guide.output}
              </p>
            )}
          </section>
        )}

        {guide.notes !== undefined && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">نکتهٔ مهم</h3>
            <p className="nvgd__text nvgd__text--note">{guide.notes}</p>
          </section>
        )}

        {guide.datasets !== undefined && guide.datasets.length > 0 && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">داده‌های پروژه</h3>
            <ul className="nvgd__files">
              {guide.datasets.map((name) => (
                <li key={name} className="nvgd__file" dir="ltr">
                  {name}
                </li>
              ))}
            </ul>
            <p className="nvgd__hint">فایل‌های داده همراه پروژه ساخته شده‌اند؛ برای دیدنشان فهرست فایل‌ها را باز کنید.</p>
          </section>
        )}

        {criteria.length > 0 && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">معیارهای پذیرش</h3>
            <p className="nvgd__hint">این‌ها همان معیارهایی هستند که ارزیابی پروژه بررسی می‌کند.</p>
            <ul className="nvgd__criteria">
              {criteria.map((criterion, index) => (
                <li key={criterion.id ?? index} className="nvgd__criterion">
                  {criterion.title}
                </li>
              ))}
            </ul>
          </section>
        )}

        {guide.prerequisites !== undefined && guide.prerequisites.length > 0 && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">پیش‌نیازها</h3>
            <ul className="nvgd__files">
              {guide.prerequisites.map((item) => (
                <li key={item} className="nvgd__file">
                  {item}
                </li>
              ))}
            </ul>
          </section>
        )}

        {guide.skills !== undefined && (
          <section className="nvgd__section">
            <h3 className="nvgd__title">مهارت‌ها</h3>
            <p className="nvgd__text" dir="ltr" style={{ textAlign: 'start' }}>
              {guide.skills}
            </p>
          </section>
        )}

        {challenge.completed === true && challenge.collected_xp !== undefined && (
          <p className="nvgd__done">این پروژه تکمیل شده و {challenge.collected_xp.toLocaleString('fa-IR')} XP آن ثبت شده است.</p>
        )}
      </div>
    </div>
  );
}
