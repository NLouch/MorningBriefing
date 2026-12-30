# The Morning Brief

Private daily news programme for [niklouch.com](https://niklouch.com/projects/MorningBriefing/).

Work happens on `development`. A pull request into `main` is what publishes. Merging that pull request still uploads `site/` to the live holding folder. A separate workflow uploads the PHP app to `MorningBriefing-staging` and a private sibling folder. The live holding page stays in place until a production cutover.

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

Fixture adapters are used when provider keys are absent. In fixture mode, enabled feeds whose host matches a file in `resources/fixtures/feeds/` are read locally. Those items are synthetic test material. Fixture research stores claims from that source text only. A fixture script repeats those stored claims. Fixture synthesis stores a labelled tone for each script line. Fixture assembly joins those tones into one labelled file. Fixture artwork draws a labelled test cover from the branding settings and the edition date. Fixture packaging gathers the audio, cover, transcript and chapter timings into one labelled test bundle. Fixture validation runs test checks on that bundle. Fixture material is never published. No paid call is made from this preview. Automatic publication is disabled.

## Live feeds

To try real news without turning on paid providers, add an RSS or Atom feed on the Sources page, enable it and start a **live-feed run**. Then choose **Run worker now**. The run fetches your enabled real feeds, clusters and scores their stories, and stops after selection for review in the editorial studio and run inspector. Fixture runs stay separate. See `docs/adr/010-live-feeds.md`.

## Provider setup

Open **Provider setup** in the newsroom to prepare credentials, model IDs, two presenter voices, spending limits and prices. After the ElevenLabs key is saved, the Voices step loads the voices in that account so each presenter can be chosen from a picker. Display names stay editable. If listing fails, or the key cannot read voices, paste a voice ID instead. **Refresh voices** reloads the list; listing does not use credits. Credentials saved in the newsroom are encrypted with a key that `php bin/migrate.php` creates once in `config/credentials.key`. Keep a safe copy of that file. A usable key set in `credentials.encryption_key` or `CREDENTIAL_ENCRYPTION_KEY` is used instead. A too-short, reused or placeholder value is ignored, and the key file is used. Provider keys can also stay in server configuration, which takes precedence. Saving setup does not start any paid call. See `docs/adr/011-provider-setup.md`.

## Live research and script drafts

Once a live-feed run has finished selection, choose **Review cost** on the run inspector or in the editorial studio and confirm to have OpenAI research the included stories and write a two-presenter script. Keep the page open while it works. Money is reserved before each request and settled from the tokens used. The result is an unpublished live draft. `ADAPTER_MODE=fixture` can stay on, and no other run or worker pass spends money. See `docs/adr/012-live-research-script.md`.

## Live review audio

Once a live draft is finished, the run inspector and editorial studio offer a voice sample of both presenters and a full review mix. Each needs the ElevenLabs key, a voice model, both presenter voices and a voice price in Provider setup, and each starts only after you confirm its cost. Keep the page open while the lines are voiced. Finished lines are kept, so a reload or a retry after an error continues where it stopped. The result is an unmastered review mix that only signed-in users can play, and publication stays off. See `docs/adr/013-live-audio.md`.

For local previews, `OPENAI_MOCK_URL=http://127.0.0.1:8099/v1` with `APP_ENV=local` or `test` sends these requests to a mock server such as `php -S 127.0.0.1:8099 tests/fixtures/fake-openai-server.php`. `ELEVENLABS_MOCK_URL=http://127.0.0.1:8098/v1` with the same environments sends speech and the Voices step list to `php -S 127.0.0.1:8098 tests/fixtures/fake-elevenlabs-server.php`.

## Tests

```bash
composer test
```

## Deploy notes

See `docs/hosting-layout.md`. Do not point the current `site/` workflow at the PHP tree. Staging deploy is `.github/workflows/deploy-php-staging.yml`.
