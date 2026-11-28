<?php
declare(strict_types=1);

// The Python editor's capability catalogue: one fixed name per capability, the
// tier that grants it, and the label a page may print. The tier comes from the
// plan table (`workspace.editor` in PLANS), so this file never states which
// plan has what — it only states which tier a capability belongs to. Adding a
// plan or moving a plan to another tier therefore needs no edit here, and a
// page can never advertise a capability the backend does not gate.
//
// Standard capabilities are the editor every Free account has. Professional
// capabilities are the Pro tier. A capability that the current textarea-based
// editor cannot implement is listed in EDITOR_UNAVAILABLE instead of being
// granted: an unimplemented capability is never advertised.

const EDITOR_TIER_STANDARD = 'standard';
const EDITOR_TIER_PROFESSIONAL = 'professional';

const EDITOR_CAPABILITIES = [
    // --- Standard: the Free editor -------------------------------------
    'editor.syntax_highlighting' => ['tier'=>'standard','label'=>'رنگ‌بندی نحوی پایتون'],
    'editor.file_type' => ['tier'=>'standard','label'=>'تشخیص فایل پایتون'],
    'editor.line_numbers' => ['tier'=>'standard','label'=>'شمارهٔ خط'],
    'editor.auto_indent' => ['tier'=>'standard','label'=>'تورفتگی خودکار'],
    'editor.bracket_matching' => ['tier'=>'standard','label'=>'تطبیق پرانتزها'],
    'editor.auto_close_brackets' => ['tier'=>'standard','label'=>'بستن خودکار پرانتز'],
    'editor.tabs' => ['tier'=>'standard','label'=>'تب‌های چندگانه'],
    'editor.unsaved_state' => ['tier'=>'standard','label'=>'نمایش تغییرات ذخیره‌نشده'],
    'editor.save' => ['tier'=>'standard','label'=>'ذخیره و بازیابی محتوا'],
    'editor.find' => ['tier'=>'standard','label'=>'جست‌وجو در فایل جاری'],
    'editor.text_editing' => ['tier'=>'standard','label'=>'عملیات پایهٔ ویرایش متن'],
    'editor.comment_toggle' => ['tier'=>'standard','label'=>'کامنت و کامنت‌زدایی'],
    'editor.duplicate_line' => ['tier'=>'standard','label'=>'تکرار خط'],
    'editor.move_line' => ['tier'=>'standard','label'=>'جابه‌جایی خط'],
    'editor.go_to_line' => ['tier'=>'standard','label'=>'رفتن به خط'],
    'editor.word_wrap' => ['tier'=>'standard','label'=>'شکستن خطوط بلند'],
    'editor.shortcuts' => ['tier'=>'standard','label'=>'کلیدهای میان‌بر پایه'],
    'editor.clipboard' => ['tier'=>'standard','label'=>'انتخاب، کپی، برش و جای‌گذاری'],
    'editor.python_errors' => ['tier'=>'standard','label'=>'نمایش خطاهای اجرای پایتون'],
    'editor.run' => ['tier'=>'standard','label'=>'اجرای فایل پایتون'],

    // --- Professional: the Pro editor ----------------------------------
    'editor.minimap' => ['tier'=>'professional','label'=>'نقشهٔ کلی کد'],
    'editor.advanced_find_replace' => ['tier'=>'professional','label'=>'جست‌وجو و جایگزینی پیشرفته'],
    'editor.split_view' => ['tier'=>'professional','label'=>'ویرایشگر دوقسمتی'],
    'editor.sticky_scroll' => ['tier'=>'professional','label'=>'عنوان چسبان بلوک'],
    'editor.breadcrumbs' => ['tier'=>'professional','label'=>'مسیر و ساختار فایل'],
    'editor.bracket_pair_colorization' => ['tier'=>'professional','label'=>'رنگ‌بندی جفت پرانتزها'],
    'editor.advanced_whitespace' => ['tier'=>'professional','label'=>'نمایش پیشرفتهٔ فاصله‌ها'],
    'editor.advanced_settings' => ['tier'=>'professional','label'=>'تنظیمات پیشرفتهٔ ویرایشگر'],
    'editor.close_other_tabs' => ['tier'=>'professional','label'=>'بستن سایر تب‌ها'],
    'editor.reopen_closed_tab' => ['tier'=>'professional','label'=>'بازگشایی تب بسته‌شده'],
    'editor.select_all_occurrences' => ['tier'=>'professional','label'=>'انتخاب همهٔ رخدادها'],
    'editor.code_snippets' => ['tier'=>'professional','label'=>'قطعه‌کدهای پایتون'],
    'editor.search_across_files' => ['tier'=>'professional','label'=>'جست‌وجو در همهٔ فایل‌ها'],
    'editor.diff_view' => ['tier'=>'professional','label'=>'مقایسهٔ نسخه‌های کد'],
    'editor.python_formatting' => ['tier'=>'professional','label'=>'قالب‌بندی کد پایتون'],
];

