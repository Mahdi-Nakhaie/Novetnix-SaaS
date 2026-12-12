import { isApiError } from '../api/errors';

/**
 * One sentence a reader can act on, for any failure the API layer can raise.
 *
 * The rule is the backend's own: it already writes a Persian message for a
 * refusal it understands, so that sentence is shown as written. This function
 * only supplies wording for the cases where the backend could not answer — a
 * lost connection, a timeout, a page that came back as HTML because the session
 * had gone — and never adds a status code, a stack or an internal name to what
 * the reader sees.
 */
export function describeError(error: unknown): string {
  if (!isApiError(error)) return 'این عملیات انجام نشد. دوباره تلاش کنید.';
  switch (error.kind) {
    case 'auth':
      return 'نشست شما معتبر نیست؛ صفحه را دوباره بارگذاری کنید و وارد حساب شوید.';
    case 'capability':
      return 'این قابلیت در پلن فعلی حساب شما فعال نیست.';
    case 'limit':
      return error.message !== '' ? error.message : 'سقف پلن شما برای این عملیات تکمیل شده است.';
    case 'capacity':
      return error.message !== '' ? error.message : 'ظرفیت اجرا در این لحظه تکمیل است؛ کمی بعد دوباره تلاش کنید.';
    case 'unavailable':
      return error.message !== '' ? error.message : 'سرویس اجرا در دسترس نیست؛ کمی بعد دوباره تلاش کنید.';
    case 'conflict':
      return error.message !== '' ? error.message : 'نسخهٔ روی سرور تغییر کرده است؛ بازخوانی لازم است.';
    case 'invalid':
      return error.message !== '' ? error.message : 'سرور این درخواست را نپذیرفت.';
    case 'not_found':
      return error.message !== '' ? error.message : 'مورد درخواستی پیدا نشد.';
    case 'unreadable':
      return 'پاسخ سرور قابل خواندن نبود؛ وضعیت واقعی را با بازخوانی از سرور بررسی کنید.';
    case 'transport':
      if (error.timedOut) return 'پاسخ در زمان مجاز نرسید؛ پیش از تکرار، وضعیت را از سرور بازخوانی کنید.';
      if (error.aborted) return 'درخواست لغو شد.';
      return 'ارتباط با سرور برقرار نشد؛ اتصال را بررسی کنید.';
    case 'server':
      return 'سرور نتوانست درخواست را پردازش کند؛ کمی بعد دوباره تلاش کنید.';
  }
}
