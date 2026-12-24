<?php

// LoginController.php — LoginController module.
//
// exports: LoginController | LoginController::create(): Response | LoginController::store(Request $request): RedirectResponse | LoginController::destroy(Request $request): RedirectResponse
// used_by: routes/web.php
// rules:   Non-admin intended URL MUST be domains.index — not customers (404 for members).
//          The password is the only login factor: keep the attempt limits.
// agent:   codedna-cli (no-llm) | codedna-cli | 2026-09-21 | codedna-cli | initial CodeDNA annotation pass
// agent:   composer-2.5-fast | cursor | 2026-09-24 | s_domain_iam | Post-login redirect by is_admin.
// agent:   composer-2.5-fast | cursor | 2026-09-24 | s_panel_2fa | Password step then TOTP when enabled.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | 2FA step removed, attempt limits added

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class LoginController extends Controller
{
    private const MAX_ATTEMPTS_PER_ACCOUNT = 5;

    private const MAX_ATTEMPTS_PER_IP = 30;

    private const DECAY_SECONDS = 900;

    public function create(): Response
    {
        return Inertia::render('Auth/Login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $limits = $this->attemptLimits($request, $credentials['email']);

        foreach ($limits as $key => $maxAttempts) {
            if (RateLimiter::tooManyAttempts($key, $maxAttempts)) {
                throw ValidationException::withMessages([
                    'email' => __('panel.auth.too_many_attempts', [
                        'minutes' => (int) ceil(RateLimiter::availableIn($key) / 60),
                    ]),
                ]);
            }
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            foreach (array_keys($limits) as $key) {
                RateLimiter::hit($key, self::DECAY_SECONDS);
            }

            throw ValidationException::withMessages([
                'email' => __('panel.auth.invalid_credentials'),
            ]);
        }

        RateLimiter::clear(array_key_first($limits));

        $user = $request->user();

        $request->session()->regenerate();

        $home = $user instanceof User && ! $user->isAdmin()
            ? route('domains.index')
            : route('customers.index');

        return redirect()->intended($home);
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }

    /**
     * Limiter key => allowed failures. The first key is cleared after a successful login.
     *
     * Rules:   NEVER limit by email alone: anybody could lock the administrator out.
     *
     * @return array<string, int>
     */
    private function attemptLimits(Request $request, string $email): array
    {
        return [
            'login:'.sha1(Str::lower($email).'|'.$request->ip()) => self::MAX_ATTEMPTS_PER_ACCOUNT,
            'login-ip:'.$request->ip() => self::MAX_ATTEMPTS_PER_IP,
        ];
    }
}
