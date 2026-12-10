import base64
import json
import os
import re
from collections import Counter
from pathlib import Path
import shutil
import subprocess
import sys
import tempfile
import unittest

ROOT = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(ROOT / 'curriculum'))
import assessment
import grading
PHP = os.environ.get('PHP_BIN') or shutil.which('php')
CATALOG = json.loads((ROOT / 'curriculum/catalog.json').read_text(encoding='utf-8'))
# Everything the sandbox image actually ships; a project may not name a library
# the learner would then find missing at run time.
ALLOWED_DEPENDENCIES = {'numpy', 'pandas', 'matplotlib', 'scikit-learn', 'openpyxl', 'pillow', 'requests', 'seaborn', 'scipy'}


def reference_executor(job, image, cancelled):
    with tempfile.TemporaryDirectory(dir=ROOT / 'outputs') as directory:
        folder = Path(directory)
        for name, item in job['files'].items():
            if item['kind'] == 'file':
                path = folder / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.write_bytes(base64.b64decode(item['data']))
        result = subprocess.run([sys.executable, 'main.py'], cwd=folder, capture_output=True, text=True, timeout=60)
        # Outputs are returned the way the sandbox returns them: every artifact
        # under the project, so a picture a project saves into outputs/images/
        # is visible to the criteria that check it.
        files = {}
        for path in folder.rglob('*'):
            if path.is_file() and path.suffix in ('.json', '.csv', '.png', '.md'):
                files[path.relative_to(folder).as_posix()] = grading.pack(path.read_bytes())
        return {'state': 'succeeded' if result.returncode == 0 else 'program_error', 'stdout': result.stdout, 'stderr': result.stderr,
                'files': files}


def notebook_document(source):
    """The saved .ipynb a learner's solution would be, in the shape the
    workspace writes: code cells in order, the runner cell marked so the grader
    skips it instead of running solve() twice. The marker is a comment in the
    cell text because the workspace's document stores text, not metadata."""
    runner = "# noventix:runner — keep this cell; the grader separates it from the code.\nif __name__ == '__main__':\n    result = solve(json.loads(Path('request.json').read_text()))\n    Path('result.json').write_text(json.dumps(result, allow_nan=False))\n"
    return json.dumps({'cells': [
        {'cell_type': 'code', 'execution_count': None, 'metadata': {}, 'outputs': [], 'source': source},
        {'cell_type': 'code', 'execution_count': None, 'metadata': {}, 'outputs': [], 'source': runner},
    ], 'metadata': {}, 'nbformat': 4, 'nbformat_minor': 5})


