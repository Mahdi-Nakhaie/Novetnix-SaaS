# Staging environment

The repository had no staging environment: one nginx vhost for `noventix.ir`,
one FPM pool, one application directory. A review deployment needs a real
second one, so this task created it.

## What exists

| Piece | Value |
| --- | --- |
| Code | `/var/www/noventix-staging` (a full copy of the deployed tree with the task's commits applied) |
| URL | `http://62.60.191.247:8080/` |
| FPM pool | `/etc/php/8.2/fpm/pool.d/noventix-staging.conf`, socket `/run/php/php8.2-fpm-staging.sock` |
| nginx vhost | `/etc/nginx/sites-available/noventix-staging`, enabled, `listen 8080` |
| Database | `sqlite:/var/www/noventix-staging/storage/noventix.sqlite` — created empty on first request |
| Logs | `/var/www/noventix-staging/storage/logs` (rotated by `/etc/logrotate.d/noventix`) |
| Sessions | `/var/lib/php/sessions-staging` |
| Error log | `/var/log/php8.2-fpm-staging.log` |

## Why it is isolated

* **Its own pool and socket.** A staging request cannot be served by the
  production pool, and vice versa.
* **Its own database file, created empty.** No production row is copied, so no
  production data can be exposed or modified. Production's database file is not
  referenced anywhere in the staging configuration.
* **No provider credentials.** The staging pool sets no `SMSIR_API_KEY` and no
  payment key, so staging cannot send a real OTP or take a real payment. The
  consequence is that the learner OTP login cannot complete on staging; the
  admin login (username, phone, password) is the authentication path that works.
* **No production secrets.** The staging pool carries only `APP_ENV`,
  `LOG_LEVEL`, `DB_DSN` and `PUBLIC_SITE_URL`. The production pool's runner and
  bootstrap values are not copied.
* **Its own session directory**, so a staging login cannot touch a production
  session file.
* `X-Robots-Tag: noindex, nofollow, noarchive` and a `robots.txt` that disallows
  everything, so the review deployment is not indexed.

The port is plain HTTP because there is no certificate for this host name. That
is acceptable for a review deployment with no production data and no
credentials; it would not be acceptable for anything carrying real user data.

## Verifying it

```bash
curl -o /dev/null -w '%{http_code}\n' http://62.60.191.247:8080/          # 200
curl -o /dev/null -w '%{http_code}\n' http://62.60.191.247:8080/courses   # 200
curl -o /dev/null -w '%{http_code}\n' http://62.60.191.247:8080/admin     # 200, login form
sudo -u www-data php /var/www/noventix-staging/tools/logs.php counts
sudo -u www-data php /var/www/noventix-staging/tools/gamification_events.php diagnose
```

## Tearing it down

```bash
rm /etc/nginx/sites-enabled/noventix-staging /etc/nginx/sites-available/noventix-staging
rm /etc/php/8.2/fpm/pool.d/noventix-staging.conf
nginx -t && systemctl reload nginx && systemctl reload php8.2-fpm
rm -rf /var/www/noventix-staging /var/lib/php/sessions-staging /var/log/php8.2-fpm-staging.log
```

Removing it changes nothing in production: the production vhost, pool and
database are separate files.

## Deploying a new build to it

```bash
git archive --format=tar <commit> > /tmp/release.tar
scp /tmp/release.tar root@62.60.191.247:/tmp/release.tar
ssh root@62.60.191.247 'tar xf /tmp/release.tar -C /var/www/noventix-staging && systemctl reload php8.2-fpm'
```

`tar x` overwrites the files that changed and leaves `storage/` alone, so the
staging database and its log survive a redeploy.
