import { Suspense, lazy } from 'react';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Tooltip from '@mui/material/Tooltip';
import { Glyph, LoadingState } from '../shared/components';
import { DOCK_TABS } from './panels';
import { OutputPane, ProblemsPane } from '../workspace/RunPanes';
import type { LayoutApi } from './layout/useLayout';
import type { DockTab } from './layout/layout-state';
import '../workspace/run.css';

/**
 * The dock.
 *
 * It is a row of the main column, so opening it shrinks the editor and closing
 * it gives the space back. Nothing here is positioned or floated over the code:
 * that was the legacy defect, and the fix is structural rather than a z-index
 * argument. The body is the dock's own scroller, separate from the content
 * above it, so a long terminal log cannot move the editor.
 *
 * Each tab is a real module now: the terminal talks to the runner's session
 * API, and the other two report the run the editor or notebook started.
 */

/**
 * The terminal is its own chunk. It is only reachable from the dock, which
 * starts closed, so a reader who never opens it never downloads it.
 */
const TerminalPane = lazy(() => import('../terminal/TerminalPane').then((module) => ({ default: module.TerminalPane })));

/**
 * The chart gallery is its own chunk as well: it reads the project manifest and
 * draws pictures, and a reader who never opens it pays for neither.
 */
const ChartsPane = lazy(() => import('../charts/ChartsPane').then((module) => ({ default: module.ChartsPane })));

export function WorkspaceDock({ layout, projectId }: { layout: LayoutApi; projectId: number | null }) {
  const tab = layout.state.dockTab;
  const active = DOCK_TABS.find((candidate) => candidate.id === tab) ?? DOCK_TABS[0];

  return (
    <section id="nvws-dock" className="nvws-dock" aria-label="پنل پایین">
      <Stack direction="row" sx={{ alignItems: 'center', minBlockSize: 40, paddingInline: '6px' }}>
        <Tabs
          value={tab}
          onChange={(_, value: DockTab) => layout.selectDockTab(value)}
          aria-label="پنل‌های پایین"
          variant="scrollable"
          scrollButtons={false}
          sx={{ minHeight: 40, flex: '1 1 auto', minWidth: 0 }}
        >
          {DOCK_TABS.map((entry) => (
            <Tab key={entry.id} value={entry.id} label={entry.label} sx={{ minHeight: 40, fontSize: '0.85rem' }} />
          ))}
        </Tabs>
        <Tooltip title="بستن پنل پایین">
          <IconButton size="small" aria-label="بستن پنل پایین" onClick={layout.toggleDock}>
            <Glyph name="close" size={16} />
          </IconButton>
        </Tooltip>
      </Stack>
      <div className="nvws-dock__body" role="tabpanel" aria-label={active?.label ?? 'پنل پایین'}>
        {tab === 'terminal' ? (
          <Suspense fallback={<LoadingState compact rows={4} label="در حال آماده‌سازی ترمینال…" />}>
            <TerminalPane projectId={projectId} />
          </Suspense>
        ) : tab === 'output' ? (
          <OutputPane />
        ) : tab === 'charts' ? (
          <Suspense fallback={<LoadingState compact rows={4} label="در حال خواندن نمودارها…" />}>
            <ChartsPane projectId={projectId} />
          </Suspense>
        ) : (
          <ProblemsPane />
        )}
      </div>
    </section>
  );
}
