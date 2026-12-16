<?php

// CriticalPasswordTest.php — Destructive panel actions ask for the critical password.
//
// exports: CriticalPasswordTest
// used_by: none
// rules:   Turns RequireCriticalPassword back on (TestCase disables it). Add every new destructive route to GUARDED.
// agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_critical | Guarded routes, attempts, audit, no password in session

namespace Tests\Feature;

use App\Http\Middleware\RequireCriticalPassword;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Domain;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class CriticalPasswordTest extends TestCase
{
    private const PASSWORD = 'una-password-di-prova';

    private const GUARDED = [
        'subscriptions.destroy',
        'domains.destroy',
        'infrastructures.destroy',
        'infrastructures.update',
        'infrastructures.mysql.reset',
        'domains.backups.restore',
        'domains.backups.dokploy.restore',
        'domains.database.import',
        'domains.align-from',
        'domains.database-users.destroy',
    ];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withMiddleware(RequireCriticalPassword::class);
        config(['panel.critical_password' => self::PASSWORD]);
        Http::preventStrayRequests();
    }

    public function test_every_destructive_route_is_guarded(): void
    {
        foreach (self::GUARDED as $name) {
            $middleware = Route::getRoutes()->getByName($name)?->gatherMiddleware() ?? [];

            $this->assertNotEmpty(
                array_filter($middleware, fn (mixed $entry): bool => is_string($entry) && str_starts_with($entry, 'critical')),
                $name.' is not guarded',
            );
        }
    }

    public function test_domain_is_kept_without_the_password_and_with_a_wrong_one(): void
    {
        $domain = Domain::factory()->create();
        $this->actingAs(User::factory()->create());

        $this->delete(route('domains.destroy', $domain))
            ->assertSessionHasErrors(['critical_password' => __('panel.critical.required')]);

        $this->delete(route('domains.destroy', $domain), ['critical_password' => 'sbagliata'])
            ->assertSessionHasErrors(['critical_password' => __('panel.critical.wrong')]);

        $this->assertModelExists($domain);
        Http::assertNothingSent();
    }

    public function test_space_is_deleted_only_with_the_password(): void
    {
        $subscription = Subscription::factory()->create(['customer_id' => Customer::factory()->create()->id]);
        $confirmation = ['confirmation' => $subscription->deletionConfirmation()];
        $this->actingAs(User::factory()->create());

        $this->delete(route('subscriptions.destroy', $subscription), $confirmation)
            ->assertSessionHasErrors('critical_password');
        $this->assertModelExists($subscription);

        $this->delete(route('subscriptions.destroy', $subscription), [...$confirmation, 'critical_password' => self::PASSWORD])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('subscriptions.index'));
        $this->assertModelMissing($subscription);
    }

    public function test_actions_are_refused_while_the_password_is_not_configured(): void
    {
        config(['panel.critical_password' => '']);
        $domain = Domain::factory()->create();

        $this->actingAs(User::factory()->create())
            ->delete(route('domains.destroy', $domain), ['critical_password' => ''])
            ->assertSessionHasErrors(['critical_password' => __('panel.critical.not_configured')]);

        $this->assertModelExists($domain);
    }

    public function test_five_wrong_attempts_block_even_the_right_password(): void
    {
        $domain = Domain::factory()->create();
        $this->actingAs(User::factory()->create());

        foreach (range(1, 5) as $attempt) {
            $this->delete(route('domains.destroy', $domain), ['critical_password' => 'sbagliata-'.$attempt]);
        }

        $this->delete(route('domains.destroy', $domain), ['critical_password' => self::PASSWORD])
            ->assertSessionHasErrors(['critical_password' => __('panel.critical.too_many', ['minutes' => 15])]);

        $this->assertModelExists($domain);
    }

    public function test_the_password_never_reaches_the_session_or_the_audit_log(): void
    {
        $subscription = Subscription::factory()->create(['customer_id' => Customer::factory()->create()->id]);
        $this->actingAs(User::factory()->create());

        $this->delete(route('subscriptions.destroy', $subscription), ['confirmation' => 'x', 'critical_password' => 'sbagliata']);
        $this->assertNull(session()->getOldInput('critical_password'));

        $this->delete(route('subscriptions.destroy', $subscription), ['confirmation' => 'x', 'critical_password' => self::PASSWORD])
            ->assertSessionHasErrors('confirmation');
        $this->assertNull(session()->getOldInput('critical_password'));

        $this->assertSame(
            ['critical.denied', 'critical.confirmed'],
            AuditLog::query()->orderBy('id')->pluck('action')->all(),
        );
        $this->assertStringNotContainsString(self::PASSWORD, (string) AuditLog::query()->get()->toJson());
        $this->assertStringNotContainsString('sbagliata', (string) AuditLog::query()->get()->toJson());
    }

    public function test_infrastructure_asks_the_password_only_when_the_stack_changes(): void
    {
        $infrastructure = $this->panelInfrastructure();
        $this->actingAs(User::factory()->create());

        $this->put(route('infrastructures.update', $infrastructure), ['dokploy_backup_destination_id' => 'dest-1'])
            ->assertSessionHasNoErrors();
        $this->assertSame('dest-1', $infrastructure->refresh()->dokploy_backup_destination_id);

        $this->put(route('infrastructures.update', $infrastructure), ['enabled_services' => []])
            ->assertSessionHasErrors('critical_password');
        Http::assertNothingSent();
    }
}
