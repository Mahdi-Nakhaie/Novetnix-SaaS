import Alert from '@mui/material/Alert';
import AlertTitle from '@mui/material/AlertTitle';
import Avatar from '@mui/material/Avatar';
import Badge from '@mui/material/Badge';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import Card from '@mui/material/Card';
import CardActions from '@mui/material/CardActions';
import CardContent from '@mui/material/CardContent';
import Chip from '@mui/material/Chip';
import CircularProgress from '@mui/material/CircularProgress';
import Divider from '@mui/material/Divider';
import LinearProgress from '@mui/material/LinearProgress';
import List from '@mui/material/List';
import ListItem from '@mui/material/ListItem';
import ListItemAvatar from '@mui/material/ListItemAvatar';
import ListItemButton from '@mui/material/ListItemButton';
import ListItemText from '@mui/material/ListItemText';
import Skeleton from '@mui/material/Skeleton';
import Stack from '@mui/material/Stack';
import Typography from '@mui/material/Typography';
import { useMemo } from 'react';
import { ActionButton, EmptyState, Glyph, MetaChip, useToast, type ToastTone } from '../../../shared/components';
import { ShowcaseSection, Specimen } from '../Specimen';

const TOASTS: Array<{ tone: ToastTone; label: string; message: string }> = [
  { tone: 'success', label: 'موفقیت', message: 'فایل main.py ذخیره شد.' },
  { tone: 'info', label: 'اطلاع', message: 'نسخهٔ جدید از سرور خوانده شد.' },
  { tone: 'warning', label: 'هشدار', message: 'خروجی آخرین اجرا هنوز ذخیره نشده است.' },
  { tone: 'error', label: 'خطا', message: 'اجرای پروژه به سقف زمان پلن رسید؛ خروجی ناقص است.' },
];

