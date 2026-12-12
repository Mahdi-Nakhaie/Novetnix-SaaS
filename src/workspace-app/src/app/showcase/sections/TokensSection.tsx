import { useMemo, type CSSProperties } from 'react';
import Box from '@mui/material/Box';
import Stack from '@mui/material/Stack';
import Table from '@mui/material/Table';
import TableBody from '@mui/material/TableBody';
import TableCell from '@mui/material/TableCell';
import TableHead from '@mui/material/TableHead';
import TableRow from '@mui/material/TableRow';
import Typography from '@mui/material/Typography';
import { contrastLevel, contrastRatio } from '../../../design/contrast';
import { readDesignTokens, type TypeStep } from '../../../design/tokens';
import { useThemeMode } from '../../../providers/AppProviders';
import { Example, ShowcaseSection, Specimen } from '../Specimen';

/** One colour, printed with its own name and value so it can be copied out. */
function Swatch({ name, value, on }: { name: string; value: string; on: 'light' | 'dark' }) {
  const text = on === 'dark' ? '#F5F2FA' : '#211B2A';
  return (
    <Box sx={{ width: 132 }}>
      <Box
        sx={{
          height: 56,
          borderRadius: 1,
          border: '1px solid',
          borderColor: 'divider',
          backgroundColor: value,
          display: 'grid',
          placeItems: 'end start',
          padding: 0.75,
        }}
      >
        <Typography component="span" sx={{ fontSize: '0.7rem', color: text, opacity: 0.8, direction: 'ltr' }}>
          {value}
        </Typography>
      </Box>
      <Typography variant="caption" component="div" sx={{ marginBlockStart: 0.5, fontWeight: 600 }}>
        {name}
      </Typography>
    </Box>
  );
}

function Ramp({ name, step }: { name: string; step: TypeStep }) {
  return (
    <Box sx={{ display: 'flex', alignItems: 'baseline', gap: 2, paddingBlock: 0.75, borderBlockEnd: '1px dashed', borderColor: 'divider' }}>
      <Typography component="span" sx={{ width: 92, flex: 'none', fontSize: '0.75rem', color: 'text.secondary', direction: 'ltr' }}>
        {name}
      </Typography>
      <Typography
        component="span"
        sx={{
          flex: '1 1 auto',
          minWidth: 0,
          fontSize: step.size,
          fontWeight: step.weight,
          lineHeight: step.lineHeight,
          letterSpacing: step.letterSpacing,
          overflow: 'hidden',
          textOverflow: 'ellipsis',
          whiteSpace: 'nowrap',
        }}
      >
        نوونتیکس؛ خواندنِ کد، نوشتنِ راه‌حل
      </Typography>
      <Typography component="span" sx={{ flex: 'none', fontSize: '0.7rem', color: 'text.secondary', direction: 'ltr' }}>
        {step.size} / {step.weight}
      </Typography>
    </Box>
  );
}

