<?php

// app.php — HTTP application bootstrap.
//
// exports: none
// used_by: public/index.php
// rules:   SetLocale runs on the web group before HandleInertiaRequests so shared translations match the session.
// agent:   grok-4.7 | cursor | 2026-10-08 | s_panel_locale | Apply session locale on each web request.
//          claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_critical | Alias «critical», password never flashed

use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\HandleInertiaRequests;
use App\Http\Middleware\RequireCriticalPassword;
use App\Http\Middleware\SetLocale;
use App\Models\User;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (Schedule $schedule): void {
        if (config('dokploy.domain_backups_enabled')) {
            $schedule->command('domains:provision-dokploy-backups')->dailyAt('02:15');
        } else {
            $schedule->command('domains:run-database-backups')->hourly();
        }
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->trustProxies(at: '*');

        $middleware->web(append: [
            SetLocale::class,
            HandleInertiaRequests::class,
        ]);

        $middleware->alias([
            'admin' => EnsureUserIsAdmin::class,
            'critical' => RequireCriticalPassword::class,
        ]);

        $middleware->redirectGuestsTo(fn () => route('login'));
        $middleware->redirectUsersTo(function (Request $request) {
            $user = $request->user();

            if ($user instanceof User && ! $user->isAdmin()) {
                return route('domains.index');
            }

            return route('customers.index');
        });
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Rules: a refused form flashes its input to the session; the critical password must never be stored there.
        $exceptions->dontFlash([RequireCriticalPassword::FIELD]);

        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
