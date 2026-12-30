<?php

declare(strict_types=1);

namespace MorningBrief\Application;

use MorningBrief\Http\Request;
use MorningBrief\Http\Response;
use MorningBrief\Http\View;

/** Owner username and password changes from the newsroom. */
final class AccountController
{
    public const PAGE = '/admin/account';

    public function __construct(
        private readonly AuthService $auth,
        private readonly Audit $audit,
        private readonly View $view,
        private readonly string $base,
        private readonly string $sessionName,
    ) {
    }

    /** @param array<string, mixed> $user @param array<string, mixed> $data */
    public function handle(Request $request, array $user, array $data): Response
    {
        $method = $request->method === 'HEAD' ? 'GET' : $request->method;
        $error = null;
        $old = ['username' => (string) $user['username']];
        if ($request->method === 'POST') {
            $current = (string) ($request->post['current_password'] ?? '');
            $username = is_string($request->post['username'] ?? null) ? $request->post['username'] : '';
            $password = (string) ($request->post['password'] ?? '');
            $confirm = (string) ($request->post['password_confirm'] ?? '');
            $old['username'] = $username;
            try {
                $result = $this->auth->updateAccount((int) $user['id'], $current, $username, $password, $confirm, $request->ip());
                $token = $request->cookies[$this->sessionName] ?? null;
                $this->auth->revokeAllExcept((int) $user['id'], is_string($token) ? $token : null);
                $this->audit->record((int) $user['id'], 'account.updated', 'user', (string) $user['id'], [
                    'username_changed' => $result['username_changed'],
                    'password_changed' => $result['password_changed'],
                    'username' => $result['username'],
                ]);
                return Response::redirect($this->base . self::PAGE . '?saved=1');
            } catch (\InvalidArgumentException $e) {
                $error = $e->getMessage();
                if ($error === 'The current password was not recognised.' || $error === 'Too many attempts. Try again later.') {
                    $this->audit->record((int) $user['id'], 'account.reauth_failed', 'user', (string) $user['id'], [
                        'locked' => $error === 'Too many attempts. Try again later.',
                    ]);
                }
            }
        }
        if ($method !== 'GET' && $method !== 'POST') {
            return Response::html($this->view->render('error', ['title' => 'Not found', 'message' => 'That admin page does not exist.']), 404);
        }
        $fresh = $this->auth->activeUser((int) $user['id']) ?? $user;
        return Response::html($this->view->render('admin/account', $data + [
            'user' => $fresh,
            'username' => (string) $fresh['username'],
            'password_min' => $this->auth->passwordMin(),
            'error' => $error,
            'saved' => isset($request->query['saved']),
            'old' => $old,
        ], 'admin_layout'));
    }
}
