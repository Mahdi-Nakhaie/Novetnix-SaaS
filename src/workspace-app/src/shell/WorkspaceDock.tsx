import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Tooltip from '@mui/material/Tooltip';
import { Glyph } from '../shared/components';
import { ModuleSlot } from './ModuleSlot';
import { DOCK_TABS, dockTab } from './panels';
import type { LayoutApi } from './layout/useLayout';
import type { DockTab } from './layout/layout-state';

/**
 * The dock.
 *
 * It is a row of the main column, so opening it shrinks the editor and closing
 * it gives the space back. Nothing here is positioned or floated over the code:
 * that was the legacy defect, and the fix is structural rather than a z-index
 * argument. The body is the dock's own scroller, separate from the content
 * above it, so a long terminal log cannot move the editor.
 */
export function WorkspaceDock({ layout }: { layout: LayoutApi }) {
  const active = dockTab(layout.state.dockTab);

  return (
    <section id="nvws-dock" className="nvws-dock" aria-label="پنل پایین">
      <Stack direction="row" sx={{ alignItems: 'center', minBlockSize: 40, paddingInline: '6px' }}>
        <Tabs
          value={layout.state.dockTab}
          onChange={(_, value: DockTab) => layout.selectDockTab(value)}
          aria-label="پنل‌های پایین"
          variant="scrollable"
          scrollButtons={false}
          sx={{ minHeight: 40, flex: '1 1 auto', minWidth: 0 }}
        >
          {DOCK_TABS.map((tab) => (
            <Tab key={tab.id} value={tab.id} label={tab.label} sx={{ minHeight: 40, fontSize: '0.85rem' }} />
          ))}
        </Tabs>
        <Tooltip title="بستن پنل پایین">
          <IconButton size="small" aria-label="بستن پنل پایین" onClick={layout.toggleDock}>
            <Glyph name="close" size={16} />
          </IconButton>
        </Tooltip>
      </Stack>
      <div className="nvws-dock__body" role="tabpanel" aria-label={active.label}>
        <ModuleSlot panel={active} compact />
      </div>
    </section>
  );
}
