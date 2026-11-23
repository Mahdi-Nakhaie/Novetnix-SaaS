import concurrent.futures
import json
import os
from pathlib import Path
import shutil
import sqlite3
import subprocess
import tempfile
import unittest

ROOT = Path(__file__).resolve().parent.parent
PHP = os.environ.get('PHP_BIN') or shutil.which('php')
AUTHORITY = 'A' + '0' * 35


@unittest.skipUnless(PHP, 'PHP runtime unavailable')
class PaymentTests(unittest.TestCase):
    def setUp(self):
        self.tmp = tempfile.TemporaryDirectory(dir=ROOT / 'tools')
        self.path = Path(self.tmp.name) / 'payments.sqlite'
        with sqlite3.connect(self.path) as db:
            db.executescript((ROOT / 'database/schema.sqlite.sql').read_text())
            db.execute("INSERT INTO users(phone,name,phone_verified_at) VALUES ('09120000901','Buyer',1)")
            db.execute("INSERT INTO users(phone,name,phone_verified_at) VALUES ('09120000902','Other',1)")
            db.execute("INSERT INTO courses(slug,title,description,status) VALUES ('data-analysis','Data','Published course','published')")
            db.execute("INSERT INTO lessons(course_id,title,content,position,status) VALUES (1,'Data lesson','Lesson content',1,'published')")

    def tearDown(self):
        self.tmp.cleanup()

    def run_php(self, action, response=None, post=None, query=None):
        fixture = {'path': str(self.path), 'root': str(ROOT), 'response': response or {},
                   'post': post or {}, 'query': query or {}}
        script = r'''
namespace PaymentFixture;
use \PDO;
use \RuntimeException;
use \Throwable;
$f=json_decode(stream_get_contents(STDIN),true);
require $f['root'].'/src/app.php';
$db=new PDO('sqlite:'.$f['path']);
$db->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE,PDO::FETCH_ASSOC);
$db->exec('PRAGMA foreign_keys=ON');
$db->exec('PRAGMA busy_timeout=10000');
$out=[];
function db() { return $GLOBALS['db']; }
function q($sql,$params=[]) { $s=db()->prepare($sql); $s->execute($params); return $s; }
function config_value($key,$default=null) { return ['PAYMENT_BASE_URL'=>'https://shop.example.test','ZARINPAL_MERCHANT_ID'=>'synthetic-test-merchant'][$key] ?? $default; }
function curl_init($url) { $GLOBALS['out']['url']=$url; return 1; }
function curl_setopt_array($handle,$options) { $GLOBALS['options']=$options; $GLOBALS['out']['payload']=json_decode($options[CURLOPT_POSTFIELDS],true); }
function curl_exec($handle) { if (!empty($GLOBALS['f']['response']['transport_failure'])) return false; $body=json_encode($GLOBALS['f']['response']); return ($GLOBALS['options'][CURLOPT_WRITEFUNCTION])(1,$body)===strlen($body); }
function curl_getinfo($handle,$key) { return 200; }
function curl_close($handle) {}
function header($header) { $GLOBALS['out']['header']=$header; }
function flash($message,$kind='success') { $GLOBALS['out']['message']=$message; }
function redirect($path) { $GLOBALS['out']['redirect']=$path; exit; }
register_shutdown_function(function() { echo json_encode($GLOBALS['out']); });
$source=file_get_contents($f['root'].'/src/payments.php');
$source=preg_replace('/^<\?php\s*declare\(strict_types=1\);/','',$source);
eval('namespace PaymentFixture; use \\PDO; use \\Throwable; use \\RuntimeException; '.$source);
$_POST=$f['post']; $_GET=$f['query'];
'''
        proc = subprocess.run([PHP, '-r', script + '\n' + action], input=json.dumps(fixture),
                              text=True, capture_output=True, timeout=30)
        self.assertEqual(proc.returncode, 0, proc.stderr)
        return json.loads(proc.stdout)

    def order(self, key='a' * 32, authority=AUTHORITY):
        with sqlite3.connect(self.path) as db:
            cursor = db.execute("INSERT INTO payment_orders(user_id,plan,amount_rial,request_key,authority,status) VALUES (1,'pro',89900000,?,?,'pending')", (key, authority))
            return cursor.lastrowid

    def scalar(self, sql):
        with sqlite3.connect(self.path) as db:
            return db.execute(sql).fetchone()[0]

    def test_retired_plans_cannot_be_sold(self):
        # A retired plan id is not purchasable at all, so the guard refuses it
        # before any order row or gateway call exists.
        out = self.run_php("$out['allowed']=array_map('plan_is_purchasable',['free','bronze','silver','gold','titanium','pro','nonsense']);")
        self.assertEqual(out['allowed'], [False, False, False, False, False, True, False])
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM payment_orders'), 0)

    def test_pro_is_sold_even_with_no_published_courses(self):
        # A plan sells its own capabilities; it never bundles a course.
        with sqlite3.connect(self.path) as db:
            db.execute("UPDATE courses SET status='draft'")
        out = self.run_php("payment_start(['id'=>1,'phone'=>'09120000901']);", post={'plan': 'pro', 'request_key': 'e' * 32})
        self.assertIn('url', out)
        self.assertEqual(self.scalar("SELECT amount_rial FROM payment_orders WHERE plan='pro'"), 89900000)
        self.assertEqual(self.scalar("SELECT COUNT(*) FROM course_purchases"), 0)

    def test_forged_amount_and_callback_are_ignored(self):
        # The client may post an amount and a callback URL; both must be
        # discarded and the gateway must see the plan's own price.
        out = self.run_php("payment_start(['id'=>1,'phone'=>'09120000901']);",
                           {'data': {'code': 100, 'authority': AUTHORITY}},
                           {'plan': 'pro', 'amount': '1', 'callback_url': 'https://invalid.test', 'request_key': 'a' * 32})
        self.assertEqual(out['payload']['amount'], 89900000)
        self.assertTrue(out['payload']['callback_url'].startswith('https://shop.example.test/'))
        self.assertNotIn('invalid.test', out['payload']['callback_url'])
        self.assertEqual(self.scalar("SELECT amount_rial FROM payment_orders"), 89900000)
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 0)

    def test_request_transport_failure_does_not_redirect_to_gateway_or_grant(self):
        out = self.run_php("payment_start(['id'=>1,'phone'=>'09120000901']);",
                           {'transport_failure': True},
                           {'plan': 'pro', 'request_key': 'a' * 32})
        # The gateway call failed, so there is no StartPay redirect and no grant.
        # The order is kept as request_failed so the payment history can recover it.
        self.assertNotIn('StartPay', out.get('url', ''))
        self.assertNotIn('header', out)
        self.assertEqual(out['redirect'], 'dashboard/payment-history')
        self.assertEqual(self.scalar('SELECT status FROM payment_orders'), 'request_failed')
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 0)

    def test_verification_transport_failure_keeps_order_recoverable(self):
        self.order()
        self.run_php('payment_callback();', {'transport_failure': True}, query={'Authority': AUTHORITY, 'Status': 'OK'})
        self.assertEqual(self.scalar('SELECT status FROM payment_orders'), 'pending')
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 0)
        self.run_php('payment_callback();', {'data': {'code': 101, 'ref_id': 123456}}, query={'Authority': AUTHORITY, 'Status': 'OK'})
        self.assertEqual(self.scalar('SELECT status FROM payment_orders'), 'paid')

    def test_request_rate_limit_prevents_gateway_call(self):
        for i in range(5):
            self.order(str(i) * 32, 'A' + str(i) * 35)
        out = self.run_php("payment_start(['id'=>1,'phone'=>'09120000901']);",
                           post={'plan': 'pro', 'request_key': 'f' * 32})
        self.assertNotIn('payload', out)
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM payment_orders'), 5)

    def test_callback_status_alone_never_grants_and_uses_stored_amount(self):
        self.order()
        out = self.run_php('payment_callback();', {'data': {'code': -21}}, query={'Authority': AUTHORITY, 'Status': 'OK', 'amount': '1', 'user_id': '2'})
        self.assertEqual(out['payload']['amount'], 89900000)
        self.assertEqual(out['url'], 'https://payment.zarinpal.com/pg/v4/payment/verify.json')
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 0)

    def test_verified_callback_is_idempotent_and_owned_by_order_not_query(self):
        self.order()
        out = self.run_php('payment_callback();', {'data': {'code': 100, 'ref_id': 123456}}, query={'Authority': AUTHORITY, 'Status': 'OK', 'user_id': '2'})
        self.assertIn('فعال', out['message'])
        repeat = self.run_php('payment_callback();', query={'Authority': AUTHORITY, 'Status': 'OK'})
        self.assertNotIn('payload', repeat)
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 1)
        self.assertEqual(self.scalar('SELECT user_id FROM subscriptions'), 1)
        self.assertEqual(self.scalar('SELECT status FROM payment_orders'), 'paid')

    def test_code_101_recovers_interrupted_local_activation(self):
        self.order()
        self.run_php('payment_callback();', {'data': {'code': 101, 'ref_id': 123456}}, query={'Authority': AUTHORITY, 'Status': 'OK'})
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 1)

    def test_missing_reference_and_malformed_authority_fail_closed(self):
        self.order()
        self.run_php('payment_callback();', {'data': {'code': 100}}, query={'Authority': AUTHORITY, 'Status': 'OK'})
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 0)
        out = self.run_php("$out['valid']=payment_authority('https://invalid.test');")
        self.assertFalse(out['valid'])

    def test_parallel_fulfillment_grants_once(self):
        order = self.order()
        action = f"$out['paid']=payment_grant({order},['code'=>100,'ref_id'=>123456]);"
        with concurrent.futures.ThreadPoolExecutor(max_workers=4) as pool:
            results = list(pool.map(lambda _: self.run_php(action), range(4)))
        self.assertTrue(all(r['paid'] for r in results))
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 1)

    def test_same_plan_renewal_keeps_remaining_days(self):
        self.order()
        with sqlite3.connect(self.path) as db:
            db.execute("INSERT INTO subscriptions(user_id,plan,status,starts_at,expires_at) VALUES (1,'pro','active',datetime('now'),datetime('now','+10 days'))")
        self.run_php("$out['paid']=payment_grant(1,['code'=>100,'ref_id'=>123456]);")
        self.assertGreater(self.scalar("SELECT julianday(MAX(expires_at))-julianday('now') FROM subscriptions"), 39.9)
        self.assertEqual(self.scalar("SELECT COUNT(*) FROM subscriptions WHERE status='active'"), 1)

    def test_reference_collision_rolls_back_subscription_changes(self):
        first = self.order()
        self.run_php(f"payment_grant({first},['code'=>100,'ref_id'=>123456]);")
        second = self.order('b' * 32, 'A' + '1' * 35)
        out = self.run_php(f"try {{ payment_grant({second},['code'=>100,'ref_id'=>123456]); }} catch (Throwable $e) {{ $out['rolled_back']=!db()->inTransaction(); }}")
        self.assertTrue(out['rolled_back'])
        self.assertEqual(self.scalar('SELECT COUNT(*) FROM subscriptions'), 1)
        self.assertEqual(self.scalar("SELECT COUNT(*) FROM subscriptions WHERE status='active'"), 1)


