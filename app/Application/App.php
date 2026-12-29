<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Pipeline\FeedMode;
use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Http\View;
use MorningBrief\Infrastructure\Adapters\AdapterFactory;
use MorningBrief\Infrastructure\Clock;
use MorningBrief\Infrastructure\Database;
use MorningBrief\Infrastructure\FileStore;
use MorningBrief\Infrastructure\Logger;
use MorningBrief\Infrastructure\Uuid;

final class App
{
    public Database $db;
    public SettingsService $settings;
    public AuthService $auth;
    public Audit $audit;
    public SchedulerService $scheduler;
    public WorkerService $worker;
    public HealthService $health;
    public BackupService $backup;
    public FeedService $feed;
    public CleanupService $cleanup;
    public AdapterFactory $adapters;
    public FileStore $store;
    public Logger $logger;
    public View $view;
    public Clock $clock;
    public IngestService $ingest;
    public SelectionService $selection;
    public ResearchService $research;
    public ScriptService $script;
    public SynthesiseService $synthesise;
    public AssembleService $assemble;
    public ArtworkService $artwork;
    public PackageService $package;
    public ValidateService $validate;
    public PublishService $publish;
    public SetupService $setup;
    public PaidCallGate $gate;
    public LiveDraftService $liveDraft;
    public LiveAudioService $liveAudio;
    private SetupController $setupController;

    /** @param array<string, mixed> $config */
    public function __construct(public readonly array $config, ?\MorningBrief\Infrastructure\Http\SafeHttpClient $http = null, ?Clock $clock = null, ?\Closure $probeFactory = null, ?\MorningBrief\Infrastructure\Adapters\OpenAiResponses $openai = null, ?\MorningBrief\Infrastructure\Adapters\ElevenLabsSpeech $speech = null)
    {
        date_default_timezone_set('UTC');
        $this->clock = $clock ?? new Clock();
        $this->db = new Database($config['db']['dsn'], $config['db']['user'], $config['db']['password']);
        $defaults = require $config['root'] . '/config/defaults.php';
        $this->settings = new SettingsService($this->db, $defaults);
        $this->auth = new AuthService(
            $this->db,
            (int) $config['security']['password_min'],
            (int) $config['security']['login_max_attempts'],
            (int) $config['security']['login_window_seconds'],
            (int) $config['session']['idle_seconds'],
            (int) $config['session']['absolute_seconds'],
        );
        $this->audit = new Audit($this->db);
        $this->store = new FileStore($config['paths']['storage']);
        $this->logger = new Logger($config['paths']['storage'] . '/logs');
        $http ??= new \MorningBrief\Infrastructure\Http\SafeHttpClient();
        $this->adapters = new AdapterFactory($config, $http);
        $this->scheduler = new SchedulerService($this->db, $this->settings, $this->clock, feedMode: $this->adapters->useFixtures() ? FeedMode::FIXTURE : FeedMode::STANDARD);
        $this->ingest = new IngestService($this->db, $this->settings, $this->adapters, $this->clock);
        $this->selection = new SelectionService($this->db, $this->settings);
        $this->research = new ResearchService($this->db, $this->adapters, $this->clock);
        $this->script = new ScriptService($this->db, $this->adapters);
        $this->synthesise = new SynthesiseService($this->db, $this->adapters, $this->store);
        $this->assemble = new AssembleService($this->db, $this->adapters, $this->store, $this->settings, $this->synthesise);
        $this->artwork = new ArtworkService($this->db, $this->adapters, $this->store, $this->settings, $this->assemble);
        $this->package = new PackageService($this->db, $this->adapters, $this->store, $this->synthesise, $this->assemble, $this->artwork);
        $this->validate = new ValidateService($this->db, $this->adapters, $this->store);
        $this->publish = new PublishService($this->db, $this->adapters);
        $this->worker = new WorkerService($this->db, $this->settings, $this->adapters, $this->clock, $this->logger, $this->ingest, $this->selection, $this->research, $this->script, $this->synthesise, $this->assemble, $this->artwork, $this->package, $this->validate, $this->publish);
        $this->health = new HealthService($config, $this->db, $this->store, $this->adapters);
        $this->backup = new BackupService($this->db, $this->store, (string) $config['backup']['encryption_key']);
        $this->feed = new FeedService($this->db, (string) $config['url']);
        $this->cleanup = new CleanupService($this->store);
        $this->view = new View($config['paths']['views'], (string) $config['base_path']);
        $this->settings->seedIfEmpty();
        $credentials = \MorningBrief\Infrastructure\CredentialKey::store($this->db, $config);
        $this->setup = new SetupService($this->db, $this->settings, $credentials, $config);
        $this->gate = new PaidCallGate($this->db, $this->setup, $this->adapters, $this->clock);
        $probe = $probeFactory !== null ? $probeFactory($this->setup) : new ProviderProbe($this->setup);
        $this->liveDraft = new LiveDraftService($this->db, $this->settings, $this->setup, $this->gate, $openai ?? \MorningBrief\Infrastructure\Adapters\OpenAiResponses::fromConfig($config), $this->audit, $this->clock, $this->logger, (string) $config['key'], new SourceEnricher($http));
        $this->liveAudio = new LiveAudioService($this->db, $this->settings, $this->setup, $this->gate, $speech ?? \MorningBrief\Infrastructure\Adapters\ElevenLabsSpeech::fromConfig($config), $this->store, $this->audit, $this->logger, (string) $config['key']);
        $this->setupController = new SetupController($this->setup, $this->gate, $probe, $this->audit, $this->view, (string) ($config['base_path'] ?? ''));
    }

    public function handle(Request $request): Response
    {
        $response = $this->dispatch($request);
        return $this->withSecurityHeaders($response);
    }

    private function dispatch(Request $request): Response
    {
        $path = $request->path;
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;

        if ($path === '/favicon.ico') {
            return new Response(204, '', ['Content-Type' => 'image/x-icon']);
        }
        if ($path === '/login' && $method === 'GET') {
            return $this->loginForm($request);
        }
        if ($path === '/login' && $request->method === 'POST') {
            return $this->login($request);
        }
        if ($path === '/logout' && $request->method === 'POST') {
            return $this->logout($request);
        }

        if (preg_match('#^/podcast/([^/]+)/feed\.xml$#', $path, $m)) {
            return $this->podcastFeed($request, $m[1]);
        }
        if (preg_match('#^/podcast/([^/]+)/media/([^/]+)/([^/]+)$#', $path, $m)) {
            return $this->podcastMedia($request, $m[1], $m[2], $m[3]);
        }

        $user = $this->currentUser($request);
        if ($user === null) {
            if ($request->wantsJson()) {
                return Response::json(['error' => ['code' => 'unauthenticated', 'message' => 'Sign in required.', 'correlation_id' => Uuid::v4()]], 401);
            }
            return Response::redirect($this->url('/login?next=' . rawurlencode($path)));
        }

        if ($this->needsCsrf($request) && !$this->csrfOk($request)) {
            return Response::html($this->view->render('error', ['title' => 'Request rejected', 'message' => 'The form token was missing or stale.']), 419);
        }

        return $this->authenticated($request, $user);
    }

