import { useState } from 'react';
import Box from '@mui/material/Box';
import Divider from '@mui/material/Divider';
import IconButton from '@mui/material/IconButton';
import ListItemIcon from '@mui/material/ListItemIcon';
import ListItemText from '@mui/material/ListItemText';
import Menu from '@mui/material/Menu';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { Glyph, MetaChip } from '../shared/components';
import { codeTextStyle } from '../design/direction';
import { QUEUED_PANELS, SIDE_VIEWS, sideView } from './panels';
import type { LayoutApi } from './layout/useLayout';

/**
 * The activity rail.
 *
 * One narrow strip, icons only, one entry per panel the shell actually hosts.
 * Pressed state follows the panel that is on screen rather than the last click,
 * and every entry carries a tooltip with its name — an icon with no label is a
 * guessing game otherwise. The panels that arrive later sit behind one menu, so
 * the rail stays three items wide instead of becoming a list.
 */
export function ActivityRail({ layout }: { layout: LayoutApi }) {
  const { state, narrow } = layout;
  const [queuedAnchor, setQueuedAnchor] = useState<HTMLElement | null>(null);
  const active = sideView(state.sideView);

  return (
    <nav className="nvws-rail" aria-label="پنل‌های میزکار">
      <Stack
        role="toolbar"
        aria-orientation={narrow ? 'horizontal' : 'vertical'}
        aria-label="پنل‌های کناری"
        sx={{ gap: '2px', flexDirection: { xs: 'row', lg: 'column' }, alignItems: 'stretch' }}
      >
        {SIDE_VIEWS.map((view) => {
          const pressed = state.sidebarOpen && state.sideView === view.id;
          return (
            <Tooltip key={view.id} title={view.label} placement={narrow ? 'top' : 'left'}>
              <IconButton
                aria-label={view.label}
                aria-pressed={pressed}
                aria-controls="nvws-sidebar"
                onClick={() => layout.showSideView(view.id)}
                sx={{
                  borderRadius: 1,
                  color: pressed ? 'primary.main' : 'text.secondary',
                  backgroundColor: pressed ? 'action.selected' : 'transparent',
                }}
              >
                <Glyph name={view.icon} />
              </IconButton>
            </Tooltip>
          );
        })}

        <Divider orientation={narrow ? 'vertical' : 'horizontal'} flexItem sx={{ margin: narrow ? '0 4px' : '4px 0' }} />

        <Tooltip title="پنل‌های بعدی" placement={narrow ? 'top' : 'left'}>
          <IconButton
            aria-label="پنل‌های بعدی"
            aria-haspopup="menu"
            aria-expanded={queuedAnchor !== null}
            onClick={(event) => setQueuedAnchor(event.currentTarget)}
          >
            <Glyph name="plus" />
          </IconButton>
        </Tooltip>
      </Stack>

      <Menu
        anchorEl={queuedAnchor}
        open={queuedAnchor !== null}
        onClose={() => setQueuedAnchor(null)}
        anchorOrigin={{ vertical: 'bottom', horizontal: 'right' }}
      >
        <Box sx={{ paddingInline: 2, paddingBlockEnd: 0.5 }}>
          <Typography variant="caption" color="text.secondary">
            این پنل‌ها هنوز در رابط جدید نیستند
          </Typography>
        </Box>
        {QUEUED_PANELS.map((panel) => (
          <MenuItem key={panel.id} disabled>
            <ListItemIcon>
              <Glyph name={panel.icon} size={16} />
            </ListItemIcon>
            <ListItemText primary={panel.label} secondary={panel.arrivesIn} />
          </MenuItem>
        ))}
      </Menu>

      <Box sx={{ flex: '1 1 auto' }} />

      <Tooltip title="تنظیمات پروژه" placement={narrow ? 'top' : 'left'}>
        <IconButton aria-label="تنظیمات پروژه" component="a" href="/dashboard/workspace">
          <Glyph name="lock" />
        </IconButton>
      </Tooltip>

      {/* The active panel is announced rather than only coloured: the rail is
          icon-only, so this is the one place its name is written out. */}
      <Box component="p" sx={{ margin: 0, padding: '4px 6px', textAlign: 'center' }}>
        <Typography variant="caption" sx={{ ...codeTextStyle, fontSize: '0.68rem', color: 'text.secondary' }}>
          {active.id}
        </Typography>
        <MetaChip label={active.label} tone="neutral" />
      </Box>
    </nav>
  );
}
