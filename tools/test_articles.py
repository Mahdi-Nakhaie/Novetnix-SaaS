import json
import os
import pathlib
import re
import tarfile
import tempfile
import unittest
import xml.etree.ElementTree as ET

from tools import test_release

ROOT = pathlib.Path(__file__).resolve().parent.parent
CONTENT = ROOT / 'content/articles'
BACKUP = pathlib.Path(os.environ.get('NOVENTIX_ARTICLE_BACKUP', ROOT / 'outputs/blog-removal-20261128'))
RETIRED = json.loads((CONTENT / 'retired.json').read_text(encoding='utf-8'))
RETIRED_SLUGS = {item['slug'] for item in RETIRED['articles']}
REMOVAL = (ROOT / 'src/articles.php').read_text(encoding='utf-8')
VIEWS = (ROOT / 'src/views.php').read_text(encoding='utf-8')
ROUTER = (ROOT / 'src/router.php').read_text(encoding='utf-8')
PAYMENTS = (ROOT / 'src/payments.php').read_text(encoding='utf-8')
SEO = (ROOT / 'src/seo.php').read_text(encoding='utf-8')


class ArticleRemovalContentTest(unittest.TestCase):
    def test_the_forty_eight_articles_are_no_longer_published(self):
        self.assertEqual(RETIRED['count'], 48)
        self.assertEqual(len(RETIRED_SLUGS), 48)
        self.assertFalse((CONTENT / 'catalog.json').exists())
        self.assertFalse(list(CONTENT.glob('*.txt')))
        for item in RETIRED['articles']:
            with self.subTest(article=item['slug']):
                self.assertRegex(item['slug'], r'^[a-z0-9-]+$')
                self.assertEqual(item['url'], 'https://noventix.ir/articles/' + item['slug'])
                self.assertRegex(item['sha256'], r'^[a-f0-9]{64}$')
                self.assertGreater(item['bytes'], 0)
                self.assertGreater(item['word_count'], 0)

    def test_the_retired_registry_keeps_no_article_body(self):
        raw = (CONTENT / 'retired.json').read_text(encoding='utf-8')
        self.assertNotIn('```', raw)
        self.assertNotIn('"body"', raw)
        self.assertNotIn('"description"', raw)
        self.assertNotIn('"sources"', raw)
        for item in RETIRED['articles']:
            self.assertEqual(set(item), {'slug', 'url', 'title', 'category', 'bytes', 'sha256', 'word_count'})

    @unittest.skipUnless(BACKUP.is_dir(), 'archival backup not present in this checkout')
    def test_verified_archive_restores_all_bodies_byte_for_byte(self):
        manifest = json.loads((BACKUP / 'manifest.json').read_text(encoding='utf-8'))
        self.assertEqual(manifest['count'], 48)
        self.assertEqual({item['slug'] for item in manifest['articles']}, RETIRED_SLUGS)
        with tempfile.TemporaryDirectory() as directory:
            with tarfile.open(BACKUP / 'articles-content.tar.gz') as archive:
                archive.extractall(directory, filter='data')
            restored = pathlib.Path(directory)
            for item in manifest['articles']:
                with self.subTest(article=item['slug']):
                    path = restored / item['file']
                    self.assertTrue(path.is_file())
                    import hashlib
                    self.assertEqual(hashlib.sha256(path.read_bytes()).hexdigest(), item['sha256'])
            catalog = restored / 'content/articles/catalog.json'
            self.assertTrue(catalog.is_file())
            self.assertEqual(len(json.loads(catalog.read_text(encoding='utf-8'))), 48)
        self.assertTrue((BACKUP / 'restore.sh').is_file())

    def test_public_layouts_no_longer_render_article_cards_or_detail_links(self):
        self.assertNotIn('article_cards(', VIEWS)
        self.assertNotIn('article_card_markup(', VIEWS)
        self.assertNotIn('article-grid', VIEWS)
        self.assertNotIn("linkto('articles/", ROUTER)
        self.assertNotIn("linkto('articles'", PAYMENTS)
        # The blog index itself stays reachable, and only that index.
        self.assertIn("linkto('articles','مقاله‌های آموزشی')", VIEWS)
        self.assertIn("$mainNav=[''=>'خانه','courses'=>'دوره‌ها','articles'=>'مقاله‌ها'", VIEWS)

    def test_the_blog_index_has_a_real_empty_state(self):
        self.assertIn('articles-empty', REMOVAL)
        self.assertIn('نسخهٔ قبلی مقاله‌ها برای بازبینی محتوایی از انتشار خارج شده', REMOVAL)
        self.assertIn('head_page(\'مقاله‌ها\'', REMOVAL)
        self.assertIn('linkto(\'courses\'', REMOVAL)
        self.assertIn('linkto(\'projects\'', REMOVAL)
        self.assertIn('linkto(\'glossary\'', REMOVAL)

    def test_removed_urls_are_answered_with_gone_and_unknown_ones_with_404(self):
        self.assertIn('retired_article_slug($articleMatch[1])', ROUTER)
        self.assertIn('page_gone()', ROUTER)
        self.assertIn('http_response_code(410)', VIEWS)
        self.assertIn('NOVENTIX / GONE', VIEWS)

    def test_sitemap_builder_skips_an_empty_blog(self):
        self.assertIn('if (count(articles())>0)', SEO)
        self.assertIn("$paths[]='articles'", SEO)
        self.assertIn("if ($path==='articles') return count(articles())>0;", SEO)


