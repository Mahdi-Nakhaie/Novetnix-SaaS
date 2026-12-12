import Alert from '@mui/material/Alert';
import Box from '@mui/material/Box';
import Chip from '@mui/material/Chip';
import Divider from '@mui/material/Divider';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { useTheme } from '@mui/material/styles';
import { ApiError } from '../../../api/errors';
import { codeTextStyle, ltrProps, numericTextStyle, technicalTextStyle } from '../../../design/direction';
import {
  ActionButton,
  DisabledHint,
  EmptyState,
  ErrorState,
  Glyph,
  LoadingState,
  LockedNotice,
  PanelHeader,
  StatusIndicator,
} from '../../../shared/components';
import { ShowcaseSection, Specimen } from '../Specimen';

const SAMPLE_ERRORS: Array<{ label: string; error: ApiError }> = [
  {
    label: 'مهلت اجرا',
    error: new ApiError({
      message: 'اجرای پروژه از سقف زمان پلن شما بیشتر شد.',
      kind: 'invalid',
      status: 422,
      code: 'invalid_request',
    }),
  },
  {
    label: 'ظرفیت',
    error: new ApiError({
      message: 'ظرفیت اجرای سرور در این لحظه تکمیل است؛ چند لحظه بعد دوباره تلاش کنید.',
      kind: 'capacity',
      status: 429,
      code: 'capacity',
    }),
  },
  {
    label: 'ارتباط',
    error: new ApiError({ message: 'ارتباط با سرور برقرار نشد.', kind: 'transport', status: 0 }),
  },
];

