import IconButton from '@mui/material/IconButton';
import Typography from '@mui/material/Typography';
import { Glyph } from '../shared/components';
import { ModuleSlot } from './ModuleSlot';
import { sideView } from './panels';
import type { LayoutApi } from './layout/useLayout';

/**
 * The sidebar.
 *
 * Its head names the panel that is showing and offers the one control that
 * closes it. Its body is the single scroller for whatever the panel renders —
 * a module mounted here must not bring a second vertical scrollbar, which is the
 * nesting the legacy page had between the file tree and the panel around it.
 */
export function ShellSidebar({ layout }: { layout: LayoutApi }) {
  const panel = sideView(layout.state.sideView);

  return (
    <aside id="nvws-sidebar" className="nvws-sidebar" aria-label={panel.title}>
      <div className="nvws-sidebar__head">
        <Typography component="h2" variant="subtitle2" sx={{ margin: 0, fontWeight: 700, flex: '1 1 auto' }}>
          {panel.title}
        </Typography>
        <IconButton size="small" aria-label="بستن نوار کناری" onClick={layout.toggleSidebar}>
          <Glyph name="close" size={16} />
        </IconButton>
      </div>
      <div className="nvws-sidebar__body">
        <ModuleSlot panel={panel} compact />
      </div>
    </aside>
  );
}