class PurchaseRoutingTests(unittest.TestCase):
    def test_plan_buttons_post_to_direct_gateway_flow(self):
        source = (ROOT / 'src/payments.php').read_text()
        button = source.split('function plan_purchase_button(', 1)[1].split('function payment_resume(', 1)[0]
        self.assertIn("form_start('payment/start')", button)
        self.assertIn('name="request_key"', button)
        self.assertNotIn('cart/add', button)
        views = (ROOT / 'src/views.php').read_text()
        self.assertIn("plan_purchase_button($id,'btn btn-primary full')", views)
        self.assertIn('$available=plan_is_available($id);', views)

    def test_login_preserves_only_validated_plan_intent(self):
        source = (ROOT / 'src/app.php').read_text()
        start = source.index("if ($path==='payment/start' && !user())")
        branch = source[start:source.index('$u=require_user(); $plan=plan_for($u);', start)]
        self.assertIn('validate_csrf();', source[:start])
        self.assertIn('!plan_is_available($selected)', branch)
        self.assertIn("$selected==='free'", branch)
        self.assertIn("$_SESSION['auth_return_to']='payment/continue';", branch)
        self.assertIn("'expires_at'=>time()+900", branch)
        self.assertIn("redirect('login');", branch)

    def test_resume_is_one_time_and_revalidates_with_existing_payment_handler(self):
        source = (ROOT / 'src/payments.php').read_text()
        resume = source.split('function payment_resume(): never {', 1)[1].split('function payment_start(', 1)[0]
        self.assertIn('$u=require_user();', resume)
        self.assertIn("unset($_SESSION['pending_plan_purchase']);", resume)
        self.assertIn("($pending['expires_at'] ?? 0)<time()", resume)
        self.assertIn('payment_start($u);', resume)
        self.assertIn("if ($path==='payment/continue') payment_resume();", (ROOT / 'src/router.php').read_text())

    def test_courses_and_combined_purchases_keep_cart(self):
        source = (ROOT / 'src/payments.php').read_text()
        self.assertIn("if ($item['type']==='plan' && plan_is_available($item['slug'])) plan_purchase_button", source)
        self.assertIn("url('cart/add')", source)
        self.assertIn("form_start('cart/checkout'", source)
        self.assertIn("url('cart/add')", (ROOT / 'src/views.php').read_text())
        self.assertIn("redirect(($order['plan'] ?? '')==='cart'?'cart':'dashboard/subscription')", source)


if __name__ == '__main__':
    unittest.main()