export function TokensSection() {
  const { mode } = useThemeMode();
  const tokens = useMemo(() => readDesignTokens(mode), [mode]);
  const { color, type, space, radius, elevation, motion } = tokens;

  const pairs: Array<{ label: string; fg: string; bg: string; large?: boolean }> = [
    { label: 'متن اصلی روی پس‌زمینه', fg: color.role.text, bg: color.role.background },
    { label: 'متن اصلی روی سطح', fg: color.role.text, bg: color.role.surface1 },
    { label: 'متن ثانویه روی سطح', fg: color.role.textSecondary, bg: color.role.surface1 },
    { label: 'متن کم‌رنگ روی سطح', fg: color.role.textMuted, bg: color.role.surface1 },
    { label: 'سفید روی بنفش', fg: '#FFFFFF', bg: color.brand.purple },
    { label: 'متن روی بنفش کم‌رنگ', fg: color.brand.purpleStrong, bg: color.brand.purpleSoft },
    { label: 'متن روی خطا', fg: color.status.danger, bg: color.status.dangerSoft },
    { label: 'متن روی موفقیت', fg: color.status.success, bg: color.status.successSoft },
  ];

  const rampNames: Array<[keyof typeof type, string]> = [
    ['display', 'display'],
    ['h1', 'h1'],
    ['h2', 'h2'],
    ['h3', 'h3'],
    ['h4', 'h4'],
    ['h5', 'h5'],
    ['h6', 'h6'],
    ['bodyLarge', 'bodyLarge'],
    ['body', 'body'],
    ['bodySmall', 'bodySmall'],
    ['label', 'label'],
    ['caption', 'caption'],
    ['button', 'button'],
    ['code', 'code'],
  ];

  return (
    <ShowcaseSection
      id="tokens"
      title="توکن‌ها"
      lead="رنگ، تایپوگرافی، فاصله، شعاع، عمق و حرکت — همان مقادیری که هر کامپوننت از آن‌ها ساخته می‌شود. هیچ کامپوننتی مقدار رنگی از خود ندارد."
    >
      <Specimen title="رنگ برند" note="پنج رنگ ثابت پروژه. بقیهٔ نقش‌ها از این‌ها مشتق می‌شوند.">
        <Swatch name="Primary · Purple" value={color.brand.purple} on={mode} />
        <Swatch name="Secondary · Slate" value={color.brand.slate} on={mode} />
        <Swatch name="Accent · Gold" value={color.brand.gold} on={mode} />
        <Swatch name="Page · Ivory" value={color.role.background} on={mode} />
        <Swatch name="Text · Dark" value={color.role.text} on={mode} />
      </Specimen>

      <Specimen title="رنگ‌های نقشی" note="سطح، خط و متن. کامپوننت‌ها فقط این نقش‌ها را می‌شناسند، نه hex را.">
        <Swatch name="Surface 1" value={color.role.surface1} on={mode} />
        <Swatch name="Surface 2" value={color.role.surface2} on={mode} />
        <Swatch name="Surface 3" value={color.role.surface3} on={mode} />
        <Swatch name="Border" value={color.role.border} on={mode} />
        <Swatch name="Border strong" value={color.role.borderStrong} on={mode} />
        <Swatch name="Text" value={color.role.text} on={mode} />
        <Swatch name="Text secondary" value={color.role.textSecondary} on={mode} />
        <Swatch name="Text muted" value={color.role.textMuted} on={mode} />
      </Specimen>

      <Specimen title="رنگ‌های وضعیت" note="موفقیت، هشدار، خطا و اطلاع؛ هر کدام با سطح نرم و خط خودش.">
        <Swatch name="Success" value={color.status.success} on={mode} />
        <Swatch name="Warning" value={color.status.warning} on={mode} />
        <Swatch name="Danger" value={color.status.danger} on={mode} />
        <Swatch name="Info" value={color.status.info} on={mode} />
        <Swatch name="Success soft" value={color.status.successSoft} on={mode} />
        <Swatch name="Danger soft" value={color.status.dangerSoft} on={mode} />
      </Specimen>

      <Specimen title="کنتراست" note="نسبت‌ها حساب می‌شوند، نه حدس زده. متن بدنه باید دست‌کم AA باشد." column bare>
        <Table size="small">
          <TableHead>
            <TableRow>
              <TableCell>جفت رنگ</TableCell>
              <TableCell align="left">نمونه</TableCell>
              <TableCell align="left">نسبت</TableCell>
              <TableCell align="left">سطح</TableCell>
            </TableRow>
          </TableHead>
          <TableBody>
            {pairs.map((pair) => {
              const ratio = contrastRatio(pair.fg, pair.bg);
              const level = contrastLevel(ratio);
              const pass = level === 'AA' || level === 'AAA';
              return (
                <TableRow key={pair.label}>
                  <TableCell>{pair.label}</TableCell>
                  <TableCell>
                    <Box
                      sx={{
                        display: 'inline-block',
                        paddingInline: 1,
                        borderRadius: 0.5,
                        backgroundColor: pair.bg,
                        color: pair.fg,
                        fontSize: '0.85rem',
                        border: '1px solid',
                        borderColor: 'divider',
                      }}
                    >
                      نمونهٔ متن
                    </Box>
                  </TableCell>
                  <TableCell sx={{ direction: 'ltr', fontVariantNumeric: 'tabular-nums' }}>
                    {ratio === null ? '—' : ratio.toFixed(2)}
                  </TableCell>
                  <TableCell sx={{ color: pass ? 'success.main' : 'error.main', fontWeight: 700 }}>
                    {level === 'AA-Large' ? 'AA (بزرگ)' : level}
                  </TableCell>
                </TableRow>
              );
            })}
          </TableBody>
        </Table>
      </Specimen>

      <Specimen title="تایپوگرافی" note="مقیاس خواندن برای فارسی: بدنه ۱۶px، کوچک‌ترین متن ۱۳px. فونت‌ها همان فایل‌های پروژه‌اند." column bare>
        <Box>
          {rampNames.map(([key, name]) => (
            <Ramp key={key} name={name} step={type[key]} />
          ))}
        </Box>
      </Specimen>

      <Specimen title="فونت خانواده‌ها" note="فارسی Vazirmatn، لاتین Inter، کد JetBrains Mono — بدون دانلود دوباره." column>
        <Example label="Persian">
          <Typography sx={{ fontFamily: tokens.font.persian }}>میزکار پایتون نوونتیکس؛ اجرای واقعی کد در محیط ایزوله.</Typography>
        </Example>
        <Example label="Latin">
          <Typography sx={{ fontFamily: tokens.font.latin }}>Noventix Workspace — 2026</Typography>
        </Example>
        <Example label="Code">
          <Typography variant="code" component="code">print(&quot;salam&quot;)  # 42</Typography>
        </Example>
      </Specimen>

      <Specimen title="فاصله" note="مقیاس ۴ پیکسلی؛ MUI با همان گام تنظیم شده، پس p:4 یعنی ۱۶px." column>
        {Object.entries(space)
          .filter(([, value]) => value > 0)
          .map(([name, value]) => (
            <Box key={name} sx={{ display: 'flex', alignItems: 'center', gap: 2 }}>
              <Typography component="span" sx={{ width: 48, fontSize: '0.75rem', color: 'text.secondary', direction: 'ltr' }}>
                {name}
              </Typography>
              <Box sx={{ width: value, height: 16, backgroundColor: 'primary.main', borderRadius: 0.5 }} />
              <Typography component="span" sx={{ fontSize: '0.7rem', color: 'text.secondary', direction: 'ltr' }}>
                {value}px
              </Typography>
            </Box>
          ))}
      </Specimen>

      <Specimen title="شعاع گوشه" note="چهار پله؛ هیچ کامپوننتی pill نمی‌شود مگر چیپ وضعیت.">
        {(['xs', 'sm', 'md', 'lg', 'xl'] as const).map((key) => (
          <Example key={key} label={`${key} · ${radius[key]}px`}>
            <Box sx={{ width: 84, height: 56, borderRadius: `${radius[key]}px`, backgroundColor: 'surface.2', border: '1px solid', borderColor: 'border.main' }} />
          </Example>
        ))}
      </Specimen>

      <Specimen title="عمق" note="سه سطح سایه؛ همهٔ سایه‌ها از همین سه مقدار می‌آیند.">
        {(['sm', 'md', 'lg'] as const).map((key) => (
          <Box
            key={key}
            sx={{
              width: 132,
              height: 72,
              display: 'grid',
              placeItems: 'center',
              borderRadius: 1.5,
              backgroundColor: 'background.paper',
              boxShadow: elevation[key],
              border: '1px solid',
              borderColor: 'divider',
            }}
          >
            <Typography variant="caption">shadow-{key}</Typography>
          </Box>
        ))}
      </Specimen>

      <Specimen title="حرکت" note="چهار مدت کوتاه و یک منحنی؛ انیمیشن بلند در میزکار وجود ندارد." column>
        <Stack direction="row" spacing={1.5} sx={{ flexWrap: 'wrap' }}>
          {(['instant', 'fast', 'normal', 'medium'] as const).map((key) => (
            <MotionChip key={key} label={key} duration={motion[key]} ease={motion.ease} />
          ))}
        </Stack>
        <Example label="نمونه">
          <Box sx={{ height: 3, width: 220, backgroundColor: 'surface.3', borderRadius: 4, overflow: 'hidden' }}>
            <MotionBar />
          </Box>
        </Example>
      </Specimen>
    </ShowcaseSection>
  );
}

