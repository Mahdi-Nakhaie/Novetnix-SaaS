import base64
import importlib.util
import json
import os
from pathlib import Path
import re
import shutil
import sqlite3
import subprocess
import sys
import tempfile
import threading
import unittest
from unittest import mock
import uuid

ROOT = Path(__file__).resolve().parent.parent
RUNNER = ROOT / 'services/python-runner'
sys.path.insert(0, str(RUNNER))
import policy
import server as runner

PHP = (ROOT / 'src/workspace.php').read_text()
SCHEMA = (ROOT / 'database/schema.sqlite.sql').read_text()


def file_data(text):
    return {'kind': 'file', 'data': base64.b64encode(text.encode()).decode()}


def payload(owner=1, code="print('real-python')", request_id=None):
    return {'owner': owner, 'request_id': request_id or 'p1-' + str(uuid.uuid4()),
            'entrypoint': 'main.py', 'files': {'main.py': file_data(code)}}


class PolicyTests(unittest.TestCase):
    def test_paths_and_encoding(self):
        for name in ('../x.py', '/x.py', 'a//x.py', 'a/../x.py', '.env', 'a/.hidden', 'x\\y.py', 'https://example.test/x.py', 'a/ x.py', 'x.py\x00'):
            with self.subTest(name=name):
                self.assertFalse(policy.valid_path(name))
        self.assertTrue(policy.valid_path('data/train-1.csv'))
        self.assertEqual(policy.manifest({'data/train.csv': file_data('x,y\n1,2')}), {'data/train.csv': file_data('x,y\n1,2')})
        with self.assertRaises(ValueError):
            policy.manifest({'bad.py': {'data': 'not-base64'}})

    def test_quota_and_parent_collisions(self):
        for files in ({'a.py': file_data('x' * (policy.FILE_BYTES + 1))},
                      {f'{i}.txt': file_data('') for i in range(101)},
                      {'x.py': file_data(''), 'x.py/y.py': file_data('')},
                      {'x.html': file_data('<script>bad</script>')},
                      {f'{i}.csv': file_data('x' * policy.FILE_BYTES) for i in range(6)}):
            with self.assertRaises(ValueError):
                policy.manifest(files)

    def test_requirements_are_exact_offline_allowlist(self):
        self.assertEqual(policy.requirements({'requirements.txt': file_data('# approved\nnumpy==2.2.3\nscikit-learn==1.6.1')}), {'numpy': '2.2.3', 'scikit-learn': '1.6.1'})
        for text in ('numpy', 'numpy>=2', 'numpy==0.0.0', '-r other.txt', '--index-url https://example.test', 'thing @ https://example.test/x.whl', 'torch==2.0.0', 'numpy==2.2.3\nnumpy==2.2.3'):
            with self.subTest(text=text), self.assertRaises(ValueError):
                policy.requirements({'requirements.txt': file_data(text)})

    def test_startup_failure_cleans_up_and_pauses(self):
        job = {**payload(), 'id': str(uuid.uuid4())}
        image = 'noventix/python@sha256:' + 'a' * 64
        with mock.patch.object(runner.subprocess, 'run', side_effect=subprocess.TimeoutExpired('docker', 10)), mock.patch.object(runner, 'remove_container') as cleanup:
            with self.assertRaises(runner.CleanupFailure):
                runner.execute(job, image, lambda: False)
            cleanup.assert_called_once_with('noventix-' + job['id'])

    def test_killed_sandbox_is_reported_as_program_error_not_infrastructure(self):
        # A child killed by the pids/cmdline ceiling emits no JSON. That must not
        # read as a runner fault, or the operator would be paged for a user's bug.
        job = {**payload(), 'id': str(uuid.uuid4())}
        image = 'noventix/python@sha256:' + 'a' * 64
        process = mock.Mock()
        process.stdout.fileno.return_value = 0
        process.poll.return_value = 2
        process.wait.return_value = 2
        process.stdin = mock.Mock()
        with mock.patch.object(runner.subprocess, 'run'), mock.patch.object(runner.subprocess, 'Popen', return_value=process), \
                mock.patch.object(runner.selectors, 'DefaultSelector'), mock.patch.object(runner.os, 'read', return_value=b''), \
                mock.patch.object(runner.subprocess, 'check_output', return_value=b'false'), \
                mock.patch.object(runner, 'remove_container'):
            result = runner.execute(job, image, lambda: False)
        self.assertEqual(result['state'], 'program_error')
        self.assertIn('terminated the program', result['stderr'])

    def test_empty_file_map_and_local_metadata_remain_authoritative(self):
        self.assertIn("'files'=>(object)hf_materialize(", PHP)
        self.assertIn("return array_replace($result,['local_id'", PHP)
        frontend = (ROOT / 'public/assets/workspace.js').read_text()
        self.assertIn('files = {...state.files}', frontend)
        self.assertEqual(policy.manifest({}), {})

    def test_container_plan_has_mandatory_isolation_and_no_host_mount(self):
        image = 'noventix/python@sha256:' + 'a' * 64
        command = runner.docker_command(image, 'noventix-' + str(uuid.uuid4()))
        limits = runner.DEFAULT_LIMITS
        for required in ('--runtime=runsc', '--network=none', '--read-only', '--user=65532:65532', '--cap-drop=ALL', '--security-opt=no-new-privileges', '--pids-limit=64', '--memory=%dm' % limits['memory_mb'], '--memory-swap=%dm' % limits['memory_mb'], '--cpus=1', '--ulimit=cpu=%d:%d' % (limits['seconds'], limits['seconds'] + 1), '--pull=never', '--log-driver=none'):
            self.assertIn(required, command)
        for prohibited in ('--privileged', '--volume', '-v', '--mount', '--env-file', '--pid=host', '--network=host'):
            self.assertNotIn(prohibited, command)
        with self.assertRaises(ValueError):
            runner.docker_command('python:latest', 'noventix-' + str(uuid.uuid4()))
        self.assertNotIn('shell=True', (RUNNER / 'server.py').read_text())

    def test_plan_limits_are_clamped_to_the_host_ceiling(self):
        # A caller cannot raise the sandbox's own ceilings by asking for more.
        clamped = runner.job_limits({'limits': {'memory_mb': 999_999, 'cpu_millis': 999_999, 'seconds': 999_999, 'concurrent_runs': 999}})
        self.assertEqual(clamped, {'memory_mb': runner.MAX_MEMORY_MB, 'cpu_millis': runner.MAX_CPU_MILLIS,
                                   'seconds': runner.MAX_SECONDS, 'concurrent_runs': runner.MAX_CONCURRENT})
        image = 'noventix/python@sha256:' + 'a' * 64
        command = runner.docker_command(image, 'noventix-' + str(uuid.uuid4()), clamped)
        self.assertIn('--memory=2048m', command)
        self.assertIn('--cpus=2', command)
        self.assertIn('--ulimit=cpu=120:121', command)
        for invalid in ({'memory_mb': 0, 'cpu_millis': 1000, 'seconds': 10, 'concurrent_runs': 1},
                        {'memory_mb': 512, 'cpu_millis': 1000, 'seconds': 10},
                        {'memory_mb': 512, 'cpu_millis': 1000, 'seconds': 10, 'concurrent_runs': 1, 'extra': 1}):
            with self.subTest(invalid=invalid), self.assertRaises(ValueError):
                runner.job_limits({'limits': invalid})

    def test_sandbox_wall_clock_comes_from_the_plan(self):
        # The sandbox used to stop every program at a fixed 25 s, so a plan that
        # buys more was silently cut short. The runner now sends the plan's
        # ceiling and the sandbox honours it.
        self.assertIn("'seconds': wall_clock", (RUNNER / 'server.py').read_text())
        # The runner's own deadline is a backstop, not the primary cutoff, so
        # the sandbox can still report its timeout with the captured output.
        self.assertIn('> wall_clock + REPORT_GRACE_SECONDS', (RUNNER / 'server.py').read_text())
        bootstrap = (RUNNER / 'bootstrap.py').read_text()
        self.assertIn("wall_clock = request.get('seconds')", bootstrap)
        self.assertIn('time.monotonic() - started > wall_clock', bootstrap)
        self.assertNotIn('time.monotonic() - started > 25', bootstrap)


class WorkerReliabilityTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(dir=ROOT / 'tools')
        self.queue = runner.Queue(Path(self.tmp.name) / 'queue.sqlite')
        self.image = 'noventix/python@sha256:' + 'a' * 64

    def tearDown(self):
        self.tmp.cleanup()

    def run_worker(self, stop, seconds=5):
        with mock.patch.object(runner, 'execute', return_value={'state': 'succeeded', 'stdout': '', 'stderr': '', 'files': {}}):
            thread = threading.Thread(target=runner.worker, args=(self.queue, self.image, stop), daemon=True)
            thread.start()
            thread.join(seconds)
        return thread

    def test_cleanup_failure_is_infrastructure_not_a_program_error(self):
        # A Docker CLI error or timeout means the sandbox's fate is unknown, so
        # it must pause the runner exactly like a failed `docker rm`.
        for failure in (subprocess.CalledProcessError(1, 'docker ps'), subprocess.TimeoutExpired('docker ps', 10)):
            with self.subTest(failure=type(failure).__name__), mock.patch.object(runner.subprocess, 'check_output', side_effect=failure):
                with self.assertRaises(runner.CleanupFailure):
                    runner.remove_container('noventix-' + str(uuid.uuid4()))

    def test_finish_refuses_an_unknown_final_state(self):
        first = self.queue.submit(payload())
        job = self.queue.claim()
        self.assertEqual(job['id'], first['id'])
        self.queue.finish(job, {'state': 'done', 'stdout': 'lost', 'files': {}})
        state = self.queue.state(job['id'], 1)
        self.assertEqual(state['state'], 'infrastructure_error')
        self.assertEqual(state['stdout'], '')

    def test_failed_result_write_does_not_kill_the_worker(self):
        first = self.queue.submit(payload())
        stop = threading.Event()
        with mock.patch.object(self.queue, 'finish', side_effect=RuntimeError('database is locked')):
            thread = self.run_worker(stop, seconds=2)
        # The worker is still waiting for work rather than having died, and the
        # job it could not record reached a terminal state instead of 'running'.
        self.assertTrue(thread.is_alive())
        self.assertFalse(stop.is_set())
        self.assertEqual(self.queue.state(first['id'], 1)['state'], 'infrastructure_error')
        stop.set()
        thread.join(5)
        self.assertFalse(thread.is_alive())

    def test_unusable_queue_pauses_instead_of_accepting_jobs(self):
        self.queue.submit(payload())
        for patches in ({'claim': mock.Mock(side_effect=sqlite3.OperationalError('disk I/O error'))},
                        {'finish': mock.Mock(side_effect=RuntimeError('locked')),
                         'fail': mock.Mock(side_effect=RuntimeError('locked'))}):
            with self.subTest(patches=sorted(patches)):
                stop = threading.Event()
                with mock.patch.multiple(self.queue, **patches):
                    self.run_worker(stop, seconds=2)
                # Paused, so the HTTP layer answers 503 instead of queueing
                # work that can never be claimed or recorded.
                self.assertTrue(stop.is_set())


class QueueTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(dir=ROOT / 'tools')
        self.path = Path(self.tmp.name) / 'queue.sqlite'
        self.queue = runner.Queue(self.path)

    def tearDown(self):
        self.tmp.cleanup()

    def test_dataset_input_spooled_and_results_exclude_original_content(self):
        path = 'datasets/' + 'a' * 32 + '/small.csv'
        request = payload()
        request['files'][path] = file_data('x,y\n1,2\n')
        request['dataset_paths'] = [path]
        first = self.queue.submit(request)
        with self.queue.connect() as db:
            stored = db.execute('SELECT payload FROM jobs WHERE id=?', (first['id'],)).fetchone()[0]
            self.assertNotIn(request['files'][path]['data'], stored)
            self.assertTrue(json.loads(stored)['spooled'])
        snapshot = self.queue.claim()
        self.assertEqual(snapshot['files'][path], request['files'][path])
        self.queue.finish(snapshot, {'state': 'succeeded', 'files': snapshot['files'], 'stdout': '', 'stderr': ''})
        self.assertNotIn(path, self.queue.state(first['id'], 1)['files'])
        self.assertFalse((self.queue.inputs / (first['id'] + '.json')).exists())

    def test_corrupt_spooled_input_fails_closed(self):
        first = self.queue.submit(payload())
        (self.queue.inputs / (first['id'] + '.json')).write_text('{}')
        self.assertIsNone(self.queue.claim())
        self.assertEqual(self.queue.state(first['id'], 1)['state'], 'infrastructure_error')
        self.assertFalse((self.queue.inputs / (first['id'] + '.json')).exists())

    def test_idempotent_snapshot_and_durable_queue(self):
        request = payload()
        first = self.queue.submit(request)
        self.assertEqual(first, self.queue.submit(request))
        self.assertEqual(first, runner.Queue(self.path).submit(request))
        changed = {**request, 'files': {'main.py': file_data('print(2)')}}
        with self.assertRaises(ValueError):
            self.queue.submit(changed)
        with self.queue.connect() as db:
            self.assertEqual(db.execute('SELECT COUNT(*) FROM jobs').fetchone()[0], 1)

    def test_per_owner_concurrency_and_ownership(self):
        first = self.queue.submit(payload())
        with self.assertRaises(OverflowError):
            self.queue.submit(payload())
        other = self.queue.submit(payload(2))
        with self.assertRaises(LookupError):
            self.queue.state(first['id'], 2)
        with self.assertRaises(LookupError):
            self.queue.cancel(first['id'], 2)
        self.assertEqual(self.queue.state(other['id'], 2)['state'], 'queued')

    def test_queued_cancel_does_not_execute(self):
        first = self.queue.submit(payload())
        self.assertEqual(self.queue.cancel(first['id'], 1)['state'], 'cancelled')
        self.assertIsNone(self.queue.claim())
        self.assertEqual(self.queue.submit(payload())['state'], 'queued')

    def test_running_cancel_wins_finish_race_and_stops_other_claims(self):
        first = self.queue.submit(payload())
        job = self.queue.claim()
        self.assertEqual(job['id'], first['id'])
        self.assertIsNone(self.queue.claim())
        self.assertEqual(self.queue.cancel(job['id'], 1)['state'], 'cancelling')
        self.queue.finish(job, {'state': 'succeeded', 'stdout': 'not persisted', 'files': {}})
        state = self.queue.state(job['id'], 1)
        self.assertEqual(state['state'], 'cancelled')
        self.assertEqual(state['stdout'], '')

    def test_cancelled_runs_keep_history_and_free_the_slot(self):
        # The fixed ten-per-minute limit that used to live here was replaced by
        # the plan's simultaneous-run ceiling plus the account's five-hour
        # allowance, which PHP enforces. Cancelling must still free the runner
        # slot while the run stays in history, because that history is what the
        # account allowance counts.
        for _ in range(10):
            job = self.queue.submit(payload())
            self.assertEqual(self.queue.cancel(job['id'], 1)['state'], 'cancelled')
        with self.queue.connect() as db:
            self.assertEqual(db.execute("SELECT COUNT(*) FROM jobs WHERE state='cancelled'").fetchone()[0], 10)
        fresh = self.queue.submit(payload())
        self.assertEqual(fresh['state'], 'queued')

    def test_global_queue_capacity(self):
        for owner in range(1, 33):
            self.queue.submit(payload(owner))
        with self.assertRaises(OverflowError):
            self.queue.submit(payload(33))


class WorkspaceDatabaseTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(dir=ROOT / 'tools')
        self.path = Path(self.tmp.name) / 'app.sqlite'
        self.db = sqlite3.connect(self.path)
        self.db.execute('PRAGMA foreign_keys=ON')
        self.db.executescript(SCHEMA)
        self.db.executemany("INSERT INTO users(phone,name,phone_verified_at) VALUES (?, ?,1)", [('09120000201', 'A'), ('09120000202', 'B')])
        self.files = json.dumps({'main.py': file_data('print(1)')})
        self.db.execute("INSERT INTO workspace_templates(title,instructions,status,files_json,bytes) VALUES ('Exercise','','published',?,8)", (self.files,))
        self.db.execute('INSERT INTO projects(user_id,catalog_index) VALUES (1,-1)')
        self.db.execute("INSERT INTO project_workspaces(project_id,template_id,title,files_json,bytes) VALUES (1,1,'Mine',?,8)", (self.files,))
        self.db.commit()

    def tearDown(self):
        self.db.close()
        self.tmp.cleanup()

    def test_same_project_identity_private_ownership_and_persistence(self):
        query = re.search(r"q\('(SELECT w\.\*,p\.user_id,p\.catalog_index[^']+)'", PHP).group(1)
        self.assertIsNotNone(self.db.execute(query, (1, 1)).fetchone())
        self.assertIsNone(self.db.execute(query, (1, 2)).fetchone())
        self.db.close(); self.db = sqlite3.connect(self.path)
        self.assertEqual(self.db.execute('SELECT files_json FROM project_workspaces WHERE project_id=1').fetchone()[0], self.files)
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM projects').fetchone()[0], 1)

    def test_template_updates_cannot_overwrite_user_copy(self):
        self.db.execute("UPDATE workspace_templates SET files_json='{}',revision=revision+1 WHERE id=1")
        self.assertEqual(self.db.execute('SELECT files_json FROM project_workspaces WHERE project_id=1').fetchone()[0], self.files)
        self.db.execute("UPDATE project_workspaces SET files_json='{}' WHERE project_id=1")
        self.assertEqual(self.db.execute('SELECT revision FROM workspace_templates WHERE id=1').fetchone()[0], 2)

    def test_compare_and_swap_rejects_stale_save(self):
        query = re.search(r"q\('(UPDATE project_workspaces SET files_json=[^']+)'", PHP).group(1)
        self.assertEqual(self.db.execute(query, ('{}', 0, 1, 1)).rowcount, 1)
        self.assertEqual(self.db.execute(query, (self.files, 8, 1, 1)).rowcount, 0)
        self.assertEqual(self.db.execute('SELECT revision,files_json FROM project_workspaces').fetchone(), (2, '{}'))

    def test_delete_restore_and_quota_include_deleted_files(self):
        self.db.execute("UPDATE project_workspaces SET deleted_at=CURRENT_TIMESTAMP WHERE project_id=1")
        query = re.search(r"q\('(SELECT COALESCE\(SUM\(w.bytes\),0\)[^']+)'", PHP).group(1)
        self.assertEqual(self.db.execute(query, (1, 0)).fetchone()[0], 8)
        self.db.execute('UPDATE project_workspaces SET deleted_at=NULL WHERE project_id=1')
        self.assertEqual(self.db.execute('SELECT files_json FROM project_workspaces').fetchone()[0], self.files)

    def test_schema_is_additive_and_reapplicable(self):
        self.db.executescript(SCHEMA)
        self.assertEqual(self.db.execute('SELECT COUNT(*) FROM users').fetchone()[0], 2)
        self.assertEqual(self.db.execute('SELECT files_json FROM project_workspaces').fetchone()[0], self.files)
        self.assertNotRegex(SCHEMA, r'\b(DROP|TRUNCATE)\b')

    def test_api_uses_existing_auth_csrf_and_no_host_execution(self):
        app = (ROOT / 'src/app.php').read_text()
        route = (ROOT / 'src/router.php').read_text()
        self.assertLess(app.index('validate_csrf();', app.index('function handle_post')), app.index("ws_post($path)"))
        self.assertIn('$u=require_user()', PHP)
        self.assertIn('require_admin();', PHP[PHP.index('function ws_template_save'):])
        self.assertIn("if ($path==='dashboard/workspace-templates') {\n        require_admin();", route)
        self.assertNotRegex(PHP, r'\b(exec|shell_exec|system|passthru|proc_open)\(')
        self.assertIn('CURLOPT_FOLLOWLOCATION=>false', PHP)
        self.assertIn('CURLOPT_PROTOCOLS=>CURLPROTO_HTTPS', PHP)
        self.assertIn('Content-Disposition: attachment', PHP)
        self.assertNotIn('extractTo', PHP)
        self.assertIn('getExternalAttributesIndex', PHP)
        self.assertIn('entitlement_quota($plan,\'project_mb\')', PHP)
        self.assertIn('revision=revision+1', PHP)
        self.assertIn('ws_lock_user($userId)', PHP)


