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
    public ElevenLabsVoiceCatalog $voiceCatalog;
    public PaidCallGate $gate;
    public DealFilterService $dealFilter;
    public LiveDraftService $liveDraft;
    public LiveAudioService $liveAudio;
    public FinishService $finish;
    public EpisodeService $episodes;
    public WeatherService $weather;
    public BrandingService $branding;
    public ScheduleService $schedules;
    public NotificationService $notifications;
    public AutomationService $automation;
    private ScheduleController $scheduleController;
    private SetupController $setupController;
    private SettingsController $settingsController;
    private AccountController $accountController;

    /** @param array<string, mixed> $config */
    public function __construct(public readonly array $config, ?\MorningBrief\Infrastructure\Http\SafeHttpClient $http = null, ?Clock $clock = null, ?\Closure $probeFactory = null, ?\MorningBrief\Infrastructure\Adapters\OpenAiResponses $openai = null, ?\MorningBrief\Infrastructure\Adapters\ElevenLabsSpeech $speech = null, ?\MorningBrief\Infrastructure\Adapters\CloudConvertMastering $cloud = null, ?\MorningBrief\Infrastructure\Adapters\MetOfficeForecast $forecast = null, ?\MorningBrief\Infrastructure\Adapters\SmtpMailer $mailer = null, ?ElevenLabsVoiceCatalog $voiceCatalog = null)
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
        $this->cleanup = new CleanupService($this->store);
        $this->view = new View($config['paths']['views'], (string) $config['base_path']);
        $this->settings->seedIfEmpty();
        $credentials = \MorningBrief\Infrastructure\CredentialKey::store($this->db, $config);
        $this->setup = new SetupService($this->db, $this->settings, $credentials, $config);
        $this->gate = new PaidCallGate($this->db, $this->setup, $this->adapters, $this->clock);
        $probe = $probeFactory !== null ? $probeFactory($this->setup) : new ProviderProbe($this->setup);
        $openai ??= \MorningBrief\Infrastructure\Adapters\OpenAiResponses::fromConfig($config);
        $this->dealFilter = new DealFilterService($this->db, $this->settings, $this->setup, $this->gate, $openai, $this->audit, $this->clock, $this->logger, (string) $config['key']);
        $this->selection->setDealFilter($this->dealFilter);
        $this->worker = new WorkerService($this->db, $this->settings, $this->adapters, $this->clock, $this->logger, $this->ingest, $this->selection, $this->research, $this->script, $this->synthesise, $this->assemble, $this->artwork, $this->package, $this->validate, $this->publish, deals: $this->dealFilter);
        $this->weather = new WeatherService($this->settings, $this->setup, $forecast ?? \MorningBrief\Infrastructure\Adapters\MetOfficeForecast::fromConfig($config), $this->clock);
        $this->liveDraft = new LiveDraftService($this->db, $this->settings, $this->setup, $this->gate, $openai, $this->audit, $this->clock, $this->logger, (string) $config['key'], new SourceEnricher($http), $this->weather);
        $this->liveAudio = new LiveAudioService($this->db, $this->settings, $this->setup, $this->gate, $speech ?? \MorningBrief\Infrastructure\Adapters\ElevenLabsSpeech::fromConfig($config), $this->store, $this->audit, $this->logger, (string) $config['key']);
        $artifacts = new ArtifactStore($this->db, $this->store);
        $this->branding = new BrandingService($this->settings, $artifacts);
        $this->finish = new FinishService($this->db, $this->settings, $this->setup, $this->gate, $this->liveDraft, $this->liveAudio, $cloud ?? \MorningBrief\Infrastructure\Adapters\CloudConvertMastering::fromConfig($config), $openai, $artifacts, $this->publish, $this->audit, $this->logger, (string) $config['key'], (string) $config['url'], $this->font());
        $this->episodes = new EpisodeService($this->db, $this->finish, $this->publish, $this->audit);
        $this->feed = new FeedService($this->db, (string) $config['url'], $this->settings, $this->episodes);
        $this->settingsController = new SettingsController($this->db, $this->settings, $this->setup, $this->branding, $this->weather, $this->audit, $this->view, (string) ($config['base_path'] ?? ''), $defaults, ($config['env'] ?? '') === 'test');
        $this->schedules = new ScheduleService($this->db, $this->settings, $this->clock);
        $this->schedules->migrate();
        $this->notifications = new NotificationService($this->db, $this->settings, $this->setup, $mailer ?? \MorningBrief\Infrastructure\Adapters\SmtpMailer::fromConfig($config), $this->clock, $this->logger, (string) $config['url']);
        $this->automation = new AutomationService($this->db, $this->settings, $this->setup, $this->schedules, $this->gate, $this->worker, $this->ingest, $this->liveDraft, $this->liveAudio, $this->finish, $this->episodes, $this->notifications, $this->audit, $this->clock, $this->logger, (string) $config['key'], $this->dealFilter);
        $this->scheduleController = new ScheduleController($this->schedules, $this->automation, $this->notifications, $this->setup, $this->settings, $this->audit, $this->view, (string) ($config['base_path'] ?? ''), (string) $config['root']);
        $this->voiceCatalog = $voiceCatalog ?? ElevenLabsVoiceCatalog::fromConfig($this->setup, $this->clock, $config);
        $this->setupController = new SetupController($this->setup, $this->gate, $probe, $this->audit, $this->view, (string) ($config['base_path'] ?? ''), $this->voiceCatalog);
        $this->accountController = new AccountController($this->auth, $this->audit, $this->view, (string) ($config['base_path'] ?? ''), (string) $config['session']['name']);
    }

    private function font(): string
    {
        return $this->config['root'] . '/resources/fonts/PlayfairDisplay-Variable.ttf';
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
            $data = $this->listenerData($user, $csrf, 'today');
            $data['featured'] = $data['latest'] ? $this->episodes->published((string) $data['latest']['public_id']) : null;
            $data['progress'] = $data['featured'] ? $this->progressFor((int) $user['id'], (int) $data['featured']['id']) : null;
            return Response::html($this->view->render('listener/today', $data));
        }
        if ($path === '/brand/theme.css' && $method === 'GET') {
            return new Response(200, SettingsController::theme((array) $this->settings->get('programme')), ['Content-Type' => 'text/css; charset=utf-8', 'Cache-Control' => 'private, max-age=3600']);
        }
        if ($path === '/brand/logo' && $method === 'GET') {
            $logo = $this->branding->logo();
            return $logo === null ? Response::text('Not found', 'text/plain; charset=utf-8', 404) : Response::media($request, $logo['path'], $logo['mime'], $logo['sha256'], $logo['created_at']);
        }
        if (preg_match('#^/episodes/([0-9a-f-]{36})/media/([a-z0-9.-]+)$#', $path, $m) && $method === 'GET') {
            return $this->media($request, $this->episodes->media($m[1], $m[2]));
        }
        if (preg_match('#^/episodes/([0-9a-f-]{36})/transcript$#', $path, $m) && $method === 'GET') {
            $episode = $this->episodes->published($m[1]);
            if ($episode === null) {
                return Response::html($this->view->render('error', ['title' => 'Episode not found', 'message' => 'That episode is not available.']), 404);
            }
            return Response::html($this->view->render('listener/transcript', $this->listenerData($user, $csrf, 'archive') + ['episode' => $episode]));
        }
        if ($path === '/episodes' && $method === 'GET') {
            $episodes = $this->publishedEpisodes($request->query, (int) $user['id']);
            return Response::html($this->view->render('listener/archive', $this->listenerData($user, $csrf, 'archive') + ['episodes' => $episodes, 'filters' => $request->query]));
        }
        if (preg_match('#^/episodes/([0-9a-f-]{36})$#', $path, $m) && $method === 'GET') {
            $episode = $this->episodes->published($m[1]);
            if ($episode === null) {
                return Response::html($this->view->render('error', ['title' => 'Episode not found', 'message' => 'That episode is not available.']), 404);
            }
            $fb = $this->db->pdo()->prepare('SELECT s.public_id, f.dimension, f.value FROM feedback f JOIN stories s ON s.id = f.story_id JOIN episode_stories es ON es.story_id = s.id WHERE es.episode_id = ? AND f.user_id = ? AND f.active = 1');
            $fb->execute([(int) $episode['id'], (int) $user['id']]);
            $feedback = [];
            foreach ($fb->fetchAll() as $row) {
                $feedback[$row['public_id']][$row['dimension']] = $row['value'];
            }
            return Response::html($this->view->render('listener/episode', $this->listenerData($user, $csrf, 'archive') + ['episode' => $episode, 'progress' => $this->progressFor((int) $user['id'], (int) $episode['id']), 'feedback' => $feedback]));
        }
        if ($path === '/stories' && $method === 'GET') {
            $q = is_string($request->query['q'] ?? null) ? mb_substr(trim($request->query['q']), 0, 100) : '';
            $sql = "SELECT s.*, es.title_snapshot, es.summary_snapshot, es.source_snapshot_json, e.public_id AS episode_public_id, e.title AS episode_title, e.published_at FROM stories s JOIN episode_stories es ON es.story_id = s.id JOIN episodes e ON e.id = es.episode_id AND e.status = 'published' WHERE s.last_reported_at IS NOT NULL";
            $params = [];
            if ($q !== '') {
                $sql .= ' AND (es.title_snapshot LIKE ? OR es.summary_snapshot LIKE ?)';
                $params = ['%' . addcslashes($q, '%_\\') . '%', '%' . addcslashes($q, '%_\\') . '%'];
            }
            $stmt = $this->db->pdo()->prepare($sql . ' ORDER BY e.published_at DESC, es.position LIMIT 100');
            $stmt->execute($params);
            return Response::html($this->view->render('listener/stories', $this->listenerData($user, $csrf, 'stories') + ['stories' => $stmt->fetchAll(), 'q' => $q]));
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
                'automatic' => ScheduleService::automaticFor($this->db, (int) $run['id']),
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
                'deal_filter' => FeedMode::isLiveFeeds($run) ? $this->dealFilter->view($run) : null,
                'live_draft' => FeedMode::isLiveFeeds($run) ? $this->liveDraft->view($run) : null,
                'live_audio' => FeedMode::isLiveFeeds($run) ? $this->liveAudio->view($run) : null,
                'finish' => FeedMode::isLiveFeeds($run) ? $this->finish->view($run) : null,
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
        if (preg_match('#^/admin/runs/([0-9a-f-]{36})/finish(/advance|/publish)?$#', $path, $m) === 1) {
            return $this->finishRoute($request, $user, $data, $m[1], $m[2] ?? '');
        }
        if (preg_match('#^/admin/runs/([0-9a-f-]{36})/finish/file/([a-z0-9_]+)$#', $path, $m) === 1 && $method === 'GET') {
            $run = $this->runByPublicId($m[1]);
            $package = $run === null ? null : ($this->finish->forRun((int) $run['id'])['package'] ?? null);
            return $this->media($request, $package === null ? null : $this->finish->file($package, $m[2]));
        }
        if (preg_match('#^/admin/runs/([0-9a-f-]{36})/live-draft(/advance)?$#', $path, $m) === 1) {
            return $this->liveDraftRoute($request, $user, $data, $m[1], ($m[2] ?? '') !== '');
        }
        if (preg_match('#^/admin/runs/([0-9a-f-]{36})/deal-filter(/advance)?$#', $path, $m) === 1) {
            return $this->dealFilterRoute($request, $user, $data, $m[1], ($m[2] ?? '') !== '');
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
        if ($path === '/admin/episodes') {
            $error = null;
            if ($request->method === 'POST') {
                if (($request->post['confirm'] ?? '') !== '1') {
                    $error = 'Tick the box to confirm.';
                } else {
                    $result = $this->episodes->unpublish((string) ($request->post['episode'] ?? ''), (int) $user['id'], (string) ($request->post['reason'] ?? ''));
                    if ($result['ok']) {
                        return Response::redirect($this->url('/admin/episodes?done=1'));
                    }
                    $error = $result['error'];
                }
            }
            $rows = $this->db->pdo()->query('SELECT f.state, f.updated_at, f.package_json, r.public_id AS run_public_id, ed.local_date, e.public_id AS episode_public_id, e.status, e.published_at FROM live_finishes f JOIN runs r ON r.id = f.run_id JOIN editions ed ON ed.id = r.edition_id LEFT JOIN episodes e ON e.id = f.episode_id ORDER BY f.id DESC LIMIT 100')->fetchAll();
            foreach ($rows as &$row) {
                $package = json_decode((string) ($row['package_json'] ?? ''), true);
                $row['title'] = is_array($package) ? (string) $package['title'] : 'Episode for ' . $row['local_date'];
                $row['duration_ms'] = is_array($package) ? (int) ($package['duration_ms'] ?? 0) : 0;
                $row['has_cover'] = is_array($package);
                unset($row['package_json']);
            }
            unset($row);
            return Response::html($this->view->render('admin/episodes', $data + ['episodes' => $rows, 'error' => $error, 'done' => isset($request->query['done'])], 'admin_layout'));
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
        if (in_array($path, ScheduleController::PAGES, true)) {
            return $this->scheduleController->handle($request, $user, $data);
        }
        if (in_array($path, SettingsController::PAGES, true)) {
            return $this->settingsController->handle($request, $user, $data);
        }
        if ($path === '/admin/branding/preview' && $method === 'GET') {
            $programme = (array) $this->settings->get('programme');
            $cover = \MorningBrief\Domain\Artwork\EpisodeCover::compose($programme, 'Your episode title appears here', $this->clock->nowIn('Europe/London')->format('Y-m-d'), null, $this->branding->logoBytes(), $this->font(), 1200);
            return new Response(200, $cover['thumb_600'], ['Content-Type' => $cover['mime'], 'Cache-Control' => 'private, max-age=300']);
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
        if ($path === '/admin/feed') {
            $issued = null;
            $error = null;
            $test = null;
            $notice = null;
            if ($request->method === 'POST') {
                $action = (string) ($request->post['action'] ?? 'issue');
                $active = $this->feed->activeTokenMeta() !== null;
                if ($action === 'test') {
                    $test = $this->feed->test();
                } elseif ($active && ($request->post['confirm'] ?? '') !== '1') {
                    $error = 'Tick the box to confirm. Podcast apps using the current URL will stop working.';
                } elseif ($action === 'revoke') {
                    $count = $this->feed->revokeAll();
                    $this->audit->record((int) $user['id'], 'feed.revoke', 'feed', null, ['revoked' => $count]);
                    $notice = 'The feed URL was revoked.';
                } else {
                    $count = $this->feed->revokeAll();
                    $issued = $this->feed->issue();
                    $issued['url'] = $this->feed->url($issued['token']);
                    $this->audit->record((int) $user['id'], 'feed.rotate', 'feed', null, ['issued' => true, 'revoked' => $count]);
                }
            }
            return new Response(200, $this->view->render('admin/feed', $data + ['token' => $this->feed->activeTokenMeta(), 'issued' => $issued, 'error' => $error, 'test' => $test, 'notice' => $notice], 'admin_layout'), ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
        }
        if ($path === '/admin/health' && $method === 'GET') {
            return Response::html($this->view->render('admin/health', $data + ['health' => $this->healthWithCron(), 'overview' => $this->setup->overview(), 'store_problem' => $this->setup->store()->problem()], 'admin_layout'));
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
        if ($path === AccountController::PAGE) {
            return $this->accountController->handle($request, $user, $data);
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
        if (!in_array($request->method, ['GET', 'HEAD'], true)) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        $xml = $this->feed->rss($token);
        $etag = '"' . hash('sha256', $xml) . '"';
        $headers = ['Content-Type' => 'application/rss+xml; charset=utf-8', 'Cache-Control' => 'private, max-age=60', 'X-Robots-Tag' => 'noindex, nofollow', 'ETag' => $etag];
        if ($request->header('If-None-Match') === $etag) {
            return new Response(304, '', $headers);
        }
        return new Response(200, $request->method === 'HEAD' ? '' : $xml, $headers + ['Content-Length' => (string) strlen($xml)]);
    }

    private function podcastMedia(Request $request, string $token, string $uuid, string $kind): Response
    {
        if (!in_array($request->method, ['GET', 'HEAD'], true) || !Uuid::isValid($uuid) || !$this->feed->tokenValid($token)) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        return $this->media($request, $this->episodes->media($uuid, $kind));
    }

    private function media(Request $request, ?array $file): Response
    {
        if ($file === null) {
            return Response::text('Not found', 'text/plain; charset=utf-8', 404);
        }
        $r = Response::media($request, (string) $file['path'], (string) $file['mime'], (string) $file['sha256'], (string) $file['created_at'], 'private, no-cache');
        return new Response($r->status, $r->body, $r->headers + ['X-Robots-Tag' => 'noindex, nofollow'], $r->file);
    }

    /** @param array<string, mixed> $user */
    private function saveProgress(array $user, string $uuid, Request $request): Response
    {
        $episode = $this->episodeByPublicId($uuid);
        if ($episode === null || $episode['status'] !== 'published') {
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
            $episode = is_string($request->post['episode'] ?? null) ? $this->episodeByPublicId($request->post['episode']) : null;
            $note = is_string($request->post['note'] ?? null) && $request->post['note'] !== '' ? mb_substr($request->post['note'], 0, 500) : null;
            $this->db->pdo()->prepare('INSERT INTO feedback (user_id, episode_id, story_id, dimension, value, note, active, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, 1, ?, ?)')
                ->execute([$user['id'], $episode['id'] ?? null, $storyId, $dimension, mb_substr($value, 0, 40), $note, $this->db->now(), $this->db->now()]);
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
        $created = $this->automation->enabled() ? [] : $this->scheduler->tick();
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
            'automatic' => $run ? ScheduleService::automaticFor($this->db, (int) $run['id']) : null,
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
            'deal_filter' => $live ? $this->dealFilter->view($run) : null,
            'live_draft' => $live ? $this->liveDraft->view($run) : null,
            'live_audio' => $live ? $this->liveAudio->view($run) : null,
            'finish' => $live ? $this->finish->view($run) : null,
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
    private function finishRoute(Request $request, array $user, array $data, string $id, string $action): Response
    {
        $run = $this->runByPublicId($id);
        if ($run === null || !FeedMode::isLiveFeeds($run)) {
            return Response::html($this->view->render('error', $data + ['title' => 'Not available', 'message' => 'Finishing is only available on live-feed runs.'], 'admin_layout'), 404);
        }
        $back = $this->url('/admin/runs/' . $id . '#finish');
        if ($action === '/advance') {
            if ($request->method !== 'POST') {
                return Response::redirect($back);
            }
            $progress = $this->finish->advance($run);
            return $request->wantsJson() ? Response::json($progress) : Response::redirect($back);
        }
        $error = null;
        if ($action === '/publish') {
            if ($request->method === 'POST') {
                if (($request->post['confirm'] ?? '') !== '1') {
                    $error = 'Tick the box to confirm publication.';
                } else {
                    $result = $this->episodes->publish($run, (int) $user['id'], (string) ($request->post['reason'] ?? ''));
                    if ($result['ok']) {
                        return Response::redirect($back);
                    }
                    $error = $result['error'];
                }
            }
            return Response::html($this->view->render('admin/finish-publish', $data + ['run' => $run, 'live_feeds' => true, 'finish' => $this->finish->view($run), 'error' => $error, 'feed_active' => $this->feed->activeTokenMeta() !== null], 'admin_layout'));
        }
        $source = $request->method === 'POST' ? $request->post : $request->query;
        $choice = ['audio' => is_string($source['audio'] ?? null) ? $source['audio'] : 'master', 'art' => is_string($source['art'] ?? null) ? $source['art'] : 'generate'];
        if ($request->method === 'POST') {
            if (($request->post['confirm'] ?? '') !== '1') {
                $error = 'Tick the box to confirm.';
            } else {
                $token = is_string($request->post['plan'] ?? null) ? $request->post['plan'] : '';
                $result = $this->finish->confirm($run, (int) $user['id'], $token, $choice);
                if ($result['ok']) {
                    return Response::redirect($back);
                }
                $error = $result['error'];
            }
        } elseif ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return Response::redirect($back);
        }
        return Response::html($this->view->render('admin/finish-confirm', $data + [
            'run' => $run, 'live_feeds' => true, 'quote' => $this->finish->quote($run, $choice), 'error' => $error, 'mock' => $this->finish->isMock(),
            'gd' => \MorningBrief\Domain\Artwork\EpisodeCover::available(),
        ], 'admin_layout'));
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $data */
    private function dealFilterRoute(Request $request, array $user, array $data, string $id, bool $advance): Response
    {
        $run = $this->runByPublicId($id);
        if ($run === null || !FeedMode::isLiveFeeds($run)) {
            return Response::html($this->view->render('error', $data + ['title' => 'Not available', 'message' => 'The deal filter is only available on live-feed runs.'], 'admin_layout'), 404);
        }
        $back = $this->url('/admin/runs/' . $id . '#deal-filter');
        if ($advance) {
            if ($request->method !== 'POST') {
                return Response::redirect($back);
            }
            $progress = $this->dealFilter->advance($run);
            if (($progress['state'] ?? '') === 'done') {
                $this->worker->runFor((int) $run['id'], 20);
                $progress = $this->dealFilter->progress((int) $run['id']);
            }
            return $request->wantsJson() ? Response::json($progress) : Response::redirect($back);
        }
        $error = null;
        if ($request->method === 'POST') {
            if (($request->post['confirm'] ?? '') !== '1') {
                $error = 'Tick the box to confirm the spend.';
            } else {
                $token = is_string($request->post['plan'] ?? null) ? $request->post['plan'] : '';
                $result = $this->dealFilter->confirm($run, (int) $user['id'], $token);
                if ($result['ok']) {
                    return Response::redirect($back);
                }
                $error = $result['error'];
            }
        } elseif ($request->method !== 'GET' && $request->method !== 'HEAD') {
            return Response::redirect($back);
        }
        return Response::html($this->view->render('admin/deal-filter-confirm', $data + [
            'run' => $run,
            'live_feeds' => true,
            'quote' => $this->dealFilter->quote($run),
            'error' => $error,
            'mock' => $this->dealFilter->view($run)['mock'],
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
        if (!empty($request->post['create'])) {
            $name = mb_substr($name, 0, 120);
            $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($name)), '-');
            if ($name !== '' && $slug !== '') {
                $now = $this->db->now();
                $pos = (int) $this->db->pdo()->query('SELECT COALESCE(MAX(position), 0) + 1 FROM topics')->fetchColumn();
                $stmt = $this->db->pdo()->prepare("INSERT IGNORE INTO topics (slug, name, description, priority, daily_policy, default_depth, position, include_terms_json, enabled, created_at, updated_at) VALUES (?, ?, ?, ?, ?, 'standard', ?, ?, ?, ?, ?)");
                $stmt->execute([substr($slug, 0, 80), $name, $name, $priority, $policy, $pos, json_encode($terms, JSON_UNESCAPED_SLASHES), $enabled, $now, $now]);
                if ($stmt->rowCount() === 1) {
                    $this->audit->record((int) $user['id'], 'topic.create', 'topic', (string) $this->db->pdo()->lastInsertId(), ['name' => $name, 'enabled' => $enabled]);
                }
            }
            return Response::redirect($this->url('/admin/topics'));
        }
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
        if (!empty($request->post['save_deal_filter'])) {
            try {
                $this->dealFilter->saveSettings(!empty($request->post['deal_filter_enabled']), (string) ($request->post['deal_filter_model'] ?? ''), (int) $user['id']);
            } catch (\InvalidArgumentException $e) {
                return Response::redirect($this->url('/admin/sources?error=' . rawurlencode($e->getMessage())));
            }
            return Response::redirect($this->url('/admin/sources?saved=filter'));
        }
        $topicIds = is_array($request->post['topics'] ?? null) ? array_values(array_map('intval', $request->post['topics'])) : [];
        $filterMode = (string) ($request->post['deal_filter'] ?? 'inherit');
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
            try {
                $this->dealFilter->saveSource($editId, $filterMode, (int) $user['id']);
            } catch (\InvalidArgumentException $e) {
                return Response::redirect($this->url('/admin/sources?error=' . rawurlencode($e->getMessage())));
            }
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
                if (in_array($filterMode, ['on', 'off'], true)) {
                    $this->dealFilter->saveSource($id, $filterMode, (int) $user['id']);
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
            'deal_filter' => $this->dealFilter->settings(),
            'research_model' => $this->setup->model('research'),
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
    private function saveExclusion(Request $request, array $user): Response
    {
        $pattern = mb_substr(trim((string) ($request->post['pattern'] ?? '')), 0, 255);
        $id = (int) ($request->post['id'] ?? 0);
        $action = (string) ($request->post['action'] ?? 'add');
        if ($id > 0 && $action === 'toggle') {
            $this->db->pdo()->prepare('UPDATE exclusion_rules SET enabled = 1 - enabled, updated_at = ? WHERE id = ?')->execute([$this->db->now(), $id]);
            $this->audit->record((int) $user['id'], 'exclusion.toggle', 'exclusion', (string) $id);
            return Response::redirect($this->url('/admin/exclusions'));
        }
        if ($id > 0 && $action === 'update' && $pattern !== '') {
            $reason = mb_substr(trim((string) ($request->post['reason'] ?? '')), 0, 255) ?: 'Edited in admin';
            $this->db->pdo()->prepare('UPDATE exclusion_rules SET pattern = ?, reason = ?, updated_at = ? WHERE id = ?')->execute([$pattern, $reason, $this->db->now(), $id]);
            $this->audit->record((int) $user['id'], 'exclusion.update', 'exclusion', (string) $id, ['pattern' => $pattern]);
            return Response::redirect($this->url('/admin/exclusions'));
        }
        if ($action === 'add' && $pattern !== '') {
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
        $recent = $this->publishedEpisodes([], (int) $user['id'], 6);
        $latest = $recent[0] ?? null;
        $run = $this->db->pdo()->query('SELECT * FROM runs ORDER BY id DESC LIMIT 1')->fetch() ?: null;
        return [
            'title' => (string) (((array) $this->settings->get('programme'))['name'] ?? 'The Morning Brief'),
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
        $month = $this->gate->spend();
        $spend = $month['committed'];
        $schedule = $this->settings->schedule();
        return [
            'run' => $run,
            'published_count' => $published,
            'spend_micros' => $spend,
            'schedule' => $schedule,
            'adapters' => $this->adapters->status(),
            'automation' => $this->automation->config(),
            'heartbeat' => $this->automation->heartbeat(),
            'next_run' => array_values(array_filter($this->schedules->upcoming(4), static fn (array $o): bool => !$o['blackout']))[0] ?? null,
            'active_run' => array_values(array_filter($this->automation->recent(3), static fn (array $a): bool => $a['state'] === 'active'))[0] ?? null,
            'paused' => $this->schedules->paused(),
            'stats' => (new DashboardStats($this->db, $this->clock))->build($this->setup->budgets(), $month),
            'stages' => $run === null ? [] : $this->db->pdo()->query('SELECT stage_key, state FROM stage_runs WHERE run_id = ' . (int) $run['id'] . ' ORDER BY id')->fetchAll(),
            'upcoming' => $this->schedules->upcoming(4),
            'overview' => $this->setup->overview(),
        ];
    }

    private function healthWithCron(): array
    {
        $health = $this->health->check();
        $health['checks']['cron'] = $this->automation->heartbeat();
        $c = $this->automation->config();
        $health['checks']['auto_publish'] = ['ok' => true, 'detail' => !$this->automation->enabled() ? 'disabled' : ($c['publish'] === 'auto' ? 'automatic runs publish when checks pass' : 'automatic runs are held for review')];
        return $health;
    }

    /** @param array<string, mixed> $query @return list<array<string, mixed>> */
    private function publishedEpisodes(array $query, int $userId, int $limit = 50): array
    {
        $sql = "SELECT e.*, ed.local_date, p.position_ms, p.completed FROM episodes e JOIN editions ed ON ed.id = e.edition_id JOIN live_finishes f ON f.episode_id = e.id LEFT JOIN playback_progress p ON p.episode_id = e.id AND p.user_id = ? WHERE e.status = 'published'";
        $params = [$userId];
        if (is_string($query['q'] ?? null) && trim($query['q']) !== '') {
            $like = '%' . addcslashes(mb_substr(trim($query['q']), 0, 100), '%_\\') . '%';
            $sql .= ' AND (e.title LIKE ? OR e.summary LIKE ? OR EXISTS (SELECT 1 FROM episode_stories es WHERE es.episode_id = e.id AND (es.title_snapshot LIKE ? OR es.summary_snapshot LIKE ?)))';
            array_push($params, $like, $like, $like, $like);
        }
        foreach (['from' => '>=', 'to' => '<='] as $key => $op) {
            if (is_string($query[$key] ?? null) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $query[$key]) === 1) {
                $sql .= " AND ed.local_date {$op} ?";
                $params[] = $query[$key];
            }
        }
        $played = $query['played'] ?? '';
        if ($played === 'played') {
            $sql .= ' AND p.completed = 1';
        } elseif ($played === 'unplayed') {
            $sql .= ' AND (p.completed IS NULL OR p.completed = 0)';
        }
        $order = ($query['sort'] ?? '') === 'oldest' ? 'ASC' : 'DESC';
        $stmt = $this->db->pdo()->prepare($sql . " ORDER BY e.published_at {$order}, e.id {$order} LIMIT " . $limit);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    private function progressFor(int $userId, int $episodeId): ?array
    {
        $stmt = $this->db->pdo()->prepare('SELECT position_ms, completed FROM playback_progress WHERE user_id = ? AND episode_id = ?');
        $stmt->execute([$userId, $episodeId]);
        return $stmt->fetch() ?: null;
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
