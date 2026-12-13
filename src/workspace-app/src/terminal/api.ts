import type { ApiClient } from '../api/client';

/**
 * Terminal sessions.
 *
 * The backend's terminal is not a PTY: a session groups commands and carries a
 * budget and a working directory, and every command is still a one-shot program
 * the isolated runner executes. Nothing here pretends otherwise — there is no
 * interactive stream to subscribe to, and a command's output arrives when the
 * command finishes, exactly as the endpoint reports it.
 */

export interface TerminalPolicy {
  readonly enabled?: boolean;
  readonly full?: boolean;
  readonly seconds?: number;
  readonly commands?: number;
  readonly sessions?: number;
}

export interface TerminalSession {
  readonly id: string;
  readonly state: 'open' | 'closed' | 'expired' | string;
  readonly commands?: number;
  /** How many commands this session has left, or null when the plan is unlimited. */
  readonly remaining?: number | null;
  readonly cwd?: string;
  readonly created_at?: string;
  readonly last_command_at?: string | null;
  readonly policy?: TerminalPolicy;
  readonly resumed?: boolean;
}

function asRecord(value: unknown): Record<string, unknown> | null {
  return typeof value === 'object' && value !== null && !Array.isArray(value) ? (value as Record<string, unknown>) : null;
}

function readSession(value: unknown): TerminalSession {
  const raw = asRecord(value);
  const id = raw?.['id'];
  if (raw === null || typeof id !== 'string' || id === '') throw new Error('پاسخ سرور برای نشست ترمینال معتبر نبود.');
  const policy = asRecord(raw['policy']);
  return {
    id,
    state: typeof raw['state'] === 'string' ? raw['state'] : 'closed',
    commands: typeof raw['commands'] === 'number' ? raw['commands'] : 0,
    remaining: typeof raw['remaining'] === 'number' ? raw['remaining'] : null,
    cwd: typeof raw['cwd'] === 'string' ? raw['cwd'] : '',
    created_at: typeof raw['created_at'] === 'string' ? raw['created_at'] : undefined,
    last_command_at: typeof raw['last_command_at'] === 'string' ? raw['last_command_at'] : null,
    policy:
      policy === null
        ? undefined
        : {
            enabled: policy['enabled'] === true,
            full: policy['full'] === true,
            seconds: typeof policy['seconds'] === 'number' ? policy['seconds'] : undefined,
            commands: typeof policy['commands'] === 'number' ? policy['commands'] : undefined,
            sessions: typeof policy['sessions'] === 'number' ? policy['sessions'] : undefined,
          },
    resumed: raw['resumed'] === true,
  };
}

/**
 * `POST /workspace/terminal-open` — opens a session, or takes back the one this
 * tab remembers.
 *
 * Resuming by id is what keeps a reload from spending another slot of the
 * plan's session ceiling: while the remembered session is still open, the
 * server returns the same row.
 */
export async function openTerminal(
  client: ApiClient,
  projectId: number,
  revision: number,
  resume: string,
): Promise<TerminalSession> {
  const body: Record<string, string | number> = { id: projectId, revision };
  if (resume !== '') body['session'] = resume;
  return readSession(await client.post<unknown>('/workspace/terminal-open', body));
}

export async function terminalState(client: ApiClient, projectId: number, session: string): Promise<TerminalSession> {
  return readSession(await client.post<unknown>('/workspace/terminal-state', { id: projectId, session }));
}

export async function closeTerminal(client: ApiClient, projectId: number, session: string): Promise<TerminalSession> {
  return readSession(await client.post<unknown>('/workspace/terminal-close', { id: projectId, session }));
}

/** The command history this tab keeps. It is a convenience, not server state. */
export const HISTORY_LIMIT = 100;

export function pushHistory(history: readonly string[], command: string): readonly string[] {
  const trimmed = command.trim();
  if (trimmed === '') return history;
  // Repeating the previous command does not add a second copy of it.
  if (history[history.length - 1] === trimmed) return history;
  const next = [...history, trimmed];
  return next.length > HISTORY_LIMIT ? next.slice(next.length - HISTORY_LIMIT) : next;
}