function MotionChip({ label, duration, ease }: { label: string; duration: string; ease: string }) {
  return (
    <Box sx={{ padding: '6px 10px', borderRadius: 1, border: '1px dashed', borderColor: 'border.strong', fontSize: '0.75rem' }}>
      <Box component="span" sx={{ fontWeight: 700 }}>{label}</Box>{' '}
      <Box component="span" sx={{ direction: 'ltr', display: 'inline-block' }}>{duration}</Box>
      <Typography component="code" variant="caption" sx={{ display: 'block', direction: 'ltr', fontSize: '0.65rem', color: 'text.secondary' }}>
        {ease}
      </Typography>
    </Box>
  );
}

/** A bar that runs once per hover of the specimen, using the theme's own duration. */
function MotionBar() {
  const style: CSSProperties = {
    height: '100%',
    width: '100%',
    backgroundColor: 'var(--mui-palette-primary-main)',
    transformOrigin: 'right center',
    animation: 'nv-motion-demo 2.4s cubic-bezier(.2,0,0,1) infinite',
    '@keyframes nv-motion-demo': {
      '0%': { transform: 'scaleX(0)' },
      '45%': { transform: 'scaleX(1)' },
      '55%': { transform: 'scaleX(1)' },
      '100%': { transform: 'scaleX(0)' },
    },
  } as CSSProperties;
  return <Box sx={style} />;
}
