import type { GlyphName } from '../shared/components';
import type { DockTab, SideView } from './layout/layout-state';

/**
 * What the shell hosts, declared once.
 *
 * The rail, the sidebar and the dock all read this list, so a panel cannot exist
 * in one of them and be missing from another. Each entry says where it lives and
 * whether its module has been moved into React yet — the shell draws the frame
 * for every entry, and a module that has not migrated shows an honest slot
 * instead of a half-working copy of the legacy panel.
 */

export type PanelStatus = 'migrated' | 'pending';

export interface PanelDefinition {
  readonly id: string;
  readonly label: string;
  readonly icon: GlyphName;
  /** The task that moves this module into React, shown in the placeholder. */
  readonly arrivesIn: string;
  readonly status: PanelStatus;
}

export interface SideViewDefinition extends PanelDefinition {
  readonly id: SideView;
  /** Heading the sidebar shows while this view is selected. */
  readonly title: string;
}

export interface DockTabDefinition extends PanelDefinition {
  readonly id: DockTab;
}

/** Sidebar views. Order is the rail's order, top to bottom. */
export const SIDE_VIEWS: readonly SideViewDefinition[] = [
  {
    id: 'explorer',
    label: 'فایل‌ها',
    title: 'فایل‌های پروژه',
    icon: 'folder',
    arrivesIn: 'Task 05',
    status: 'migrated',
  },
  {
    id: 'search',
    label: 'جست‌وجو',
    title: 'جست‌وجو در پروژه',
    icon: 'search',
    arrivesIn: 'Task 06',
    status: 'pending',
  },
  {
    id: 'resources',
    label: 'منابع',
    title: 'مصرف منابع',
    icon: 'inbox',
    arrivesIn: 'Task 08',
    status: 'pending',
  },
];

/** Dock panes. Order is the dock's tab order, at the reading start. */
export const DOCK_TABS: readonly DockTabDefinition[] = [
  { id: 'terminal', label: 'ترمینال', icon: 'terminal', arrivesIn: 'Task 07', status: 'pending' },
  { id: 'output', label: 'خروجی', icon: 'file', arrivesIn: 'Task 06', status: 'pending' },
  { id: 'problems', label: 'مشکلات', icon: 'alert', arrivesIn: 'Task 06', status: 'pending' },
];

/**
 * Panels the legacy workspace has and this shell does not host yet.
 *
 * They are listed in the rail's overflow menu, disabled, with the task that
 * brings them — so a reader moving between the two surfaces can see that nothing
 * was dropped, only queued. The legacy page keeps all of them working today.
 */
export const QUEUED_PANELS: readonly PanelDefinition[] = [
  { id: 'versions', label: 'تاریخچه', icon: 'refresh', arrivesIn: 'Task 08', status: 'pending' },
  { id: 'datasets', label: 'دیتاست', icon: 'inbox', arrivesIn: 'Task 08', status: 'pending' },
  { id: 'charts', label: 'نمودارها', icon: 'eye', arrivesIn: 'Task 08', status: 'pending' },
];

/**
 * The main column.
 *
 * It is a slot rather than an entry in `SIDE_VIEWS`: the editor is not a sidebar
 * panel, and the shell's geometry treats the two regions differently. It names
 * the task that brings it, like every other unmigrated surface.
 */
export const EDITOR_SLOT: PanelDefinition = {
  id: 'editor',
  label: 'ویرایشگر',
  icon: 'file',
  arrivesIn: 'Task 06',
  status: 'pending',
};

export function sideView(id: SideView): SideViewDefinition {
  const found = SIDE_VIEWS.find((view) => view.id === id);
  // The state type and this list are the same union, so a miss is a build-time
  // error rather than a runtime one; the fallback keeps the component total.
  if (found === undefined) throw new Error(`unknown side view: ${id}`);
  return found;
}

export function dockTab(id: DockTab): DockTabDefinition {
  const found = DOCK_TABS.find((tab) => tab.id === id);
  if (found === undefined) throw new Error(`unknown dock tab: ${id}`);
  return found;
}
