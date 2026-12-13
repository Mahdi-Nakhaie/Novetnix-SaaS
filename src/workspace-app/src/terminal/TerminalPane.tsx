import { useCallback, useEffect, useRef, useState } from 'react';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { useApiClient } from '../api/context';
import { isApiError } from '../api/errors';
import { ActionButton, Glyph, StatePanel } from '../shared/components';
import { describeError } from '../shared/describe-error';
import { useProjectSnapshot } from '../explorer/queries';
import { useDocuments } from '../workspace/documents';
import { applyRunOutput, cancelRun, isRunActive, pollRun, requestKey, runLabel, submitRun, type RunSnapshot } from '../workspace/run';
import { closeTerminal, openTerminal, pushHistory, terminalState, type TerminalSession } from './api';
import './terminal.css';

/**
 * The terminal.
 *
 * A command is submitted to the same run endpoint the editor uses, with the
 * session it belongs to; the answer is followed with the same poll. What the
 * reader sees is the command they typed, the standard output, the standard
 * error and the exit code the sandbox reported — nothing is invented, and a
 * command that is still running says so.
 *
 * It is not a PTY. The backend has no interactive stream, so a command that
 * asks for input gets what the sandbox gives it, and the panel says that
 * plainly rather than faking a prompt.
 */

interface Chunk {
  readonly id: number;
  readonly kind: 'input' | 'out' | 'error' | 'note';
  readonly text: string;
}

const STORAGE_KEY = 'nvws.terminal.session';

