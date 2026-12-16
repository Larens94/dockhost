<?php

// RequireCriticalPassword.php — Ask for the critical-actions password before destructive panel actions.
//
// exports: RequireCriticalPassword | RequireCriticalPassword::handle(Request $request, Closure $next, ?string $onlyWhenPresent = null): Response
// used_by: bootstrap/app.php (alias «critical») → routes/web.php
// rules:   Fails closed: an empty PANEL_CRITICAL_PASSWORD refuses the action.
//          NEVER log, flash or return the password; only the route name goes to the audit log.
//          Every new route that deletes a site, an infrastructure or overwrites a database needs this middleware.
// agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_critical | Password, attempt limit and audit on destructive actions

namespace App\Http\Middleware;

use App\Services\Audit\AuditLogger;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

class RequireCriticalPassword
{
    public const FIELD = 'critical_password';

    private const MAX_ATTEMPTS = 5;

    private const DECAY_SECONDS = 900;

    public function __construct(private AuditLogger $audit) {}

    /**
     * Rules: $onlyWhenPresent limits the check to requests that carry that field (a route with a harmless use too).
     *
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next, ?string $onlyWhenPresent = null): Response
    {
        if ($onlyWhenPresent !== null && ! $request->has($onlyWhenPresent)) {
            return $next($request);
        }

        $expected = (string) config('panel.critical_password');

        if ($expected === '') {
            $this->refuse(__('panel.critical.not_configured'));
        }

        $limiterKey = 'critical-password:'.$request->user()?->getAuthIdentifier();

        if (RateLimiter::tooManyAttempts($limiterKey, self::MAX_ATTEMPTS)) {
            $this->refuse(__('panel.critical.too_many', [
                'minutes' => (int) ceil(RateLimiter::availableIn($limiterKey) / 60),
            ]));
        }

        $given = $request->input(self::FIELD);
        $given = is_string($given) ? trim($given) : '';

        if ($given === '') {
            $this->refuse(__('panel.critical.required'));
        }

        if (! hash_equals($expected, $given)) {
            RateLimiter::hit($limiterKey, self::DECAY_SECONDS);
            $this->audit->record('critical.denied', null, $this->auditMeta($request));
            $this->refuse(__('panel.critical.wrong'));
        }

        RateLimiter::clear($limiterKey);
        $request->offsetUnset(self::FIELD);
        $this->audit->record('critical.confirmed', null, $this->auditMeta($request));

        return $next($request);
    }

    private function refuse(string $message): never
    {
        throw ValidationException::withMessages([self::FIELD => $message]);
    }

    /**
     * @return array<string, string>
     */
    private function auditMeta(Request $request): array
    {
        return [
            'route' => (string) $request->route()?->getName(),
            'path' => $request->path(),
        ];
    }
}
