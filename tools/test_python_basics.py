import json
import pathlib
import shutil
import subprocess
import unittest
import xml.etree.ElementTree as ET

from tools import test_learning_projects, test_release

grading = test_learning_projects.grading
ROOT = pathlib.Path(__file__).resolve().parents[1]
PROJECTS = json.loads((ROOT / 'curriculum/catalog.json').read_text())
RETIRED = json.loads((ROOT / 'content/articles/retired.json').read_text())
RETIRED_SLUGS = {item['slug'] for item in RETIRED['articles']}
BEGINNERS = [p for p in PROJECTS if p['key'].startswith('py-')]
TOKEN = 'ac80Ad6zRSLvvfcYFAMfV2JVVj8rUKlz49RpTpzwv70'


class BeginnerContentTests(unittest.TestCase):
    def test_every_project_has_specific_guidance_and_transfer(self):
        guidance = json.loads((ROOT / 'curriculum/project-guidance.json').read_text())
        self.assertEqual(set(guidance), {p['key'] for p in PROJECTS})
        self.assertEqual(len({v[0] for v in guidance.values()}), 100)
        self.assertTrue(all(len(v) == 2 and all(len(t) > 45 for t in v) for v in guidance.values()))

    def test_assessment_names_the_catalog_criteria_in_order(self):
        # The report shows the challenge's own criteria, in the order the
        # catalogue declares them, and never a placeholder such as "معیار ۲".
        def wrong(job, image, cancelled):
            return {'state': 'succeeded', 'stdout': '', 'stderr': '', 'files': {'result.json': grading.pack('{}')}}
        for project in PROJECTS:
            result = grading.grade({'id': project['key'], 'files': {}, 'assessment': {'key': project['key'], 'version': grading.version()}}, wrong, None, lambda: False)
            checks = result['assessment']['checks']
            self.assertEqual([check['name'] for check in checks], project['criteria'])
            self.assertEqual([check['id'] for check in checks], ['c%d' % (index + 1) for index in range(len(checks))])
            self.assertEqual([check['order'] for check in checks], list(range(1, len(checks) + 1)))
            self.assertFalse(any(check['name'].startswith('معیار ') for check in checks))
            # The first criterion fails on an empty answer; the rest are not run.
            self.assertFalse(checks[0]['passed'])
            self.assertTrue(all(check['passed'] is None for check in checks[1:]))

    def test_a_failed_criterion_stops_the_rest(self):
        cases = grading.cases('py-hello', 1)
        broken = [{'name': 'x'}, {'message': 'wrong'}]
        runs = [(cases[0][0], cases[0][1], {'state': 'succeeded', 'stdout': '', 'stderr': '', 'files': {'result.json': grading.pack('{}')}}, {})]
        checks = grading.beginner_criteria('py-hello', runs, 3)
        self.assertFalse(checks[0]['passed'])
        self.assertEqual([check['passed'] for check in checks[1:]], [None, None])

    def test_exact_counts_order_and_prerequisites(self):
        self.assertEqual((len(PROJECTS), len(BEGINNERS)), (100, 48))
        # The 24 projects that used to open with a python-basics lesson: their
        # order and starter shape are unchanged, and the article they pointed
        # at is now only a retired-registry entry.
        for index, project in enumerate(BEGINNERS[:24], 12):
            with self.subTest(project=project['key']):
                self.assertEqual(len(project['prerequisite_articles']), 1)
                # The prerequisite article was withdrawn from publication; the
                # project keeps its learning order but must not point at a live
                # article route. The retired registry is the only owner of it.
                self.assertIn(project['prerequisite_articles'][0], RETIRED_SLUGS)
                self.assertTrue(project['prerequisites'])
                self.assertEqual(project['level'], 'از صفر')
                self.assertTrue(project['input'].startswith('request.json:'))
                self.assertTrue((ROOT / 'curriculum/solutions' / (project['key']+'.py')).is_file())

    def test_new_beginner_projects_have_multiple_non_example_cases(self):
        for project in BEGINNERS:
            with self.subTest(project=project['key']):
                cases = grading.cases(project['key'], 123)
                self.assertGreaterEqual(len(cases), 3)
                self.assertTrue(any(payload != project['example']['input'] for payload, expected in cases))
                for payload, expected in cases:
                    self.assertFalse(grading.validate(project['key'], payload, {}, expected, {}))

    def test_booleans_are_not_numbers_and_wrong_types_fail(self):
        self.assertTrue(grading.close({'passed': True}, {'passed': True}))
        self.assertFalse(grading.close({'passed': 1}, {'passed': True}))
        self.assertFalse(grading.close({'passed': 'true'}, {'passed': True}))
        self.assertFalse(grading.close({'total': True}, {'total': 1}))

    @unittest.skipUnless(shutil.which('php'), 'PHP CLI required')
    def test_php_and_python_assessment_versions_match(self):
        code = 'require '+json.dumps(str(ROOT / 'src/data.php'))+'; require '+json.dumps(str(ROOT / 'src/learning_projects.php'))+'; echo lp_version();'
        result = subprocess.check_output(['php', '-r', code], text=True)
        self.assertEqual(result, grading.version())


