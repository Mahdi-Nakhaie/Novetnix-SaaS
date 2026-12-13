import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { useApiClient } from '../api/context';
import { describeError } from '../shared/describe-error';
import { isApiError } from '../api/errors';
import { cancelRun, isRunActive, pollRun, requestKey, submitRun, type RunSnapshot } from './run';

/**
 * The one code run the workspace is following.
 *
 * The editor starts it and the dock reports it, so the state lives above both.
 * There is exactly one at a time — the backend itself allows one job per
 * account at a time, and a second submit would be refused — and the loop that
 * follows it is a single timer that is cancelled when the surface unmounts.
 *
 * Nothing here invents a result. A run that has not answered shows its state;
 * a run that failed shows the server's own message; a runner that is not
 * configured shows that instead of a fabricated output.
 */

export interface RunOutput {
  readonly stdout: string;
  readonly stderr: string;
  readonly exitCode: number | null;
  readonly result: string | null;
  readonly truncated: boolean;
  readonly assessment: RunSnapshot['assessment'];
}

export interface RunApi {
  readonly runId: number | null;
  readonly state: string | null;
  readonly active: boolean;
  readonly output: RunOutput;
  readonly error: string | null;
  readonly entrypoint: string | null;
  /** True when the runner is not configured; the surfaces say so instead of a result. */
  readonly unavailable: boolean;
  readonly start: (entrypoint: string) => Promise<boolean>;
  readonly cancel: () => Promise<void>;
  readonly clear: () => void;
}

const EMPTY_OUTPUT: RunOutput = {
  stdout: '',
  stderr: '',
  exitCode: null,
  result: null,
  truncated: false,
  assessment: null,
};

const RunContext = createContext<RunApi | null>(null);

export function useRun(): RunApi {
  const api = useContext(RunContext);
  if (api === null) throw new Error('useRun() must be used inside <WorkspaceShell>.');
  return api;
}

function outputOf(snapshot: RunSnapshot): RunOutput {
  return {
    stdout: typeof snapshot.stdout === 'string' ? snapshot.stdout : '',
    stderr: typeof snapshot.stderr === 'string' ? snapshot.stderr : '',
    exitCode: typeof snapshot.exit_code === 'number' ? snapshot.exit_code : null,
    result: typeof snapshot.result === 'string' ? snapshot.result : null,
    truncated: snapshot.truncated === true,
    assessment: snapshot.assessment ?? null,
  };
}

const POLL_MS = 1000;

export function RunProvider({ projectId, children }: { projectId: number | null; children: ReactNode }) {
  const client = useApiClient();
  const [runId, setRunId] = useState<number | null>(null);
  const [state, setState] = useState<string | null>(null);
  const [output, setOutput] = useState<RunOutput>(EMPTY_OUTPUT);
  const [error, setError] = useState<string | null>(null);
  const [unavailable, setUnavailable] = useState(false);
  const [entrypoint, setEntrypoint] = useState<string | null>(null);

  const timer = useRef<number | null>(null);
  // The id the loop is following. A poll that lands after the reader started
  // another run must not overwrite the newer one's state.
  const watching = useRef<number | null>(null);
  const mounted = useRef(true);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      if (timer.current !== null) window.clearTimeout(timer.current);
      timer.current = null;
    };
  }, []);

  const stopPolling = useCallback(() => {
    if (timer.current !== null) window.clearTimeout(timer.current);
    timer.current = null;
  }, []);

  const poll = useCallback(
    async (id: number) => {
      try {
        const snapshot = await pollRun(client, id);
        if (!mounted.current || watching.current !== id) return;
        setState(snapshot.state ?? null);
        setOutput(outputOf(snapshot));
        if (isRunActive(snapshot.state)) {
          timer.current = window.setTimeout(() => void poll(id), POLL_MS);
        }
      } catch (failure) {
        if (!mounted.current || watching.current !== id) return;
        setError(describeError(failure));
        // A poll that fails does not end the run on the server; the loop stops
        // and the panel says the state could not be read, rather than claiming
        // an outcome.
        setState(null);
      }
    },
    [client],
  );

  const start = useCallback(
    async (target: string): Promise<boolean> => {
      if (projectId === null) return false;
      if (watching.current !== null) return false;
      setError(null);
      setUnavailable(false);
      setOutput(EMPTY_OUTPUT);
      setState('queued');
      setEntrypoint(target);
      try {
        const id = await submitRun(client, projectId, { requestKey: requestKey(), entrypoint: target });
        watching.current = id;
        setRunId(id);
        await poll(id);
        return true;
      } catch (failure) {
        watching.current = null;
        setState(null);
        if (isApiError(failure) && failure.kind === 'unavailable') {
          setUnavailable(true);
          setError(failure.message);
        } else {
          setError(describeError(failure));
        }
        return false;
      }
    },
    [client, projectId, poll],
  );

  const cancel = useCallback(async () => {
    const id = watching.current;
    if (id === null || projectId === null) return;
    try {
      const snapshot = await cancelRun(client, projectId, id);
      if (!mounted.current) return;
      setState(snapshot.state ?? null);
      if (snapshot.stdout !== undefined || snapshot.stderr !== undefined) setOutput(outputOf(snapshot));
      if (isRunActive(snapshot.state)) {
        stopPolling();
        timer.current = window.setTimeout(() => void poll(id), POLL_MS);
      } else {
        watching.current = null;
      }
    } catch (failure) {
      if (!mounted.current) return;
      setError(describeError(failure));
    }
  }, [client, projectId, poll, stopPolling]);

  const clear = useCallback(() => {
    if (watching.current !== null) return;
    setRunId(null);
    setState(null);
    setOutput(EMPTY_OUTPUT);
    setError(null);
    setEntrypoint(null);
  }, []);

  // A finished run stops being "watched" so the next start is accepted, while
  // its output stays on screen until it is cleared or replaced.
  useEffect(() => {
    if (state !== null && !isRunActive(state)) watching.current = null;
  }, [state]);

  const api = useMemo<RunApi>(
    () => ({
      runId,
      state,
      active: state !== null && isRunActive(state),
      output,
      error,
      entrypoint,
      unavailable,
      start,
      cancel,
      clear,
    }),
    [runId, state, output, error, entrypoint, unavailable, start, cancel, clear],
  );

  return <RunContext.Provider value={api}>{children}</RunContext.Provider>;
}
