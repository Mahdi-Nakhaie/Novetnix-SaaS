import { Suspense, lazy, useEffect, useRef, useState } from 'react';
import Box from '@mui/material/Box';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { Glyph, LoadingState, MetaChip } from '../shared/components';
import { ActivityRail } from './ActivityRail';
import { Resizer } from './Resizer';
import { ShellSidebar } from './ShellSidebar';
import { WorkspaceDock } from './WorkspaceDock';
import { WorkspaceStatusBar } from './WorkspaceStatusBar';
import { WorkspaceTabs } from './WorkspaceChrome';
import { useKeyboardViewport, useLayout } from './layout/useLayout';
import { LAYOUT_LIMITS, type MobileView } from './layout/layout-state';
import { EditorPane } from '../editor/EditorPane';
import { DocumentsProvider, useDocuments } from '../workspace/documents';
import { RunProvider } from '../workspace/run-controller';
import { SettingsProvider } from '../settings/SettingsProvider';
import { SettingsDialog } from '../settings/SettingsDialog';
import type { WorkspaceBootstrap } from '../shared/bootstrap';
import './shell.css';

/**
 * The workspace shell.
 *
 * It owns the frame and nothing else: the header, the rail, the sidebar, the
 * main column with its tabs, toolbar, content, dock and status bar. The modules
 * inside those regions arrive in later tasks and are mounted into the slots this
 * file provides.
 *
 * The layout is the point. `useLayout` is the single owner of every dimension;
 * `shell.css` turns those numbers into one grid whose rows are the real regions
 * of the screen, so the dock cannot overlap the editor and closing a panel hands
 * its space back instead of leaving a gap.
 */
/**
 * The notebook is a dynamic import: the editor is the surface a project opens
 * on, and a reader who never opens an ipynb never downloads the cell model,
 * the markdown renderer or the kernel client.
 */
const NotebookPane = lazy(() => import('../notebook/NotebookPane').then((module) => ({ default: module.NotebookPane })));

/**
 * The main column.
 *
 * Which surface it shows is decided by the document that is active, not by a
 * mode switch: a `.ipynb` is a notebook, anything else is a file in the editor.
 * With nothing open the editor renders its own empty state, which is the same
 * invitation the legacy page gives.
 */
function WorkspaceContent({ projectId }: { projectId: number | null }) {
  const documents = useDocuments();
  const active = documents.state.active;
  if (active !== null && active.toLowerCase().endsWith('.ipynb')) {
    return (
      <Suspense fallback={<LoadingState rows={6} label="در حال آماده‌سازی نوتبوک…" />}>
        <NotebookPane projectId={projectId} path={active} />
      </Suspense>
    );
  }
  return <EditorPane projectId={projectId} />;
}

