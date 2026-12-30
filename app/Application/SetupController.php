<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Domain\Setup\Providers;
use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Http\View;

/** The guided provider setup pages. Authentication and CSRF are enforced by App. */
final class SetupController
{
    public const STEPS = [
        'overview' => 'Overview',
        'credentials' => '1. Credentials',
        'models' => '2. Models',
        'voices' => '3. Voices',
        'budget' => '4. Budget and pricing',
        'review' => '5. Review',
    ];

    private const SAVED = [
        'credential' => 'Credential saved. It is encrypted and will not be shown again.',
        'removed' => 'Credential removed.',
        'models' => 'Provider settings saved.',
        'voices' => 'Voices saved.',
        'voices_refreshed' => 'Voices refreshed from ElevenLabs. Listing voices does not use credits.',
        'budget' => 'Budget limits saved.',
        'price' => 'Price saved.',
        'cleared' => 'Price cleared.',
        'tested' => 'Connection test finished.',
    ];

    public function __construct(
        private readonly SetupService $setup,
        private readonly PaidCallGate $gate,
        private readonly ProviderProbe $probe,
        private readonly Audit $audit,
        private readonly View $view,
        private readonly string $basePath,
        private readonly ElevenLabsVoiceCatalog $voices,
    ) {
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $data */
    public function handle(Request $request, array $user, array $data): Response
    {
        $step = $this->step((string) ($request->query['step'] ?? 'overview'));
        $error = null;
        $old = [];
        $notice = self::SAVED[(string) ($request->query['done'] ?? '')] ?? null;
        if ($request->method === 'POST') {
            $in = static fn (string $k): string => is_string($request->post[$k] ?? null) ? $request->post[$k] : '';
            $step = $this->step($in('step'));
            try {
                $done = $this->apply($in('action'), $in, array_filter($request->post, 'is_string'), (int) $user['id']);
                return new Response(303, '', ['Location' => $this->basePath . '/admin/setup?step=' . $step . '&done=' . $done, 'Cache-Control' => 'no-store']);
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
                $old = array_diff_key(array_filter($request->post, 'is_string'), ['_csrf' => true, 'credential' => true]);
                $notice = null;
            }
        }
        $overview = $this->setup->overview();
        $gates = [];
        foreach (Providers::ROLES as $role => $def) {
            if ($def['paid']) {
                $gates[$role] = $this->gate->dryRun($role);
            }
        }
        $html = $this->view->render('admin/setup', $data + [
            'step' => $step,
            'error' => $error,
            'old' => $old,
            'notice' => $notice,
            'overview' => $overview,
            'gates' => $gates,
            'voices' => $this->setup->voices(),
            'voice_catalog' => $step === 'voices' ? $this->voices->list(false) : ['ok' => false, 'voices' => [], 'message' => null, 'cached' => false, 'fetched_at' => null, 'fallback' => true],
            'budgets' => $this->setup->budgets(),
            'spend' => $this->gate->spend(),
            'smtp' => $this->setup->options('notify'),
            'assembler' => $this->setup->options('assembler'),
            'store_problem' => $this->setup->store()->problem(),
            'store_source' => $this->setup->store()->source,
        ], 'admin_layout');
        return new Response(200, $html, ['Content-Type' => 'text/html; charset=utf-8', 'Cache-Control' => 'no-store']);
    }

    private function step(string $step): string
    {
        return isset(self::STEPS[$step]) ? $step : 'overview';
    }

    /** @param \Closure(string): string $in @param array<string, string> $post */
    private function apply(string $action, \Closure $in, #[\SensitiveParameter] array $post, int $userId): string
    {
        switch ($action) {
            case 'save_credential':
                $name = $in('name');
                if (!isset(Providers::CREDENTIALS[$name])) {
                    throw new \InvalidArgumentException('Unknown credential.');
                }
                $replacing = isset($this->setup->store()->saved()[$name]);
                $this->setup->saveCredential($name, $in('credential'));
                if ($name === 'elevenlabs') {
                    $this->voices->clear();
                }
                $this->audit->record($userId, $replacing ? 'setup.credential.replace' : 'setup.credential.save', 'credential', $name);
                return 'credential';
            case 'remove_credential':
                if ($in('confirm') !== '1') {
                    throw new \InvalidArgumentException('Tick the box to confirm removing that credential.');
                }
                $name = $in('name');
                if (!isset(Providers::CREDENTIALS[$name])) {
                    throw new \InvalidArgumentException('Unknown credential.');
                }
                if ($this->setup->removeCredential($name)) {
                    $this->audit->record($userId, 'setup.credential.remove', 'credential', $name);
                }
                if ($name === 'elevenlabs') {
                    $this->voices->clear();
                }
                return 'removed';
            case 'save_models':
                $this->setup->saveModels($post);
                $models = [];
                foreach (array_keys(Providers::SUGGESTED_MODELS) as $role) {
                    $models[$role] = $this->setup->model($role);
                }
                $this->audit->record($userId, 'setup.models', 'providers', null, $models);
                return 'models';
            case 'save_voices':
                $merged = $post;
                $listed = [];
                foreach ($this->voices->list(false)['voices'] as $choice) {
                    $listed[$choice['id']] = $choice['name'];
                }
                foreach (SetupService::PRESENTERS as $slot) {
                    $manual = trim((string) ($post['voice_id_manual_' . $slot] ?? ''));
                    if ($manual !== '') {
                        $merged['voice_id_' . $slot] = $manual;
                    }
                    $id = trim((string) ($merged['voice_id_' . $slot] ?? ''));
                    $name = trim((string) ($merged['voice_name_' . $slot] ?? ''));
                    if ($name === '' && isset($listed[$id])) {
                        $merged['voice_name_' . $slot] = $listed[$id];
                    }
                }
                $this->setup->saveVoices($merged, $userId);
                $this->audit->record($userId, 'setup.voices', 'voices', null, array_map(static fn (?array $v): ?string => $v['external_voice_id'] ?? null, $this->setup->voices()));
                return 'voices';
            case 'refresh_voices':
                $list = $this->voices->list(true);
                $this->audit->record($userId, 'setup.voices.refresh', 'voices', null, ['ok' => $list['ok'], 'count' => count($list['voices'])]);
                if (!$list['ok']) {
                    throw new \InvalidArgumentException((string) ($list['message'] ?? 'Could not load voices from ElevenLabs. You can paste a voice ID instead.'));
                }
                return 'voices_refreshed';
            case 'save_budget':
                $this->setup->saveBudgets($in('monthly'), $in('run'), $in('warning'));
                $b = $this->setup->budgets();
                $this->audit->record($userId, 'setup.budget', 'budget', null, ['monthly_micros' => $b['monthly']['limit'], 'run_micros' => $b['run']['limit'], 'warning_pct' => $b['monthly']['warning_pct']]);
                return 'budget';
            case 'save_price':
                $role = $in('role');
                $this->setup->savePrice($role, $in('amount'), $in('quantity'), $in('units'), $in('note'));
                $this->audit->record($userId, 'setup.price', 'price', $role, ['version' => $this->setup->price($role)['pricing_version'] ?? null]);
                return 'price';
            case 'clear_price':
                $role = $in('role');
                if (!isset(Providers::ROLES[$role])) {
                    throw new \InvalidArgumentException('Unknown provider.');
                }
                $this->setup->clearPrice($role);
                $this->audit->record($userId, 'setup.price.clear', 'price', $role);
                return 'cleared';
            case 'test':
                $role = $in('role');
                if (!isset(ProviderProbe::DESCRIPTIONS[$role])) {
                    throw new \InvalidArgumentException('No test is available for that provider.');
                }
                $result = $this->probe->run($role);
                $this->setup->recordCheck($role, $result);
                $this->audit->record($userId, 'setup.test', 'provider', $role, ['ok' => $result['ok']]);
                return 'tested';
            default:
                throw new \InvalidArgumentException('Unknown setup action.');
        }
    }
}