    /** @param array<string, mixed> $user */
    private function authenticated(Request $request, array $user): Response
    {
        $path = $request->path;
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $csrf = $this->csrfToken($request);

        if ($path === '/' && $method === 'GET') {
            return Response::html($this->view->render('listener/today', $this->listenerData($user, $csrf, 'today')));
        }
        if ($path === '/episodes' && $method === 'GET') {
            $episodes = $this->publishedEpisodes($request->query);
            return Response::html($this->view->render('listener/archive', $this->listenerData($user, $csrf, 'archive') + ['episodes' => $episodes, 'filters' => $request->query]));
        }
        if (preg_match('#^/episodes/([0-9a-f-]{36})$#', $path, $m) && $method === 'GET') {
            $episode = $this->episodeByPublicId($m[1]);
            if ($episode === null) {
                return Response::html($this->view->render('error', ['title' => 'Episode not found', 'message' => 'That episode is not available.']), 404);
            }
            return Response::html($this->view->render('listener/episode', $this->listenerData($user, $csrf, 'archive') + ['episode' => $episode]));
        }
        if ($path === '/stories' && $method === 'GET') {
            $stories = $this->db->pdo()->query("SELECT s.* FROM stories s WHERE s.last_reported_at IS NOT NULL ORDER BY s.last_reported_at DESC")->fetchAll();
            return Response::html($this->view->render('listener/stories', $this->listenerData($user, $csrf, 'stories') + ['stories' => $stories]));
        }
        if ($path === '/feed' && $method === 'GET') {
            return Response::html($this->view->render('listener/feed', $this->listenerData($user, $csrf, 'feed') + ['token' => $this->feed->activeTokenMeta()]));
        }
        if ($path === '/api/episodes/' && false) {
        }
        if (preg_match('#^/api/episodes/([0-9a-f-]{36})/progress$#', $path, $m) && $request->method === 'POST') {
            return $this->saveProgress($user, $m[1], $request);
        }
        if (preg_match('#^/api/stories/([0-9a-f-]{36})/feedback$#', $path, $m) && $request->method === 'POST') {
            return $this->saveFeedback($user, $m[1], $request);
        }

        if (str_starts_with($path, '/admin')) {
            return $this->admin($request, $user, $csrf);
        }

        return Response::html($this->view->render('error', ['title' => 'Not found', 'message' => 'That page does not exist.']), 404);
    }

