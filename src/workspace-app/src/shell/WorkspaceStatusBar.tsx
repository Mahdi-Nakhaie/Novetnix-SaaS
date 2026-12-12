import Typography from '@mui/material/Typography';
import { MetaChip } from '../shared/components';
import { codeTextStyle } from '../design/direction';
import type { LayoutApi } from './layout/useLayout';
import type { WorkspaceBootstrap } from '../shared/bootstrap';

/**
 * The status bar.
 *
 * Four facts, no repeats: which plan the account is on, which project the shell
 * is attached to, whether the dock is taking height, and the two shortcuts that
 * are not discoverable otherwise. Everything else a legacy status bar printed —
 * cursor position, encoding, indentation — belongs to the editor module and will
 * arrive with it.
 */
export function WorkspaceStatusBar({ layout, bootstrap }: { layout: LayoutApi; bootstrap: WorkspaceBootstrap }) {
  const { state } = layout;
  return (
    <footer className="nvws-status" aria-label="نوار وضعیت">
      <MetaChip label={bootstrap.plan} tone="primary" />
      <Typography variant="caption" sx={{ whiteSpace: 'nowrap' }}>
        {bootstrap.projectId === null ? 'بدون پروژه' : `پروژه #${bootstrap.projectId}`}
      </Typography>
      <Typography variant="caption" sx={{ ...codeTextStyle, whiteSpace: 'nowrap' }}>
        dock {state.dockOpen ? `${state.dockHeight}px` : 'closed'}
      </Typography>
      <Typography variant="caption" sx={{ ...codeTextStyle, whiteSpace: 'nowrap' }}>
        sidebar {state.sidebarOpen ? `${state.sidebarWidth}px` : 'closed'}
      </Typography>
      <Typography variant="caption" color="text.secondary" sx={{ marginInlineStart: 'auto', whiteSpace: 'nowrap' }}>
        Ctrl+B نوار کناری · Ctrl+` پنل پایین
      </Typography>
    </footer>
  );
}