export function WorkspaceShell({ bootstrap }: { bootstrap: WorkspaceBootstrap }) {
  const layout = useLayout();
  const { state, narrow } = layout;
  const rootRef = useRef<HTMLDivElement | null>(null);
  useKeyboardViewport(rootRef);

  // The settings dialog is mounted once, beside the shell, and opened from the
  // header. Whether it can save is the plan's answer, taken from the same
  // capability list the server enforces — the dialog is still readable on a
  // plan without it, it simply cannot be changed.
  const [settingsOpen, setSettingsOpen] = useState(false);
  const settingsAvailable = bootstrap.editor.features.includes('editor.advanced_settings');

  // Two shortcuts, the same two the legacy page documents. They are bound here
  // rather than in each panel so they keep working whichever panel is focused.
  useEffect(() => {
    const onKey = (event: KeyboardEvent): void => {
      if (!event.ctrlKey && !event.metaKey) return;
      if (event.key === 'b' || event.key === 'B') {
        event.preventDefault();
        layout.toggleSidebar();
      }
      if (event.key === '`') {
        event.preventDefault();
        layout.toggleDock();
      }
    };
    window.addEventListener('keydown', onKey);
    return () => window.removeEventListener('keydown', onKey);
  }, [layout]);

  const mobileView: MobileView = narrow ? state.mobileView : 'editor';

  return (
    <SettingsProvider initial={bootstrap.editor.settings}>
      <DocumentsProvider>
        <RunProvider projectId={bootstrap.projectId}>
    <div
      className="nvws-shell"
      ref={rootRef}
      data-sidebar={state.sidebarOpen ? 'open' : 'closed'}
      data-dock={state.dockOpen ? 'open' : 'closed'}
      data-mobile={mobileView}
    >
      <header className="nvws-header">
        <Stack direction="row" spacing={1} sx={{ alignItems: 'center', minWidth: 0, flex: '1 1 auto' }}>
          <Box
            aria-hidden="true"
            sx={{
              display: 'grid',
              placeItems: 'center',
              inlineSize: 30,
              blockSize: 30,
              borderRadius: 1,
              backgroundColor: 'primary.main',
              color: 'primary.contrastText',
              fontWeight: 800,
              fontSize: '0.9rem',
            }}
          >
            N
          </Box>
          <Stack spacing={0} sx={{ minWidth: 0 }}>
            <Typography
              variant="subtitle2"
              component="span"
              lang="en"
              dir="ltr"
              sx={{ fontFamily: 'var(--nv-font-en)', fontWeight: 800, letterSpacing: '0.04em' }}
            >
              NOVENTIX
            </Typography>
            <Typography
              variant="caption"
              component="span"
              sx={{ color: 'text.secondary', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}
            >
              {bootstrap.projectId === null ? 'میزکار پایتون' : `پروژه #${bootstrap.projectId}`}
            </Typography>
          </Stack>
          <MetaChip label="پیش‌نمایش پوسته" tone="warning" />
        </Stack>

        <Stack direction="row" spacing={0.5} sx={{ alignItems: 'center', flex: '0 0 auto' }}>
          <Tooltip title={state.sidebarOpen ? 'بستن نوار کناری (Ctrl+B)' : 'باز کردن نوار کناری (Ctrl+B)'}>
            <IconButton
              aria-label={state.sidebarOpen ? 'بستن نوار کناری' : 'باز کردن نوار کناری'}
              aria-pressed={state.sidebarOpen}
              aria-controls="nvws-sidebar"
              onClick={layout.toggleSidebar}
            >
              <Glyph name="folder" size={18} />
            </IconButton>
          </Tooltip>
          <Tooltip title={state.dockOpen ? 'بستن پنل پایین (Ctrl+`)' : 'باز کردن پنل پایین (Ctrl+`)'}>
            <IconButton
              aria-label={state.dockOpen ? 'بستن پنل پایین' : 'باز کردن پنل پایین'}
              aria-pressed={state.dockOpen}
              aria-controls="nvws-dock"
              onClick={layout.toggleDock}
            >
              <Glyph name="terminal" size={18} />
            </IconButton>
          </Tooltip>
          <Tooltip title="تنظیمات ویرایشگر">
            <IconButton aria-label="تنظیمات ویرایشگر" aria-haspopup="dialog" onClick={() => setSettingsOpen(true)}>
              <Glyph name="pencil" size={18} />
            </IconButton>
          </Tooltip>
          <Tooltip title="راهنمای میزکار">
            <IconButton
              aria-label="راهنمای میزکار"
              component="a"
              href={`/dashboard/help/workspace-overview${bootstrap.projectId === null ? '' : `?project=${bootstrap.projectId}`}`}
            >
              <Glyph name="info" size={18} />
            </IconButton>
          </Tooltip>
          <Tooltip title="بازگشت به میزکار فعلی">
            <IconButton aria-label="بازگشت به میزکار فعلی" component="a" href="/dashboard/workspace">
              <Glyph name="chevron" size={18} />
            </IconButton>
          </Tooltip>
        </Stack>
      </header>

      <div className="nvws-body">
        <ActivityRail layout={layout} />
        {state.sidebarOpen && <ShellSidebar layout={layout} projectId={bootstrap.projectId} />}
        <Resizer
          orientation="vertical"
          label="تغییر عرض نوار کناری"
          value={state.sidebarWidth}
          min={LAYOUT_LIMITS.sidebarMin}
          max={LAYOUT_LIMITS.sidebarMax}
          onResize={layout.resizeSidebar}
          className="nvws-resizer--side"
        />

        <main className="nvws-main" ref={layout.mainRef} aria-label="ناحیهٔ اصلی میزکار">
          <WorkspaceTabs />
          <div className="nvws-content" id="nvws-content">
            <WorkspaceContent projectId={bootstrap.projectId} />
          </div>
          {state.dockOpen && <WorkspaceDock layout={layout} projectId={bootstrap.projectId} />}
          <WorkspaceStatusBar layout={layout} bootstrap={bootstrap} />
        </main>
      </div>

      {/* A phone gets one surface at a time; this bar is how it moves between
          them. It hides itself while the keyboard is open, so it never sits on
          the keys the reader is typing with. */}
      <nav className="nvws-mobilebar" aria-label="جابه‌جایی بین پنل‌ها">
        <Stack direction="row" sx={{ justifyContent: 'space-around', inlineSize: '100%', gap: 1, padding: '4px 8px' }}>
          <IconButton
            data-mobile-view="sidebar"
            aria-label="پنل کناری"
            aria-pressed={state.mobileView === 'sidebar'}
            onClick={() => layout.setMobileView('sidebar')}
          >
            <Glyph name="folder" size={18} />
          </IconButton>
          <IconButton
            data-mobile-view="editor"
            aria-label="ویرایشگر"
            aria-pressed={state.mobileView === 'editor'}
            onClick={() => layout.setMobileView('editor')}
          >
            <Glyph name="file" size={18} />
          </IconButton>
          <IconButton
            data-mobile-view="dock"
            aria-label="پنل پایین"
            aria-pressed={state.mobileView === 'dock'}
            onClick={() => layout.setMobileView('dock')}
          >
            <Glyph name="terminal" size={18} />
          </IconButton>
        </Stack>
      </nav>
    </div>
        <SettingsDialog open={settingsOpen} onClose={() => setSettingsOpen(false)} available={settingsAvailable} />
      </RunProvider>
    </DocumentsProvider>
    </SettingsProvider>
  );
}
