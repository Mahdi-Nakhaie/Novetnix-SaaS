/**
 * The workspace's colour mode.
 *
 * Kept in its own module because both the token reader and the theme need it,
 * and a theme that imported tokens while tokens imported the theme would be a
 * cycle.
 */
export type ThemeMode = 'light' | 'dark';