    /** @param array<string, mixed> $user */
    private function admin(Request $request, array $user, string $csrf): Response
    {
        $path = $request->path;
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $data = $this->adminData($user, $csrf);

        if ($path === '/admin' && $method === 'GET') {
            return Response::html($this->view->render('admin/dashboard', $data + $this->dashboard() + [
                'worker_notice' => $this->workerNotice($request),
            ], 'admin_layout'));
        }
        if ($path === '/admin/worker' && $request->method === 'POST') {
            return $this->runWorkerNow($user);
        }
        if ($path === '/admin/runs' && $method === 'GET') {
            $runs = $this->db->pdo()->query('SELECT r.*, e.local_date, e.edition_type FROM runs r JOIN editions e ON e.id = r.edition_id ORDER BY r.id DESC LIMIT 50')->fetchAll();
            return Response::html($this->view->render('admin/runs', $data + [
                'runs' => $runs,
                'created_notice' => match ((string) ($request->query['created'] ?? '')) {
                    '' => null,
                    'live' => 'Queued a live-feed run. Click Run worker now to fetch your feeds.',
                    'live-early' => 'Queued a live-feed run before today\'s cutoff, so it covers news up to now. Click Run worker now to fetch your feeds.',
                    default => 'Created a review run. Click Run worker now on the dashboard to process it.',
                },
                'live_error' => isset($request->query['no_live_feeds']) ? 'Enable at least one real feed on the Sources page before starting a live-feed run.' : null,
                'live_feed_count' => $this->enabledLiveFeedCount(),
            ], 'admin_layout'));
        }
        if (preg_match('#^/admin/runs/([0-9a-f-]{36})$#', $path, $m) && $method === 'GET') {
            $run = $this->runByPublicId($m[1]);
            if ($run === null) {
                return Response::html($this->view->render('error', ['title' => 'Run not found', 'message' => 'That run does not exist.']), 404);
            }
            $stages = $this->db->pdo()->prepare('SELECT * FROM stage_runs WHERE run_id = ? ORDER BY id');
            $stages->execute([$run['id']]);
            $rejections = $this->db->pdo()->prepare('SELECT reason, scope, title_redacted, created_at FROM ingest_rejections WHERE run_id = ? ORDER BY id');
            $rejections->execute([$run['id']]);
            $cards = $this->selection->cardsForRun((int) $run['id']);
            $claims = $this->research->claimsByStory((int) $run['id']);
            foreach ($cards as &$card) {
                $card['claims'] = $claims[(int) $card['story_id']] ?? [];
            }
            unset($card);
            return Response::html($this->view->render('admin/run', $data + [
                'run' => $run,
                'live_feeds' => FeedMode::isLiveFeeds($run),
                'feed_results' => FeedMode::isLiveFeeds($run) ? $this->ingest->feedResultsForRun((int) $run['id']) : [],
                'stages' => $stages->fetchAll(),
                'rejections' => $rejections->fetchAll(),
                'selections' => $cards,
                'script' => $this->script->latestForRun((int) $run['id']),
                'clips' => $this->synthesise->clipsForRun((int) $run['id']),
                'assembly' => $this->assemble->assemblyForRun((int) $run['id']),
                'artwork' => $this->artwork->artworkForRun((int) $run['id']),
                'package' => $this->package->packageForRun((int) $run['id']),
                'validation' => $this->validate->validationForRun((int) $run['id']),
                'live_draft' => FeedMode::isLiveFeeds($run) ? $this->liveDraft->view($run) : null,
                'live_audio' => FeedMode::isLiveFeeds($run) ? $this->liveAudio->view($run) : null,
            ], 'admin_layout'));
        }
        if (preg_match('#^/admin/runs/([0-9a-f-]{36})/live-audio/(sample|mix)(/advance)?$#', $path, $m) === 1) {
            return $this->liveAudioRoute($request, $user, $data, $m[1], $m[2], ($m[3] ?? '') !== '');
        }
        if (preg_match('#^/admin/live-audio/(\d+)\.mp3$#', $path, $m) === 1 && ($method === 'GET' || $method === 'HEAD')) {
            $file = $this->liveAudio->artifact((int) $m[1]);
            if ($file === null) {
                return Response::text('Not found', 'text/plain; charset=utf-8', 404);
            }
            return new Response(200, '', ['Content-Type' => 'audio/mpeg', 'Cache-Control' => 'private, no-cache', 'X-Robots-Tag' => 'noindex, nofollow'], (string) $file['path']);
        }
        if (preg_match('#^/admin/runs/([0-9a-f-]{36})/live-draft(/advance)?$#', $path, $m) === 1) {
            return $this->liveDraftRoute($request, $user, $data, $m[1], ($m[2] ?? '') !== '');
        }
        if ($path === '/admin/runs' && $request->method === 'POST') {
            return $this->createRun($user);
        }
        if ($path === '/admin/runs/live' && $request->method === 'POST') {
            return $this->createLiveFeedRun($user);
        }
        if ($path === '/admin/editor') {
            return $this->editor($request, $user, $data);
        }
        if (preg_match('#^/admin/clips/(\d+)$#', $path, $m) && $method === 'GET') {
            return $this->fixtureClip((int) $m[1]);
        }
        if (preg_match('#^/admin/assemblies/(\d+)$#', $path, $m) && $method === 'GET') {
            return $this->fixtureAssembly((int) $m[1]);
        }
        if (preg_match('#^/admin/artwork/(\d+)$#', $path, $m) && $method === 'GET') {
            return $this->fixtureArtwork((int) $m[1]);
        }
        if (preg_match('#^/admin/packages/(\d+)$#', $path, $m) && $method === 'GET') {
            return $this->fixturePackage((int) $m[1]);
        }
        if ($path === '/admin/episodes' && $method === 'GET') {
            $episodes = $this->db->pdo()->query('SELECT * FROM episodes ORDER BY id DESC')->fetchAll();
            return Response::html($this->view->render('admin/episodes', $data + ['episodes' => $episodes], 'admin_layout'));
        }
        if ($path === '/admin/story-memory' && $method === 'GET') {
            $stories = $this->db->pdo()->query('SELECT * FROM stories ORDER BY last_seen_at DESC')->fetchAll();
            return Response::html($this->view->render('admin/stories', $data + ['stories' => $stories], 'admin_layout'));
        }
        if ($path === '/admin/topics') {
            if ($request->method === 'POST') {
                return $this->saveTopic($request, $user);
            }
            return Response::html($this->view->render('admin/topics', $data + ['topics' => $this->settings->topics()], 'admin_layout'));
        }
        if ($path === '/admin/sources') {
            if ($request->method === 'POST') {
                return $this->saveSource($request, $user);
            }
            return Response::html($this->view->render('admin/sources', $data + $this->sourcesData() + [
                'error' => (string) ($request->query['error'] ?? ''),
                'saved' => (string) ($request->query['saved'] ?? ''),
                'preview' => null,
            ], 'admin_layout'));
        }
        if ($path === '/admin/exclusions') {
            if ($request->method === 'POST') {
                return $this->saveExclusion($request, $user);
            }
            return Response::html($this->view->render('admin/exclusions', $data + ['rules' => $this->settings->exclusions()], 'admin_layout'));
        }
        if ($path === '/admin/schedule') {
            $error = null;
            if ($request->method === 'POST') {
                $error = $this->saveSchedule($request, $user);
                if ($error === null) {
                    return Response::redirect($this->url('/admin/schedule'));
                }
            }
            $programmeSchedule = $this->settings->get('schedule') ?? [];
            return Response::html($this->view->render('admin/schedule', $data + [
                'schedule' => $this->settings->schedule(),
                'paused' => !empty($programmeSchedule['paused']),
                'error' => $error,
            ], 'admin_layout'));
        }
        if ($path === '/admin/branding' && $method === 'GET') {
            return Response::html($this->view->render('admin/branding', $data + ['programme' => $this->settings->get('programme')], 'admin_layout'));
        }
        if ($path === '/admin/format' && $method === 'GET') {
            return Response::html($this->view->render('admin/format', $data + ['format' => $this->settings->get('format')], 'admin_layout'));
        }
        if ($path === '/admin/setup') {
            return $this->setupController->handle($request, $user, $data);
        }
        if ($path === '/admin/providers' && $method === 'GET') {
            return Response::html($this->view->render('admin/providers', $data + ['adapters' => $this->adapters->status(), 'overview' => $this->setup->overview()], 'admin_layout'));
        }
        if ($path === '/admin/budgets' && $method === 'GET') {
            $ledger = $this->db->pdo()->query('SELECT * FROM cost_ledger ORDER BY id DESC LIMIT 50')->fetchAll();
            return Response::html($this->view->render('admin/budgets', $data + ['budgets' => $this->setup->budgets(), 'spend' => $this->gate->spend(), 'overview' => $this->setup->overview(), 'ledger' => $ledger], 'admin_layout'));
        }
        if ($path === '/admin/voices' && $method === 'GET') {
            return Response::html($this->view->render('admin/voices', $data + ['voices' => $this->setup->voices()], 'admin_layout'));
        }
        if ($path === '/admin/pronunciation' && $method === 'GET') {
            $rules = $this->db->pdo()->query('SELECT * FROM pronunciation_rules')->fetchAll();
            return Response::html($this->view->render('admin/pronunciation', $data + ['rules' => $rules], 'admin_layout'));
        }
        if ($path === '/admin/feed') {
            $issued = null;
            if ($request->method === 'POST') {
                $issued = $this->feed->issue();
                $this->audit->record((int) $user['id'], 'feed.rotate', 'feed', null, ['issued' => true]);
            }
            return Response::html($this->view->render('admin/feed', $data + ['token' => $this->feed->activeTokenMeta(), 'issued' => $issued], 'admin_layout'));
        }
        if ($path === '/admin/health' && $method === 'GET') {
            return Response::html($this->view->render('admin/health', $data + ['health' => $this->health->check(), 'overview' => $this->setup->overview(), 'store_problem' => $this->setup->store()->problem()], 'admin_layout'));
        }
        if ($path === '/admin/backups') {
            $created = null;
            $error = null;
            if ($request->method === 'POST') {
                try {
                    $created = $this->backup->create();
                } catch (\Throwable $e) {
                    $error = $e->getMessage();
                }
            }
            return Response::html($this->view->render('admin/backups', $data + ['backups' => $this->backup->list(), 'created' => $created, 'error' => $error], 'admin_layout'));
        }
        if ($path === '/admin/audit' && $method === 'GET') {
            $events = $this->db->pdo()->query('SELECT * FROM audit_events ORDER BY id DESC LIMIT 100')->fetchAll();
            return Response::html($this->view->render('admin/audit', $data + ['events' => $events], 'admin_layout'));
        }
        if ($path === '/admin/notifications' && $method === 'GET') {
            return Response::html($this->view->render('admin/notifications', $data, 'admin_layout'));
        }
        if ($path === '/admin/feedback' && $method === 'GET') {
            $rows = $this->db->pdo()->query('SELECT * FROM feedback ORDER BY id DESC LIMIT 100')->fetchAll();
            return Response::html($this->view->render('admin/feedback', $data + ['rows' => $rows], 'admin_layout'));
        }
        if ($path === '/admin/costs' && $method === 'GET') {
            return Response::redirect($this->url('/admin/budgets'));
        }
        if (preg_match('#^/api/admin/runs/([0-9a-f-]{36})/status$#', $path, $m) && $method === 'GET') {
            $run = $this->runByPublicId($m[1]);
            if ($run === null) {
                return Response::json(['error' => ['code' => 'not_found', 'message' => 'Run not found.']], 404);
            }
            return Response::json(['data' => ['state' => $run['state'], 'stage' => $run['current_stage'], 'deadline' => $run['deadline_at']], 'meta' => []]);
        }

        return Response::html($this->view->render('error', ['title' => 'Not found', 'message' => 'That admin page does not exist.']), 404);
    }

