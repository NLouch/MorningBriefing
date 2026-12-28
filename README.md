# The Morning Brief

Private daily news programme for [niklouch.com](https://niklouch.com/projects/MorningBriefing/).

Work happens on `development`. A pull request into `main` is what publishes. Merging that pull request still uploads `site/` to one Hostinger folder under `public_html/projects/`. The live holding page stays in place until a PHP deploy path exists.

## Holding page preview

```bash
python3 -m http.server 43187 --bind 127.0.0.1 --directory site
```

## Application preview

Requires PHP 8.3+, MariaDB and Composer.

```bash
composer install
cp .env.example .env   # then export the values, or create config/local.php
php bin/migrate.php
php bin/setup-owner.php nik
php -S 127.0.0.1:8080 -t public public/router.php
```

Open `http://127.0.0.1:8080/login`.

Fixture adapters are used when provider keys are absent. In fixture mode, enabled feeds whose host matches a file in `resources/fixtures/feeds/` are read locally. Those items are synthetic test material. No paid call is made from this preview. Automatic publication is disabled.

## Tests

```bash
composer test
```

## Deploy notes

See `docs/hosting-layout.md`. Do not point the current `site/` workflow at the PHP tree.