export function StatesSection() {
  const theme = useTheme();

  return (
    <ShowcaseSection
      id="states"
      title="وضعیت‌ها و جهت"
      lead="بارگذاری، خالی، خطا، غیرفعال و محدود — یک زبان برای هر پنج وضعیت. سپس رفتار راست‌به‌چپ و محتوای دوطرفه."
    >
      <Specimen title="بارگذاری" note="اسکلت با شکل معلوم؛ برای صفحه‌خوان هم اعلام می‌شود." column>
        <LoadingState rows={2} />
      </Specimen>

      <Specimen title="خالی" note="می‌گوید چه چیزی نیست و چه کاری آن را پر می‌کند." column>
        <EmptyState
          title="هنوز فایلی در این پروژه نیست"
          description="یک فایل پایتون بسازید یا مجموعهٔ ZIP را بارگذاری کنید."
          action={
            <ActionButton size="small" startIcon={<Glyph name="plus" size={16} />}>
              ساخت فایل
            </ActionButton>
          }
        />
      </Specimen>

      <Specimen title="خطا" note="پیام سرور همان‌که هست نمایش داده می‌شود؛ وضعیت و کد آن به خواننده نمی‌رسد." column bare>
        <Stack spacing={2} sx={{ maxWidth: 560 }}>
          {SAMPLE_ERRORS.map((sample) => (
            <ErrorState key={sample.label} error={sample.error} title={`خطا — ${sample.label}`} onRetry={() => undefined} />
          ))}
        </Stack>
      </Specimen>

      <Specimen title="محدودیت پلن" note="قفل، خطا نیست: می‌گوید کدام قابلیت است و کجا می‌شود تغییرش داد." column>
        <LockedNotice
          title="ویرایشگر دوقسمتی"
          description="مقایسهٔ دو فایل کنار هم در پلن پرو فعال است."
        />
      </Specimen>

      <Specimen title="غیرفعال" note="کم‌رنگ اما خوانا؛ دلیل غیرفعالی همیشه نوشته شده است." column>
        <Stack spacing={1.5}>
          <Stack direction="row" spacing={1} sx={{ flexWrap: 'wrap' }}>
            <ActionButton disabled>ذخیره</ActionButton>
            <ActionButton tone="neutral" disabled>
              اجرا
            </ActionButton>
            <ActionButton tone="quiet" disabled>
              بازنشانی
            </ActionButton>
          </Stack>
          <DisabledHint>اجرای کد تا وقتی فایل ورودی انتخاب نشده فعال نمی‌شود.</DisabledHint>
        </Stack>
      </Specimen>

      <Specimen title="نشانگر وضعیت" note="رنگ هرگز تنها نشانه نیست؛ متن همیشه نوشته شده است.">
        <StatusIndicator tone="idle" label="اجرا نشده" />
        <StatusIndicator tone="busy" label="در حال اجرا" live />
        <StatusIndicator tone="ok" label="موفق" />
        <StatusIndicator tone="warn" label="با هشدار" />
        <StatusIndicator tone="error" label="ناموفق" />
      </Specimen>

      <Divider sx={{ marginBlock: 3 }} />

      <Specimen
        title="راست‌به‌چپ"
        note="ویژگی‌های منطقی: border-inline-start در چیدمان RTL به سمت راست می‌افتد."
        column
      >
        <Box
          sx={{
            padding: 1.5,
            borderInlineStart: '3px solid',
            borderInlineStartColor: 'primary.main',
            backgroundColor: 'action.hover',
            borderRadius: 1,
          }}
        >
          <Typography variant="body2">
            این کارت یک حاشیهٔ <Box component="code" sx={codeTextStyle}>border-inline-start</Box> دارد؛ در این صفحه سمت راست دیده می‌شود.
          </Typography>
        </Box>
        <Stack direction="row" spacing={2} sx={{ alignItems: 'center', flexWrap: 'wrap' }}>
          <PanelHeader title="عنوان پنل" description="توضیح کوتاه" divider={false} />
          <Chip label="چیپ" size="small" />
          <ActionButton size="small" startIcon={<Glyph name="chevron" size={14} />}>
            دکمه با آیکون آغاز
          </ActionButton>
        </Stack>
      </Specimen>

      <Specimen title="محتوای دوطرفه" note="مسیر و کد چپ‌به‌راست و ایزوله می‌مانند؛ جملهٔ فارسی را نمی‌شکنند." column>
        <Typography variant="body1">
          فایل{' '}
          <Box component="span" sx={{ ...technicalTextStyle, paddingInline: 0.5, backgroundColor: 'surface.2', borderRadius: 0.5 }}>
            outputs/charts/figure-1.png
          </Box>{' '}
          در پوشهٔ خروجی ساخته شد، نه در ریشهٔ پروژه.
        </Typography>
        <Typography variant="body1" component="div">
          <Box component="pre" sx={{ ...codeTextStyle, margin: 0, padding: 1.5, backgroundColor: 'surface.2', borderRadius: 1 }}>
            {'for name in files:\n    print(f"{name}: {len(name)}")'}
          </Box>
        </Typography>
        <Typography variant="body1">
          شمارهٔ نسخه{' '}
          <Box component="span" sx={technicalTextStyle}>
            v2.10.3
          </Box>{' '}
          از{' '}
          <Box component="span" sx={codeTextStyle}>
            2026-12-12T16:11:08Z
          </Box>{' '}
          ثبت شد.
        </Typography>
        <Typography variant="body1">
          نشانی ایمیل:{' '}
          <Box component="span" {...ltrProps} sx={technicalTextStyle}>
            support@noventix.ir
          </Box>
        </Typography>
        <Typography variant="body1">
          مبلغ{' '}
          <Box component="span" sx={numericTextStyle}>
            ۸٬۹۹۰٬۰۰۰
          </Box>{' '}
          تومان؛ ۴ اجرا در ۵ ساعت.
        </Typography>
      </Specimen>

      <Specimen title="واکنش‌گرا" note="شبکه با عرضِ خودش ستون می‌سازد؛ روی موبایل تک‌ستون و روی دسکتاپ سه‌ستون." column>
        <Box sx={{ display: 'grid', gap: 1.5, gridTemplateColumns: { xs: '1fr', md: 'repeat(3, 1fr)', xl: 'repeat(4, 1fr)' } }}>
          {['xs', 'md', 'xl'].map((key) => (
            <Box
              key={key}
              sx={{
                padding: 1.5,
                border: '1px dashed',
                borderColor: 'border.strong',
                borderRadius: 1,
                display: 'flex',
                alignItems: 'center',
                gap: 1,
              }}
            >
              <Glyph name="file" size={16} />
              <Typography variant="caption">ستون {key}</Typography>
            </Box>
          ))}
        </Box>
        <Alert severity="info" variant="outlined">
          نقاط شکست از خود تم می‌آیند: {(['sm', 'md', 'lg', 'xl'] as const).map((key) => `${key} ${theme.breakpoints.values[key]}px`).join(' · ')}
        </Alert>
      </Specimen>
    </ShowcaseSection>
  );
}
