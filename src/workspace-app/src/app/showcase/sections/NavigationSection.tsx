import { useState } from 'react';
import Box from '@mui/material/Box';
import Breadcrumbs from '@mui/material/Breadcrumbs';
import Button from '@mui/material/Button';
import Drawer from '@mui/material/Drawer';
import IconButton from '@mui/material/IconButton';
import Link from '@mui/material/Link';
import Menu from '@mui/material/Menu';
import MenuItem from '@mui/material/MenuItem';
import Pagination from '@mui/material/Pagination';
import Stack from '@mui/material/Stack';
import Tab from '@mui/material/Tab';
import Tabs from '@mui/material/Tabs';
import TextField from '@mui/material/TextField';
import Tooltip from '@mui/material/Tooltip';
import Typography from '@mui/material/Typography';
import { ActionButton, ConfirmDialog, FormDialog, Glyph, PanelHeader } from '../../../shared/components';
import { codeTextStyle } from '../../../design/direction';
import { ShowcaseSection, Specimen } from '../Specimen';

export function NavigationSection() {
  const [tab, setTab] = useState(0);
  const [page, setPage] = useState(2);
  const [menuAnchor, setMenuAnchor] = useState<HTMLElement | null>(null);
  const [confirmOpen, setConfirmOpen] = useState(false);
  const [confirmPending, setConfirmPending] = useState(false);
  const [formOpen, setFormOpen] = useState(false);
  const [drawerOpen, setDrawerOpen] = useState(false);
  const [title, setTitle] = useState('تحلیل فروش فصلی');

  const runConfirm = (): void => {
    setConfirmPending(true);
    window.setTimeout(() => {
      setConfirmPending(false);
      setConfirmOpen(false);
    }, 1200);
  };

  return (
    <ShowcaseSection
      id="navigation"
      title="پیمایش و لایه‌ها"
      lead="تب، مسیر، منو، tooltip و صفحه‌بندی؛ به‌همراه دیالوگ و پنل کنار که در Portal رندر می‌شوند و باید همان جهت صفحه را بگیرند."
    >
      <Specimen title="تب" note="نشانگر ۲px، ارتفاع ۴۴px و یک نشانگر عددی برای بخش‌های فعال." column>
        <Tabs value={tab} onChange={(_, value: number) => setTab(value)} aria-label="نمونهٔ تب">
          <Tab label="ویرایشگر" />
          <Tab label="نوتبوک" />
          <Tab label="ترمینال" />
          <Tab label="تاریخچه" disabled />
        </Tabs>
        <Typography variant="caption" color="text.secondary">
          تب انتخاب‌شده: {['ویرایشگر', 'نوتبوک', 'ترمینال', 'تاریخچه'][tab] ?? '—'}
        </Typography>
      </Specimen>

      <Specimen title="مسیر" note="بخش فارسی می‌ماند راست‌به‌چپ؛ نام فایل در انتها چپ‌به‌راست و ایزوله است." column>
        <Breadcrumbs aria-label="مسیر فایل">
          <Link href="#navigation" underline="hover" onClick={(event) => event.preventDefault()}>
            میزکار
          </Link>
          <Link href="#navigation" underline="hover" onClick={(event) => event.preventDefault()}>
            پروژهٔ تحلیل فروش
          </Link>
          <Box component="span" sx={codeTextStyle}>
            outputs/charts/figure-1.png
          </Box>
        </Breadcrumbs>
      </Specimen>

      <Specimen title="منو" note="یک دکمه، یک فهرست؛ Escape و کلیک بیرون آن را می‌بندند.">
        <Box>
          <Button
            variant="outlined"
            color="inherit"
            onClick={(event) => setMenuAnchor(event.currentTarget)}
            aria-haspopup="menu"
            aria-expanded={menuAnchor !== null}
            endIcon={<Glyph name="chevron" size={14} style={{ transform: 'rotate(90deg)' }} />}
          >
            ابزارهای بیشتر
          </Button>
          <Menu anchorEl={menuAnchor} open={menuAnchor !== null} onClose={() => setMenuAnchor(null)}>
            <MenuItem onClick={() => setMenuAnchor(null)}>
              <Glyph name="search" size={16} /> جست‌وجو در پروژه
            </MenuItem>
            <MenuItem onClick={() => setMenuAnchor(null)}>
              <Glyph name="refresh" size={16} /> تازه‌سازی
            </MenuItem>
            <MenuItem disabled>
              <Glyph name="lock" size={16} /> ویرایشگر دوقسمتی
            </MenuItem>
          </Menu>
        </Box>
        <Tooltip title="راهنمای فشردهٔ کلیدها">
          <IconButton aria-label="راهنمای کلیدها">
            <Glyph name="info" />
          </IconButton>
        </Tooltip>
      </Specimen>

      <Specimen title="صفحه‌بندی" note="برای فهرست‌های بلند؛ شماره‌ها با ارقام فارسی نمایش داده می‌شوند.">
        <Pagination
          count={9}
          page={page}
          onChange={(_, value) => setPage(value)}
          shape="rounded"
          aria-label="صفحه‌های تاریخچه"
        />
      </Specimen>

      <Specimen title="دیالوگ فرم" note="عنوان، فیلدها و دو اقدام. Enter فرم را می‌فرستد و Escape آن را می‌بندد.">
        <ActionButton tone="neutral" onClick={() => setFormOpen(true)}>
          بازکردن دیالوگ فرم
        </ActionButton>
        <FormDialog
          open={formOpen}
          onClose={() => setFormOpen(false)}
          title="تغییر نام پروژه"
          description="نام تازه در فهرست پروژه‌ها و در عنوان ویرایشگر دیده می‌شود."
          submitLabel="ذخیره"
          onSubmit={() => setFormOpen(false)}
        >
          <TextField label="نام پروژه" value={title} onChange={(event) => setTitle(event.target.value)} autoFocus fullWidth />
        </FormDialog>
      </Specimen>

      <Specimen title="دیالوگ تأیید" note="برای اقدام مخرب؛ دکمهٔ تأیید رنگ خطر دارد و تا پایان درخواست قفل می‌شود.">
        <ActionButton tone="danger" onClick={() => setConfirmOpen(true)}>
          حذف پروژه
        </ActionButton>
        <ConfirmDialog
          open={confirmOpen}
          onClose={() => setConfirmOpen(false)}
          title="انتقال پروژه به سطل بازیافت؟"
          message="پروژه از میزکار خارج می‌شود. بازیابی از فهرست پروژه‌ها ممکن است و کامیت‌های ثبت‌شده پاک نمی‌شوند."
          confirmLabel="انتقال به سطل بازیافت"
          tone="danger"
          pending={confirmPending}
          onConfirm={runConfirm}
        />
      </Specimen>

      <Specimen title="پنل کنار" note="Drawer در Portal رندر می‌شود و از لبهٔ راست صفحه وارد می‌شود؛ در موبایل تمام عرض را می‌گیرد.">
        <ActionButton tone="neutral" onClick={() => setDrawerOpen(true)}>
          بازکردن پنل تنظیمات
        </ActionButton>
        <Drawer anchor="right" open={drawerOpen} onClose={() => setDrawerOpen(false)}>
          <Box sx={{ width: { xs: '100vw', sm: 360 }, padding: 2.5 }}>
            <PanelHeader
              title="تنظیمات پروژه"
              description="اطلاعات و محدودیت‌های همین پروژه."
              actions={
                <IconButton aria-label="بستن پنل" onClick={() => setDrawerOpen(false)}>
                  <Glyph name="close" size={18} />
                </IconButton>
              }
            />
            <Stack spacing={1.5}>
              <TextField label="نام پروژه" value={title} onChange={(event) => setTitle(event.target.value)} fullWidth />
              <Typography variant="caption" color="text.secondary">
                هر تغییر در پنل کنار در همان کارت پروژه ذخیره می‌شود.
              </Typography>
            </Stack>
          </Box>
        </Drawer>
      </Specimen>
    </ShowcaseSection>
  );
}
