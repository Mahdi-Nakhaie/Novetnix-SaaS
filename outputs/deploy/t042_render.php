<?php
declare(strict_types=1);

/* Dumps the server-rendered Projects and Challenges pages for a throwaway
 * account, so the markup the browser receives can be inspected off-line.
 * It runs against a fresh SQLite copy, never the site's own database. */

define('ROOT', getenv('NV_ROOT') ?: '/var/www/noventix');
$dir='/tmp/nv-render';
$db=$dir.'/db.sqlite';
if (!is_dir($dir)) mkdir($dir,0777,true);
if (is_file($db)) unlink($db);
putenv('DB_DSN=sqlite:'.$db);
require ROOT.'/src/app.php';
require ROOT.'/src/views.php';
require ROOT.'/src/workspace_views.php';

q('INSERT INTO users(name,phone) VALUES (?,?)',['نمونه','09991230000']);
$uid=(int)db()->lastInsertId();
q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (?,'pro','active',?,?)",[$uid,gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
$me=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
$cat=project_category_create($uid,project_category_plan_rules($me),'تمرین‌های پایتون','کارهای روزانه');
$starter=['main.py'=>['kind'=>'file','data'=>base64_encode("print('hi')\n")]];
$ids=[];
foreach ([[0,'تحلیل فروش با پایتون'],[3,'پیش‌بینی قیمت خانه با رگرسیون چندمتغیره و پاک‌سازی داده'],[7,'داشبورد داده']] as [$index,$title]) {
    $ids[]=ws_create($uid,0,$title,$index,$starter);
}
q('UPDATE projects SET category_id=? WHERE id=?',[$cat,$ids[0]]);
ws_create($uid,0,'پروژهٔ بایگانی‌شده',120,$starter);
$archived=(int)q('SELECT project_id FROM project_workspaces ORDER BY project_id DESC LIMIT 1')->fetchColumn();
q('UPDATE project_workspaces SET deleted_at=CURRENT_TIMESTAMP WHERE project_id=?',[$archived]);
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,state) VALUES (?,?,?,?,?,'succeeded')",[$ids[0],'render-run',1,'main.py','{}']);
$renderRun=(int)db()->lastInsertId();
q('INSERT INTO project_completions(user_id,learning_key,project_id,run_id,revision,snapshot_hash,assessment_version,xp) VALUES (?,?,?,?,1,?,?,40)',[$uid,PROJECTS[0]['key'],$ids[0],$renderRun,str_repeat('a',64),'v1']);
$templateFiles=json_encode(['main.py'=>['kind'=>'file','data'=>base64_encode("print('hi')
")]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
q("INSERT INTO workspace_templates(title,instructions,course_id,lesson_id,status,catalog_index,files_json,bytes,revision) VALUES ('تمرین جمع اعداد','فایل main.py را کامل کن.',NULL,NULL,'published',1,?,8,1)",[$templateFiles]);

$me=q('SELECT * FROM users WHERE id=?',[$uid])->fetch();
ob_start(); ws_index($me); $projects=(string)ob_get_clean();
ob_start(); ws_challenges($me); $challenges=(string)ob_get_clean();
file_put_contents($dir.'/projects.html',$projects);
file_put_contents($dir.'/challenges.html',$challenges);
printf("projects %d bytes, challenges %d bytes\n",strlen($projects),strlen($challenges));