    private function loginForm(Request $request): Response
    {
        if ($this->currentUser($request)) {
            return Response::redirect($this->url('/'));
        }
        $setup = !$this->auth->ownerExists();
        return Response::html($this->view->render('auth/login', [
            'title' => 'Sign in',
            'setup' => $setup,
            'error' => null,
            'csrf' => $this->csrfToken($request),
            'next' => (string) ($request->query['next'] ?? '/'),
        ], 'auth_layout'));
    }

    private function login(Request $request): Response
    {
        if (!$this->csrfOk($request)) {
            return Response::html('Invalid form token', 419);
        }
        if (!$this->auth->ownerExists()) {
            return Response::html($this->view->render('auth/login', [
                'title' => 'Sign in',
                'setup' => true,
                'error' => 'Create the owner account with php bin/setup-owner.php before signing in.',
                'csrf' => $this->csrfToken($request, true),
                'next' => '/',
            ], 'auth_layout'), 403);
        }
        $user = $this->auth->attempt((string) ($request->post['username'] ?? ''), (string) ($request->post['password'] ?? ''), $request->ip());
        if ($user === null) {
            return Response::html($this->view->render('auth/login', [
                'title' => 'Sign in',
                'setup' => false,
                'error' => 'Those details were not recognised.',
                'csrf' => $this->csrfToken($request, true),
                'next' => (string) ($request->post['next'] ?? '/'),
            ], 'auth_layout'), 401);
        }
        $token = $this->auth->issueSession((int) $user['id']);
        $this->setSessionCookie($token);
        $next = (string) ($request->post['next'] ?? '/');
        if ($next === '' || !str_starts_with($next, '/')) {
            $next = '/';
        }
        $this->audit->record((int) $user['id'], 'auth.login');
        return Response::redirect($this->url($next));
    }

    private function logout(Request $request): Response
    {
        $token = $request->cookies[$this->config['session']['name']] ?? null;
        $this->auth->revoke(is_string($token) ? $token : null);
        $this->clearSessionCookie();
        return Response::redirect($this->url('/login'));
    }

