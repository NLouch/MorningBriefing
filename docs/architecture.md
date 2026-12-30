# Architecture

The Morning Brief is a PHP 8.3 application for shared Hostinger hosting. There is no persistent worker, Node runtime, or Redis.

## Request path

`public/index.php` is the front controller. Listener and admin pages are server-rendered. Podcast clients use a secret token path. The intended generation path is CLI cron. Until cron is installed, the signed-in dashboard can run one short scheduler and worker pass.

Both interfaces use Bootstrap 5 and Font Awesome Free. The newsroom also uses DataTables 3 with its Responsive extension and Chart.js. These libraries are served from `public/assets/lib`, so the Content Security Policy stays limited to `self`. Templates contain no inline scripts or styles, and chart data travels in `data-series` attributes. `public/assets/manifest.webmanifest` uses relative URLs so it works under a sub-path.

## Private files

The document root must expose only `public/`. `config/`, `storage/`, `vendor/`, `database/`, `bin/` and backups stay outside HTTP. On Hostinger staging, those private files live in `morning-brief/staging`, and `public/index.php` reads the private root from a denied `app-root.php`.

## Adapters

Live adapters exist for RSS/Atom, Brave Search, OpenAI research/script/image, ElevenLabs, CloudConvert, Transloadit, Met Office and SMTP. Model IDs are configuration, not code. When keys are absent, or `ADAPTER_MODE=fixture`, fixture adapters are used. Fixture output cannot publish a production edition.

## Provider setup and budget gate

`SetupService` holds provider models, SMTP and CloudConvert options, presenter voices, prices and limits. `ElevenLabsVoiceCatalog` lists the account voices through `ProviderHttp` for the setup picker and caches that free read briefly. `CredentialStore` encrypts credentials saved in the newsroom using AES-256-GCM and a separate server key from configuration when usable or from the private `config/credentials.key` file. `PaidCallGate` is the one check a paid call must pass. The only paid work is an owner-confirmed live draft, which reserves through `reserveLiveDraft()`, and owner-confirmed live audio, which reserves through `reserveLiveAudio()`. `settle()` and `release()` close the reservation.

## Audio

On-host FFmpeg is not planned. CloudConvert is the primary assembler and Transloadit is the fallback. Assembly is unverified until a real test job is approved and run.

## Editorial pipeline

Enabled feeds are ingested before any wider search. Fixture mode reads labelled synthetic feeds and skips publisher hosts. Selection clusters articles, scores them with recorded components, and stores inspectable cards. Manual include, exclude and reorder cannot override a hard exclusion. Fixture research stores claims tied only to those supplied URLs. A fixture script repeats those stored claims and cites no others. Fixture synthesis stores a labelled tone for each script line. Fixture assembly joins those tones into one labelled file. Fixture artwork then draws a labelled test cover from the branding snapshot and the edition date. Fixture packaging gathers those artifacts, a transcript and chapter timings into a private, unpublished test bundle. Fixture validation then checks that bundle and stores a private test report. The publish stage refuses any run that carries fixture material. A fixture run started before its cutoff judges the synthetic feed dates as if the cutoff had arrived. Story `last_reported_at` advances only after publication.

## Live-feed runs

`runs.feed_mode` records when a run is queued whether it is a fixture, standard or live-feed run. A live-feed run is started by hand, reads only enabled real RSS and Atom feeds through `AdapterFactory::liveFeed()`, and stops after selection in `awaiting_approval`. The worker refuses research and every later stage for it. `LiveDraftService` separately runs confirmed OpenAI research and scripting through background Responses API calls, driven by polling from the newsroom page, and stops before synthesis. `SourceEnricher` adds longer feed excerpts or permitted short article excerpts before research. `LiveAudioService` then voices a finished draft with ElevenLabs in the same polled way, stores each validated clip privately and joins them into an unmastered review mix that only signed-in users can play. Feed fetches are guarded against SSRF on each redirect, limited in size and time, and share a 12-second budget. Fixture and real articles are selected separately.

## Publication

Only finished live-feed episodes can be published, by the owner or by an automatic run the owner has enabled. Fixture material is never published.

## Automatic runs

`bin/cron.php` runs `AutomationService::tick()`. When the owner has enabled automatic runs, it starts due `scheduled_runs`, drives the live draft, audio and finish services, and collects live feeds in the background. `NotificationService` sends deduplicated emails over SMTP. See ADR 015.