export function TerminalPane({ projectId }: { projectId: number | null }) {
  const client = useApiClient();
  const snapshot = useProjectSnapshot(projectId);
  const documents = useDocuments();

  const [session, setSession] = useState<TerminalSession | null>(null);
  const [phase, setPhase] = useState<'disconnected' | 'connecting' | 'connected' | 'running' | 'stopping' | 'error'>('disconnected');
  const [chunks, setChunks] = useState<readonly Chunk[]>([]);
  const [command, setCommand] = useState('');
  const [history, setHistory] = useState<readonly string[]>([]);
  const [historyAt, setHistoryAt] = useState<number | null>(null);
  const [draft, setDraft] = useState('');
  const [note, setNote] = useState<string | null>(null);

  const nextId = useRef(1);
  const logRef = useRef<HTMLDivElement | null>(null);
  const inputRef = useRef<HTMLInputElement | null>(null);
  const runId = useRef<number | null>(null);
  const pollTimer = useRef<number | null>(null);
  const mounted = useRef(true);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      if (pollTimer.current !== null) window.clearTimeout(pollTimer.current);
    };
  }, []);

  const push = useCallback((kind: Chunk['kind'], text: string) => {
    if (text === '') return;
    setChunks((current) => [...current, { id: nextId.current++, kind, text }]);
  }, []);

  // The log follows the newest line unless the reader scrolled up to read
  // something older, which is the one case where jumping would lose their place.
  useEffect(() => {
    const node = logRef.current;
    if (node === null) return;
    const atEnd = node.scrollHeight - node.scrollTop - node.clientHeight < 40;
    if (atEnd) node.scrollTop = node.scrollHeight;
  }, [chunks]);

  const connect = useCallback(
    async (resume: string) => {
      if (projectId === null) return;
      setPhase('connecting');
      setNote(null);
      try {
        const opened = await openTerminal(client, projectId, snapshot.data?.revision ?? 0, resume);
        if (!mounted.current) return;
        setSession(opened);
        setPhase(opened.state === 'open' ? 'connected' : 'disconnected');
        try {
          window.localStorage.setItem(STORAGE_KEY, opened.id);
        } catch {
          /* storage blocked: the session still works, it just is not remembered */
        }
        push('note', opened.resumed === true ? 'نشست قبلی دوباره وصل شد.' : 'نشست ترمینال باز شد.');
        window.requestAnimationFrame(() => inputRef.current?.focus());
      } catch (error) {
        if (!mounted.current) return;
        setPhase('error');
        setNote(describeError(error));
      }
    },
    [client, projectId, snapshot.data?.revision, push],
  );

  // Take back the session this tab remembers, once the project is known.
  useEffect(() => {
    if (projectId === null || snapshot.data === undefined) return;
    let remembered = '';
    try {
      remembered = window.localStorage.getItem(STORAGE_KEY) ?? '';
    } catch {
      remembered = '';
    }
    void connect(remembered);
    // Only on the project changing: a re-render must not open a second session.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [projectId, snapshot.data?.id]);

  const disconnect = useCallback(async () => {
    if (session === null || projectId === null) return;
    try {
      await closeTerminal(client, projectId, session.id);
      if (!mounted.current) return;
      setSession(null);
      setPhase('disconnected');
      push('note', 'نشست بسته شد.');
      try {
        window.localStorage.removeItem(STORAGE_KEY);
      } catch {
        /* nothing to clean */
      }
    } catch (error) {
      if (mounted.current) setNote(describeError(error));
    }
  }, [client, projectId, session, push]);

  const finish = useCallback(
    (state: RunSnapshot) => {
      if (state.stdout !== undefined && state.stdout !== '') push('out', state.stdout);
      if (state.stderr !== undefined && state.stderr !== '') push('error', state.stderr);
      const took =
        typeof state.usage?.elapsed_seconds === 'number'
          ? ` · ${Math.round(state.usage.elapsed_seconds)}s`
          : '';
      push('note', `[${runLabel(state.state)} · exit ${state.exit_code ?? '—'}${took}]`);
      setPhase('connected');
      runId.current = null;
      setSession((current) =>
        current === null ? current : { ...current, cwd: typeof state.cwd === 'string' ? state.cwd : current.cwd },
      );
      // A command that changed the project's files is written back through the
      // same guarded path every run uses — but only when nothing in this tab is
      // holding an unsaved edit, which is the lost update the legacy page also
      // refused to risk.
      const touched = state.files === undefined ? 0 : Object.keys(state.files).length;
      if (touched > 0) {
        if (documents.state.dirty.size > 0) {
          push('note', 'این فرمان فایل‌های پروژه را تغییر داد؛ چون تغییرات ذخیره‌نشده‌ای در ویرایشگر داری، روی پروژه نوشته نشد. ابتدا ذخیره کن.');
        } else {
          void applyRunOutput(client, projectId ?? 0, state.local_id ?? 0)
            .then(() => {
              if (mounted.current) push('note', 'تغییرات فایل این فرمان در پروژه ذخیره شد.');
              void snapshot.refetch();
            })
            .catch((error: unknown) => {
              if (mounted.current) push('error', `تغییرات فایل این فرمان نوشته نشد: ${describeError(error)}`);
            });
        }
      }
    },
    [client, projectId, push, documents.state.dirty, snapshot],
  );

  const follow = useCallback(
    async (id: number): Promise<void> => {
      for (;;) {
        if (!mounted.current || runId.current !== id) return;
        let state: RunSnapshot;
        try {
          state = await pollRun(client, id);
        } catch (error) {
          if (!mounted.current) return;
          setNote(describeError(error));
          setPhase('error');
          runId.current = null;
          return;
        }
        if (!mounted.current || runId.current !== id) return;
        if (isRunActive(state.state)) {
          setPhase(state.state === 'cancelling' ? 'stopping' : 'running');
          await new Promise<void>((resolve) => {
            pollTimer.current = window.setTimeout(resolve, 1000);
          });
          continue;
        }
        finish(state);
        return;
      }
    },
    [client, finish],
  );

  const submit = useCallback(async () => {
    const value = command.trim();
    if (value === '' || session === null || session.state !== 'open') return;
    if (runId.current !== null) {
      push('note', 'یک فرمان در جریان است؛ تا پایان یا توقف آن صبر کنید.');
      return;
    }
    setHistory((current) => pushHistory(current, value));
    setHistoryAt(null);
    setDraft('');
    setCommand('');
    push('input', `${session.cwd === '' ? '~' : session.cwd} $ ${value}`);
    setPhase('running');
    setNote(null);
    try {
      const id = await submitRun(client, projectId ?? 0, {
        requestKey: requestKey(),
        entrypoint: 'main.py',
        command: value,
        session: session.id,
      });
      runId.current = id;
      await follow(id);
    } catch (error) {
      if (!mounted.current) return;
      push('error', describeError(error));
      setPhase('connected');
      runId.current = null;
    }
  }, [command, session, projectId, client, follow, push]);

  const stop = useCallback(async () => {
    const id = runId.current;
    if (id === null || projectId === null) return;
    setPhase('stopping');
    try {
      const state = await cancelRun(client, projectId, id);
      if (!mounted.current) return;
      if (isRunActive(state.state)) {
        if (pollTimer.current !== null) window.clearTimeout(pollTimer.current);
        void follow(id);
      } else {
        finish(state);
      }
    } catch (error) {
      if (mounted.current) {
        setNote(describeError(error));
        setPhase('running');
      }
    }
  }, [client, projectId, follow, finish]);

  const refreshState = useCallback(async () => {
    if (session === null || projectId === null) return;
    try {
      const fresh = await terminalState(client, projectId, session.id);
      if (!mounted.current) return;
      setSession(fresh);
      if (fresh.state !== 'open') {
        setPhase('disconnected');
        try {
          window.localStorage.removeItem(STORAGE_KEY);
        } catch {
          /* nothing to clean */
        }
      }
    } catch (error) {
      if (!mounted.current) return;
      if (isApiError(error) && error.kind === 'not_found') {
        setSession(null);
        setPhase('disconnected');
      }
      setNote(describeError(error));
    }
  }, [client, projectId, session]);

  if (projectId === null) {
    return (
      <StatePanel icon="terminal" title="پروژه‌ای انتخاب نشده" description="ترمینال روی فایل‌های یک پروژه کار می‌کند." compact />
    );
  }

  const policy = session?.policy;
  const disabled = policy?.enabled === false;

  return (
    <div className="nvterm" data-phase={phase}>
      <div className="nvterm__head">
        <Stack direction="row" spacing={1} sx={{ alignItems: 'center', minWidth: 0, flex: '1 1 auto' }}>
          <span className="nvterm__dot" data-phase={phase} aria-hidden="true" />
          <Typography component="span" variant="caption" sx={{ whiteSpace: 'nowrap' }}>
            {phase === 'connected'
              ? 'متصل'
              : phase === 'running'
                ? 'در حال اجرا'
                : phase === 'stopping'
                  ? 'در حال توقف'
                  : phase === 'connecting'
                    ? 'در حال اتصال…'
                    : phase === 'error'
                      ? 'خطا'
                      : 'قطع'}
          </Typography>
          {session?.cwd !== undefined && session.cwd !== '' && (
            <Typography component="span" variant="caption" className="nvterm__cwd" title={session.cwd}>
              {session.cwd}
            </Typography>
          )}
          {session?.remaining !== undefined && session.remaining !== null && (
            <Typography component="span" variant="caption" color="text.secondary" sx={{ whiteSpace: 'nowrap' }}>
              {session.remaining.toLocaleString('fa-IR')} فرمان مانده
            </Typography>
          )}
        </Stack>
        <Stack direction="row" spacing={0.25} sx={{ alignItems: 'center' }}>
          {session === null || session.state !== 'open' ? (
            <ActionButton size="small" tone="neutral" onClick={() => void connect('')} pending={phase === 'connecting'} disabled={disabled}>
              اتصال
            </ActionButton>
          ) : (
            <Tooltip title="بستن نشست" describeChild>
              <span>
                <IconButton size="small" aria-label="بستن نشست" onClick={() => void disconnect()} disabled={phase === 'running' || phase === 'stopping'}>
                  <Glyph name="close" size={16} />
                </IconButton>
              </span>
            </Tooltip>
          )}
          <Tooltip title="بازخوانی وضعیت نشست" describeChild>
            <span>
              <IconButton size="small" aria-label="بازخوانی وضعیت نشست" onClick={() => void refreshState()} disabled={session === null}>
                <Glyph name="refresh" size={16} />
              </IconButton>
            </span>
          </Tooltip>
          <Tooltip title="پاک‌کردن خروجی این پنل" describeChild>
            <span>
              <IconButton size="small" aria-label="پاک‌کردن خروجی ترمینال" onClick={() => setChunks([])} disabled={phase === 'running'}>
                <Glyph name="trash" size={16} />
              </IconButton>
            </span>
          </Tooltip>
        </Stack>
      </div>

      {disabled && (
        <div className="nvterm__notice">ترمینال در پلن فعلی حساب شما فعال نیست.</div>
      )}
      {note !== null && (
        <div className="nvterm__notice" role="alert">
          {note}
        </div>
      )}

      <div className="nvterm__log" ref={logRef} role="log" aria-live="polite" aria-label="خروجی ترمینال">
        {chunks.length === 0 ? (
          <p className="nvterm__empty">
            {session === null ? 'برای شروع، «اتصال» را بزنید.' : 'فرمانی اجرا نشده است.'}
          </p>
        ) : (
          chunks.map((chunk) => (
            <pre key={chunk.id} className="nvterm__chunk" data-kind={chunk.kind}>
              {chunk.text}
            </pre>
          ))
        )}
      </div>

      <form
        className="nvterm__form"
        onSubmit={(event) => {
          event.preventDefault();
          void submit();
        }}
      >
        <span className="nvterm__prompt" aria-hidden="true">
          {session?.cwd === undefined || session.cwd === '' ? '~' : session.cwd} $
        </span>
        <input
          ref={inputRef}
          className="nvterm__input"
          value={command}
          onChange={(event) => setCommand(event.target.value)}
          onKeyDown={(event) => {
            if (event.key === 'ArrowUp') {
              event.preventDefault();
              if (history.length === 0) return;
              const at = historyAt === null ? history.length : historyAt;
              if (historyAt === null) setDraft(command);
              const next = Math.max(0, at - 1);
              setHistoryAt(next);
              setCommand(history[next] ?? '');
            }
            if (event.key === 'ArrowDown') {
              event.preventDefault();
              if (historyAt === null) return;
              const next = historyAt + 1;
              if (next >= history.length) {
                setHistoryAt(null);
                setCommand(draft);
              } else {
                setHistoryAt(next);
                setCommand(history[next] ?? '');
              }
            }
          }}
          placeholder={session === null ? 'ابتدا متصل شوید' : 'فرمان را بنویسید و Enter بزنید'}
          disabled={session === null || session.state !== 'open' || phase === 'running' || phase === 'stopping'}
          dir="ltr"
          spellCheck={false}
          autoComplete="off"
          autoCapitalize="off"
          aria-label="فرمان ترمینال"
        />
        {phase === 'running' || phase === 'stopping' ? (
          <ActionButton size="small" tone="danger" onClick={() => void stop()} pending={phase === 'stopping'}>
            توقف
          </ActionButton>
        ) : (
          <ActionButton size="small" type="submit" disabled={session === null || session.state !== 'open' || command.trim() === ''}>
            اجرا
          </ActionButton>
        )}
      </form>
    </div>
  );
}
