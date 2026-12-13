import { Suspense, lazy } from 'react';
import IconButton from '@mui/material/IconButton';
import Typography from '@mui/material/Typography';
import { Glyph, LoadingState } from '../shared/components';
import { ModuleSlot } from './ModuleSlot';
import { sideView } from './panels';
import type { LayoutApi } from './layout/useLayout';

/**
 * The explorer is loaded as its own chunk.
 *
 * The shell route is the only page that shows it, and the two other surfaces
 * that share this bundle — the infrastructure check and the design sheet — do
 * not need a file tree. Splitting it keeps those pages from paying for it, and
 * the shell pays one parallel request it would have spent on the same bytes
 * anyway.
 */
const ExplorerPanel = lazy(() => import('../explorer').then((module) => ({ default: module.ExplorerPanel })));

/**
 * The guide and the dataset library are their own chunks too. A reader who
 * never opens the guide should not download the catalogue reader, and the
 * dataset library carries the Hub client, which the explorer never needs.
 */
const GuidePane = lazy(() => import('../guide/GuidePane').then((module) => ({ default: module.GuidePane })));
const DatasetPane = lazy(() => import('../datasets/DatasetPane').then((module) => ({ default: module.DatasetPane })));

/**
 * The sidebar.
 *
 * Its head names the panel that is showing and offers the one control that
 * closes it. Its body is the single scroller for whatever the panel renders —
 * a module mounted here must not bring a second vertical scrollbar, which is the
 * nesting the legacy page had between the file tree and the panel around it.
 *
 * The explorer is the exception, and it is the exception in the stylesheet
 * rather than here: it needs a fixed toolbar over a scrolling tree, so it takes
 * the body's scroll for itself (`shell.css`, the `:has()` rule). Either way there
 * is exactly one scroller in this panel, never two.
 */
export function ShellSidebar({ layout, projectId }: { layout: LayoutApi; projectId: number | null }) {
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
        {panel.id === 'explorer' ? (
          <Suspense fallback={<LoadingState compact rows={6} label="در حال آماده‌سازی فهرست فایل‌ها…" />}>
            <ExplorerPanel projectId={projectId} />
          </Suspense>
        ) : panel.id === 'guide' ? (
          <Suspense fallback={<LoadingState compact rows={6} label="در حال آماده‌سازی راهنمای پروژه…" />}>
            <GuidePane projectId={projectId} />
          </Suspense>
        ) : panel.id === 'datasets' ? (
          <Suspense fallback={<LoadingState compact rows={6} label="در حال آماده‌سازی کتابخانهٔ دیتاست…" />}>
            <DatasetPane projectId={projectId} />
          </Suspense>
        ) : (
          <ModuleSlot panel={panel} compact />
        )}
      </div>
    </aside>
  );
}
