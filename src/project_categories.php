<?php
declare(strict_types=1);

// Personal project categories. Every lookup is scoped by user_id in the WHERE
// clause, so an id belonging to another account never matches. The numeric cap
// is read from the central settings table; while it is unset there is no cap
// and the UI never shows an invented one.

const PROJECT_CATEGORY_FREE_NAME_CHARS = 60;
const PROJECT_CATEGORY_FREE_EDITABLE = false;

function project_category_limit(?array $user): ?int {
    $raw=trim((string)q("SELECT svalue FROM settings WHERE skey='project_categories_limit'")->fetchColumn());
    if ($raw==='' || !preg_match('/^[0-9]{1,4}$/D',$raw)) return null;
    $limit=(int)$raw;
    return $limit>0 ? $limit : null;
}
function project_category_plan_rules(?array $user): array {
    // The effective plan, so a temporary grant reads as Pro everywhere the
    // panel asks, instead of only in the paid check below it.
    $plan=entitlement_effective_plan($user);
    $paid=entitlement_can_customize_categories($user);
    return [
        'plan'=>$plan,
        'paid'=>$paid,
        'name_chars'=>$paid ? 60 : PROJECT_CATEGORY_FREE_NAME_CHARS,
        'description'=>true,
        'editable'=>$paid,
        'assignable'=>$paid,
        'limit'=>project_category_limit($user),
    ];
}
// Arabic letters are mapped to their Persian equivalents so "پروژه" and
// "پروژه" share one key. ZWNJ/ZWJ are dropped because they are invisible
// keyboard artifacts, while Arabic diacritics are stripped for the same reason.
function project_category_normalize_name(string $name): string {
    $name=strtr($name,['ي'=>'ی','ى'=>'ی','ك'=>'ک','ۀ'=>'ه','ة'=>'ه','أ'=>'ا','إ'=>'ا','آ'=>'ا','ٱ'=>'ا','ؤ'=>'و']);
    $name=str_replace(["\u{200c}","\u{200d}","\u{200f}","\u{200e}","\u{064B}","\u{064C}","\u{064D}","\u{064E}","\u{064F}","\u{0650}","\u{0651}","\u{0652}","\u{0670}"],'',$name);
    return mb_strtolower(trim(preg_replace('/\s+/u',' ',$name) ?? ''));
}
function project_category_require_paid(array $rules,string $field): void {
    if (!$rules['paid']) throw new InvalidArgumentException('برای '.$field.' به پلن پرو نیاز دارید.');
}
function project_category_validate(int $userId,array $rules,mixed $name,mixed $description,?int $ignoreId=null): array {
    if (!is_string($name) || !is_string($description)) throw new InvalidArgumentException('نام و توضیحات دسته‌بندی باید متنی باشند.');
    $name=trim(preg_replace('/\s+/u',' ',$name) ?? '');
    $description=trim(str_replace(["\r\n","\r"],"\n",$description));
    $nameLength=mb_strlen($name);
    if ($nameLength<1 || $nameLength>$rules['name_chars']) throw new InvalidArgumentException('نام دسته‌بندی باید بین ۱ تا '.fa($rules['name_chars']).' نویسه باشد.');
    if (preg_match('/[\x00-\x1F\x7F]/u',$name)) throw new InvalidArgumentException('نام دسته‌بندی نویسهٔ کنترلی ندارد.');
    if (mb_strlen($description)>2000) throw new InvalidArgumentException('توضیحات دسته‌بندی حداکثر ۲۰۰۰ نویسه است.');
    $key=project_category_normalize_name($name);
    $duplicate=q('SELECT id FROM project_categories WHERE user_id=? AND name_key=? AND id<>?',[$userId,$key,$ignoreId ?? 0])->fetchColumn();
    if ($duplicate) throw new InvalidArgumentException('دسته‌بندی دیگری با همین نام دارید.');
    return ['name'=>$name,'name_key'=>$key,'description'=>$description];
}
function project_category_owned(int $userId,int $id): array {
    $row=$id>0 ? q('SELECT * FROM project_categories WHERE id=? AND user_id=?',[$id,$userId])->fetch() : false;
    if (!$row) throw new InvalidArgumentException('دسته‌بندی پیدا نشد.');
    return $row;
}
function project_category_list(int $userId): array {
    return q('SELECT c.*,(SELECT COUNT(*) FROM projects p WHERE p.category_id=c.id AND p.user_id=c.user_id) AS project_count FROM project_categories c WHERE c.user_id=? ORDER BY c.name',[$userId])->fetchAll();
}
function project_category_create(int $userId,array $rules,mixed $name,mixed $description): int {
    project_category_require_paid($rules,'ساخت دسته‌بندی');
    $clean=project_category_validate($userId,$rules,$name,$description);
    $pdo=db(); $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        ws_lock_user($userId);
        $limit=$rules['limit'];
        if ($limit!==null) {
            $count=(int)q('SELECT COUNT(*) FROM project_categories WHERE user_id=?',[$userId])->fetchColumn();
            if ($count>=$limit) throw new InvalidArgumentException('سقف دسته‌بندی‌های حساب تکمیل است؛ یک دسته‌بندی را حذف کنید.');
        }
        try {
            q('INSERT INTO project_categories(user_id,name,name_key,description) VALUES (?,?,?,?)',[$userId,$clean['name'],$clean['name_key'],$clean['description']]);
        } catch (PDOException $e) {
            if ((string)$e->getCode()==='23000') throw new InvalidArgumentException('دسته‌بندی دیگری با همین نام دارید.');
            throw $e;
        }
        $id=(int)$pdo->lastInsertId();
        if ($ownsTransaction) $pdo->commit();
        return $id;
    } catch (Throwable $e) { if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function project_category_update(int $userId,array $rules,int $id,mixed $name,mixed $description,int $revision): void {
    project_category_require_paid($rules,'ویرایش دسته‌بندی');
    project_category_owned($userId,$id);
    $clean=project_category_validate($userId,$rules,$name,$description,$id);
    try {
        $saved=q('UPDATE project_categories SET name=?,name_key=?,description=?,revision=revision+1,updated_at=CURRENT_TIMESTAMP WHERE id=? AND user_id=? AND revision=?',[$clean['name'],$clean['name_key'],$clean['description'],$id,$userId,$revision]);
    } catch (PDOException $e) {
        if ((string)$e->getCode()==='23000') throw new InvalidArgumentException('دسته‌بندی دیگری با همین نام دارید.');
        throw $e;
    }
    if ($saved->rowCount()!==1) throw new InvalidArgumentException('دسته‌بندی هم‌زمان تغییر کرده است؛ صفحه را تازه کنید.');
}
// Deleting a category never deletes projects: they move to "without category".
function project_category_delete(int $userId,array $rules,int $id): void {
    project_category_require_paid($rules,'حذف دسته‌بندی');
    project_category_owned($userId,$id);
    $pdo=db(); $ownsTransaction=!$pdo->inTransaction();
    if ($ownsTransaction) $pdo->beginTransaction();
    try {
        q('UPDATE projects SET category_id=NULL WHERE category_id=? AND user_id=?',[$id,$userId]);
        q('DELETE FROM project_categories WHERE id=? AND user_id=?',[$id,$userId]);
        if ($ownsTransaction) $pdo->commit();
    } catch (Throwable $e) { if ($ownsTransaction && $pdo->inTransaction()) $pdo->rollBack(); throw $e; }
}
function project_category_assign(int $userId,array $rules,int $projectId,mixed $rawCategory): void {
    if (!is_string($rawCategory)) throw new InvalidArgumentException('دسته‌بندی انتخاب‌شده معتبر نیست.');
    $categoryId=$rawCategory==='' ? null : filter_var($rawCategory,FILTER_VALIDATE_INT);
    if ($categoryId===false || ($categoryId!==null && $categoryId<1)) throw new InvalidArgumentException('دسته‌بندی انتخاب‌شده معتبر نیست.');
    // Categories are a Pro feature, so filing a project into one is gated too:
    // the chosen category is refused rather than stored.
    if ($categoryId!==null) project_category_require_paid($rules,'اختصاص پروژه به دسته‌بندی');
    $project=q('SELECT p.id,w.title FROM projects p LEFT JOIN project_workspaces w ON w.project_id=p.id WHERE p.id=? AND p.user_id=?',[$projectId,$userId])->fetch();
    if (!$project) throw new InvalidArgumentException('پروژه پیدا نشد.');
    if ($categoryId!==null) project_category_owned($userId,$categoryId);
    if ($project['title']===null) throw new InvalidArgumentException('برای این پروژه هنوز میزکاری ساخته نشده؛ ابتدا میزکار را باز کنید.');
    q('UPDATE projects SET category_id=? WHERE id=? AND user_id=?',[$categoryId,$projectId,$userId]);
}
function project_category_post(string $path): never {
    $u=require_user(); $userId=(int)$u['id']; $rules=project_category_plan_rules($u);
    try {
        if ($path==='workspace/category/create') {
            project_category_create($userId,$rules,$_POST['name'] ?? null,$_POST['description'] ?? '');
            flash('دسته‌بندی ساخته شد.');
            redirect('dashboard/projects');
        }
        if ($path==='workspace/category/update') {
            project_category_update($userId,$rules,(int)($_POST['id'] ?? 0),$_POST['name'] ?? null,$_POST['description'] ?? '',(int)($_POST['revision'] ?? 0));
            flash('دسته‌بندی ویرایش شد.');
            redirect('dashboard/projects');
        }
        if ($path==='workspace/category/delete') {
            project_category_delete($userId,$rules,(int)($_POST['id'] ?? 0));
            flash('دسته‌بندی حذف شد؛ پروژه‌های آن بدون دسته‌بندی‌اند و حذف نشدند.');
            redirect('dashboard/projects');
        }
        if ($path==='workspace/category/assign') {
            project_category_assign($userId,$rules,(int)($_POST['project_id'] ?? 0),$_POST['category_id'] ?? '');
            flash('دسته‌بندی پروژه ذخیره شد.');
            redirect('dashboard/projects');
        }
    } catch (InvalidArgumentException $e) { flash($e->getMessage(),'error'); redirect('dashboard/projects'); }
    catch (Throwable $e) { flash('ذخیرهٔ دسته‌بندی ناموفق بود؛ دادهٔ قبلی حفظ شد.','error'); redirect('dashboard/projects'); }
    http_response_code(404); exit;
}
