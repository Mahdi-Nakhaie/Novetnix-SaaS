import type { ReactNode } from 'react';
import Box from '@mui/material/Box';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';

/**
 * One specimen on the showcase sheet: a heading, a note on what it proves, and
 * the component itself on a surface of its own.
 *
 * The surface matters. A control shown directly on the page background hides the
 * fact that its own surface, border and shadow are part of the system.
 */
export interface SpecimenProps {
  readonly title: string;
  readonly note?: string;
  readonly children: ReactNode;
  /** Stack the examples vertically instead of letting them flow in a row. */
  readonly column?: boolean;
  /** Drop the inner surface for specimens that draw their own. */
  readonly bare?: boolean;
}

export function Specimen({ title, note, children, column = false, bare = false }: SpecimenProps) {
  return (
    <Stack spacing={1} sx={{ marginBlockEnd: 4 }}>
      <Stack spacing={0.25}>
        <Typography variant="h6" component="h3" sx={{ fontWeight: 700, margin: 0 }}>
          {title}
        </Typography>
        {note !== undefined && (
          <Typography variant="caption" color="text.secondary">
            {note}
          </Typography>
        )}
      </Stack>
      <Box
        sx={
          bare
            ? undefined
            : {
                padding: 2,
                border: '1px solid',
                borderColor: 'divider',
                borderRadius: 1.5,
                backgroundColor: 'background.paper',
              }
        }
      >
        <Stack
          direction={column ? 'column' : 'row'}
          spacing={1.5}
          sx={{ alignItems: column ? 'stretch' : 'center', flexWrap: column ? undefined : 'wrap' }}
        >
          {children}
        </Stack>
      </Box>
    </Stack>
  );
}

/** A labelled group inside a specimen, so examples keep their own caption. */
export function Example({ label, children, grow = false }: { label: string; children: ReactNode; grow?: boolean }) {
  return (
    <Stack spacing={0.5} sx={grow ? { flex: '1 1 240px', minWidth: 0 } : { alignItems: 'flex-start' }}>
      <Typography variant="caption" color="text.secondary" component="span">
        {label}
      </Typography>
      {children}
    </Stack>
  );
}

/** The section frame: a heading and an anchor target the nav points at. */
export function ShowcaseSection({
  id,
  title,
  lead,
  children,
}: {
  id: string;
  title: string;
  lead: string;
  children: ReactNode;
}) {
  return (
    <Box component="section" id={id} aria-labelledby={`${id}-title`} sx={{ scrollMarginTop: 16, marginBlockEnd: 5 }}>
      <Stack spacing={0.5} sx={{ marginBlockEnd: 2.5, paddingBlockEnd: 1.5, borderBlockEnd: '1px solid', borderColor: 'divider' }}>
        <Typography id={`${id}-title`} variant="h3" component="h2" sx={{ fontWeight: 700, margin: 0 }}>
          {title}
        </Typography>
        <Typography variant="body2" color="text.secondary">
          {lead}
        </Typography>
      </Stack>
      {children}
    </Box>
  );
}