class ReferenceTests(unittest.TestCase):
    def test_every_project_cover_names_a_file_that_exists(self):
        source = (ROOT / 'src/views.php').read_text()
        block = source[source.index('function project_covers'):source.index('function project_cover(')]
        covers = re.findall(r"'([a-z0-9\-]+)'=>\['([^']+)',\[([^\]]+)\]\]", block)
        self.assertGreaterEqual(len(covers), 98)
        for key, slug, formats in covers:
            names = [part.strip().strip("'") for part in formats.split(',')]
            for name in names:
                self.assertTrue((ROOT / 'public/assets' / (slug + '.' + name)).is_file(),
                                f'{key} points at a missing {slug}.{name}')
        # The first 36 projects carry the replacement artwork, not the originals.
        first = dict((key, slug) for key, slug, _ in covers)
        self.assertEqual(first['calculator'], 'house-price-prediction-regression')
        self.assertEqual(first['py-pandas'], 'pandas_expense_category_report')
        self.assertIn('srcset="/assets/', source)
        self.assertIn('h($format)', source)
        self.assertIn('alt=""', source)

    def test_catalog_is_one_hundred_real_projects(self):
        catalog = json.loads((ROOT / 'curriculum/catalog.json').read_text(encoding='utf-8'))
        self.assertEqual(len(catalog), 100)
        self.assertEqual(len({item['key'] for item in catalog}), 100)
        self.assertEqual(Counter(item['topic'] for item in catalog),
                         {'Python': 48, 'Machine Learning': 32, 'Data Analysis': 20})
        # The image-processing block was retired from the library; its solutions,
        # starters and sample pictures stay in the repository for a later
        # decision, but no index points at them and none is offered to a learner.
        # The retired files themselves are deliberately not deployed, so this
        # checks the catalogue the app serves, not a folder on the server.
        self.assertFalse([item for item in catalog if item['topic'] == 'Image Processing'])
        self.assertFalse([item['key'] for item in catalog if item['key'].startswith('img-')])
        self.assertFalse([item['key'] for item in grading.definitions() if item['key'].startswith('img-')])
        # The original twelve ML projects keep their place and their datasets.
        self.assertTrue(all(item['topic'] == 'Machine Learning' and item['datasets'] for item in catalog[:12]))
        # The from-zero Python block keeps its prerequisite articles.
        self.assertTrue(all(item['topic'] == 'Python' and item['prerequisite_articles'] for item in catalog[12:48]))
        for item in catalog:
            self.assertGreaterEqual(len(item['steps']), 5, item['key'])
            self.assertLessEqual(len(item['steps']), 10, item['key'])
            self.assertEqual(len(set(item['steps'])), len(item['steps']), item['key'])
            self.assertGreaterEqual(len(item['criteria']), 3, item['key'])
            self.assertTrue(item['input'] and item['output'] and item['example'], item['key'])
            for name in item['datasets']:
                self.assertTrue((ROOT / 'curriculum/data' / name).is_file(), item['key'] + ': ' + name)
            self.assertTrue(set(item['dependencies']) <= ALLOWED_DEPENDENCIES, item['key'])
        self.assertEqual({item['key'] for item in catalog}, {item['key'] for item in grading.definitions()})
        # Two projects may not carry the same written path: a copied step list is
        # catalogue filler even when the titles differ.
        paths = [tuple(item['steps']) for item in catalog]
        self.assertEqual(len(paths), len(set(paths)), 'two projects share the same steps')

    def test_every_data_project_ships_a_work_notebook(self):
        expected = {'Machine Learning': 'main.ipynb', 'Data Analysis': 'analysis.ipynb'}
        for definition in grading.definitions():
            key = definition['key']
            notebook = definition.get('starter_notebook')
            if definition['topic'] == 'Python':
                # A Python project stays a single script; a notebook beside it
                # would be a second solution file the assessment never reads.
                self.assertIsNone(notebook, key)
                continue
            self.assertIsInstance(notebook, dict, key)
            self.assertEqual(notebook['path'], expected[definition['topic']], key)
            path = ROOT / 'curriculum' / notebook['file']
            self.assertTrue(path.is_file(), key)
            document = json.loads(path.read_text(encoding='utf-8'))
            cells = document['cells']
            # The notebook is handed over empty: the task is described on the
            # project's own page, and the learner writes the code here. A guide,
            # a step-by-step or a skeleton would be a second copy of that page.
            self.assertEqual([cell['cell_type'] for cell in cells], ['code'], key)
            self.assertEqual(''.join(cells[0]['source']).strip(), '', key)
            # The notebook is the only solution file: a main.py in the starter
            # would be graded while the learner edits the notebook.
            self.assertNotIn('main.py', definition.get('starter_files') or {}, key)

    def test_every_dataset_is_documented_and_intact(self):
        import csv
        import hashlib
        manifest = json.loads((ROOT / 'curriculum/data/manifest.json').read_text(encoding='utf-8'))
        for entry in manifest:
            path = ROOT / 'curriculum/data' / entry['file']
            raw = path.read_bytes()
            self.assertEqual(hashlib.sha256(raw).hexdigest(), entry['sha256'], entry['file'])
            with path.open(encoding='utf-8') as handle:
                rows = list(csv.DictReader(handle))
            self.assertEqual(len(rows), entry['rows'], entry['file'])
            self.assertTrue(entry['source'] and entry['license'] and entry['attribution'], entry['file'])
            # The learner reads the column meanings before writing code, so every
            # header has to be documented and nothing else may be.
            self.assertEqual(list(entry['columns']), list(rows[0]), entry['file'])

    def test_every_project_has_a_reference_solution_and_a_case_builder(self):
        beginner = set(json.loads((ROOT / 'curriculum/beginner_cases.json').read_text()))
        for definition in grading.definitions():
            key = definition['key']
            self.assertTrue((ROOT / 'curriculum/solutions' / (key + '.py')).is_file(), key)
            # Every project is graded by a builder: the second wave declares its
            # family here, the first wave keeps its original case source.
            self.assertTrue(key in assessment.FAMILY or key in grading.MODEL_KEYS or key in beginner, key)
            # Advanced and specialised projects are Pro-only; a free project can
            # only be a beginner one.
            if definition['level'] in ('پیشرفته', 'تخصصی'):
                self.assertEqual(definition.get('access_plan'), 'pro', key)
            if definition.get('access_plan') == 'free':
                self.assertIn(definition['level'], ('از صفر', 'مقدماتی'), key)

    def test_every_family_is_covered(self):
        families = Counter(assessment.FAMILY.values())
        # Supervised, unsupervised and the mixed methods each have real projects.
        self.assertGreaterEqual(families['supervised'], 11)
        self.assertGreaterEqual(families['clustering'], 5)
        self.assertGreaterEqual(families['pca'], 1)
        self.assertGreaterEqual(families['anomaly'], 1)
        self.assertGreaterEqual(families['rules'], 1)
        self.assertGreaterEqual(families['pipeline'], 2)
        self.assertGreaterEqual(families['exact'], 12)
        self.assertGreaterEqual(families['artifact'], 20)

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
                source = (ROOT / 'curriculum/solutions' / (definition['key']+'.py')).read_text(encoding='utf-8')
                notebook = definition.get('starter_notebook') or {}
                # The reference solution travels the same way a learner's work
                # does: a Python project as main.py, the three data subjects as
                # the cells of their notebook.
                if isinstance(notebook, dict) and notebook.get('path'):
                    files = {notebook['path']: grading.pack(notebook_document(source))}
                else:
                    files = {'main.py': grading.pack(source)}
                result = grading.grade({'id': definition['key'], 'files': files, 'assessment': {'key': definition['key'], 'version': grading.version()}}, reference_executor, None, lambda: False)
                self.assertTrue(result.get('assessment', {}).get('passed'), result)

    def test_an_empty_notebook_does_not_pass(self):
        definition = next(item for item in grading.definitions() if item.get('starter_notebook'))
        document = (ROOT / 'curriculum' / definition['starter_notebook']['file']).read_bytes()
        result = grading.grade({'id': definition['key'], 'files': {definition['starter_notebook']['path']: grading.pack(document)},
                                'assessment': {'key': definition['key'], 'version': grading.version()}}, reference_executor, None, lambda: False)
        # Handing the empty notebook back unchanged is the learner's code
        # failing to answer, not a pass and not an infrastructure error: no
        # result.json is written, so the first criterion reports its own reason
        # and the later ones are never marked done.
        self.assertFalse(result.get('assessment', {}).get('passed'))
        self.assertEqual(result['state'], 'succeeded')
        checks = result['assessment']['checks']
        self.assertFalse(checks[0]['passed'])
        self.assertTrue(checks[0]['detail'], 'a failed criterion says why')
        self.assertTrue(all(check['passed'] is None for check in checks[1:]))

    def test_wrong_output_fails(self):
        def wrong(job, image, cancelled):
            return {'state': 'succeeded', 'stdout': 'PASS', 'stderr': '', 'files': {'result.json': grading.pack('{}')}, 'assessment': {'passed': True}}
        for definition in grading.definitions():
            result = grading.grade({'id': definition['key'], 'files': {}, 'assessment': {'key': definition['key'], 'version': grading.version()}}, wrong, None, lambda: False)
            # A notebook project with no notebook file never reaches a verdict,
            # which is still a refusal, not a pass.
            self.assertFalse(result.get('assessment', {}).get('passed'))

    # ── the engine's own contract ──────────────────────────────────────────
    def grade_source(self, key, source):
        definition = next(item for item in grading.definitions() if item['key'] == key)
        notebook = definition.get('starter_notebook') or {}
        path = notebook.get('path') if notebook.get('path') else 'main.py'
        files = {path: grading.pack(notebook_document(source))} if path.endswith('.ipynb') else {path: grading.pack(source)}
        return grading.grade({'id': key, 'files': files, 'assessment': {'key': key, 'version': grading.version()}},
                             reference_executor, None, lambda: False)

    def test_no_two_projects_share_a_criteria_list(self):
        # The same rubric on two different problems is the thing this engine
        # exists to avoid: every project states its own contract, its own
        # computation and its own invalid-input rule.
        seen = {}
        for definition in grading.definitions():
            key = tuple(definition['criteria'])
            self.assertNotIn(key, seen, definition['key'] + ' repeats the criteria of ' + seen.get(key, ''))
            seen[key] = definition['key']
            self.assertEqual(len(set(definition['criteria'])), len(definition['criteria']), definition['key'])

    def test_every_project_names_the_criteria_it_actually_runs(self):
        # The panel shows the catalogue sentence next to the server's verdict,
        # so the number and the order of the two lists have to be the same.
        for definition in grading.definitions():
            key = definition['key']
            wrong = lambda job, image, cancelled: {'state': 'succeeded', 'stdout': '', 'stderr': '',
                                                   'files': {'result.json': grading.pack('{}')}}
            result = grading.grade({'id': key, 'files': {k: v for k, v in self.entry_files(definition).items()},
                                    'assessment': {'key': key, 'version': grading.version()}}, wrong, None, lambda: False)
            checks = result['assessment']['checks']
            self.assertEqual([check['name'] for check in checks], definition['criteria'], key)
            self.assertEqual(result['assessment']['total'], len(definition['criteria']), key)
            self.assertEqual(result['assessment']['met'], 0, key)

    def entry_files(self, definition):
        """The file a project is graded on, with an empty but readable answer."""
        notebook = definition.get('starter_notebook') or {}
        if notebook.get('path'):
            return {notebook['path']: grading.pack(notebook_document(''))}
        return {'main.py': grading.pack('')}

    def test_every_exact_project_has_an_ordinary_and_an_edge_case(self):
        # A bucket with no case would mark its criterion passed without testing
        # anything, which is a free score the challenge never earned.
        for definition in grading.definitions():
            key = definition['key']
            family = assessment.FAMILY.get(key) or ('supervised' if key in grading.MODEL_KEYS else 'exact')
            if family not in ('exact', 'artifact'):
                continue
            cases = grading.cases(key, 123)
            ordinary = [item for item in cases if not grading.boundary(item[0], item[1])]
            edge = [item for item in cases if grading.boundary(item[0], item[1])]
            self.assertTrue(ordinary, key + ' has no ordinary case')
            self.assertTrue(edge, key + ' has no edge case')

    def test_a_negative_number_is_data_not_an_edge(self):
        # A sub-zero temperature or an overdue task is ordinary arithmetic; if it
        # were filed as an edge, the ordinary criterion would test nothing.
        self.assertFalse(grading.boundary({'value': -40, 'unit': 'C'}, {'value': -40}))
        self.assertTrue(grading.boundary({'value': 0}, {'value': 32}))
        self.assertTrue(grading.boundary({'items': []}, {'items': []}))
        self.assertTrue(grading.boundary({'name': '  '}, {'message': 'x'}))
        self.assertTrue(grading.boundary({'value': None}, {'value': 0}))

    def test_a_hardcoded_sample_answer_fails(self):
        # The catalogue's example is public; printing it back is not a solution.
        example = next(item for item in grading.definitions() if item['key'] == 'py-hello')['example']['output']
        source = ("import json\nfrom pathlib import Path\n"
                  "Path('result.json').write_text(json.dumps(" + repr(example).replace("'", '"') + ", ensure_ascii=False))\n")
        result = self.grade_source('py-hello', source)
        self.assertFalse(result['assessment']['passed'])
        # The shape of the sample answer is right, so the contract criterion
        # passes and the values criterion is the one that refuses it.
        self.assertTrue(result['assessment']['checks'][0]['passed'])
        self.assertFalse(result['assessment']['checks'][1]['passed'])

    def test_a_partial_answer_fails_on_the_edge_criterion_only(self):
        # The receipt is computed for ordinary quantities but a zero quantity is
        # answered with a price instead of zero: the arithmetic criterion passes,
        # the edge criterion is the one that stops the report.
        source = '''import json
from pathlib import Path

def solve(data):
    return {'total': round(data['price'] * max(1, data['quantity']), 2)}

if __name__ == '__main__':
    Path('result.json').write_text(json.dumps(solve(json.loads(Path('request.json').read_text()))))
'''
        result = self.grade_source('py-receipt', source)
        checks = result['assessment']['checks']
        self.assertFalse(result['assessment']['passed'])
        self.assertEqual([check['passed'] for check in checks], [True, True, False])
        self.assertIn('total', checks[2]['detail'])
        self.assertTrue(checks[2].get('hint'))

    def test_fake_principal_components_are_refused(self):
        # Any orthonormal pair with a self-reported variance share used to pass.
        source = '''import json
from pathlib import Path

def solve(data):
    width, count = len(data['features']), int(data['components'])
    return {'components': [[1.0 if i == j else 0.0 for j in range(width)] for i in range(count)],
            'explained': [1.0 / count] * count}

if __name__ == '__main__':
    Path('result.json').write_text(json.dumps(solve(json.loads(Path('request.json').read_text()))))
'''
        result = self.grade_source('ml-pca-housing', source)
        self.assertFalse(result['assessment']['passed'])
        self.assertEqual([check['passed'] for check in result['assessment']['checks']], [True, False, None])

    def test_an_untrained_model_does_not_pass(self):
        # A constant answer has the contracted shape and no learning behind it:
        # the shape criterion passes and the quality criterion is what refuses.
        constant = '''import json
from pathlib import Path

def solve(data):
    return {'predictions': [0 for _ in data.get('data', data.get('test', []))]}

if __name__ == '__main__':
    Path('result.json').write_text(json.dumps(solve(json.loads(Path('request.json').read_text()))))
'''
        mean = '''import json
from pathlib import Path

def solve(data):
    values = [float(row[data['target']]) for row in data['train']]
    centre = sum(values) / len(values)
    return {'predictions': [centre for _ in data['test']]}

if __name__ == '__main__':
    Path('result.json').write_text(json.dumps(solve(json.loads(Path('request.json').read_text()))))
'''
        majority = '''import json
from collections import Counter
from pathlib import Path

def solve(data):
    label = Counter(row[data['target']] for row in data['train']).most_common(1)[0][0]
    return {'predictions': [label for _ in data['test']]}

if __name__ == '__main__':
    Path('result.json').write_text(json.dumps(solve(json.loads(Path('request.json').read_text()))))
'''
        for key, source in (('housing', mean), ('iris', majority), ('ml-customer-segments', constant)):
            with self.subTest(project=key):
                result = self.grade_source(key, source)
                self.assertFalse(result['assessment']['passed'], key)
                self.assertTrue(result['assessment']['checks'][0]['passed'], key)
                self.assertFalse(result['assessment']['checks'][1]['passed'], key)

    def test_a_notebook_without_a_solution_is_not_graded_as_a_pass(self):
        # The last cell writing result.json by hand must not stand in for the
        # notebook's own code: the grader calls solve() on the joined cells.
        source = '''import json
from pathlib import Path
Path('result.json').write_text(json.dumps({'predictions': []}))
'''
        result = self.grade_source('housing', source)
        self.assertFalse(result['assessment']['passed'])
        first = result['assessment']['checks'][0]
        self.assertFalse(first['passed'])
        self.assertEqual(first['execution_state'], 'program_error')


