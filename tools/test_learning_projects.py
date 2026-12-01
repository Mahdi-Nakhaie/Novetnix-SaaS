import base64
import json
import os
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'curriculum'))
import grading
PHP = os.environ.get('PHP_BIN') or shutil.which('php')
CATALOG = json.loads((ROOT / 'curriculum/catalog.json').read_text(encoding='utf-8'))


def reference_executor(job, image, cancelled):
    with tempfile.TemporaryDirectory(dir=ROOT / 'outputs') as directory:
        folder = Path(directory)
        for name, item in job['files'].items():
            if item['kind'] == 'file':
                path = folder / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(base64.b64decode(item['data']))
        result = subprocess.run([sys.executable, 'main.py'], cwd=folder, capture_output=True, text=True, timeout=25)
        return {'state': 'succeeded' if result.returncode == 0 else 'program_error', 'stdout': result.stdout, 'stderr': result.stderr,
                'files': {p.name: grading.pack(p.read_bytes()) for p in folder.iterdir() if p.is_file() and p.suffix in ('.json', '.csv', '.png')}}


class ReferenceTests(unittest.TestCase):
    def test_first_two_projects_use_original_named_images_with_alt_text(self):
        source = (ROOT / 'src/views.php').read_text()
        for filename in ('house-price-regression', 'multiclass-flower-classification', 'python-welcome-card', 'python-shopping-receipt', 'python-temperature-converter', 'python-grade-conditions', 'python-even-numbers', 'python-measurement-summary', 'python-word-count', 'python-book-search', 'python-inventory'):
            self.assertTrue((ROOT / 'public/assets' / (filename+'.jpg')).is_file())
            self.assertIn(filename, source)
        self.assertIn('h($image[1])', source)
        self.assertIn('type="image/webp"', source)

    def test_catalog_preserves_ml_and_adds_beginner_projects(self):
        catalog = json.loads((ROOT / 'curriculum/catalog.json').read_text(encoding='utf-8'))
        self.assertEqual(len(catalog), 48)
        self.assertTrue(all(item['topic'] == 'Machine Learning' for item in catalog[:12]))
        self.assertTrue(all(item['datasets'] for item in catalog[:12]))
        self.assertTrue(all(item['topic'] == 'Python' and item['prerequisite_articles'] for item in catalog[12:]))
        self.assertEqual(len({item['key'] for item in catalog}), 48)
        self.assertTrue(all((ROOT / 'curriculum/data' / name).is_file() for item in catalog for name in item['datasets']))
        self.assertEqual({item['key'] for item in catalog}, {item['key'] for item in grading.definitions()})

    def test_student_image_excludes_hidden_grader(self):
        dockerfile = (ROOT / 'services/python-runner/Dockerfile').read_text()
        for line in dockerfile.splitlines():
            if line.startswith(('COPY ', 'ADD ')):
                self.assertNotIn('curriculum', line)
                self.assertNotIn('grading', line)
                self.assertNotIn('solutions', line)

    def test_all_references(self):
        for definition in grading.definitions():
            with self.subTest(project=definition['key']):
                source = (ROOT / 'curriculum/solutions' / (definition['key']+'.py')).read_bytes()
                result = grading.grade({'id': definition['key'], 'files': {'main.py': grading.pack(source)}, 'assessment': {'key': definition['key'], 'version': grading.version()}}, reference_executor, None, lambda: False)
                self.assertTrue(result.get('assessment', {}).get('passed'), result)

    def test_wrong_output_fails(self):
        def wrong(job, image, cancelled):
            return {'state': 'succeeded', 'stdout': 'PASS', 'stderr': '', 'files': {'result.json': grading.pack('{}')}, 'assessment': {'passed': True}}
        for definition in grading.definitions():
            result = grading.grade({'id': definition['key'], 'files': {}, 'assessment': {'key': definition['key'], 'version': grading.version()}}, wrong, None, lambda: False)
            self.assertFalse(result['assessment']['passed'])


@unittest.skipUnless(PHP, 'PHP unavailable')
class CompletionTests(unittest.TestCase):
    def run_case(self, modification=''):
        with tempfile.TemporaryDirectory(dir=ROOT / 'storage/tooling/tmp') as directory:
            script = r'''
require __APP__;
q("INSERT INTO users(phone,name,phone_verified_at) VALUES ('09990000111','Student',1),('09990000112','Other',1)");
$d=PROJECTS[0]; $id=ws_create(1,0,$d['title'],100,lp_starter($d));
$w=ws_owned(1,$id);
$result=['state'=>'succeeded','assessment'=>['key'=>$d['key'],'version'=>lp_version(),'passed'=>true,'checks'=>[['name'=>'case','passed'=>true,'execution_state'=>'succeeded']]]];
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,remote_id,state,result_json,assessment_key,assessment_version) VALUES (?, 'fixture', 1, 'main.py', ?, 'trusted-fixture', 'succeeded', ?, ?, ?)",[$id,$w['files_json'],json_encode($result,JSON_THROW_ON_ERROR),$d['key'],lp_version()]);
$run=ws_run_owned(1,1);
'''.replace('__APP__', json.dumps(str(ROOT / 'src/app.php')))
            action = "echo json_encode([lp_grant($run,$result,1),lp_grant($run,$result,1),lp_xp(1),lp_xp(2),(int)q('SELECT COUNT(*) FROM activities')->fetchColumn()]);"
            proc = subprocess.run([PHP, '-r', script+modification+action], env=dict(os.environ, DB_DSN='sqlite:'+str(Path(directory)/'test.sqlite')), capture_output=True, text=True, timeout=20)
            self.assertEqual(proc.returncode, 0, proc.stderr)
            return json.loads(proc.stdout)

    def test_atomic_completion_and_repeat(self):
        self.assertEqual(self.run_case(), [True, False, 60, 0, 1])

    def test_stale_revision_fails(self):
        self.assertEqual(self.run_case("q('UPDATE project_workspaces SET revision=2');"), [False, False, 0, 0, 0])

    def test_wrong_assessment_version_fails(self):
        self.assertEqual(self.run_case("$result['assessment']['version']=str_repeat('0',64);"), [False, False, 0, 0, 0])

    def test_client_forged_result_not_persisted_fails(self):
        self.assertEqual(self.run_case("q(\"UPDATE workspace_runs SET result_json='{}'\");"), [False, False, 0, 0, 0])

    def test_wrong_project_result_fails(self):
        self.assertEqual(self.run_case("$result['assessment']['key']='other';"), [False, False, 0, 0, 0])


