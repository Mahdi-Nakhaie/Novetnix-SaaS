import type { ApiClient } from '../api/client';

/**
 * The workspace's editor settings.
 *
 * These are the account's settings, not the device's: the backend keeps them in
 * `workspace_editor_settings`, one row per account, and the same keys travel in
 * the page bootstrap and in the save request. The list below is the server's own
 * allowed set — a key it does not accept would be refused with a 422, so the
 * panel never offers one.
 *
 * Layout (panel widths, which panels are open) is deliberately *not* here. It is
 * a property of this browser, it already lives in `nvws.layout.v1`, and putting
 * it in the account would make a phone inherit a desktop's dock height.
 */

export interface EditorSettings {
  readonly font_size: number;
  readonly tab_size: number;
  readonly minimap: boolean;
  readonly word_wrap: boolean;
  readonly line_highlight: boolean;
  readonly bracket_colors: boolean;
  readonly whitespace: boolean;
  readonly sticky_scroll: boolean;
  readonly breadcrumbs: boolean;
}

export const SETTINGS_DEFAULTS: EditorSettings = {
  font_size: 14,
  tab_size: 4,
  minimap: true,
  word_wrap: false,
  line_highlight: true,
  bracket_colors: true,
  whitespace: false,
  sticky_scroll: true,
  breadcrumbs: true,
};

// The same range the server accepts and the legacy editor clamps to; offering
// a narrower list would silently rewrite a stored 19 to the default.
export const FONT_SIZES: readonly number[] = Array.from({ length: 9 }, (_, index) => 12 + index);
export const TAB_SIZES: readonly number[] = [2, 4, 8];

/** The flags the settings dialog offers, with the sentence each one explains. */
export const FLAGS: readonly { readonly key: BooleanKey; readonly label: string; readonly hint: string }[] = [
  { key: 'word_wrap', label: 'شکستن خطوط بلند', hint: 'خطی که از عرض پنل بیشتر است به خط بعد می‌رود.' },
  { key: 'line_highlight', label: 'برجسته‌سازی خط جاری', hint: 'خطی که مکان‌نما در آن است کمی روشن‌تر دیده می‌شود.' },
  { key: 'bracket_colors', label: 'رنگ‌بندی جفت پرانتزها', hint: 'پرانتزها و آکولادهای تودرتو با رنگ‌های چرخشی رنگ می‌شوند.' },
  { key: 'whitespace', label: 'نمایش فاصله‌ها', hint: 'هر فاصله با یک نقطهٔ کوچک نشان داده می‌شود.' },
];

export type BooleanKey = 'minimap' | 'word_wrap' | 'line_highlight' | 'bracket_colors' | 'whitespace' | 'sticky_scroll' | 'breadcrumbs';

export function readSettings(value: unknown): EditorSettings {
  if (typeof value !== 'object' || value === null) return SETTINGS_DEFAULTS;
  const raw = value as Record<string, unknown>;
  const size = raw['font_size'];
  const tab = raw['tab_size'];
  const flag = (key: BooleanKey): boolean => (typeof raw[key] === 'boolean' ? (raw[key] as boolean) : SETTINGS_DEFAULTS[key]);
  return {
    font_size: typeof size === 'number' && Number.isInteger(size) && size >= 12 && size <= 20 ? size : SETTINGS_DEFAULTS.font_size,
    tab_size: typeof tab === 'number' && TAB_SIZES.includes(tab) ? tab : SETTINGS_DEFAULTS.tab_size,
    minimap: flag('minimap'),
    word_wrap: flag('word_wrap'),
    line_highlight: flag('line_highlight'),
    bracket_colors: flag('bracket_colors'),
    whitespace: flag('whitespace'),
    sticky_scroll: flag('sticky_scroll'),
    breadcrumbs: flag('breadcrumbs'),
  };
}

/**
 * `POST workspace/editor-settings` — saves the account's settings.
 *
 * The endpoint answers with the settings it actually stored, so the panel shows
 * the server's values rather than the ones it hoped to send. It is gated by the
 * `editor.advanced_settings` capability, and a refusal is reported as it is.
 */
export async function saveSettings(client: ApiClient, settings: EditorSettings): Promise<EditorSettings> {
  const answer = await client.post<{ settings?: unknown }>('/workspace/editor-settings', {
    font_size: String(settings.font_size),
    tab_size: String(settings.tab_size),
    minimap: settings.minimap ? '1' : '0',
    word_wrap: settings.word_wrap ? '1' : '0',
    line_highlight: settings.line_highlight ? '1' : '0',
    bracket_colors: settings.bracket_colors ? '1' : '0',
    whitespace: settings.whitespace ? '1' : '0',
    sticky_scroll: settings.sticky_scroll ? '1' : '0',
    breadcrumbs: settings.breadcrumbs ? '1' : '0',
  });
  return readSettings(answer.settings);
}