@unittest.skipUnless(PHP, 'PHP unavailable')
class PlanPolicyTests(unittest.TestCase):
    """The catalogue's plan policy, read from the server that enforces it."""

    def policy(self):
        with tempfile.TemporaryDirectory(dir=ROOT / 'storage/tooling/tmp') as directory:
            script = r'''
require __APP__;
q("INSERT INTO users(phone,name,phone_verified_at) VALUES ('09990000331','Free',1),('09990000332','Pro',1)");
q("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (2,'pro','active',?,?)",[gmdate('Y-m-d H:i:s',time()-60),gmdate('Y-m-d H:i:s',time()+86400)]);
$free=q('SELECT * FROM users WHERE id=1')->fetch();
$pro=q('SELECT * FROM users WHERE id=2')->fetch();
$out=[];
foreach (range(0,count(PROJECTS)-1) as $i) $out[$i]=['level'=>PROJECTS[$i]['level'],'plan'=>PROJECTS[$i]['access_plan']??null,'tier'=>entitlement_project_tier($i),'free'=>entitlement_can_project($free,$i),'pro'=>entitlement_can_project($pro,$i)];
echo json_encode($out);
'''.replace('__APP__', json.dumps(str(ROOT / 'src/app.php')))
            proc = subprocess.run([PHP, '-r', script], env=dict(os.environ, DB_DSN='sqlite:' + str(Path(directory) / 'test.sqlite')), capture_output=True, text=True, timeout=30)
            self.assertEqual(proc.returncode, 0, proc.stderr)
            return json.loads(proc.stdout)

    def test_advanced_and_specialised_are_pro_only(self):
        policy = self.policy()
        for index, row in enumerate(policy):
            if row['level'] in ('پیشرفته', 'تخصصی'):
                self.assertEqual(row['tier'], 'pro', index)
                self.assertFalse(row['free'], index)
                self.assertTrue(row['pro'], index)

    def test_a_free_project_is_open_to_both_plans(self):
        policy = self.policy()
        free = [row for row in policy if row['tier'] == 'free']
        self.assertTrue(free, 'the catalogue still has beginner projects')
        for row in free:
            self.assertIn(row['level'], ('از صفر', 'مقدماتی'))
            self.assertTrue(row['free'])
            self.assertTrue(row['pro'])

    def test_the_catalogue_policy_matches_what_the_server_answers(self):
        policy = self.policy()
        for index, row in enumerate(policy):
            if row['plan'] in ('free', 'pro'):
                self.assertEqual(row['tier'], row['plan'], index)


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
