<?php

// DomainReadonlyRoleTest.php — A readonly member cannot change anything on the domain.
//
// exports: DomainReadonlyRoleTest
// used_by: none
// rules:   Reads the route list: a new mutating domain route without a role check fails here.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_roles | Every domains/{domain} mutation

namespace Tests\Feature;

use App\Enums\DomainMemberRole;
use App\Http\Middleware\EnsureUserIsAdmin;
use App\Http\Middleware\RequireCriticalPassword;
use App\Models\DatabaseAccount;
use App\Models\Domain;
use App\Models\DomainAlias;
use App\Models\DomainBackup;
use App\Models\SftpUser;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route as Router;
use Tests\TestCase;

class DomainReadonlyRoleTest extends TestCase
{
    use LazilyRefreshDatabase;

    public function test_every_mutating_domain_route_refuses_a_readonly_member(): void
    {
        Http::preventStrayRequests();
        $this->withoutMiddleware(RequireCriticalPassword::class);

        $domain = Domain::factory()->create();
        $member = $this->member($domain, DomainMemberRole::Readonly);
        $parameters = [
            'domain' => $domain->id,
            'databaseAccount' => DatabaseAccount::factory()->create(['domain_id' => $domain->id])->id,
            'sftpUser' => SftpUser::factory()->create(['domain_id' => $domain->id])->id,
            'alias' => DomainAlias::factory()->create(['domain_id' => $domain->id])->id,
            'backup' => $this->backup($domain)->id,
            'user' => $member->id,
        ];

        $routes = collect(Router::getRoutes()->getRoutes())->filter(
            fn (Route $route): bool => str_starts_with($route->uri(), 'domains/{domain}')
                && ! in_array('GET', $route->methods(), true)
                && ! in_array('admin', $route->gatherMiddleware(), true)
                && ! in_array(EnsureUserIsAdmin::class, $route->gatherMiddleware(), true),
        );
        $this->assertGreaterThan(20, $routes->count());

        $statuses = $routes->mapWithKeys(function (Route $route) use ($member, $parameters): array {
            $uri = preg_replace_callback('/\{(\w+)\}/', fn (array $match): string => (string) $parameters[$match[1]], $route->uri());

            return [$route->methods()[0].' '.$route->uri() => $this->actingAs($member)->call($route->methods()[0], '/'.$uri)->status()];
        });

        $this->assertSame([], $statuses->reject(fn (int $status): bool => $status === 403)->all());
    }

    public function test_developer_can_still_change_backup_settings(): void
    {
        $domain = Domain::factory()->create(['backup_retain_days' => 14]);

        $this->actingAs($this->member($domain, DomainMemberRole::Developer))
            ->post(route('domains.backups.settings', $domain), [
                'backup_enabled' => true,
                'backup_schedule' => '0 3 * * *',
                'backup_retain_days' => 30,
            ])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(30, (int) $domain->fresh()->backup_retain_days);
    }

    private function member(Domain $domain, DomainMemberRole $role): User
    {
        $member = User::factory()->member()->create();
        $member->domains()->attach($domain, ['role' => $role->value]);

        return $member;
    }

    private function backup(Domain $domain): DomainBackup
    {
        return DomainBackup::query()->create([
            'domain_id' => $domain->id,
            'kind' => 'database',
            'status' => 'completed',
        ]);
    }
}
