# Hosting layout

Live holding page: `https://niklouch.com/projects/MorningBriefing/`

Merging to `main` still publishes `site/` only. That workflow is unchanged so the holding page stays in place.

## Intended PHP layout, not created on the live account

Production, later:

```
domains/niklouch.com/morning-brief/production/
  app/ bin/ config/ database/ resources/ storage/ vendor/
domains/niklouch.com/public_html/projects/MorningBriefing/
  index.php assets/ .htaccess
```

Staging, later, after Nik creates the folder and database:

```
domains/niklouch.com/morning-brief/staging/
domains/niklouch.com/public_html/projects/MorningBriefing-staging/
separate database and feed token
```

If a private sibling of `public_html` cannot be created, deny every non-public path in the project folder and keep secrets outside that folder.

## Runtime

The app targets PHP 8.3+. The live plan currently reports PHP 8.2.37. Do not change the plan-wide PHP version used by the rest of niklouch.com. A folder handler can be considered later.

Cron, when the PHP deploy exists:

- every 5 minutes: `php bin/scheduler.php` then `php bin/worker.php --max-seconds=120`
- daily: `php bin/cleanup.php`, `php bin/backup.php`, `php bin/health.php`

Evaluate editions in Europe/London. Hostinger cron is UTC.
