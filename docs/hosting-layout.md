# Hosting layout

Live holding page: `https://niklouch.com/projects/MorningBriefing/`

Merging to `main` still publishes `site/` to the holding folder. A separate workflow publishes the PHP app to staging only.

## Staging layout

The staging deploy writes these folders and refuses to write to `public_html/projects/MorningBriefing/`:

```
domains/niklouch.com/morning-brief/staging/
  app/ bin/ config/ database/ resources/ storage/ vendor/
domains/niklouch.com/public_html/projects/MorningBriefing-staging/
  index.php assets/ .htaccess app-root.php
```

`app-root.php` is generated on the server, points at the private folder, and is denied over HTTP. `config/local.php`, `config/env` and `config/credentials.key` are never overwritten by deploy. The staging setup creates `config/credentials.key` once when no usable credential key is configured. The deploy log explains an ignored value and shows a warning if credential storage stays off. The log also lists whether CLI PHP has openssl and sodium. The Health page shows the same for the web PHP build, which may differ. AES-256-GCM needs only OpenSSL.

The staging folder requests PHP 8.3 with Hostinger's `application/x-lsphp83` handler. That does not change the plan-wide PHP version used by the rest of niklouch.com.

Staging has its own database and private `config/local.php`. The DSN host must be `localhost`. The hPanel connection card shows a remote host for tools outside the account; PHP on the same account does not use that host. After those exist, the staging deploy finds a PHP 8.3 CLI binary, runs migrations, and creates the owner account `nik` if none exists. A failed database step prints a short reason and never prints the DSN, username, or password. The generated password is written only to the private file `config/owner-login.txt`. Delete that file after signing in. Until setup succeeds, the staging URL returns a generic unavailable response.

## Production layout, later

```
domains/niklouch.com/morning-brief/production/
  app/ bin/ config/ database/ resources/ storage/ vendor/
domains/niklouch.com/public_html/projects/MorningBriefing/
  index.php assets/ .htaccess
```

The holding page stays on the live URL until that production cutover is deliberate.

If a private sibling of `public_html` cannot be created, deny every non-public path in the project folder and keep secrets outside that folder.

## Runtime

The app targets PHP 8.3+. The live plan currently reports PHP 8.2.37. Do not change the plan-wide PHP version used by the rest of niklouch.com. A folder handler can be considered later.

The staging deploy runs `bin/scheduler.php` and `bin/worker.php --max-seconds=120` once, then writes `storage/worker-once.stamp` in the private staging folder so later deploys skip that pass. A later deploy can run `bin/scheduler.php --ignore-time` once, so today's edition is created before 04:30 Europe/London, then writes `storage/worker-now.stamp`. One further deploy pass requeues runs that stopped at blocked research, runs the worker once, and writes `storage/worker-research.stamp`. A later pass does the same for runs that stopped at blocked script and writes `storage/worker-script.stamp`. A later pass requeues runs that stopped at blocked synthesis and writes `storage/worker-synthesise.stamp`. A later pass requeues runs that stopped at blocked assembly and writes `storage/worker-assemble.stamp`. A later pass requeues runs that stopped at blocked artwork and writes `storage/worker-artwork.stamp`. A later pass requeues runs that stopped at blocked packaging and writes `storage/worker-package.stamp`. A later pass requeues runs that stopped at blocked validation and writes `storage/worker-validate.stamp`. If the staging deploy cannot read the host key, it retries a few times before stopping. None of these passes installs a recurring cron. The ordinary scheduler still waits until 04:30.

The staging dashboard button **Run worker now** runs one worker pass of up to 20 seconds for manual runs. While automatic runs are off it also runs one old scheduler tick. It does not install cron. A live-feed run from that pass spends at most 12 seconds fetching feeds, so the hosting account needs outbound HTTPS to those publishers.

## Cron

The default `php` on this account is PHP 8.1, so cron must call the PHP 8.3 binary that the staging deploy uses. In hPanel open **Advanced → Cron Jobs**, choose **Custom**, set the schedule to every minute (`* * * * *`) and use:

```
/opt/alt/php83/usr/bin/php /home/<user>/domains/niklouch.com/morning-brief/staging/bin/cron.php
```

The Schedule page shows this command with the account's real path filled in. Each tick works for about 90 seconds, does not start a step that could pass 300 seconds, and skips itself while another tick is running. Installing it spends nothing until automatic runs are turned on. Do not schedule `bin/scheduler.php`, which creates the old daily fixture runs.

Optional daily jobs, with the same PHP binary and folder: `bin/cleanup.php`, `bin/backup.php`, `bin/health.php`.

Scheduled runs are evaluated in Europe/London. Hostinger cron is UTC.

## Email

Outbound port 25 is closed, so SMTP notifications use port 465 (TLS) or 587 (STARTTLS). Save the SMTP password under provider setup credentials and the host, port, username, sender and recipient under models. Send a test from the Notifications page.