class BeginnerHttpTests(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        test_release.ReleaseHttpTest.setUpClass()
        cls.base = test_release.ReleaseHttpTest.base

    @classmethod
    def tearDownClass(cls):
        test_release.ReleaseHttpTest.tearDownClass()

    def test_every_project_explains_craft_and_has_native_help(self):
        client = test_release.Client(self.base)
        for index in range(len(PROJECTS)):
            status, _, source = client.request('/project/'+str(index))
            self.assertEqual(status, 200)
            for label in ('هدف این پروژه', 'مسیر انجام پروژه', 'ورودی و خروجی', 'معیارهای موفقیت', 'تمرین انتقال'):
                self.assertIn(label, source)
            self.assertIn('<details class="lp-block lp-hints">', source)
            self.assertIn('/assets/learning-projects.css?v=4', source)

    def test_beginner_projects_are_public_and_do_not_link_to_retired_articles(self):
        client = test_release.Client(self.base)
        article_index = client.request('/articles')[2]
        project_index = client.request('/projects')[2]
        self.assertNotIn('href="/articles/', article_index)
        self.assertNotIn('article-card', article_index)
        # Every beginner project stays public and none of them links to the
        # withdrawn article that used to sit beside it.
        for index, project in enumerate(BEGINNERS, 12):
            with self.subTest(project=project['key']):
                self.assertIn('/project/'+str(index), project_index)
                status, _, source = client.request('/project/'+str(index))
                self.assertEqual(status, 200)
                self.assertEqual(test_release.Head(source).meta['robots'], 'index,follow')
                self.assertIn(project['title'], source)
                for slug in project['prerequisite_articles']:
                    self.assertNotIn('/articles/'+slug, source)
        # The 24 projects that were introduced with a python-basics lesson keep
        # their learning-order prerequisite card, now fed only by the project's
        # own data rather than by a link to the withdrawn article.
        for index, project in enumerate(BEGINNERS[:24], 12):
            with self.subTest(project=project['key']):
                status, _, source = client.request('/project/'+str(index))
                self.assertEqual(status, 200)
                self.assertIn('<span class="lp-block-label">پیش‌نیاز</span>', source)

    def test_verification_is_in_document_head_and_sitemap_includes_every_live_page(self):
        client = test_release.Client(self.base)
        for path in ('/', '/articles', '/projects', '/project/12'):
            source = client.request(path)[2]
            head = source.split('</head>', 1)[0]
            self.assertEqual(test_release.Head(source).meta['google-site-verification'], TOKEN)
            self.assertEqual(head.count('name="google-site-verification"'), 1)
        status, _, xml = client.request('/sitemap.xml')
        self.assertEqual(status, 200)
        paths = {node.text for node in ET.fromstring(xml).iter('{http://www.sitemaps.org/schemas/sitemap/0.9}loc')}
        self.assertNotIn('https://release.invalid/articles', paths)
        for index in range(len(PROJECTS)):
            self.assertIn('https://release.invalid/project/'+str(index), paths)

    def test_beginner_starter_is_private_and_does_not_expose_grading_material(self):
        client = test_release.Client(self.base)
        test_release.ReleaseHttpTest.register(self, client, '09990000661')
        status, headers, _ = client.post('/projects/start', {'index': '12'})
        self.assertEqual(status, 303)
        self.assertRegex(headers['Location'], r'^/dashboard/workspace/[1-9][0-9]*$')
        project_id = headers['Location'].rsplit('/', 1)[-1]
        state = json.loads(client.request('/workspace/data?id='+project_id)[2])
        self.assertEqual(set(state['files']), {'main.py', 'request.json'})
        self.assertNotIn('beginner_cases.json', json.dumps(state))
        other = test_release.Client(self.base)
        test_release.ReleaseHttpTest.register(self, other, '09990000662')
        self.assertNotEqual(other.request('/workspace/data?id='+project_id)[0], 200)


if __name__ == '__main__':
    unittest.main()
