import type { ReactNode } from 'react';
import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';

import CircularProgress from '@mui/material/CircularProgress';
import Divider from '@mui/material/Divider';
import Paper from '@mui/material/Paper';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { version as reactVersion } from 'react';
import { isApiError } from '../api/errors';
import { useRuntimeHealth, useVersionPanel } from '../api/queries';
import { codeTextStyle } from '../design/theme';
import type { WorkspaceBootstrap } from '../shared/bootstrap';

/**
 * The foundation's own page.
 *
 * This is not a workspace surface and does not replace one. It is the controlled
 * mount point the brief asks for: the one place where the new stack is loaded by
 * PHP, styled by MUI, laid out right-to-left, and wired to the real API — so the
 * infrastructure can be proven on the server before a single feature moves.
 * It is retired when the shell lands.
 */

function describeFailure(error: unknown): string {
  if (!isApiError(error)) return 'خطای پیش‌بینی‌نشده رخ داد.';
  switch (error.kind) {
    case 'auth':
      return 'نشست یا توکن امنیتی معتبر نیست؛ صفحه را دوباره بارگذاری کنید.';
    case 'capability':
      return 'این قابلیت در پلن فعلی حساب فعال نیست.';
    case 'limit':
      return 'سقف پلن برای این عملیات تکمیل شده است.';
    case 'capacity':
      return 'ظرفیت اجرا در این لحظه تکمیل است؛ چند لحظه بعد دوباره تلاش کنید.';
    case 'unavailable':
      return 'سرویس اجرا در دسترس نیست.';
    case 'conflict':
      return 'نسخهٔ روی سرور تغییر کرده است؛ بازخوانی لازم است.';
    case 'invalid':
      return 'سرور این درخواست را نپذیرفت.';
    case 'not_found':
      return 'مورد درخواستی پیدا نشد.';
    case 'unreadable':
      return 'پاسخ سرور قابل خواندن نبود.';
    case 'transport':
      return error.timedOut ? 'پاسخ در زمان مجاز نرسید.' : 'ارتباط با سرور برقرار نشد.';
    case 'server':
      return 'سرور نتوانست درخواست را پردازش کند.';
  }
}

function Fact({ label, value, code = false }: { label: string; value: string; code?: boolean }) {
  return (
    <Stack
      direction="row"
      spacing={2}
      sx={{ alignItems: 'baseline', justifyContent: 'space-between', py: 0.5 }}
    >
      <Typography variant="body2" color="text.secondary">
        {label}
      </Typography>
      <Typography variant="body2" component="span" sx={code ? codeTextStyle : undefined}>
        {value}
      </Typography>
    </Stack>
  );
}

interface ProbeProps {
  readonly title: string;
  readonly hint: string;
  readonly loading: boolean;
  readonly error: unknown;
  readonly onRetry: () => void;
  readonly children?: ReactNode;
}

/** One API round trip, with the three states a reader has to be able to tell apart. */
function Probe({ title, hint, loading, error, onRetry, children }: ProbeProps) {
  return (
    <Paper variant="outlined" sx={{ p: 2 }}>
      <Stack spacing={1}>
        <Stack direction="row" spacing={1} sx={{ alignItems: 'center', justifyContent: 'space-between' }}>
          <Typography variant="subtitle1" component="h3" sx={{ fontWeight: 700 }}>
            {title}
          </Typography>
          <Button size="small" onClick={onRetry} disabled={loading}>
            تلاش دوباره
          </Button>
        </Stack>
        <Typography variant="body2" color="text.secondary">
          {hint}
        </Typography>
        {loading ? (
          <Stack direction="row" spacing={1} sx={{ alignItems: 'center' }}>
            <CircularProgress size={16} />
            <Typography variant="body2">در حال خواندن…</Typography>
          </Stack>
        ) : error ? (
          <Alert severity="error" variant="outlined">
            {describeFailure(error)}
          </Alert>
        ) : (
          children
        )}
      </Stack>
    </Paper>
  );
}

