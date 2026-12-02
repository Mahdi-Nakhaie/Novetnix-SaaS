"""Focused tests for the runner's admission, limit and session-directory rules.

These exercise the runner's own code (no Docker, no sandbox): the values it
accepts from the backend, the capacity gate it applies before a sandbox starts,
and the directory a `cd` reports back. Run with:

    python3 -I -m unittest discover -s services/python-runner/tests
"""

import base64
import json
import sys
import tempfile
import unittest
from pathlib import Path

RUNNER = Path(__file__).resolve().parents[1]
sys.path.insert(0, str(RUNNER))

import bootstrap  # noqa: E402
import server  # noqa: E402


def job(request_id='p7-0b6a0e0e-1111-4111-8111-111111111111', owner=7, limits=None):
    payload = {
        'owner': owner,
        'request_id': request_id,
        'entrypoint': 'main.py',
        'dataset_paths': [],
        'files': {'main.py': {'kind': 'file', 'data': base64.b64encode(b'print(1)').decode()}},
    }
    if limits is not None:
        payload['limits'] = limits
    return payload


class ManifestTest(unittest.TestCase):
    """A notebook the workspace stores must not make a payload invalid.

    The workspace has kept .ipynb files since notebooks existed, but the
    runner's allow-list did not include the extension, so one saved notebook
    refused every run and every kernel start in that project as a bad request.
    """

    def test_a_saved_notebook_is_accepted_and_kept(self):
        notebook = json.dumps({'cells': [], 'metadata': {}, 'nbformat': 4,
                               'nbformat_minor': 5}).encode()
        clean = server.manifest({
            'main.py': {'kind': 'file', 'data': base64.b64encode(b'print(1)').decode()},
            'analysis.ipynb': {'kind': 'file', 'data': base64.b64encode(notebook).decode()},
        })
        self.assertEqual(clean['analysis.ipynb']['kind'], 'file')
        self.assertEqual(base64.b64decode(clean['analysis.ipynb']['data']), notebook)


class JobLimitsTest(unittest.TestCase):
    def test_defaults_apply_when_the_backend_sends_none(self):
        self.assertEqual(server.job_limits({}), server.DEFAULT_LIMITS)

    def test_values_above_the_host_ceiling_are_clamped(self):
        limits = server.job_limits({'limits': {'memory_mb': 65536, 'cpu_millis': 64000,
                                               'seconds': 86400, 'concurrent_runs': 64}})
        self.assertEqual(limits, {'memory_mb': server.MAX_MEMORY_MB, 'cpu_millis': server.MAX_CPU_MILLIS,
                                  'seconds': server.MAX_SECONDS, 'concurrent_runs': server.MAX_CONCURRENT})

    def test_a_value_inside_the_ceiling_is_kept_as_sent(self):
        limits = server.job_limits({'limits': {'memory_mb': 256, 'cpu_millis': 1000,
                                               'seconds': 10, 'concurrent_runs': 1}})
        self.assertEqual(limits['seconds'], 10)
        self.assertEqual(limits['memory_mb'], 256)

    def test_malformed_limits_are_refused(self):
        for bad in ({'seconds': 10}, {'memory_mb': 256, 'cpu_millis': 1000, 'seconds': 0, 'concurrent_runs': 1},
                    {'memory_mb': True, 'cpu_millis': 1000, 'seconds': 10, 'concurrent_runs': 1},
                    {'memory_mb': '256', 'cpu_millis': 1000, 'seconds': 10, 'concurrent_runs': 1},
                    'seconds=10'):
            with self.subTest(bad=bad), self.assertRaises(ValueError):
                server.job_limits({'limits': bad})


class AdmissionTest(unittest.TestCase):
    def test_active_count_is_the_first_ceiling(self):
        gate = server.Admission(1, 2048, 2000)
        self.assertTrue(gate.admit('a', {'memory_mb': 256, 'cpu_millis': 1000}))
        self.assertFalse(gate.admit('b', {'memory_mb': 256, 'cpu_millis': 1000}))
        gate.release('a')
        self.assertTrue(gate.admit('b', {'memory_mb': 256, 'cpu_millis': 1000}))

    def test_memory_budget_keeps_two_large_jobs_apart(self):
        gate = server.Admission(4, 2048, 2000)
        self.assertTrue(gate.admit('pro-a', {'memory_mb': 2048, 'cpu_millis': 2000}))
        self.assertFalse(gate.admit('pro-b', {'memory_mb': 2048, 'cpu_millis': 2000}))

    def test_cpu_budget_is_independent_of_memory(self):
        gate = server.Admission(4, 4096, 2000)
        self.assertTrue(gate.admit('a', {'memory_mb': 256, 'cpu_millis': 1000}))
        self.assertTrue(gate.admit('b', {'memory_mb': 256, 'cpu_millis': 1000}))
        self.assertFalse(gate.admit('c', {'memory_mb': 256, 'cpu_millis': 1000}))

    def test_the_same_job_is_never_admitted_twice(self):
        gate = server.Admission(4, 2048, 2000)
        self.assertTrue(gate.admit('a', {'memory_mb': 256, 'cpu_millis': 1000}))
        self.assertFalse(gate.admit('a', {'memory_mb': 256, 'cpu_millis': 1000}))

    def test_release_of_an_unknown_job_is_harmless(self):
        gate = server.Admission(1, 2048, 2000)
        gate.release('never-admitted')
        self.assertTrue(gate.admit('a', {'memory_mb': 256, 'cpu_millis': 1000}))


class QueueTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.path = str(Path(self.dir.name) / 'queue.sqlite')
        self.queue = server.Queue(self.path, server.Admission(4, 2048, 2000))

    def tearDown(self):
        self.dir.cleanup()

    def test_a_job_is_claimed_once_and_keeps_its_limits(self):
        submitted = self.queue.submit(job(limits={'memory_mb': 256, 'cpu_millis': 1000,
                                                  'seconds': 10, 'concurrent_runs': 1}))
        claimed = self.queue.claim()
        self.assertEqual(claimed['id'], submitted['id'])
        self.assertEqual(claimed['limits']['seconds'], 10)
        self.assertIsNone(self.queue.claim())

    def test_a_repeated_request_id_is_the_same_job(self):
        first = self.queue.submit(job())
        again = self.queue.submit(job())
        self.assertEqual(first['id'], again['id'])

    def test_a_notebook_entry_belongs_to_its_own_assessment_only(self):
        """A notebook is graded by reading its cells, never started as a script.

        The runner accepts it as an entry only when the payload is an
        assessment of the project that declares that notebook; a plain run, a
        foreign notebook name and main.py for a notebook project are refused.
        """
        notebook = base64.b64encode(json.dumps({'cells': [], 'metadata': {}, 'nbformat': 4, 'nbformat_minor': 5}).encode()).decode()
        files = {'image_processing.ipynb': {'kind': 'file', 'data': notebook},
                 'main.py': {'kind': 'file', 'data': base64.b64encode(b'print(1)').decode()}}
        spec = {'key': 'img-resize', 'version': server.grading.version()}

        def payload(entry, request_id, assessment=None):
            body = {'owner': 7, 'request_id': request_id, 'entrypoint': entry, 'files': files, 'dataset_paths': []}
            if assessment is not None:
                body['assessment'] = assessment
            return body

        with self.assertRaises(ValueError):
            self.queue.submit(payload('image_processing.ipynb', 'p7-0b6a0e0e-2222-4222-8222-222222222222'))
        with self.assertRaises(ValueError):
            self.queue.submit(payload('analysis.ipynb', 'p7-0b6a0e0e-3333-4333-8333-333333333333', spec))
        accepted = self.queue.submit(payload('image_processing.ipynb', 'p7-0b6a0e0e-4444-4444-8444-444444444444', spec))
        self.assertTrue(accepted['id'])
        with self.assertRaises(ValueError):
            self.queue.submit(payload('main.py', 'p7-0b6a0e0e-5555-4555-8555-555555555555', spec))
        # A project created before its subject moved to a notebook has no
        # notebook file, so its assessment still runs main.py.
        legacy = payload('main.py', 'p8-0b6a0e0e-6666-4666-8666-666666666666', spec)
        legacy['owner'] = 8
        legacy['files'] = {'main.py': files['main.py']}
        self.assertTrue(self.queue.submit(legacy)['id'])

    def test_a_reused_request_id_with_other_files_is_refused(self):
        self.queue.submit(job())
        with self.assertRaises(ValueError):
            self.queue.submit(job(limits={'memory_mb': 256, 'cpu_millis': 1000,
                                          'seconds': 20, 'concurrent_runs': 1}))

    def test_per_owner_concurrency_is_enforced(self):
        self.queue.submit(job(owner=7, request_id='p7-0b6a0e0e-1111-4111-8111-111111111111'))
        with self.assertRaises(server.OwnerCapacityError):
            self.queue.submit(job(owner=7, request_id='p7-0b6a0e0e-2222-4222-8222-222222222222'))
        # Another account is unaffected by that owner's slot.
        other = self.queue.submit(job(owner=8, request_id='p8-0b6a0e0e-3333-4333-8333-333333333333'))
        self.assertEqual(other['state'], 'queued')

    def test_an_owner_gets_the_slot_back_when_their_job_ends(self):
        first = self.queue.submit(job(owner=7))
        self.queue.claim()
        self.queue.finish({'id': first['id'], 'dataset_paths': []},
                          {'state': 'succeeded', 'stdout': '1', 'stderr': '', 'files': {}})
        self.queue.admission.release(first['id'])
        second = self.queue.submit(job(owner=7, request_id='p7-0b6a0e0e-4444-4444-8444-444444444444'))
        self.assertEqual(second['state'], 'queued')

    def test_capacity_gate_skips_a_job_that_does_not_fit(self):
        self.queue = server.Queue(self.path, server.Admission(2, 2048, 2000))
        big = self.queue.submit(job(owner=7, request_id='p7-0b6a0e0e-1111-4111-8111-111111111111',
                                    limits={'memory_mb': 2048, 'cpu_millis': 2000,
                                            'seconds': 60, 'concurrent_runs': 1}))
        small = self.queue.submit(job(owner=8, request_id='p8-0b6a0e0e-2222-4222-8222-222222222222',
                                      limits={'memory_mb': 256, 'cpu_millis': 1000,
                                              'seconds': 10, 'concurrent_runs': 1}))
        claimed = self.queue.claim()
        self.assertEqual(claimed['id'], big['id'])
        # The big job now holds the whole memory budget, so the small one stays
        # queued instead of being started over the host's ceiling.
        self.assertIsNone(self.queue.claim())
        self.assertEqual(self.queue.state(small['id'], 8)['state'], 'queued')
        self.queue.admission.release(big['id'])
        self.queue.finish({'id': big['id'], 'dataset_paths': []},
                          {'state': 'succeeded', 'stdout': '', 'stderr': '', 'files': {}})
        self.assertEqual(self.queue.claim()['id'], small['id'])

    def test_a_smaller_job_behind_a_blocked_one_still_runs(self):
        self.queue = server.Queue(self.path, server.Admission(2, 512, 2000))
        held = self.queue.submit(job(owner=7, request_id='p7-0b6a0e0e-1111-4111-8111-111111111111',
                                     limits={'memory_mb': 512, 'cpu_millis': 1000,
                                             'seconds': 60, 'concurrent_runs': 1}))
        waiting = self.queue.submit(job(owner=8, request_id='p8-0b6a0e0e-2222-4222-8222-222222222222',
                                        limits={'memory_mb': 512, 'cpu_millis': 1000,
                                                'seconds': 10, 'concurrent_runs': 1}))
        self.assertEqual(self.queue.claim()['id'], held['id'])
        # The head job is already running; the one behind it does not fit yet.
        self.assertIsNone(self.queue.claim())
        self.assertEqual(self.queue.state(waiting['id'], 8)['state'], 'queued')

    def test_cancelling_a_queued_job_hands_nothing_to_a_worker(self):
        submitted = self.queue.submit(job())
        self.queue.cancel(submitted['id'], 7)
        self.assertIsNone(self.queue.claim())

    def test_an_unreadable_payload_is_closed_as_a_runner_fault(self):
        submitted = self.queue.submit(job())
        (self.queue.inputs / (submitted['id'] + '.json')).write_bytes(b'{}')
        self.assertIsNone(self.queue.claim())
        self.assertEqual(self.queue.state(submitted['id'], 7)['state'], 'infrastructure_error')