class ArticleRemovalHttpTest(unittest.TestCase):
    @classmethod
    def setUpClass(cls):
        test_release.ReleaseHttpTest.setUpClass()
        cls.base = test_release.ReleaseHttpTest.base

    @classmethod
    def tearDownClass(cls):
        test_release.ReleaseHttpTest.tearDownClass()

    def test_blog_index_is_an_empty_state_and_not_indexable(self):
        client = test_release.Client(self.base)
        status, headers, text = client.request('/articles')
        self.assertEqual(status, 200)
        head = test_release.Head(text)
        self.assertEqual(head.h1, 1)
        self.assertEqual(head.meta['robots'], 'noindex,follow')
        self.assertIn('noindex', headers.get('X-Robots-Tag', ''))
        self.assertIsNone(head.canonical)
        self.assertIn('articles-empty', text)
        self.assertIn('empty-state', text)
        self.assertNotIn('<article class="article-card"', text)
        self.assertNotIn('href="/articles/', text)
        for destination in ('/courses', '/projects', '/glossary'):
            self.assertIn('href="' + destination + '"', text)
        for item in RETIRED['articles']:
            self.assertNotIn(item['title'], text)

    def test_every_retired_url_is_410_without_the_old_content(self):
        client = test_release.Client(self.base)
        for item in RETIRED['articles']:
            with self.subTest(article=item['slug']):
                path = '/articles/' + item['slug']
                status, headers, text = client.request(path)
                self.assertEqual(status, 410)
                self.assertIn('noindex', headers.get('X-Robots-Tag', ''))
                head = test_release.Head(text)
                self.assertEqual(head.h1, 1)
                self.assertEqual(head.meta['robots'], 'noindex,follow')
                self.assertIsNone(head.canonical)
                self.assertNotIn(item['title'], text)
                self.assertIn('NOVENTIX / GONE', text)
                self.assertIn('410', text)

    def test_unknown_article_url_still_404s(self):
        client = test_release.Client(self.base)
        for path in ('/articles/not-a-real-article', '/articles/ai-foundation', '/articles/ai-foundations/extra'):
            with self.subTest(path=path):
                status, headers, text = client.request(path)
                self.assertEqual(status, 404)
                self.assertIn('noindex', headers.get('X-Robots-Tag', ''))
                self.assertIsNone(test_release.Head(text).canonical)

    def test_sitemap_has_no_removed_or_empty_blog_urls_and_every_url_resolves(self):
        client = test_release.Client(self.base)
        status, _, xml = client.request('/sitemap.xml')
        self.assertEqual(status, 200)
        urls = [node.text for node in ET.fromstring(xml).iter('{http://www.sitemaps.org/schemas/sitemap/0.9}loc')]
        self.assertEqual(len(urls), len(set(urls)))
        self.assertTrue(all(url.startswith('https://release.invalid/') for url in urls))
        self.assertNotIn('https://release.invalid/articles', urls)
        for slug in RETIRED_SLUGS:
            self.assertNotIn('https://release.invalid/articles/' + slug, urls)
        for url in urls:
            path = '/' + url.split('https://release.invalid/', 1)[1]
            with self.subTest(path=path):
                page_status, headers, page = client.request(path)
                self.assertEqual(page_status, 200)
                head = test_release.Head(page)
                self.assertEqual(head.canonical, url)
                self.assertEqual(head.meta['robots'], 'index,follow')
                self.assertNotIn('noindex', headers.get('X-Robots-Tag', ''))
                self.assertNotIn('href="/articles/', page)

    def test_public_pages_do_not_link_to_removed_articles(self):
        client = test_release.Client(self.base)
        for path in ('', 'courses', 'courses/all', 'projects', 'about', 'contact', 'terms', 'privacy', 'glossary', 'articles', 'project/12', 'project/47'):
            with self.subTest(path=path):
                status, _, text = client.request('/' + path)
                self.assertEqual(status, 200)
                self.assertNotIn('href="/articles/', text)
                self.assertNotIn('<article class="article-card"', text)
                for slug in RETIRED_SLUGS:
                    self.assertNotIn('/articles/' + slug, text)

    def test_home_no_longer_advertises_an_article_grid(self):
        client = test_release.Client(self.base)
        status, _, home = client.request('/')
        self.assertEqual(status, 200)
        self.assertNotIn('article-grid', home)
        self.assertNotIn('lp-articles-title', home)
        self.assertNotIn('class="article-card', home)
        self.assertIn('href="/projects"', home)
        self.assertIn('href="/courses"', home)

    def test_robots_points_to_the_live_sitemap_and_blocks_private_areas(self):
        client = test_release.Client(self.base)
        status, _, text = client.request('/robots.txt')
        self.assertEqual(status, 200)
        self.assertIn('Sitemap: https://release.invalid/sitemap.xml', text)
        for private in ('/dashboard', '/workspace', '/login', '/verify', '/auth'):
            self.assertIn('Disallow: ' + private, text)
        self.assertNotIn('/articles/', text)


if __name__ == '__main__':
    unittest.main()