// Capabilities the brief names that this editor cannot honestly provide. The
// editor is a textarea over a highlight layer: it has one caret and no per-line
// rendering, so folding a region and holding several carets cannot be done
// without replacing the editing engine. They stay unadvertised until the IDE
// rewrite; the gate refuses them exactly like any other unknown name.
const EDITOR_UNAVAILABLE = [
    'editor.code_folding' => 'تاشدن کد به موتور ویرایشگر خط‌به‌خط نیاز دارد و با ویرایشگر فعلی قابل اجرا نیست.',
    'editor.multi_cursor' => 'چند نشانگر هم‌زمان با ویرایشگر تک‌مکانی فعلی قابل اجرا نیست.',
];

// The editor tier a plan grants, taken from the plan table itself.
function editor_plan_tier(string $plan): string {
    $tier=(string)(PLANS[$plan]['workspace']['editor'] ?? '');
    return $tier===EDITOR_TIER_PROFESSIONAL ? EDITOR_TIER_PROFESSIONAL : EDITOR_TIER_STANDARD;
}
// Every capability name this plan grants, in catalogue order.
function editor_plan_capabilities(string $plan): array {
    $tier=editor_plan_tier($plan);
    $out=[];
    foreach (EDITOR_CAPABILITIES as $name=>$capability) {
        if ($tier===EDITOR_TIER_PROFESSIONAL || $capability['tier']===EDITOR_TIER_STANDARD) $out[]=$name;
    }
    return $out;
}
// The one gate every backend editor path calls. The plan is the account's
// effective plan (subscription or an unexpired grant), so an expired Pro
// subscription loses these capabilities on the next request, and the client
// never sends a plan the server would trust.
function editor_can(?array $user, string $feature): bool {
    if (!isset(EDITOR_CAPABILITIES[$feature])) return false;
    $tier=editor_plan_tier(entitlement_effective_plan($user));
    return $tier===EDITOR_TIER_PROFESSIONAL || EDITOR_CAPABILITIES[$feature]['tier']===EDITOR_TIER_STANDARD;
}
class EditorCapabilityRefused extends RuntimeException {
    public string $feature;
    public function __construct(string $feature) {
        parent::__construct('این قابلیت ویرایشگر در پلن فعلی شما فعال نیست.');
        $this->feature=$feature;
    }
}
function editor_require(?array $user, string $feature): void {
    if (!editor_can($user,$feature)) throw new EditorCapabilityRefused($feature);
}
// The labels a page prints for one tier, used by the plan table so the rows it
// shows are the capabilities the backend really gates.
function editor_capability_labels(string $tier): array {
    $out=[];
    foreach (EDITOR_CAPABILITIES as $name=>$capability) if ($capability['tier']===$tier) $out[$name]=$capability['label'];
    return $out;
}

