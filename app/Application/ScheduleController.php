<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Http\View;

final class ScheduleController
{
    public const PAGES = ['/admin/schedule', '/admin/schedule/enable', '/admin/notifications'];

    public function __construct(
        private readonly ScheduleService $schedules,
        private readonly AutomationService $automation,
        private readonly NotificationService $notifications,
        private readonly SetupService $setup,
        private readonly SettingsService $settings,
        private readonly Audit $audit,
        private readonly View $view,
        private readonly string $base,
        private readonly string $root,
    ) {
    }

    public function handle(Request $request, array $user, array $data): Response
    {
        $userId = (int) $user['id'];
        return match ($request->path) {
            '/admin/schedule/enable' => $this->enable($request, $userId, $data),
            '/admin/notifications' => $this->notificationsPage($request, $userId, $data),
            default => $this->schedule($request, $userId, $data),
        };
    }

    private function schedule(Request $request, int $userId, array $data): Response
    {
        $error = null;
        $old = [];
        if ($request->method === 'POST') {
            $in = $request->post;
            $str = static fn (string $k): string => is_string($in[$k] ?? null) ? $in[$k] : '';
            $id = (int) $str('id');
            $action = $str('action');
            try {
                switch ($action) {
                    case 'save':
                        $saved = $this->schedules->save($in, $id > 0 ? $id : null);
                        $row = $this->schedules->find($saved);
                        $this->audit->record($userId, $id > 0 ? 'schedule.update' : 'schedule.add', 'scheduled_run', (string) $saved, array_intersect_key($row, array_flip(['name', 'repeat_kind', 'weekdays', 'one_off_date', 'hours_back', 'start_local', 'cutoff_local', 'ready_local', 'episode_minutes'])));
                        break;
                    case 'toggle':
                        $on = $str('on') === '1';
                        $this->schedules->toggle($id, $on);
                        $this->audit->record($userId, $on ? 'schedule.on' : 'schedule.off', 'scheduled_run', (string) $id);
                        break;
                    case 'delete':
                        if ($str('confirm') !== '1') {
                            throw new \InvalidArgumentException('Tick the box to delete this scheduled run.');
                        }
                        $this->schedules->delete($id);
                        $this->audit->record($userId, 'schedule.delete', 'scheduled_run', (string) $id);
                        break;
                    case 'global':
                        $paused = $str('paused') === '1';
                        $this->schedules->setGlobal($paused, $str('late_policy'), $userId);
                        $this->audit->record($userId, 'schedule.global', 'schedule', null, ['paused' => $paused, 'late_policy' => $this->schedules->latePolicy()]);
                        break;
                    case 'options':
                        $this->automation->saveOptions($str('publish'), $str('art'), $userId);
                        break;
                    case 'disable':
                        $this->automation->disable($userId);
                        break;
                    case 'blackout':
                        $n = $this->schedules->addBlackout($str('from'), $str('to'), $str('note'));
                        $this->audit->record($userId, 'schedule.blackout_add', 'schedule', null, ['from' => $str('from'), 'to' => $str('to'), 'days' => $n]);
                        break;
                    case 'unblackout':
                        $this->schedules->removeBlackout($id);
                        $this->audit->record($userId, 'schedule.blackout_remove', 'schedule', (string) $id);
                        break;
                    case 'cancel':
                        if ($str('confirm') !== '1') {
                            throw new \InvalidArgumentException('Tick the box to cancel this run.');
                        }
                        $this->automation->cancel($id, $userId);
                        $back = $str('back');
                        if (preg_match('/^[0-9a-f-]{36}$/', $back) === 1) {
                            return Response::redirect($this->base . '/admin/runs/' . $back);
                        }
                        break;
                    default:
                        throw new \InvalidArgumentException('Unknown schedule action.');
                }
                return Response::redirect($this->base . '/admin/schedule?saved=1');
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
                $old = $in;
            }
        }
        return Response::html($this->view->render('admin/schedule', $data + [
            'schedules' => $this->schedules->all(),
            'upcoming' => $this->schedules->upcoming(),
            'blackouts' => $this->schedules->blackouts(),
            'recent' => $this->automation->recent(),
            'automation' => $this->automation->config(),
            'raised' => $this->automation->limitsRaised(),
            'paused' => $this->schedules->paused(),
            'late_policy' => $this->schedules->latePolicy(),
            'heartbeat' => $this->automation->heartbeat(),
            'collection' => $this->schedules->state('collection'),
            'cron' => AutomationService::cronCommand($this->root),
            'target_minutes' => (int) (((array) $this->settings->get('format'))['target_minutes'] ?? 15),
            'error' => $error, 'old' => $old, 'saved' => isset($request->query['saved']) && $error === null,
        ], 'admin_layout'), $error === null ? 200 : 422);
    }

    private function enable(Request $request, int $userId, array $data): Response
    {
        $error = null;
        if ($request->method === 'POST') {
            try {
                if (($request->post['confirm'] ?? '') !== '1') {
                    throw new \InvalidArgumentException('Tick the box to confirm.');
                }
                $this->automation->enable($userId, is_string($request->post['plan'] ?? null) ? $request->post['plan'] : '');
                return Response::redirect($this->base . '/admin/schedule?saved=1');
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
            }
        }
        return Response::html($this->view->render('admin/schedule-enable', $data + [
            'ready' => $this->automation->readiness(), 'automation' => $this->automation->config(),
            'upcoming' => $this->schedules->upcoming(5), 'heartbeat' => $this->automation->heartbeat(), 'error' => $error,
        ], 'admin_layout'));
    }

    private function notificationsPage(Request $request, int $userId, array $data): Response
    {
        $test = null;
        if ($request->method === 'POST') {
            if (($request->post['action'] ?? '') === 'test') {
                $test = $this->notifications->test();
                $this->audit->record($userId, 'notification.test', 'notification', null, ['ok' => $test['ok'], 'code' => $test['code']]);
            } else {
                $this->notifications->saveEnabled($request->post, $userId);
                $this->audit->record($userId, 'notification.settings', 'notification', null, $this->notifications->enabled());
                return Response::redirect($this->base . '/admin/notifications?saved=1');
            }
        }
        $smtp = $this->setup->options('notify');
        return Response::html($this->view->render('admin/notifications', $data + [
            'smtp' => $smtp, 'missing' => $this->notifications->missing(), 'kinds' => $this->notifications->enabled(),
            'events' => $this->notifications->recent(), 'test' => $test, 'error' => null,
            'saved' => isset($request->query['saved']) && $test === null,
        ], 'admin_layout'));
    }
}