class SandboxCwdTest(unittest.TestCase):
    def setUp(self):
        self.dir = tempfile.TemporaryDirectory()
        self.file = Path(self.dir.name) / 'cwd'

    def tearDown(self):
        self.dir.cleanup()

    def write(self, payload):
        self.file.write_text(payload if isinstance(payload, str) else json.dumps(payload), encoding='utf-8')

    def test_a_project_relative_directory_is_reported(self):
        self.write({'cwd': 'datasets/course'})
        self.assertEqual(bootstrap.sandbox_cwd(self.file), 'datasets/course')

    def test_the_project_root_is_the_empty_string(self):
        self.write({'cwd': ''})
        self.assertEqual(bootstrap.sandbox_cwd(self.file), '')

    def test_a_path_outside_the_project_is_dropped(self):
        for value in ('../etc', '/etc', 'lib/../../x', '.hidden', 'a//b'):
            with self.subTest(value=value):
                self.write({'cwd': value})
                self.assertIsNone(bootstrap.sandbox_cwd(self.file))

    def test_missing_or_malformed_state_is_ignored(self):
        self.assertIsNone(bootstrap.sandbox_cwd(self.file))
        self.write('not json')
        self.assertIsNone(bootstrap.sandbox_cwd(self.file))
        self.write({'cwd': 5})
        self.assertIsNone(bootstrap.sandbox_cwd(self.file))
        self.write(['datasets'])
        self.assertIsNone(bootstrap.sandbox_cwd(self.file))


class DockerCommandTest(unittest.TestCase):
    IMAGE = 'noventix-runner@sha256:' + 'a' * 64

    def test_the_sandbox_is_isolated_and_pinned(self):
        command = ' '.join(server.docker_command(self.IMAGE, 'noventix-0b6a0e0e-1111-4111-8111-111111111111'))
        for flag in ('--runtime=runsc', '--network=none', '--read-only', '--cap-drop=ALL',
                     '--security-opt=no-new-privileges', '--pids-limit=64', '--user=65532:65532',
                     '--pull=never', '--memory-swap=', '--cgroupns=private'):
            self.assertIn(flag, command)

    def test_an_unpinned_image_is_refused(self):
        with self.assertRaises(ValueError):
            server.docker_command('noventix-runner:latest', 'noventix-0b6a0e0e-1111-4111-8111-111111111111')

    def test_the_cpu_ulimit_follows_the_wall_clock(self):
        command = server.docker_command(self.IMAGE, 'noventix-0b6a0e0e-1111-4111-8111-111111111111',
                                        {'memory_mb': 256, 'cpu_millis': 1000, 'seconds': 10, 'concurrent_runs': 1})
        self.assertIn('--ulimit=cpu=10:11', command)


if __name__ == '__main__':
    unittest.main()