    private function podcastFeed(Request $request, string $token): Response
    {
        if (!$this->feed->tokenValid($token)) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        $xml = $this->feed->rss($token);
        return new Response(200, $request->method === 'HEAD' ? '' : $xml, [
            'Content-Type' => 'application/rss+xml; charset=utf-8',
            'Cache-Control' => 'private, max-age=60',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
    }

    private function podcastMedia(Request $request, string $token, string $uuid, string $kind): Response
    {
        if (!$this->feed->tokenValid($token) || !Uuid::isValid($uuid)) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        $episode = $this->episodeByPublicId($uuid);
        if ($episode === null || $episode['status'] !== 'published') {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        return Response::text('Not found', 'text/plain; charset=utf-8', 404);
    }

    /** @param array<string, mixed> $user */
    private function saveProgress(array $user, string $uuid, Request $request): Response
    {
        $episode = $this->episodeByPublicId($uuid);
        if ($episode === null) {
            return Response::json(['error' => ['code' => 'not_found', 'message' => 'Episode not found.']], 404);
        }
        $position = max(0, (int) ($request->post['position_ms'] ?? 0));
        $duration = (int) ($episode['duration_ms'] ?? 0);
        if ($duration > 0) {
            $position = min($position, $duration);
        }
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO playback_progress (user_id, episode_id, position_ms, completed, updated_at)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE position_ms = VALUES(position_ms), completed = VALUES(completed), updated_at = VALUES(updated_at)'
        );
        $stmt->execute([(int) $user['id'], (int) $episode['id'], $position, !empty($request->post['completed']) ? 1 : 0, $this->db->now()]);
        return Response::json(['data' => ['position_ms' => $position], 'meta' => []]);
    }

    /** @param array<string, mixed> $user */
    private function saveFeedback(array $user, string $uuid, Request $request): Response
    {
        $stmt = $this->db->pdo()->prepare('SELECT id FROM stories WHERE public_id = ?');
        $stmt->execute([$uuid]);
        $storyId = $stmt->fetchColumn();
        if ($storyId === false) {
            return Response::json(['error' => ['code' => 'not_found', 'message' => 'Story not found.']], 404);
        }
        $dimension = (string) ($request->post['dimension'] ?? '');
        $value = (string) ($request->post['value'] ?? '');
        if (!in_array($dimension, ['interest', 'novelty', 'depth'], true)) {
            return Response::json(['error' => ['code' => 'invalid', 'message' => 'Unknown feedback dimension.']], 422);
        }
        $this->db->pdo()->prepare('UPDATE feedback SET active = 0, updated_at = ? WHERE user_id = ? AND story_id = ? AND dimension = ? AND active = 1')
            ->execute([$this->db->now(), $user['id'], $storyId, $dimension]);
        if ($value !== '' && $value !== 'undo') {
            $this->db->pdo()->prepare('INSERT INTO feedback (user_id, story_id, dimension, value, note, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 1, ?, ?)')
                ->execute([$user['id'], $storyId, $dimension, $value, $request->post['note'] ?? null, $this->db->now(), $this->db->now()]);
        }
        return Response::json(['data' => ['dimension' => $dimension, 'value' => $value], 'meta' => []]);
    }

    /**
     * One scheduler tick and one short worker pass, for use until cron is installed.
     *
     * @param array<string, mixed> $user
     */
    private function runWorkerNow(array $user): Response
    {
        if (function_exists('set_time_limit')) {
            set_time_limit(30);
        }
        $created = $this->scheduler->tick();
        $processed = $this->worker->run(20);
        $this->audit->record((int) $user['id'], 'worker.run', 'worker', 'dashboard', [
            'created' => count($created),
            'processed' => $processed,
        ]);
        $query = http_build_query([
            'created' => count($created),
            'processed' => $processed,
        ]);
        return Response::redirect($this->url('/admin?' . $query));
    }

    private function workerNotice(Request $request): ?string
    {
        if (!isset($request->query['processed'])) {
            return null;
        }
        $created = max(0, (int) ($request->query['created'] ?? 0));
        $processed = max(0, (int) $request->query['processed']);
        $edition = $created === 1 ? 'Scheduler created 1 edition.' : 'Scheduler created no new edition.';
        if ($processed === 0) {
            return $edition . ' The worker found no queued stage to run.';
        }
        $stages = $processed === 1 ? '1 stage' : $processed . ' stages';
        return $edition . ' The worker processed ' . $stages . '.';
    }

    /** @param array<string, mixed> $user */
    private function createRun(array $user): Response
    {
        $schedule = $this->settings->schedule();
        if ($schedule === null) {
            return Response::redirect($this->url('/admin/runs'));
        }
        $localDate = $this->clock->nowIn((string) $schedule['timezone'])->format('Y-m-d');
        $created = $this->scheduler->enqueueManualReview((int) $schedule['id'], $localDate, $schedule);
        $this->audit->record((int) $user['id'], 'run.create', 'run', (string) $created['public_id'], ['mode' => 'review']);
        return Response::redirect($this->url('/admin/runs?created=1'));
    }

    /** @param array<string, mixed> $user */
    private function createLiveFeedRun(array $user): Response
    {
        $schedule = $this->settings->schedule();
        if ($schedule === null) {
            return Response::redirect($this->url('/admin/runs'));
        }
        if ($this->enabledLiveFeedCount() === 0) {
            return Response::redirect($this->url('/admin/runs?no_live_feeds=1'));
        }
        $localDate = $this->clock->nowIn((string) $schedule['timezone'])->format('Y-m-d');
        $created = $this->scheduler->enqueueLiveFeeds((int) $schedule['id'], $localDate, $schedule);
        $this->audit->record((int) $user['id'], 'run.create', 'run', (string) $created['public_id'], ['mode' => 'review', 'feed_mode' => FeedMode::LIVE_FEEDS]);
        return Response::redirect($this->url('/admin/runs?created=' . ($created['early'] ? 'live-early' : 'live')));
    }

    private function enabledLiveFeedCount(): int
    {
        $count = 0;
        foreach ($this->settings->sources() as $source) {
            if ((int) $source['enabled'] === 1 && !FeedMode::isFixtureHost((string) $source['normalized_url'])) {
                $count++;
            }
        }
        return $count;
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $data
     */
    private function editor(Request $request, array $user, array $data): Response
    {
        $run = $this->db->pdo()->query('SELECT r.*, e.local_date, e.cutoff_at, e.scheduled_at FROM runs r JOIN editions e ON e.id = r.edition_id ORDER BY r.id DESC LIMIT 1')->fetch() ?: null;
        $live = $run !== null && FeedMode::isLiveFeeds($run);
        $error = null;
        if ($request->method === 'POST' && $run) {
            $selectionId = (int) ($request->post['selection_id'] ?? 0);
            $action = (string) ($request->post['action'] ?? '');
            $result = $this->selection->applyEdit((int) $run['id'], $selectionId, $action);
            if ($result['ok']) {
                $this->audit->record((int) $user['id'], 'selection.' . $action, 'selection', (string) $selectionId, ['run' => $run['public_id']]);
                return Response::redirect($this->url('/admin/editor'));
            }
            $error = $result['error'];
        }
        $cards = $run ? $this->selection->cardsForRun((int) $run['id']) : [];
        if ($run) {
            $claims = $this->research->claimsByStory((int) $run['id']);
            foreach ($cards as &$card) {
                $card['claims'] = $claims[(int) $card['story_id']] ?? [];
            }
            unset($card);
        }
        $seconds = $run ? $this->selection->estimatedIncludedSeconds((int) $run['id']) : 0;
        return Response::html($this->view->render('admin/editor', $data + [
            'run' => $run,
            'cards' => $cards,
            'estimated_seconds' => $seconds,
            'error' => $error,
            'fixture' => !$live && $this->adapters->useFixtures(),
            'live_feeds' => $live,
            'feed_results' => $live ? $this->ingest->feedResultsForRun((int) $run['id']) : [],
            'script' => $run ? $this->script->latestForRun((int) $run['id']) : null,
            'clips' => $run ? $this->synthesise->clipsForRun((int) $run['id']) : [],
            'assembly' => $run ? $this->assemble->assemblyForRun((int) $run['id']) : null,
            'artwork' => $run ? $this->artwork->artworkForRun((int) $run['id']) : null,
            'package' => $run ? $this->package->packageForRun((int) $run['id']) : null,
            'validation' => $run ? $this->validate->validationForRun((int) $run['id']) : null,
            'live_draft' => $live ? $this->liveDraft->view($run) : null,
            'live_audio' => $live ? $this->liveAudio->view($run) : null,
        ], 'admin_layout'));
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $data */
    private function liveAudioRoute(Request $request, array $user, array $data, string $id, string $kind, bool $advance): Response
    {
        $run = $this->runByPublicId($id);
        if ($run === null || !FeedMode::isLiveFeeds($run)) {
            return Response::html($this->view->render('error', $data + ['title' => 'Not available', 'message' => 'Live audio is only available on live-feed runs.'], 'admin_layout'), 404);
        }
        $back = $this->url('/admin/runs/' . $id . '#live-audio');
        if ($advance) {
            if ($request->method !== 'POST') {
                return Response::redirect($back);
            }
            $progress = $this->liveAudio->advance($run, $kind);
            return $request->wantsJson() ? Response::json($progress) : Response::redirect($back);
        }
        $error = null;
        if ($request->method === 'POST') {
            if (($request->post['confirm'] ?? '') !== '1') {
                $error = 'Tick the box to confirm the spend.';
            } else {
                $token = is_string($request->post['plan'] ?? null) ? $request->post['plan'] : '';
                $result = $this->liveAudio->confirm($run, $kind, (int) $user['id'], $token);
                if ($result['ok']) {
                    return Response::redirect($back);
                }
                $error = $result['error'];
            }
        } elseif ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return Response::redirect($back);
        }
        return Response::html($this->view->render('admin/live-audio-confirm', $data + [
            'run' => $run,
            'live_feeds' => true,
            'quote' => $this->liveAudio->quote($run, $kind),
            'error' => $error,
            'mock' => (bool) ($this->liveAudio->view($run)['mock'] ?? false),
        ], 'admin_layout'));
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $data */
    private function liveDraftRoute(Request $request, array $user, array $data, string $id, bool $advance): Response
    {
        $run = $this->runByPublicId($id);
        if ($run === null || !FeedMode::isLiveFeeds($run)) {
            return Response::html($this->view->render('error', $data + ['title' => 'Not available', 'message' => 'Live drafts are only available on live-feed runs.'], 'admin_layout'), 404);
        }
        $back = $this->url('/admin/runs/' . $id . '#live-draft');
        if ($advance) {
            if ($request->method !== 'POST') {
                return Response::redirect($back);
            }
            $progress = $this->liveDraft->advance($run);
            return $request->wantsJson() ? Response::json($progress) : Response::redirect($back);
        }
        $error = null;
        if ($request->method === 'POST') {
            if (($request->post['confirm'] ?? '') !== '1') {
                $error = 'Tick the box to confirm the spend.';
            } else {
                $token = is_string($request->post['plan'] ?? null) ? $request->post['plan'] : '';
                $result = $this->liveDraft->confirm($run, (int) $user['id'], $token);
                if ($result['ok']) {
                    return Response::redirect($back);
                }
                $error = $result['error'];
            }
        } elseif ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return Response::redirect($back);
        }
        return Response::html($this->view->render('admin/live-draft-confirm', $data + [
            'run' => $run,
            'live_feeds' => true,
            'quote' => $this->liveDraft->quote($run),
            'error' => $error,
            'mock' => $this->liveDraft->view($run)['mock'],
        ], 'admin_layout'));
    }

    /** @param array<string, mixed> $user */
    private function saveTopic(Request $request, array $user): Response
    {
        $id = (int) ($request->post['id'] ?? 0);
        if (!empty($request->post['move'])) {
            $this->settings->moveTopic($id, (string) $request->post['move']);
            $this->audit->record((int) $user['id'], 'topic.reorder', 'topic', (string) $id, ['move' => $request->post['move']]);
            return Response::redirect($this->url('/admin/topics'));
        }
        $priority = (string) ($request->post['priority'] ?? 'optional');
        if (!in_array($priority, ['essential', 'preferred', 'optional'], true)) {
            $priority = 'optional';
        }
        $policy = (string) ($request->post['daily_policy'] ?? 'daily');
        if (!in_array($policy, ['daily', 'significant'], true)) {
            $policy = 'daily';
        }
        $terms = array_values(array_filter(array_map('trim', explode(',', (string) ($request->post['include_terms'] ?? '')))));
        $name = trim((string) ($request->post['name'] ?? ''));
        $enabled = !empty($request->post['enabled']) ? 1 : 0;
        if ($id > 0 && $name !== '') {
            $this->settings->updateTopic($id, [
                'name' => $name,
                'priority' => $priority,
                'daily_policy' => $policy,
                'include_terms' => $terms,
                'enabled' => $enabled,
            ]);
            $this->audit->record((int) $user['id'], 'topic.update', 'topic', (string) $id, ['enabled' => $enabled, 'priority' => $priority]);
        }
        return Response::redirect($this->url('/admin/topics'));
    }

    /** @param array<string, mixed> $user */
    private function saveSource(Request $request, array $user): Response
    {
        $previewUrl = trim((string) ($request->post['preview_url'] ?? ''));
        if ($previewUrl !== '') {
            $preview = $this->ingest->preview($previewUrl) + ['url' => $previewUrl];
            $csrf = (string) ($request->post['_csrf'] ?? '');
            return Response::html($this->view->render('admin/sources', $this->adminData($user, $csrf) + $this->sourcesData() + [
                'error' => $preview['ok'] ? '' : 'Feed preview failed: ' . (string) $preview['error'],
                'saved' => '',
                'preview' => $preview,
            ], 'admin_layout'));
        }
        $topicIds = is_array($request->post['topics'] ?? null) ? array_values(array_map('intval', $request->post['topics'])) : [];
        $publisher = mb_substr(trim((string) ($request->post['publisher'] ?? '')), 0, 120);
        $url = trim((string) ($request->post['url'] ?? ''));
        $editId = (int) ($request->post['edit_id'] ?? 0);
        if ($editId > 0) {
            $stmt = $this->db->pdo()->prepare('SELECT * FROM sources WHERE id = ?');
            $stmt->execute([$editId]);
            $source = $stmt->fetch();
            if ($source === false) {
                return Response::redirect($this->url('/admin/sources?error=missing'));
            }
            try {
                $canonical = $this->checkedSourceUrl($url);
            } catch (\InvalidArgumentException) {
                return Response::redirect($this->url('/admin/sources?error=invalid'));
            }
            $changed = $canonical !== (string) $source['normalized_url'];
            if ($changed && $this->settings->sourceUrlExists($canonical)) {
                return Response::redirect($this->url('/admin/sources?error=duplicate'));
            }
            if ($changed && FeedMode::isFixtureHost($canonical) !== FeedMode::isFixtureHost((string) $source['normalized_url'])) {
                return Response::redirect($this->url('/admin/sources?error=kind'));
            }
            $host = (string) parse_url($canonical, PHP_URL_HOST);
            $enabled = !empty($request->post['enabled']) ? 1 : 0;
            $this->db->pdo()->prepare(
                'UPDATE sources SET normalized_url = ?, host = ?, publisher = ?, enabled = ?, updated_at = ? WHERE id = ?'
            )->execute([
                $canonical,
                $host,
                $publisher !== '' ? $publisher : $host,
                $enabled,
                $this->db->now(),
                $editId,
            ]);
            if ($changed) {
                $this->db->pdo()->prepare("UPDATE sources SET etag = NULL, last_modified = NULL, last_fetch_at = NULL, last_success_at = NULL, health = 'unknown' WHERE id = ?")
                    ->execute([$editId]);
            }
            $this->settings->setSourceTopics($editId, $topicIds);
            $this->audit->record((int) $user['id'], 'source.update', 'source', (string) $editId, ['enabled' => $enabled, 'topics' => count($topicIds)]);
            return Response::redirect($this->url('/admin/sources?saved=updated'));
        }
        if ($url !== '') {
            try {
                $canonical = $this->checkedSourceUrl($url);
                if ($this->settings->sourceUrlExists($canonical)) {
                    return Response::redirect($this->url('/admin/sources?error=duplicate'));
                }
                $host = parse_url($canonical, PHP_URL_HOST) ?: '';
                $now = $this->db->now();
                $enabled = !empty($request->post['enabled']) ? 1 : 0;
                $this->db->pdo()->prepare(
                    'INSERT INTO sources (normalized_url, source_type, host, publisher, enabled, health, created_at, updated_at)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
                )->execute([$canonical, 'rss', $host, $publisher !== '' ? $publisher : $host, $enabled, 'unknown', $now, $now]);
                $id = (int) $this->db->pdo()->lastInsertId();
                if ($topicIds !== []) {
                    $this->settings->setSourceTopics($id, $topicIds);
                }
                $this->audit->record((int) $user['id'], 'source.add', 'source', $host, ['enabled' => $enabled]);
                return Response::redirect($this->url('/admin/sources?saved=added'));
            } catch (\Throwable) {
                return Response::redirect($this->url('/admin/sources?error=invalid'));
            }
        }
        if (!empty($request->post['toggle_id'])) {
            $id = (int) $request->post['toggle_id'];
            $this->db->pdo()->prepare('UPDATE sources SET enabled = 1 - enabled, updated_at = ? WHERE id = ?')->execute([$this->db->now(), $id]);
            $this->audit->record((int) $user['id'], 'source.toggle', 'source', (string) $id, []);
        }
        return Response::redirect($this->url('/admin/sources'));
    }

    /** @return array<string, mixed> */
    private function sourcesData(): array
    {
        return [
            'sources' => $this->settings->sources(),
            'topics' => $this->settings->topics(),
            'source_topics' => $this->settings->sourceTopics(),
            'live_feed_count' => $this->enabledLiveFeedCount(),
            'fixture' => $this->adapters->useFixtures(),
        ];
    }

    private function checkedSourceUrl(string $url): string
    {
        $guard = new \MorningBrief\Domain\Security\SsrfGuard();
        if ($this->adapters->useFixtures()) {
            // DNS is checked again whenever the feed is fetched.
            $guard->assertWellFormed($url);
        } else {
            $guard->assertPublicHttpUrl($url);
        }
        $canonical = (new \MorningBrief\Domain\Editorial\CanonicalUrl())->normalise($url);
        if (strlen($canonical) > 500 || strlen((string) parse_url($canonical, PHP_URL_HOST)) > 120) {
            throw new \InvalidArgumentException('That feed URL is too long.');
        }
        return $canonical;
    }

    /** @param array<string, mixed> $user */
    private function saveSchedule(Request $request, array $user): ?string
    {
        $start = (string) ($request->post['start_local'] ?? '');
        $cutoff = (string) ($request->post['cutoff_local'] ?? '');
        $target = (string) ($request->post['target_local'] ?? '');
        $late = (string) ($request->post['late_policy'] ?? 'publish_late_labelled');
        foreach ([$start, $cutoff, $target] as $clock) {
            if (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $clock)) {
                return 'Use 24-hour times such as 04:30.';
            }
        }
        if ($start > $target) {
            return 'Start must be at or before the ready-by time.';
        }
        if (!in_array($late, ['publish_late_labelled', 'hold'], true)) {
            $late = 'publish_late_labelled';
        }
        $this->settings->updateSchedule([
            'start_local' => $start,
            'cutoff_local' => $cutoff,
            'target_local' => $target,
            'late_policy' => $late,
            'paused' => !empty($request->post['paused']),
        ], (int) $user['id']);
        $this->audit->record((int) $user['id'], 'schedule.update', 'schedule', null, ['start' => $start, 'cutoff' => $cutoff, 'target' => $target]);
        return null;
    }

    /** @param array<string, mixed> $user */
    private function saveExclusion(Request $request, array $user): Response
    {
        $pattern = trim((string) ($request->post['pattern'] ?? ''));
        if ($pattern !== '') {
            $now = $this->db->now();
            $this->db->pdo()->prepare('INSERT INTO exclusion_rules (scope, pattern, match_type, reason, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, 1, ?, ?)')
                ->execute(['phrase', $pattern, 'phrase', 'Added in admin', $now, $now]);
            $this->audit->record((int) $user['id'], 'exclusion.add', 'exclusion', $pattern, []);
        }
        return Response::redirect($this->url('/admin/exclusions'));
    }

    /** @return array<string, mixed> */
    private function listenerData(array $user, string $csrf, string $nav): array
    {
        $latest = $this->db->pdo()->query("SELECT * FROM episodes WHERE status = 'published' ORDER BY published_at DESC LIMIT 1")->fetch() ?: null;
        $run = $this->db->pdo()->query('SELECT * FROM runs ORDER BY id DESC LIMIT 1')->fetch() ?: null;
        $recent = $this->db->pdo()->query("SELECT * FROM episodes WHERE status = 'published' ORDER BY published_at DESC LIMIT 6")->fetchAll();
        return [
            'title' => 'The Morning Brief',
            'user' => $user,
            'csrf' => $csrf,
            'nav' => $nav,
            'latest' => $latest,
            'run' => $run,
            'recent' => $recent,
            'programme' => $this->settings->get('programme'),
            'demo' => in_array($this->config['mode'], ['demo', 'test'], true),
        ];
    }

    /** @return array<string, mixed> */
    private function adminData(array $user, string $csrf): array
    {
        return [
            'title' => 'Newsroom',
            'user' => $user,
            'csrf' => $csrf,
            'programme' => $this->settings->get('programme'),
            'demo' => in_array($this->config['mode'], ['demo', 'test'], true) || ($this->config['adapter_mode'] ?? '') === 'fixture',
            'now_local' => $this->clock->nowIn('Europe/London')->format('D j M Y H:i'),
        ];
    }

    /** @return array<string, mixed> */
    private function dashboard(): array
    {
        $run = $this->db->pdo()->query('SELECT r.*, e.local_date, e.target_at FROM runs r JOIN editions e ON e.id = r.edition_id ORDER BY r.id DESC LIMIT 1')->fetch() ?: null;
        $published = (int) $this->db->pdo()->query("SELECT COUNT(*) FROM episodes WHERE status = 'published'")->fetchColumn();
        $spend = (int) $this->db->pdo()->query("SELECT COALESCE(SUM(gbp_micros),0) FROM cost_ledger WHERE entry_type = 'settle'")->fetchColumn();
        $schedule = $this->settings->schedule();
        return [
            'run' => $run,
            'published_count' => $published,
            'spend_micros' => $spend,
            'schedule' => $schedule,
            'adapters' => $this->adapters->status(),
        ];
    }

    /** @param array<string, mixed> $query @return list<array<string, mixed>> */
    private function publishedEpisodes(array $query): array
    {
        $sql = "SELECT * FROM episodes WHERE status = 'published'";
        $params = [];
        if (!empty($query['q'])) {
            $sql .= ' AND (title LIKE ? OR summary LIKE ?)';
            $like = '%' . $query['q'] . '%';
            $params[] = $like;
            $params[] = $like;
        }
        $sql .= ' ORDER BY published_at DESC LIMIT 50';
        $stmt = $this->db->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /** @return array<string, mixed>|null */
    private function episodeByPublicId(string $uuid): ?array
    {
        if (!Uuid::isValid($uuid)) {
            return null;
        }
        $stmt = $this->db->pdo()->prepare('SELECT * FROM episodes WHERE public_id = ?');
        $stmt->execute([$uuid]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    /** @return array<string, mixed>|null */
    private function runByPublicId(string $uuid): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT r.*, e.local_date, e.edition_type, e.cutoff_at, e.scheduled_at FROM runs r JOIN editions e ON e.id = r.edition_id WHERE r.public_id = ?');
        $stmt->execute([$uuid]);
        $row = $stmt->fetch();
        return $row === false ? null : $row;
    }

    private function currentUser(Request $request): ?array
    {
        $token = $request->cookies[$this->config['session']['name']] ?? null;
        return $this->auth->userForSession(is_string($token) ? $token : null);
    }

    private function needsCsrf(Request $request): bool
    {
        return in_array($request->method, ['POST', 'PATCH', 'PUT', 'DELETE'], true);
    }

    private function csrfToken(Request $request, bool $issue = false): string
    {
        $cookie = $request->cookies['mb_csrf'] ?? '';
        if ($issue || !is_string($cookie) || strlen($cookie) < 32) {
            $cookie = bin2hex(random_bytes(32));
            $this->setCookie('mb_csrf', $cookie, false);
        }
        return hash_hmac('sha256', $cookie, (string) $this->config['key']);
    }

    private function csrfOk(Request $request): bool
    {
        $cookie = $request->cookies['mb_csrf'] ?? '';
        $sent = (string) ($request->post['_csrf'] ?? $request->header('X-CSRF-Token') ?? '');
        if (!is_string($cookie) || $cookie === '' || $sent === '') {
            return false;
        }
        $expected = hash_hmac('sha256', $cookie, (string) $this->config['key']);
        return hash_equals($expected, $sent);
    }

    private function setSessionCookie(string $token): void
    {
        $this->setCookie((string) $this->config['session']['name'], $token, true);
    }

    private function clearSessionCookie(): void
    {
        $this->setCookie((string) $this->config['session']['name'], '', true, time() - 3600);
    }

    private function setCookie(string $name, string $value, bool $httpOnly, ?int $expires = null): void
    {
        $secure = str_starts_with((string) $this->config['url'], 'https://');
        setcookie($name, $value, [
            'expires' => $expires ?? 0,
            'path' => $this->config['base_path'] !== '' ? $this->config['base_path'] . '/' : '/',
            'secure' => $secure,
            'httponly' => $httpOnly,
            'samesite' => 'Lax',
        ]);
    }

    private function fixtureClip(int $artifactId): Response
    {
        $clip = $this->synthesise->fixtureClip($artifactId);
        if ($clip === null) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        return new Response(200, '', [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ], (string) $clip['path']);
    }

    private function fixtureAssembly(int $artifactId): Response
    {
        $assembly = $this->assemble->fixtureAssembly($artifactId);
        if ($assembly === null) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        return new Response(200, '', [
            'Content-Type' => 'audio/wav',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ], (string) $assembly['path']);
    }

    private function fixtureArtwork(int $artifactId): Response
    {
        $artwork = $this->artwork->fixtureArtwork($artifactId);
        if ($artwork === null) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        return new Response(200, '', [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ], (string) $artwork['path']);
    }

    private function fixturePackage(int $artifactId): Response
    {
        $artifact = $this->package->fixtureArtifact($artifactId);
        if ($artifact === null) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        return new Response(200, '', [
            'Content-Type' => $artifact['mime'] . '; charset=utf-8',
            'Cache-Control' => 'private, no-store',
            'X-Robots-Tag' => 'noindex, nofollow',
        ], (string) $artifact['path']);
    }

    private function url(string $path): string
    {
        return ($this->config['base_path'] ?? '') . $path;
    }

    private function withSecurityHeaders(Response $response): Response
    {
        $headers = $response->headers + [
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Referrer-Policy' => 'no-referrer',
            'Content-Security-Policy' => "default-src 'self'; img-src 'self' data:; media-src 'self'; style-src 'self'; script-src 'self'; font-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
            'Permissions-Policy' => 'geolocation=(), microphone=(), camera=()',
        ];
        return new Response($response->status, $response->body, $headers, $response->file);
    }
}
