import { useState } from 'react';
import Autocomplete from '@mui/material/Autocomplete';
import Box from '@mui/material/Box';
import Button from '@mui/material/Button';
import IconButton from '@mui/material/IconButton';
import MenuItem from '@mui/material/MenuItem';
import Stack from '@mui/material/Stack';
import TextField from '@mui/material/TextField';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { ActionButton, Glyph, NumberField, PasswordField, SearchField, TechnicalField, type ActionTone } from '../../../shared/components';
import { Example, ShowcaseSection, Specimen } from '../Specimen';

const TONES: Array<{ tone: ActionTone; label: string }> = [
  { tone: 'primary', label: 'اصلی' },
  { tone: 'secondary', label: 'ثانویه' },
  { tone: 'neutral', label: 'خنثی' },
  { tone: 'quiet', label: 'متنی' },
  { tone: 'danger', label: 'خطر' },
];

const PATHS = ['main.py', 'analysis.ipynb', 'data/sales.csv'];

export function ActionsSection() {
  const [pending, setPending] = useState(true);
  const [search, setSearch] = useState('');
  const [password, setPassword] = useState('correct horse battery staple');
  const [path, setPath] = useState('outputs/charts/figure-1.png');
  const [count, setCount] = useState('3');
  const [plan, setPlan] = useState('pro');
  const [dataset, setDataset] = useState<string | null>('iris');
  const [notes, setNotes] = useState('');

  return (
    <ShowcaseSection
      id="actions"
      title="کنترل‌ها"
      lead="دکمه‌ها و ورودی‌ها؛ هر کدام با حالت‌های عادی، غیرفعال، در حال انجام و خطا."
    >
      <Specimen title="دکمه" note="پنج لحن، یک اندازه، یک حالت focus. دکمهٔ در حال انجام دوبار کلیک نمی‌پذیرد.">
        {TONES.map(({ tone, label }) => (
          <ActionButton key={tone} tone={tone}>
            {label}
          </ActionButton>
        ))}
      </Specimen>

      <Specimen title="اندازه‌ها" note="کوچک ۳۴، متوسط ۴۰، بزرگ ۴۶؛ روی صفحهٔ لمسی حداقل ۴۴.">
        <ActionButton size="small">کوچک</ActionButton>
        <ActionButton size="medium">متوسط</ActionButton>
        <ActionButton size="large">بزرگ</ActionButton>
      </Specimen>

      <Specimen title="حالت‌ها" note="غیرفعالِ خوانا، در حال انجام با نشانگر و متن جایگزین، و دکمهٔ آیکونی.">
        <ActionButton disabled>غیرفعال</ActionButton>
        <ActionButton tone="neutral" disabled>
          خنثی غیرفعال
        </ActionButton>
        <ActionButton pending pendingLabel="در حال ذخیره…">
          ذخیره
        </ActionButton>
        <ActionButton
          pending={pending}
          pendingLabel={pending ? 'در حال اجرا…' : undefined}
          onClick={() => setPending((value) => !value)}
        >
          اجرای پروژه
        </ActionButton>
        <ActionButton tone="danger" startIcon={<Glyph name="close" size={16} />}>
          حذف
        </ActionButton>
        <Tooltip title="تازه‌سازی فهرست">
          <IconButton aria-label="تازه‌سازی فهرست">
            <Glyph name="refresh" />
          </IconButton>
        </Tooltip>
        <IconButton aria-label="افزودن" size="small">
          <Glyph name="plus" size={16} />
        </IconButton>
      </Specimen>

      <Specimen title="متن" note="برچسب، راهنما و پیام خطا؛ هر سه در یک ردیف قابل اسکن." column>
        <Stack direction="row" spacing={2} sx={{ flexWrap: 'wrap' }}>
          <TextField label="نام پروژه" defaultValue="تحلیل فروش" sx={{ flex: '1 1 220px' }} />
          <TextField label="نام پروژه" placeholder="مثلاً تحلیل فروش" helperText="نام را کوتاه و گویا انتخاب کنید." sx={{ flex: '1 1 220px' }} />
          <TextField label="نام پروژه" error helperText="این نام قبلاً استفاده شده است." sx={{ flex: '1 1 220px' }} />
          <TextField label="نام پروژه" disabled defaultValue="غیرقابل ویرایش" sx={{ flex: '1 1 220px' }} />
        </Stack>
        <Stack direction="row" spacing={2} sx={{ flexWrap: 'wrap' }}>
          <TextField label="الزامی" required helperText="ستاره یعنی پر کردن این فیلد لازم است." sx={{ flex: '1 1 220px' }} />
          <TextField label="چندخطی" multiline minRows={3} value={notes} onChange={(event) => setNotes(event.target.value)} helperText="برای توضیح کوتاه؛ Enter خط جدید می‌سازد." sx={{ flex: '1 1 320px' }} />
        </Stack>
      </Specimen>

      <Specimen title="جست‌وجو" note="گلیف داخل فیلد و دکمهٔ پاک‌کردن که فقط وقتی متنی هست دیده می‌شود." column>
        <SearchField
          value={search}
          onChange={(event) => setSearch(event.target.value)}
          label="جست‌وجوی فایل"
          sx={{ maxWidth: 380 }}
        />
      </Specimen>

      <Specimen title="مقدار فنی" note="مسیر، فرمان و نشانی از چپ به راست خوانده می‌شوند، حتی داخل صفحهٔ راست‌به‌چپ." column>
        <TechnicalField
          label="مسیر فایل"
          value={path}
          onChange={(event) => setPath(event.target.value)}
          helperText="مسیر با اسلش رو به جلو؛ پوشه‌ها خودکار ساخته می‌شوند."
          sx={{ maxWidth: 420 }}
        />
        <Stack direction="row" spacing={2} sx={{ flexWrap: 'wrap' }}>
          <TechnicalField label="نشانی مخزن" defaultValue="https://github.com/Mahdi-Nakhaie/Novetnix-SaaS" sx={{ flex: '1 1 340px' }} />
          <NumberField label="نسخه" value={count} onChange={(event) => setCount(event.target.value)} helperText="فقط رقم." sx={{ flex: '1 1 160px' }} />
        </Stack>
      </Specimen>

      <Specimen title="رمز" note="پنهان تا وقتی خواننده بخواهد؛ دکمه وضعیت خود را با aria-pressed اعلام می‌کند." column>
        <PasswordField
          label="رمز فعلی"
          value={password}
          onChange={(event) => setPassword(event.target.value)}
          helperText="رمز در جایی ذخیره نمی‌شود."
          sx={{ maxWidth: 380 }}
        />
      </Specimen>

      <Specimen title="انتخاب" note="فهرست بازشو و جست‌وجوی گزینه‌ها؛ گزینه‌ها با صفحه‌کلید هم انتخاب می‌شوند." column>
        <Stack direction="row" spacing={2} sx={{ flexWrap: 'wrap' }}>
          <TextField select label="پلن" value={plan} onChange={(event) => setPlan(event.target.value)} sx={{ flex: '1 1 200px' }}>
            <MenuItem value="free">رایگان</MenuItem>
            <MenuItem value="pro">پرو</MenuItem>
          </TextField>
          <Autocomplete
            options={PATHS}
            value={dataset}
            onChange={(_, value) => setDataset(value)}
            renderInput={(params) => <TextField {...params} label="دیتاست" />}
            sx={{ flex: '1 1 240px' }}
          />
          <TextField select label="غیرفعال" value="pro" disabled sx={{ flex: '1 1 200px' }}>
            <MenuItem value="pro">پرو</MenuItem>
          </TextField>
        </Stack>
      </Specimen>

      <Specimen title="محدودیت پلن" note="دکمهٔ قفل‌شده دلیلش را در tooltip دارد، نه فقط در ظاهر.">
        <Tooltip title="این ابزار در پلن پرو فعال است">
          <Box component="span" sx={{ display: 'inline-flex' }}>
            <Button
              variant="outlined"
              color="inherit"
              disabled
              aria-describedby="pro-lock-note"
              startIcon={<Glyph name="lock" size={16} />}
            >
              ویرایشگر دوقسمتی
            </Button>
          </Box>
        </Tooltip>
        <Typography id="pro-lock-note" variant="caption" color="text.secondary">
          قابلیت‌های پلن پرو از سمت سرور هم بررسی می‌شوند.
        </Typography>
      </Specimen>

      <Specimen title="نمونهٔ ترکیبی" note="یک ردیف واقعی: جست‌وجو، انتخاب و اقدام." bare>
        <Stack direction="row" spacing={1} sx={{ flexWrap: 'wrap', alignItems: 'center' }}>
          <SearchField value={search} onChange={(event) => setSearch(event.target.value)} size="small" sx={{ minWidth: 220 }} />
          <TextField select size="small" value={plan} onChange={(event) => setPlan(event.target.value)} sx={{ minWidth: 140 }}>
            <MenuItem value="free">رایگان</MenuItem>
            <MenuItem value="pro">پرو</MenuItem>
          </TextField>
          <ActionButton size="small" tone="primary">
            ساخت پروژه
          </ActionButton>
          <ActionButton size="small" tone="quiet">
            بازنشانی
          </ActionButton>
        </Stack>
        <Example label="خروجی" grow>
          <Typography variant="caption" color="text.secondary">
            متن جست‌وجو: {search === '' ? '—' : search} · پلن: {plan}
          </Typography>
        </Example>
      </Specimen>
    </ShowcaseSection>
  );
}