// --- Saved professional editor settings -----------------------------------
// Stored per account, not per project, and never deleted on a downgrade: a
// lapsed Pro account keeps its choices and gets them back on renewal. A Free
// account cannot write them, and its page ignores them.
const EDITOR_SETTINGS_TABLE = 'workspace_editor_settings';
const EDITOR_SETTINGS_DEFAULTS = [
    'font_size'=>14,
    'tab_size'=>4,
    'minimap'=>true,
    'word_wrap'=>false,
    'line_highlight'=>true,
    'bracket_colors'=>true,
    'whitespace'=>false,
    'sticky_scroll'=>true,
    'breadcrumbs'=>true,
];
// Only known keys with a value in range survive; anything else is dropped
// rather than stored, so a crafted request cannot write junk the page then
// renders.
function editor_settings_sanitize(mixed $raw): array {
    $out=EDITOR_SETTINGS_DEFAULTS;
    if (!is_array($raw)) return $out;
    if (isset($raw['font_size'])) {
        $size=filter_var($raw['font_size'],FILTER_VALIDATE_INT);
        if ($size!==false && $size>=12 && $size<=20) $out['font_size']=$size;
    }
    if (isset($raw['tab_size'])) {
        $tab=filter_var($raw['tab_size'],FILTER_VALIDATE_INT);
        if (in_array($tab,[2,4,8],true)) $out['tab_size']=$tab;
    }
    foreach (['minimap','word_wrap','line_highlight','bracket_colors','whitespace','sticky_scroll','breadcrumbs'] as $flag) {
        if (array_key_exists($flag,$raw)) $out[$flag]=filter_var($raw[$flag],FILTER_VALIDATE_BOOLEAN);
    }
    return $out;
}
function editor_settings_load(int $userId): array {
    $raw=q('SELECT settings_json FROM '.EDITOR_SETTINGS_TABLE.' WHERE user_id=?',[$userId])->fetchColumn();
    if (!is_string($raw) || $raw==='') return EDITOR_SETTINGS_DEFAULTS;
    $decoded=json_decode($raw,true);
    return editor_settings_sanitize($decoded);
}
// The upsert works on both drivers the project supports. A request that omits a
// key changes nothing for that key: the stored value is the base, so a partial
// POST cannot reset the settings the account already chose.
function editor_settings_save(int $userId, array $settings): array {
    $clean=editor_settings_sanitize($settings + editor_settings_load($userId));
    $json=json_encode($clean,JSON_THROW_ON_ERROR);
    $now=gmdate('Y-m-d H:i:s');
    $sql=db()->getAttribute(PDO::ATTR_DRIVER_NAME)==='mysql'
        ? 'INSERT INTO '.EDITOR_SETTINGS_TABLE.'(user_id,settings_json,updated_at) VALUES (?,?,?) ON DUPLICATE KEY UPDATE settings_json=?,updated_at=?'
        : 'INSERT INTO '.EDITOR_SETTINGS_TABLE.'(user_id,settings_json,updated_at) VALUES (?,?,?) ON CONFLICT(user_id) DO UPDATE SET settings_json=?,updated_at=?';
    q($sql,[$userId,$json,$now,$json,$now]);
    return $clean;
}

// --- What the workspace page receives -------------------------------------
// One payload for the page: the tier, every granted capability name, the ones
// the editor cannot provide, and the saved settings. The client only hides or
// enables controls from this list; every Pro action it triggers is checked
// again on the server by the same catalogue.
function editor_bundle(?array $user): array {
    $plan=entitlement_effective_plan($user);
    return [
        'plan'=>$plan,
        'tier'=>editor_plan_tier($plan),
        'features'=>editor_plan_capabilities($plan),
        'unavailable'=>array_keys(EDITOR_UNAVAILABLE),
        'settings'=>($user && !empty($user['id'])) ? editor_settings_load((int)$user['id']) : EDITOR_SETTINGS_DEFAULTS,
    ];
}