@unittest.skipUnless(os.environ.get('NOVENTIX_SANDBOX_TESTS') == '1' and shutil.which('docker'),
                     'NOT TESTED: isolated runner requires a registered staging server with Docker, gVisor and reviewed image')
class SandboxAcceptanceTests(unittest.TestCase):
    def execute(self, code, extra=None):
        job = payload(code=code)
        job['id'] = str(uuid.uuid4())
        job['files'].update(extra or {})
        return runner.execute(job, os.environ['RUNNER_IMAGE'], lambda: False)

    def test_real_python_and_multifile_csv(self):
        result = self.execute("from helper import total\nimport csv\nprint(total([int(r['x']) for r in csv.DictReader(open('data.csv'))]))", {'helper.py': file_data('def total(xs): return sum(xs)\n'), 'data.csv': file_data('x\n2\n3\n')})
        self.assertEqual(result['state'], 'succeeded')
        self.assertEqual(result['stdout'].strip(), '5')

    def test_syntax_and_runtime_tracebacks(self):
        for code, error in [('def invalid(:', 'SyntaxError'), ('print(1/0)', 'ZeroDivisionError')]:
            result = self.execute(code)
            self.assertEqual(result['state'], 'program_error')
            self.assertIn(error, result['stderr'])

    def test_sklearn_training_and_plot_artifact(self):
        code = "import pandas as pd\nfrom sklearn.model_selection import train_test_split\nfrom sklearn.tree import DecisionTreeClassifier\nfrom sklearn.metrics import accuracy_score\nimport matplotlib\nmatplotlib.use('Agg')\nimport matplotlib.pyplot as plt\ndf=pd.read_csv('data.csv')\nx1,x2,y1,y2=train_test_split(df[['x']],df['y'],test_size=.5,random_state=1)\nm=DecisionTreeClassifier(random_state=1).fit(x1,y1)\nprint(accuracy_score(y2,m.predict(x2)))\nplt.plot(df.x,df.y)\nplt.savefig('plot.png')\n"
        result = self.execute(code, {'data.csv': file_data('x,y\n0,0\n1,0\n2,0\n3,1\n4,1\n5,1\n6,1\n7,1\n'), 'requirements.txt': file_data('pandas==2.2.3\nscikit-learn==1.6.1\nmatplotlib==3.10.1\n')})
        self.assertEqual(result['state'], 'succeeded', result.get('stderr'))
        self.assertIn('plot.png', result['files'])
        self.assertGreaterEqual(float(result['stdout'].strip()), 0)

    def test_seaborn_and_matplotlib_show_produce_pngs(self):
        code = "import matplotlib.pyplot as plt\nimport seaborn as sns\nimport sklearn\nfrom sklearn.tree import DecisionTreeClassifier\nmodel=DecisionTreeClassifier(random_state=1).fit([[0],[1],[2],[3]],[0,0,1,1])\nprint(sklearn.__version__, model.predict([[3]])[0])\nplt.figure()\nplt.plot([1,2,3],[2,4,3])\nplt.show()\nplt.figure()\nsns.scatterplot(x=[1,2,3],y=[3,1,4])\nplt.show()\n"
        result = self.execute(code)
        self.assertEqual(result['state'], 'succeeded', result.get('stderr'))
        self.assertIn('1.6.1 1', result['stdout'])
        for name in ('figure-1.png', 'figure-2.png'):
            raw = base64.b64decode(result['files'][name]['data'])
            self.assertTrue(raw.startswith(b'\x89PNG\r\n\x1a\n'))
            self.assertGreater(len(raw), 1000)

    def test_timeout_and_output_cap(self):
        self.assertIn(self.execute('while True: pass')['state'], ('timeout', 'cpu_limit'))
        self.assertEqual(self.execute("while True: print('x'*4096)")['state'], 'output_limit')

    def test_readonly_root_and_absent_host_files(self):
        code = "from pathlib import Path\nassert not Path('/project').exists()\ntry:\n Path('/opt/runner/write-probe.txt').write_text('test')\nexcept OSError:\n print('root-is-readonly')\nelse:\n raise AssertionError('root writable')\n"
        result = self.execute(code)
        self.assertEqual(result['state'], 'succeeded')
        self.assertIn('root-is-readonly', result['stdout'])


if __name__ == '__main__':
    unittest.main()
