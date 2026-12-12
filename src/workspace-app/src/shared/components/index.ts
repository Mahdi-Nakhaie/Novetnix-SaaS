/**
 * The shared component library.
 *
 * Importing from here rather than from a file path keeps the surface of the
 * design system in one place: a component that exists is listed, and a change to
 * where it lives does not ripple through every screen.
 *
 * Everything that is *only* styling — Card, Chip, Badge, Divider, Avatar,
 * ListItem, Tabs, Breadcrumbs, Menu, Tooltip, Pagination, Alert, Progress,
 * Skeleton, TextField, Select, Autocomplete — is the MUI component with the
 * theme applied. Wrapping those would add a layer that forwards every prop and
 * decides nothing, so they are used directly.
 */
export { ActionButton, type ActionButtonProps, type ActionTone } from './ActionButton';
export { Glyph, type GlyphName, type GlyphProps } from './Glyph';
export { SearchField, TechnicalField, PasswordField, NumberField } from './fields';
export { ConfirmDialog, FormDialog, type ConfirmDialogProps, type FormDialogProps } from './dialogs';
export { ToastProvider, useToast, type ToastTone, type ToastApi } from './feedback';
export {
  StatePanel,
  EmptyState,
  ErrorState,
  LoadingState,
  LockedNotice,
  DisabledHint,
  type StatePanelProps,
  type EmptyStateProps,
  type ErrorStateProps,
  type LoadingStateProps,
  type LockedNoticeProps,
} from './states';
export {
  PanelHeader,
  SectionHeader,
  ActionToolbar,
  StatusIndicator,
  MetaChip,
  type PanelHeaderProps,
  type SectionHeaderProps,
  type ActionToolbarProps,
  type StatusIndicatorProps,
  type StatusTone,
  type MetaChipProps,
} from './workspace';
