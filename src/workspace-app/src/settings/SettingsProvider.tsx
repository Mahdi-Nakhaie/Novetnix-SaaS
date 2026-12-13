import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';
import { useApiClient } from '../api/context';
import { describeError } from '../shared/describe-error';
import { readSettings, saveSettings, type EditorSettings } from './api';

/**
 * The account's editor settings, for every surface that reads them.
 *
 * They start from the page bootstrap — the same values the server would save —
 * and every change is written back to the server before it is adopted. A save
 * the server refuses leaves the previous values in place, so the editor never
 * shows a setting the account does not actually hold.
 */

export interface SettingsApi {
  readonly settings: EditorSettings;
  readonly saving: boolean;
  readonly error: string | null;
  /** Writes the settings and adopts what the server stored. */
  readonly update: (next: EditorSettings) => Promise<boolean>;
  readonly clearError: () => void;
}

const SettingsContext = createContext<SettingsApi | null>(null);

export function useSettings(): SettingsApi {
  const api = useContext(SettingsContext);
  if (api === null) throw new Error('useSettings() must be used inside <WorkspaceShell>.');
  return api;
}

export function SettingsProvider({ initial, children }: { initial: unknown; children: ReactNode }) {
  const client = useApiClient();
  const [settings, setSettings] = useState<EditorSettings>(() => readSettings(initial));
  const [saving, setSaving] = useState(false);
  const [error, setError] = useState<string | null>(null);

  // A different page (another project, a reload) can carry different stored
  // values; the bootstrap is the authority when it changes.
  useEffect(() => {
    setSettings(readSettings(initial));
  }, [initial]);

  const update = useCallback(
    async (next: EditorSettings): Promise<boolean> => {
      setSaving(true);
      setError(null);
      try {
        const stored = await saveSettings(client, next);
        setSettings(stored);
        return true;
      } catch (failure) {
        setError(describeError(failure));
        return false;
      } finally {
        setSaving(false);
      }
    },
    [client],
  );

  const clearError = useCallback(() => setError(null), []);

  const api = useMemo<SettingsApi>(() => ({ settings, saving, error, update, clearError }), [settings, saving, error, update, clearError]);
  return <SettingsContext.Provider value={api}>{children}</SettingsContext.Provider>;
}
