import { lazy, Suspense } from 'react';
import Box from '@mui/material/Box';
import Chip from '@mui/material/Chip';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { FoundationPanel } from './FoundationPanel';
import { LoadingState, ToastProvider } from '../shared/components';
import { WorkspaceShell } from '../shell/WorkspaceShell';
import type { WorkspaceBootstrap } from '../shared/bootstrap';

/**
 * The design sheet is a test surface, not a product screen, so it is fetched on
 * demand: a reader who opens the infrastructure page should not download the
 * forty specimens they never asked for.
 */
const ShowcasePage = lazy(() => import('./showcase/ShowcasePage').then((module) => ({ default: module.ShowcasePage })));

export interface WorkspaceAppProps {
  readonly bootstrap: WorkspaceBootstrap;
}

/**
 * The application root.
 *
 * Two surfaces live behind the same mount: the infrastructure check, which
 * proves the stack is served, styled and connected, and the design system sheet,
 * which proves the components. Both are test surfaces for the workspace that
 * comes next; neither is reachable from a product menu, and PHP decides who may
 * open them.
 */
export function WorkspaceApp({ bootstrap }: WorkspaceAppProps) {
  if (bootstrap.view === 'shell') {
    return (
      <ToastProvider>
        <WorkspaceShell bootstrap={bootstrap} />
      </ToastProvider>
    );
  }
  return (
    <ToastProvider>
      {bootstrap.view === 'showcase' ? (
        <Suspense fallback={<LoadingState label="در حال بارگذاری نمونه‌ها…" rows={4} />}>
          <ShowcasePage />
        </Suspense>
      ) : (
        <Box component="section" aria-labelledby="wsf-title" sx={{ width: '100%', maxWidth: 1080, marginInline: 'auto' }}>
          <Stack spacing={0.5} sx={{ marginBlockEnd: 2 }}>
            <Stack direction="row" spacing={1} sx={{ alignItems: 'center', flexWrap: 'wrap' }}>
              <Typography id="wsf-title" variant="h4" component="h2" sx={{ fontWeight: 800 }}>
                زیرساخت میزکار
              </Typography>
              <Chip size="small" label={bootstrap.plan} color="primary" variant="outlined" />
              {bootstrap.projectId !== null && (
                <Chip size="small" label={`پروژه #${bootstrap.projectId}`} variant="outlined" />
              )}
            </Stack>
            <Typography variant="body2" color="text.secondary">
              این صفحه فقط برای بررسی زیرساخت است: بارگذاری React از PHP، استایل MUI با CSP، چیدمان راست‌به‌چپ و
              اتصال به همان API موجود. میزکار فعلی دست‌نخورده است.
            </Typography>
            <Typography variant="body2">
              <Box
                component="a"
                href="/dashboard/workspace-foundation/showcase"
                sx={{ color: 'primary.main', fontWeight: 700, textDecoration: 'underline' }}
              >
                دیدن سیستم طراحی
              </Box>
              {' · '}
              <Box
                component="a"
                href="/dashboard/workspace"
                sx={{ color: 'primary.main', fontWeight: 700, textDecoration: 'underline' }}
              >
                بازگشت به میزکار فعلی
              </Box>
            </Typography>
          </Stack>
          <FoundationPanel bootstrap={bootstrap} />
        </Box>
      )}
    </ToastProvider>
  );
}