@unittest.skipUnless(PHP, 'PHP unavailable')
class ClaimTests(unittest.TestCase):
    """Collecting the reward is its own request, and the only writer of XP."""

    def claim_case(self, modification=''):
        with tempfile.TemporaryDirectory(dir=ROOT / 'storage/tooling/tmp') as directory:
            script = r'''
require __APP__;
q("INSERT INTO users(phone,name,phone_verified_at) VALUES ('09990000221','Student',1)");
$d=PROJECTS[0]; $id=ws_create(1,0,$d['title'],100,lp_starter($d));
$w=ws_owned(1,$id);
$checks=[]; foreach ($d['criteria'] as $i=>$name) $checks[]=['id'=>'c'.($i+1),'order'=>$i+1,'name'=>$name,'passed'=>true,'execution_state'=>'succeeded','detail'=>''];
$result=['state'=>'succeeded','assessment'=>['key'=>$d['key'],'version'=>lp_version(),'passed'=>true,'xp'=>999999,'checks'=>$checks]];
q("INSERT INTO workspace_runs(project_id,request_key,revision,entrypoint,snapshot_json,remote_id,state,result_json,assessment_key,assessment_version) VALUES (?, 'fixture', 1, 'main.py', ?, 'trusted-fixture', 'succeeded', ?, ?, ?)",[$id,$w['files_json'],json_encode($result,JSON_THROW_ON_ERROR),$d['key'],lp_version()]);
$other=ws_create(1,0,'second project');
'''.replace('__APP__', json.dumps(str(ROOT / 'src/app.php')))
            # A refusal is the product's answer, not a crash: each claim is
            # caught so the test can assert what the server decided.
            action = ("$out=[]; "
                      "try { $out[]=lp_claim(1,$id,1); } catch (InvalidArgumentException $e) { $out[]=['refused'=>$e->getMessage()]; } "
                      "try { $out[]=lp_claim(1,$id,1); } catch (InvalidArgumentException $e) { $out[]=['refused'=>$e->getMessage()]; } "
                      "$out[]=lp_xp(1); $out[]=(int)q('SELECT COUNT(*) FROM project_completions')->fetchColumn(); "
                      "try { lp_claim(1,$other,1); $out[]='accepted'; } catch (InvalidArgumentException $e) { $out[]='refused'; } "
                      "echo json_encode($out);")
            proc = subprocess.run([PHP, '-r', script + modification + action], env=dict(os.environ, DB_DSN='sqlite:' + str(Path(directory) / 'test.sqlite')), capture_output=True, text=True, timeout=20)
            self.assertEqual(proc.returncode, 0, proc.stderr)
            return json.loads(proc.stdout)

    def test_claim_awards_the_catalogue_amount_once(self):
        first, second, total, rows, foreign = self.claim_case()
        self.assertTrue(first['awarded'])
        self.assertFalse(first['already'])
        # The amount is the catalogue's, not the one stored in the run result.
        self.assertEqual(first['xp'], CATALOG[0]['xp'])
        self.assertEqual(total, CATALOG[0]['xp'])
        self.assertEqual(rows, 1)
        self.assertFalse(second['awarded'])
        self.assertTrue(second['already'])
        self.assertEqual(second['total'], CATALOG[0]['xp'])
        self.assertEqual(foreign, 'refused')

    def test_a_run_that_did_not_pass_earns_nothing(self):
        first, second, total, rows, foreign = self.claim_case("$result['assessment']['passed']=false; q('UPDATE workspace_runs SET result_json=?',[json_encode($result,JSON_THROW_ON_ERROR)]);")
        self.assertIn('refused', first)
        self.assertEqual((rows, total), (0, 0))

    def test_a_stale_assessment_version_earns_nothing(self):
        first, second, total, rows, foreign = self.claim_case("$result['assessment']['version']=str_repeat('0',64); q('UPDATE workspace_runs SET result_json=?',[json_encode($result,JSON_THROW_ON_ERROR)]);")
        self.assertIn('refused', first)
        self.assertEqual((rows, total), (0, 0))

    def test_a_single_failed_criterion_earns_nothing(self):
        first, second, total, rows, foreign = self.claim_case("$result['assessment']['checks'][1]['passed']=false; q('UPDATE workspace_runs SET result_json=?',[json_encode($result,JSON_THROW_ON_ERROR)]);")
        self.assertIn('refused', first)
        self.assertEqual((rows, total), (0, 0))


if __name__ == '__main__':
    unittest.main()
