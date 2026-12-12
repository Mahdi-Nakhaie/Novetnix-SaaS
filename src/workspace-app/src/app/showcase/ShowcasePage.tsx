import { useEffect, useRef, useState } from 'react';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Divider from '@mui/material/Divider';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { useTheme } from '@mui/material/styles';
import { Glyph } from '../../shared/components';
import { useThemeMode } from '../../providers/AppProviders';
import { ActionsSection } from './sections/ActionsSection';
import { FeedbackSection } from './sections/FeedbackSection';
import { NavigationSection } from './sections/NavigationSection';
import { StatesSection } from './sections/StatesSection';
import { TokensSection } from './sections/TokensSection';

const SECTIONS = [
  { id: 'tokens', label: 'توکن‌ها' },
  { id: 'actions', label: 'کنترل‌ها' },
  { id: 'navigation', label: 'پیمایش و لایه‌ها' },
  { id: 'feedback', label: 'بازخورد و داده' },
  { id: 'states', label: 'وضعیت‌ها و جهت' },
] as const;

/**
 * The design system sheet.
 *
 * It is a specimen page, not a product screen: it exists so a component can be
 * seen in its states, at both colour modes, in both text directions, before a
 * feature is built on it. It is reached only from the workspace's own test
 * route, which PHP guards, and it is not linked from any menu.
 */
export function ShowcasePage() {
  const theme = useTheme();
  const { mode, setMode } = useThemeMode();
  const [active, setActive] = useState<string>(SECTIONS[0].id);
  const rootRef = useRef<HTMLDivElement>(null);

  // The nav reports the section the reader is actually in, rather than the one
  // they last clicked — the two differ as soon as anyone scrolls.
  useEffect(() => {
    const nodes = SECTIONS.map((section) => document.getElementById(section.id)).filter(
      (node): node is HTMLElement => node !== null,
    );
    if (nodes.length === 0 || typeof IntersectionObserver === 'undefined') return;
    const observer = new IntersectionObserver(
      (entries) => {
        const visible = entries
          .filter((entry) => entry.isIntersecting)
          .sort((a, b) => a.boundingClientRect.top - b.boundingClientRect.top)[0];
        if (visible) setActive(visible.target.id);
      },
      { rootMargin: '-15% 0px -70% 0px', threshold: 0 },
    );
    nodes.forEach((node) => observer.observe(node));
    return () => observer.disconnect();
  }, []);

  return (
    <Box ref={rootRef} component="div" sx={{ width: '100%', maxWidth: 1320, marginInline: 'auto' }}>
      <Box
        component="header"
        sx={{
          display: 'flex',
          alignItems: 'flex-start',
          gap: 2,
          flexWrap: 'wrap',
          paddingBlockEnd: 2,
          marginBlockEnd: 2.5,
          borderBlockEnd: '1px solid',
          borderColor: 'divider',
        }}
      >
        <Stack spacing={0.5} sx={{ flex: '1 1 320px', minWidth: 0 }}>
          <Typography variant="overline" component="span" sx={{ color: 'text.secondary' }}>
            NOVENTIX · DESIGN SYSTEM
          </Typography>
          <Typography variant="h2" component="h1" sx={{ fontWeight: 700, margin: 0 }}>
            سیستم طراحی میزکار
          </Typography>
          <Typography variant="body2" color="text.secondary" sx={{ maxWidth: '70ch' }}>
            برگهٔ نمونه برای بازبینی اجزا و حالت‌ها. هر چیزی که اینجا دیده می‌شود از همان تم و توکن‌هایی
            ساخته شده که میزکار در تسک‌های بعد استفاده می‌کند.
          </Typography>
        </Stack>
        <Stack direction="row" spacing={1} sx={{ alignItems: 'center', flexWrap: 'wrap' }}>
          <Button
            variant="outlined"
            color="inherit"
            onClick={() => setMode(mode === 'light' ? 'dark' : 'light')}
            startIcon={<Glyph name={mode === 'light' ? 'eye' : 'eyeOff'} size={16} />}
            aria-pressed={mode === 'dark'}
          >
            {mode === 'light' ? 'نمایش حالت تیره' : 'نمایش حالت روشن'}
          </Button>
          <Button variant="text" color="inherit" href="/dashboard/workspace-foundation">
            بازگشت به صفحهٔ زیرساخت
          </Button>
        </Stack>
      </Box>

      <Box
        sx={{
          display: 'grid',
          gap: 3,
          alignItems: 'start',
          gridTemplateColumns: { xs: '1fr', lg: 'minmax(0, 1fr) 208px' },
        }}
      >
        <Box component="main" id="showcase-main" sx={{ minWidth: 0 }}>
          <TokensSection />
          <ActionsSection />
          <NavigationSection />
          <FeedbackSection />
          <StatesSection />
        </Box>

        <Box
          component="nav"
          aria-label="فهرست بخش‌های سیستم طراحی"
          sx={{
            order: { xs: -1, lg: 0 },
            position: { xs: 'sticky', lg: 'sticky' },
            top: { xs: 0, lg: 16 },
            zIndex: 2,
            paddingBlockEnd: { xs: 1, lg: 0 },
            backgroundColor: { xs: 'background.default', lg: 'transparent' },
            borderBlockEnd: { xs: '1px solid', lg: 'none' },
            borderColor: 'divider',
          }}
        >
          <Typography
            variant="caption"
            component="p"
            sx={{ margin: '0 0 8px', fontWeight: 700, color: 'text.secondary', display: { xs: 'none', lg: 'block' } }}
          >
            بخش‌ها
          </Typography>
          <Divider sx={{ display: { xs: 'none', lg: 'block' }, marginBlockEnd: 1 }} />
          <Stack
            component="ol"
            sx={{
              listStyle: 'none',
              margin: 0,
              padding: 0,
              display: 'flex',
              flexDirection: { xs: 'row', lg: 'column' },
              gap: 0.5,
              overflowX: { xs: 'auto', lg: 'visible' },
              scrollbarWidth: 'none',
              '&::-webkit-scrollbar': { display: 'none' },
            }}
          >
            {SECTIONS.map((section) => {
              const isActive = section.id === active;
              return (
                <Box component="li" key={section.id} sx={{ flex: 'none' }}>
                  <Box
                    component="a"
                    href={`#${section.id}`}
                    aria-current={isActive ? 'location' : undefined}
                    sx={{
                      display: 'block',
                      padding: '6px 10px',
                      borderRadius: 1,
                      fontSize: '0.875rem',
                      fontWeight: isActive ? 700 : 500,
                      color: isActive ? 'primary.main' : 'text.secondary',
                      backgroundColor: isActive ? 'action.selected' : 'transparent',
                      whiteSpace: 'nowrap',
                      '&:hover': { backgroundColor: 'action.hover', color: 'text.primary' },
                      '&:focus-visible': {
                        outline: `2px solid ${theme.palette.primary.main}`,
                        outlineOffset: 2,
                      },
                    }}
                  >
                    {section.label}
                  </Box>
                </Box>
              );
            })}
          </Stack>
        </Box>
      </Box>

      <Box component="footer" sx={{ marginBlockStart: 4, paddingBlockStart: 2, borderBlockStart: '1px solid', borderColor: 'divider' }}>
        <Typography variant="caption" color="text.secondary">
          این صفحه فقط برای بازبینی است و در هیچ منویی پیوند ندارد. دسترسی از همان مسیر آزمون میزکار و با
          همان سازوکار احراز هویت انجام می‌شود.
        </Typography>
      </Box>
    </Box>
  );
}