export function FoundationPanel({ bootstrap }: { bootstrap: WorkspaceBootstrap }) {
  const runtime = useRuntimeHealth();
  const versions = useVersionPanel(bootstrap.projectId);

  const runtimeFacts = runtime.data
    ? Object.entries(runtime.data)
        .filter(([, value]) => typeof value === 'string' || typeof value === 'number')
        .slice(0, 6)
    : [];
  const versionCount = versions.data?.versions?.length ?? 0;

  return (
    <Stack spacing={2}>
      <Paper variant="outlined" sx={{ p: 2 }}>
        <Stack spacing={0.5} divider={<Divider flexItem />}>
          <Fact label="نسخهٔ React" value={reactVersion} code />
          <Fact label="جهت چیدمان" value="راست‌به‌چپ (RTL)" />
          <Fact label="کلید کش Emotion" value="nv-ws" code />
          <Fact label="Nonce استایل" value={bootstrap.nonce === '' ? 'دریافت نشد' : 'دریافت شد'} />
          <Fact label="پلن" value={bootstrap.plan} code />
          <Fact label="سطح ویرایشگر" value={bootstrap.editor.tier} code />
          <Fact
            label="قابلیت‌های ویرایشگر"
            value={`${bootstrap.editor.features.length} مورد`}
          />
          <Fact
            label="سقف فایل / پروژه"
            value={`${bootstrap.limits.file} / ${bootstrap.limits.project} بایت`}
            code
          />
        </Stack>
      </Paper>

      <Probe
        title="سلامت سرویس اجرا"
        hint="GET /workspace/runtime — پاسخ خود سرویس اجرا، بدون تغییر."
        loading={runtime.isPending}
        error={runtime.error}
        onRetry={() => void runtime.refetch()}
      >
        {runtimeFacts.length === 0 ? (
          <Alert severity="success" variant="outlined">
            سرویس اجرا پاسخ داد.
          </Alert>
        ) : (
          <Stack spacing={0.25}>
            {runtimeFacts.map(([key, value]) => (
              <Fact key={key} label={key} value={String(value)} code />
            ))}
          </Stack>
        )}
      </Probe>

      {bootstrap.projectId === null ? (
        <Alert severity="info" variant="outlined">
          برای خواندن دادهٔ یک پروژه، همین صفحه را با <code style={codeTextStyle}>?project=&lt;id&gt;</code> باز
          کنید. شناسه با مالکیت حساب بررسی می‌شود.
        </Alert>
      ) : (
        <Probe
          title="خواندن پروژه"
          hint={`GET /workspace/versions?id=${bootstrap.projectId} — خواندنی و محدود به همین حساب.`}
          loading={versions.isPending}
          error={versions.error}
          onRetry={() => void versions.refetch()}
        >
          <Stack spacing={0.5}>
            <Fact label="نسخه‌های قابل مشاهده" value={String(versionCount)} code />
            <Fact
              label="سیاست تاریخچه"
              value={versions.data?.policy?.enabled === true ? 'فعال' : 'غیرفعال در این پلن'}
            />
          </Stack>
        </Probe>
      )}

      <Paper variant="outlined" sx={{ p: 2 }}>
        <Typography variant="subtitle1" component="h3" sx={{ fontWeight: 700, mb: 1 }}>
          مرز راست‌به‌چپ
        </Typography>
        <Box
          sx={{
            borderInlineStartWidth: 3,
            borderInlineStartStyle: 'solid',
            borderInlineStartColor: 'primary.main',
            bgcolor: 'action.hover',
            px: 2,
            py: 1,
            borderRadius: 1,
          }}
        >
          <Typography variant="body2">
            این خط با ویژگی منطقی <code style={codeTextStyle}>border-inline-start</code> کشیده شده است؛ در
            چیدمان راست‌به‌چپ باید در سمت راست دیده شود.
          </Typography>
        </Box>
        <Box sx={{ mt: 1, p: 1, bgcolor: 'grey.100', borderRadius: 1, ...codeTextStyle }}>
          <Typography variant="body2" component="span" sx={codeTextStyle}>
            print(&quot;salam&quot;)
          </Typography>
        </Box>
      </Paper>
    </Stack>
  );
}
