import { useCallback, useEffect, useMemo, useRef, useState } from 'react';
import { useQueryClient } from '@tanstack/react-query';
import { useApiClient } from '../api/context';
import { isApiError } from '../api/errors';
import { describeError } from '../shared/describe-error';
import { explorerKeys, useProjectSnapshot } from '../explorer/queries';
import type { ProjectSnapshot } from '../explorer/types';
import {
  clearOutput,
  executeCell,
  fetchNotebook,
  kernelAction,
  pollCell,
  saveNotebook,
  saveNotebookFile,
  warmKernel,
  type CellOutput,
  type KernelInfo,
  type NotebookDoc,
} from './api';
import {
  insertCell,
  moveCell,
  removeCell,
  retypeCell,
  runnableFrom,
  updateSource,
  type CellType,
  type NotebookCell,
} from './cells';

/**
 * The notebook's state, in one place.
 *
 * Three loops share this document and they must not fight: autosave writes the
 * cells, execution reads them and writes back outputs, and the kernel reports a
 * state neither of them controls. The rules are the backend's:
 *
 *  - a save carries the document's revision, and a 409 stops autosave instead
 *    of overwriting another tab's work;
 *  - a cell runs only after its text is on the server, or the answer would
 *    describe cells the saved document no longer contains;
 *  - one cell at a time, because the workspace has one interpreter.
 */

const AUTOSAVE_MS = 1200;
const POLL_MS = 450;

export type SaveState = 'idle' | 'dirty' | 'saving' | 'saved' | 'conflict' | 'error';

export interface NotebookApi {
  readonly loaded: boolean;
  readonly loading: boolean;
  readonly loadError: string | null;
  readonly cells: readonly NotebookCell[];
  readonly outputs: Readonly<Record<string, CellOutput>>;
  readonly kernel: KernelInfo;
  readonly canRun: boolean;
  readonly runnerReady: boolean;
  readonly saveState: SaveState;
  readonly note: string | null;
  readonly running: boolean;
  readonly runningCell: string | null;
  readonly executionCount: number;
  readonly reload: () => Promise<void>;
  readonly edit: (id: string, source: string) => void;
  readonly add: (afterId: string | null, type: CellType) => void;
  readonly remove: (id: string) => void;
  readonly move: (id: string, direction: -1 | 1) => void;
  readonly retype: (id: string, type: CellType) => void;
  readonly run: (id: string) => Promise<void>;
  readonly runAll: () => Promise<void>;
  readonly interrupt: () => Promise<void>;
  readonly restart: () => Promise<void>;
  readonly shutdown: () => Promise<void>;
  readonly clearCell: (id: string) => Promise<void>;
  readonly clearAll: () => Promise<void>;
  readonly writeFile: () => Promise<void>;
  readonly saveNow: () => Promise<void>;
}

