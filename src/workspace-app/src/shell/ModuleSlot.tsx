import Box from '@mui/material/Box';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { ActionButton, Glyph, MetaChip } from '../shared/components';
import type { PanelDefinition } from './panels';

/**
 * The stand-in for a module that has not moved into React yet.
 *
 * It is deliberately not a mock of the panel: a fake file tree would be worse
 * than no tree, because a reader would try to use it. It says what the panel is,
 * which task brings it, and offers the working version on the legacy page — so
 * the shell is honest about being a frame, and nothing the reader can click
 * pretends to be the real thing.
 */
export interface ModuleSlotProps {
  readonly panel: PanelDefinition;
  /** Where the working version of this panel lives today. */
  readonly legacyHref?: string;
  readonly compact?: boolean;
}

export function ModuleSlot({ panel, legacyHref = '/dashboard/workspace', compact = false }: ModuleSlotProps) {
  return (
    <Stack
      spacing={1}
      sx={{
        alignItems: 'center',
        justifyContent: 'center',
        textAlign: 'center',
        minBlockSize: '100%',
        padding: compact ? 2 : 4,
        color: 'text.secondary',
      }}
    >
      <Box
        aria-hidden="true"
        sx={{
          display: 'grid',
          placeItems: 'center',
          inlineSize: 40,
          blockSize: 40,
          borderRadius: '50%',
          color: 'secondary.main',
          backgroundColor: 'action.hover',
        }}
      >
        <Glyph name={panel.icon} size={20} />
      </Box>
      <Typography variant="subtitle1" component="h3" sx={{ fontWeight: 700, color: 'text.primary' }}>
        {panel.label}
      </Typography>
      <Typography variant="body2" sx={{ maxWidth: '46ch' }}>
        این پنل هنوز به رابط جدید منتقل نشده است. چیدمان و محل استقرار آن آماده است و در {panel.arrivesIn}{' '}
        به همین قاب اضافه می‌شود.
      </Typography>
      <MetaChip label={panel.arrivesIn} tone="primary" />
      <ActionButton size="small" tone="quiet" href={legacyHref}>
        ادامه در میزکار فعلی
      </ActionButton>
    </Stack>
  );
}
