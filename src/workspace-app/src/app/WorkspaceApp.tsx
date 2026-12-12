import Box from '@mui/material/Box';
import Chip from '@mui/material/Chip';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { FoundationPanel } from './FoundationPanel';
import type { WorkspaceBootstrap } from '../shared/bootstrap';

export interface WorkspaceAppProps {
  readonly bootstrap: WorkspaceBootstrap;
}

/**
 * The application root for the new workspace.
 *
 * For now it draws the app's chrome — identity, plan, a way back — around the
 * foundation panel. The panel is what the shell will replace; the chrome is the
 * part that survives.
 */
export function WorkspaceApp({ bootstrap }: WorkspaceAppProps) {
  return (
    <Box component="section" aria-labelledby="wsf-title" sx={{ width: '100%', maxWidth: 1080, mx: 'auto' }}>
      <Stack spacing={0.5} sx={{ mb: 2 }}>
        <Stack direction="row" spacing={1} sx={{ alignItems: 'center', flexWrap: 'wrap' }}>
          <Typography id="wsf-title" variant="h5" component="h2" sx={{ fontWeight: 800 }}>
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
        <Box>
          <Typography
            component="a"
            href="/dashboard/workspace"
            variant="body2"
            sx={{ color: 'primary.main', fontWeight: 700, textDecoration: 'underline' }}
          >
            بازگشت به میزکار فعلی
          </Typography>
        </Box>
      </Stack>
      <FoundationPanel bootstrap={bootstrap} />
    </Box>
  );
}
