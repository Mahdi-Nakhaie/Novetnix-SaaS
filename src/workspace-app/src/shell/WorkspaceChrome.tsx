import Box from '@mui/material/Box';
import IconButton from '@mui/material/IconButton';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { Glyph } from '../shared/components';

/**
 * The tab strip and the toolbar.
 *
 * The strip scrolls sideways rather than wrapping: a second row of tabs takes
 * its height out of the code, and the whole point of the layout is that the code
 * keeps its space. The toolbar carries only the controls that work today —
 * panel toggles and a way back to the working workspace — because a button that
 * does nothing is worse than an absent one.
 */
export interface WorkspaceChromeProps {
  readonly sidebarOpen: boolean;
  readonly dockOpen: boolean;
  readonly onToggleSidebar: () => void;
  readonly onToggleDock: () => void;
}

export function WorkspaceTabs() {
  return (
    <div className="nvws-tabs">
      {/* A real Tabs container, not a lone Tab: MUI's tab is a roving-tabindex
          item and only works inside the list that owns the keyboard roving. */}
      <Tabs
        value="shell"
        aria-label="فایل‌های باز"
        variant="scrollable"
        scrollButtons={false}
        sx={{ minHeight: 40, minWidth: 0 }}
      >
        {/* The shell hosts no documents yet; this tab is the page itself, and it
            is honest about that rather than naming a file that is not open. */}
        <Tab value="shell" label="پیش‌نمایش پوسته" sx={{ minHeight: 38, fontSize: '0.85rem' }} />
      </Tabs>
    </div>
  );
}

export function WorkspaceToolbar({ sidebarOpen, dockOpen, onToggleSidebar, onToggleDock }: WorkspaceChromeProps) {
  return (
    <div className="nvws-toolbar" role="toolbar" aria-label="ابزارهای میزکار">
      <Stack direction="row" spacing={0.5} sx={{ alignItems: 'center' }}>
        <Tooltip title={sidebarOpen ? 'بستن نوار کناری (Ctrl+B)' : 'باز کردن نوار کناری (Ctrl+B)'}>
          <IconButton
            size="small"
            aria-label={sidebarOpen ? 'بستن نوار کناری' : 'باز کردن نوار کناری'}
            aria-pressed={sidebarOpen}
            aria-controls="nvws-sidebar"
            onClick={onToggleSidebar}
          >
            <Glyph name="folder" size={18} />
          </IconButton>
        </Tooltip>
        <Tooltip title={dockOpen ? 'بستن پنل پایین (Ctrl+`)' : 'باز کردن پنل پایین (Ctrl+`)'}>
          <IconButton
            size="small"
            aria-label={dockOpen ? 'بستن پنل پایین' : 'باز کردن پنل پایین'}
            aria-pressed={dockOpen}
            aria-controls="nvws-dock"
            onClick={onToggleDock}
          >
            <Glyph name="terminal" size={18} />
          </IconButton>
        </Tooltip>
      </Stack>

      <Box sx={{ flex: '1 1 auto' }} />

      <Stack direction="row" spacing={1} sx={{ alignItems: 'center', minWidth: 0 }}>
        <Typography variant="caption" color="text.secondary" sx={{ whiteSpace: 'nowrap' }}>
          ماژول‌ها به‌تدریج به این پوسته اضافه می‌شوند
        </Typography>
        <Tooltip title="نسخهٔ فعلی میزکار">
          <IconButton size="small" aria-label="نسخهٔ فعلی میزکار" component="a" href="/dashboard/workspace">
            <Glyph name="chevron" size={16} />
          </IconButton>
        </Tooltip>
      </Stack>
    </div>
  );
}