export function useNotebook(projectId: number | null, document: string): NotebookApi {
  const client = useApiClient();
  const queryClient = useQueryClient();
  const snapshot = useProjectSnapshot(projectId);

  const [loaded, setLoaded] = useState(false);
  const [loading, setLoading] = useState(true);
  const [loadError, setLoadError] = useState<string | null>(null);
  const [cells, setCells] = useState<readonly NotebookCell[]>([]);
  const [outputs, setOutputs] = useState<Readonly<Record<string, CellOutput>>>({});
  const [kernel, setKernel] = useState<KernelInfo>({ state: 'stopped', execution_count: 0 });
  const [canRun, setCanRun] = useState(false);
  const [runnerReady, setRunnerReady] = useState(false);
  const [saveState, setSaveState] = useState<SaveState>('idle');
  const [note, setNote] = useState<string | null>(null);
  const [running, setRunning] = useState(false);
  const [runningCell, setRunningCell] = useState<string | null>(null);
  const [executionCount, setExecutionCount] = useState(0);

  // The async loops read the newest values from refs: a poll that started two
  // seconds ago must settle against the document as it is now, not as it was
  // when the closure was made.
  const cellsRef = useRef<readonly NotebookCell[]>(cells);
  const revisionRef = useRef(0);
  const dirtyRef = useRef(false);
  const conflictRef = useRef(false);
  const saveTimer = useRef<number | null>(null);
  const pollTimer = useRef<number | null>(null);
  const queue = useRef<string[]>([]);
  const runningRef = useRef(false);
  const mounted = useRef(true);
  const savingRef = useRef<Promise<void> | null>(null);

  useEffect(() => {
    mounted.current = true;
    return () => {
      mounted.current = false;
      if (saveTimer.current !== null) window.clearTimeout(saveTimer.current);
      if (pollTimer.current !== null) window.clearTimeout(pollTimer.current);
    };
  }, []);

  useEffect(() => {
    cellsRef.current = cells;
  }, [cells]);

  const applyDoc = useCallback((doc: NotebookDoc) => {
    setCells(doc.cells);
    cellsRef.current = doc.cells;
    setOutputs(doc.outputs);
    revisionRef.current = doc.revision;
    setKernel(doc.kernel);
    setCanRun(doc.can_run);
    setRunnerReady(doc.runner_ready);
    setExecutionCount(doc.kernel.execution_count ?? 0);
    setLoaded(true);
    setLoading(false);
    setLoadError(null);
    dirtyRef.current = false;
    conflictRef.current = false;
    setSaveState('idle');
    setNote(null);
  }, []);

  /** One poll of a running cell, repeated until the runner answers "done". */
  const follow = useCallback(
    async (token: string, cellId: string): Promise<void> => {
      if (projectId === null) return;
      for (;;) {
        if (!mounted.current) return;
        let answer;
        try {
          answer = await pollCell(client, projectId, document, token);
        } catch (error) {
          if (!mounted.current) return;
          setNote(describeError(error));
          setRunning(false);
          runningRef.current = false;
          setRunningCell(null);
          return;
        }
        if (!mounted.current) return;
        if (answer.state !== 'done') {
          await new Promise<void>((resolve) => {
            pollTimer.current = window.setTimeout(resolve, POLL_MS);
          });
          continue;
        }
        if (answer.output !== null) {
          const output = answer.output;
          setOutputs((current) => ({ ...current, [cellId]: output }));
        }
        setExecutionCount(answer.executionCount);
        setKernel((current) => ({ ...current, state: 'idle', execution_count: answer.executionCount }));
        if (answer.stale) setNote('نتیجهٔ این سلول در دسترس نیست؛ دوباره اجرا کنید.');
        else if (answer.output !== null && answer.output.status === 'ok') setNote('اجرا تمام شد.');
        else setNote('اجرا با پیام پایان یافت؛ جزئیات در خروجی سلول است.');
        return;
      }
    },
    [client, projectId, document],
  );

  const load = useCallback(async () => {
    if (projectId === null) return;
    setLoading(true);
    try {
      const doc = await fetchNotebook(client, projectId, document);
      if (!mounted.current) return;
      applyDoc(doc);
      // A cell that was running when the page was closed is still the kernel's.
      if (doc.pending !== null) {
        setRunning(true);
        setRunningCell(doc.pending.cell);
        void follow(doc.pending.token, doc.pending.cell);
      }
    } catch (error) {
      if (!mounted.current) return;
      setLoading(false);
      setLoadError(describeError(error));
    }
    // `follow` is declared below and is stable enough for this one call: it
    // reads its state from refs.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [client, projectId, document, applyDoc]);

  // Load on open, and again when the document changes.
  useEffect(() => {
    setLoaded(false);
    setCells([]);
    setOutputs({});
    revisionRef.current = 0;
    dirtyRef.current = false;
    conflictRef.current = false;
    setSaveState('idle');
    if (projectId !== null && document !== '') void load();
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [projectId, document]);

  // Warm the workspace kernel once the document says execution is allowed. The
  // call is idempotent: a second notebook finds the interpreter already there.
  useEffect(() => {
    if (!loaded || !canRun || projectId === null) return;
    warmKernel(client, projectId, document)
      .then((info) => {
        if (mounted.current) setKernel((current) => ({ ...current, ...info }));
      })
      .catch(() => {
        /* the kernel strip reports the state it really has */
      });
  }, [loaded, canRun, client, projectId, document]);

  const save = useCallback(async (): Promise<boolean> => {
    if (projectId === null || conflictRef.current) return false;
    if (savingRef.current !== null) {
      await savingRef.current;
      // A save that was already running may have written the text that made
      // this call necessary; the document is checked again below.
    }
    if (!dirtyRef.current) return true;
    if (saveTimer.current !== null) {
      window.clearTimeout(saveTimer.current);
      saveTimer.current = null;
    }
    const task = (async () => {
      dirtyRef.current = false;
      setSaveState('saving');
      try {
        const answer = await saveNotebook(client, projectId, document, revisionRef.current, cellsRef.current);
        revisionRef.current = answer.revision;
        if (!mounted.current) return;
        // A keystroke that landed while the request was in flight keeps the
        // document dirty; it will be saved by the next tick.
        setSaveState(dirtyRef.current ? 'dirty' : 'saved');
      } catch (error) {
        if (!mounted.current) return;
        if (isApiError(error) && error.kind === 'conflict') {
          conflictRef.current = true;
          setSaveState('conflict');
          setNote(`${error.message} برای ادامه، صفحه را تازه کنید.`);
        } else {
          dirtyRef.current = true;
          setSaveState('error');
          setNote(describeError(error));
        }
      }
    })();
    savingRef.current = task;
    await task;
    savingRef.current = null;
    return !conflictRef.current;
  }, [client, projectId, document]);

  const scheduleSave = useCallback(() => {
    dirtyRef.current = true;
    setSaveState((current) => (current === 'conflict' ? current : 'dirty'));
    if (conflictRef.current) return;
    if (saveTimer.current !== null) window.clearTimeout(saveTimer.current);
    saveTimer.current = window.setTimeout(() => {
      saveTimer.current = null;
      void save();
    }, AUTOSAVE_MS);
  }, [save]);

  const edit = useCallback(
    (id: string, source: string) => {
      setCells((current) => {
        const next = updateSource(current, id, source);
        cellsRef.current = next;
        return next;
      });
      scheduleSave();
    },
    [scheduleSave],
  );

  const add = useCallback(
    (afterId: string | null, type: CellType) => {
      setCells((current) => {
        const next = insertCell(current, afterId, type);
        cellsRef.current = next;
        return next;
      });
      scheduleSave();
    },
    [scheduleSave],
  );

  const remove = useCallback(
    (id: string) => {
      setCells((current) => {
        const next = removeCell(current, id);
        cellsRef.current = next;
        return next;
      });
      setOutputs((current) => {
        const next = { ...current };
        delete next[id];
        return next;
      });
      scheduleSave();
    },
    [scheduleSave],
  );

  const move = useCallback(
    (id: string, direction: -1 | 1) => {
      setCells((current) => {
        const next = moveCell(current, id, direction);
        cellsRef.current = next;
        return next;
      });
      scheduleSave();
    },
    [scheduleSave],
  );

  const retype = useCallback(
    (id: string, type: CellType) => {
      setCells((current) => {
        const next = retypeCell(current, id, type);
        cellsRef.current = next;
        return next;
      });
      // An answer produced by code is not an answer about prose.
      if (type === 'markdown') {
        setOutputs((current) => {
          if (!(id in current)) return current;
          const next = { ...current };
          delete next[id];
          return next;
        });
      }
      scheduleSave();
    },
    [scheduleSave],
  );

  const nextInQueue = useCallback(async (): Promise<void> => {
    const id = queue.current.shift();
    if (id === undefined) {
      setRunning(false);
      runningRef.current = false;
      setRunningCell(null);
      return;
    }
    const cell = cellsRef.current.find((candidate) => candidate.id === id);
    if (cell === undefined || cell.type !== 'code' || cell.source.trim() === '') {
      await nextInQueue();
      return;
    }
    setRunningCell(id);
    try {
      const started = await executeCell(client, projectId ?? 0, document, cell.id, cell.source);
      if (!mounted.current) return;
      setKernel({ ...started.kernel, state: 'busy' });
      await follow(started.token, cell.id);
    } catch (error) {
      if (!mounted.current) return;
      setNote(describeError(error));
    }
    if (!mounted.current) return;
    await nextInQueue();
  }, [client, projectId, document, follow]);

  const startQueue = useCallback(
    async (ids: readonly string[]): Promise<void> => {
      if (runningRef.current) return;
      if (!canRun) {
        setNote('اجرای کد در پلن شما فعال نیست؛ برای اجرا پلن را ارتقا دهید.');
        return;
      }
      if (!runnerReady) {
        setNote('موتور اجرای ایزوله در دسترس نیست؛ ذخیرهٔ سلول‌ها همچنان کار می‌کند.');
        return;
      }
      if (ids.length === 0) {
        setNote('سلولی برای اجرا انتخاب نشده است.');
        return;
      }
      // The run starts on the saved document: the answer would otherwise
      // describe cells the server has not seen.
      const saved = await save();
      if (!saved) {
        setNote('نسخهٔ ذخیره‌شده و صفحه یکی نیستند؛ صفحه را تازه کنید.');
        return;
      }
      queue.current = [...ids];
      runningRef.current = true;
      setRunning(true);
      await nextInQueue();
    },
    [canRun, runnerReady, save, nextInQueue],
  );

  const run = useCallback(
    async (id: string) => {
      await startQueue([id]);
    },
    [startQueue],
  );

  const runAll = useCallback(async () => {
    const first = cellsRef.current.find((cell) => cell.type === 'code');
    if (first === undefined) {
      setNote('سلول کدی برای اجرا نیست.');
      return;
    }
    await startQueue(runnableFrom(cellsRef.current, first.id));
  }, [startQueue]);

  const interrupt = useCallback(async () => {
    if (projectId === null) return;
    try {
      const info = await kernelAction(client, projectId, 'interrupt');
      if (!mounted.current) return;
      setKernel((current) => ({ ...current, ...info }));
      setNote('درخواست توقف فرستاده شد.');
    } catch (error) {
      if (mounted.current) setNote(describeError(error));
    }
  }, [client, projectId]);

  const restart = useCallback(async () => {
    if (projectId === null) return;
    try {
      const info = await kernelAction(client, projectId, 'restart');
      if (!mounted.current) return;
      setKernel((current) => ({ ...current, ...info, state: 'starting' }));
      setExecutionCount(0);
      setNote('هسته دوباره راه‌اندازی شد؛ متغیرهای قبلی پاک شدند.');
    } catch (error) {
      if (mounted.current) setNote(describeError(error));
    }
  }, [client, projectId]);

  const shutdown = useCallback(async () => {
    if (projectId === null) return;
    try {
      const info = await kernelAction(client, projectId, 'shutdown');
      if (!mounted.current) return;
      setKernel({ ...info, state: 'stopped' });
      setNote('هسته متوقف شد.');
    } catch (error) {
      if (mounted.current) setNote(describeError(error));
    }
  }, [client, projectId]);

  const clearCell = useCallback(
    async (id: string) => {
      if (projectId === null) return;
      try {
        await clearOutput(client, projectId, document, id);
        if (!mounted.current) return;
        setOutputs((current) => {
          const next = { ...current };
          delete next[id];
          return next;
        });
      } catch (error) {
        if (mounted.current) setNote(describeError(error));
      }
    },
    [client, projectId, document],
  );

  const clearAll = useCallback(async () => {
    if (projectId === null) return;
    try {
      await clearOutput(client, projectId, document);
      if (mounted.current) setOutputs({});
    } catch (error) {
      if (mounted.current) setNote(describeError(error));
    }
  }, [client, projectId, document]);

  /** Writes the `.ipynb`, through the project's own save path. */
  const writeFile = useCallback(async () => {
    if (projectId === null) return;
    const saved = await save();
    if (!saved) return;
    try {
      const answer = await saveNotebookFile(client, projectId, document);
      if (!mounted.current) return;
      // The server wrote the file and moved the project's revision; the tree
      // and the editor's manifest must follow it.
      queryClient.setQueryData<ProjectSnapshot>(explorerKeys.project(projectId), (previous) =>
        previous === undefined
          ? previous
          : {
              ...previous,
              revision: answer.revision,
              files: { ...previous.files, [document]: { kind: 'file', data: answer.data } },
            },
      );
      void snapshot.refetch();
      setNote('فایل نوتبوک نوشته شد.');
    } catch (error) {
      if (mounted.current) setNote(describeError(error));
    }
  }, [client, projectId, document, save, queryClient, snapshot]);

  const reload = useCallback(async () => {
    conflictRef.current = false;
    dirtyRef.current = false;
    setSaveState('idle');
    await load();
  }, [load]);

  return useMemo<NotebookApi>(
    () => ({
      loaded,
      loading,
      loadError,
      cells,
      outputs,
      kernel,
      canRun,
      runnerReady,
      saveState,
      note,
      running,
      runningCell,
      executionCount,
      reload,
      edit,
      add,
      remove,
      move,
      retype,
      run,
      runAll,
      interrupt,
      restart,
      shutdown,
      clearCell,
      clearAll,
      writeFile,
      saveNow: async () => {
        await save();
      },
    }),
    [
      loaded,
      loading,
      loadError,
      cells,
      outputs,
      kernel,
      canRun,
      runnerReady,
      saveState,
      note,
      running,
      runningCell,
      executionCount,
      reload,
      edit,
      add,
      remove,
      move,
      retype,
      run,
      runAll,
      interrupt,
      restart,
      shutdown,
      clearCell,
      clearAll,
      writeFile,
      save,
    ],
  );
}