export function FeedbackSection() {
  const toast = useToast();
  const rows = useMemo(() => ['main.py', 'analysis.ipynb', 'data/sales.csv'], []);

  return (
    <ShowcaseSection
      id="feedback"
      title="بازخورد و داده"
      lead="اعلان، پیشرفت، اسکلت بارگذاری و کارت‌ها. پیام خطا می‌گوید چه شد و قدم بعدی چیست؛ کد وضعیت یا جزئیات داخلی نشان داده نمی‌شود."
    >
      <Specimen title="اعلان" note="چهار شدت، هر کدام با سطح نرم و خط خودش؛ عنوان اختیاری است." column>
        <Alert severity="success">
          <AlertTitle>ذخیره شد</AlertTitle>
          نسخهٔ ۱۲ پروژه ثبت شد.
        </Alert>
        <Alert severity="info">اجرای پروژه با نسخهٔ فعلی فایل‌ها انجام می‌شود.</Alert>
        <Alert severity="warning">سقف فضای پروژه در حال تکمیل است؛ دیتاست‌های بلااستفاده را حذف کنید.</Alert>
        <Alert severity="error">فایل ورودی پیدا نشد؛ ابتدا main.py را ذخیره کنید.</Alert>
      </Specimen>

      <Specimen title="Toast" note="حداکثر چهار مورد، تکرار پیام همان مورد را تازه می‌کند، و خطا بیشتر روی صفحه می‌ماند.">
        {TOASTS.map(({ tone, label, message }) => (
          <Button key={tone} variant="outlined" color="inherit" onClick={() => toast.notify(message, tone)}>
            {label}
          </Button>
        ))}
      </Specimen>

      <Specimen title="پیشرفت" note="نوار تعیین‌شده برای درصد، نامعین برای انتظار، و دایره برای دکمه." column>
        <Stack spacing={2} sx={{ maxWidth: 420 }}>
          <Box>
            <Typography variant="caption" color="text.secondary">
              مصرف سهمیهٔ اجرا — ۶۵٪
            </Typography>
            <LinearProgress variant="determinate" value={65} aria-label="مصرف سهمیهٔ اجرا، ۶۵ درصد" />
          </Box>
          <Box>
            <Typography variant="caption" color="text.secondary">
              در حال خواندن پروژه
            </Typography>
            <LinearProgress aria-label="در حال خواندن پروژه" />
          </Box>
        </Stack>
        <Stack direction="row" spacing={2} sx={{ alignItems: 'center' }}>
          <CircularProgress size={24} aria-label="در حال بارگذاری" />
          <CircularProgress size={24} variant="determinate" value={40} aria-label="۴۰ درصد" />
        </Stack>
      </Specimen>

      <Specimen title="اسکلت" note="وقتی شکل پاسخ معلوم است، اسکلت گرفته می‌شود تا چیدمان نپرد." column>
        <Stack spacing={1}>
          <Skeleton variant="text" width="38%" height={24} />
          <Skeleton variant="rounded" height={44} />
          <Skeleton variant="rounded" height={44} />
          <Stack direction="row" spacing={1}>
            <Skeleton variant="circular" width={36} height={36} />
            <Skeleton variant="text" width="55%" height={36} />
          </Stack>
        </Stack>
      </Specimen>

      <Specimen title="کارت" note="سطح، خط و عنوان؛ بدون سایهٔ اضافه و بدون تزئین." column bare>
        <Stack direction="row" spacing={2} sx={{ flexWrap: 'wrap' }}>
          <Card sx={{ flex: '1 1 300px' }}>
            <CardContent>
              <Stack spacing={0.5}>
                <Typography variant="h6" component="h4">
                  تحلیل فروش فصلی
                </Typography>
                <Typography variant="body2" color="text.secondary">
                  ۹ فایل · آخرین ذخیره ۱۲ دقیقه پیش · پلن پرو
                </Typography>
              </Stack>
            </CardContent>
            <Divider />
            <CardActions sx={{ padding: 2, gap: 1 }}>
              <ActionButton size="small">بازکردن</ActionButton>
              <Button size="small" variant="text" color="inherit">
                تنظیمات
              </Button>
            </CardActions>
          </Card>
          <Card sx={{ flex: '1 1 300px' }}>
            <CardContent>
              <Stack spacing={1}>
                <Typography variant="h6" component="h4">
                  وضعیت خدمت
                </Typography>
                <Stack direction="row" spacing={1} sx={{ flexWrap: 'wrap' }}>
                  <MetaChip label="فعال" tone="success" />
                  <Chip size="small" label="فعال" color="success" variant="outlined" />
                  <Chip size="small" label="پرو" color="primary" variant="outlined" />
                  <Chip size="small" label="۴ پروژه" variant="outlined" />
                  <Chip size="small" label="قفل‌شده" variant="outlined" icon={<Glyph name="lock" size={12} />} />
                </Stack>
              </Stack>
            </CardContent>
          </Card>
        </Stack>
      </Specimen>

      <Specimen title="فهرست" note="ردیف‌های ۴۰px با آیکون، عنوان و توضیح؛ ردیف انتخاب‌شده با تن بنفش کم‌رنگ مشخص می‌شود." column bare>
        <List disablePadding sx={{ maxWidth: 460 }}>
          <ListItem disablePadding>
            <ListItemButton selected>
              <ListItemAvatar sx={{ minWidth: 40 }}>
                <Avatar variant="rounded">
                  <Glyph name="file" size={18} />
                </Avatar>
              </ListItemAvatar>
              <ListItemText primary="main.py" secondary="پایتون · ۲.۴ کیلوبایت" />
              <Badge color="primary" badgeContent="۳" aria-label="سه تغییر ذخیره‌نشده" />
            </ListItemButton>
          </ListItem>
          <ListItem disablePadding>
            <ListItemButton>
              <ListItemAvatar sx={{ minWidth: 40 }}>
                <Avatar variant="rounded">
                  <Glyph name="folder" size={18} />
                </Avatar>
              </ListItemAvatar>
              <ListItemText primary="data" secondary="پوشه · ۲ فایل" />
            </ListItemButton>
          </ListItem>
        </List>
      </Specimen>

      <Specimen title="حالت خالی" note="توضیح کوتاه و یک اقدام بعدی؛ نه صفحه‌ای خالی و بی‌توضیح." column>
        <EmptyState
          title="هنوز نموداری ذخیره نشده است"
          description="با ذخیرهٔ نمودار در outputs/charts/ فایل‌ها همین‌جا فهرست می‌شوند."
          action={
            <ActionButton size="small" tone="neutral" startIcon={<Glyph name="refresh" size={16} />}>
              تازه‌سازی
            </ActionButton>
          }
        />
      </Specimen>

      <Specimen title="فهرست فایل‌ها" note="نمونهٔ واقعی ردیف‌ها با ارقام فارسی و نام فایل چپ‌به‌راست." column>
        {rows.map((row) => (
          <Box key={row} sx={{ display: 'flex', gap: 1, alignItems: 'center', fontSize: '0.875rem' }}>
            <Glyph name="file" size={15} />
            <Box component="span" sx={{ direction: 'ltr', unicodeBidi: 'isolate' }}>
              {row}
            </Box>
          </Box>
        ))}
      </Specimen>
    </ShowcaseSection>
  );
}
