<?php

// RecreateMysqlDatadirTest.php — RecreateMysqlDatadirTest module.
//
// exports: RecreateMysqlDatadirTest | RecreateMysqlDatadirTest::test_authenticated_user_recreates_only_the_mariadb_volume(): void | RecreateMysqlDatadirTest::test_reset_requires_matching_slug(): void | RecreateMysqlDatadirTest::test_reset_is_refused_while_site_databases_exist(): void | RecreateMysqlDatadirTest::test_reset_is_not_found_when_disabled(): void
// used_by: none
// rules:   Datadir reset is off by default (404); these tests turn infra.mysql_datadir_reset_enabled on.
//          Datadir reset keeps the old MariaDB volume (no cleanUnusedVolumes) and is refused while database accounts exist.
// agent:   codedna-cli (no-llm) | codedna-cli | 2026-09-21 | codedna-cli | initial CodeDNA annotation pass
//          claude-opus-5-5 | anthropic | 2026-12-13 | s_20261213_tenant_grants | Keep old volume, refuse with site databases
// message:

namespace Tests\Feature;

use App\Models\DatabaseAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class RecreateMysqlDatadirTest extends TestCase
{
    use LazilyRefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['infra.mysql_datadir_reset_enabled' => true]);
    }

    public function test_reset_is_not_found_when_disabled(): void
    {
        Http::preventStrayRequests();
        config(['infra.mysql_datadir_reset_enabled' => false]);

        $infrastructure = $this->panelInfrastructure(['slug' => 'infra1', 'mariadb_volume_generation' => 0]);

        $this->actingAs(User::factory()->create())
            ->post(route('infrastructures.mysql.reset', $infrastructure), ['slug' => 'infra1'])
            ->assertNotFound();

        $this->assertSame(0, $infrastructure->refresh()->mariadb_volume_generation);
        Http::assertNothingSent();
    }

    public function test_authenticated_user_recreates_only_the_mariadb_volume(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            ...$this->dokployComposeStatusFakes(),
            'https://dokploy.test/api/compose.stop' => Http::response(['ok' => true]),
            'https://dokploy.test/api/compose.update' => Http::response(['ok' => true]),
            'https://dokploy.test/api/compose.saveEnvironment' => Http::response(['ok' => true]),
            'https://dokploy.test/api/compose.deploy' => Http::response(['ok' => true]),
            'https://dokploy.test/api/domain.create' => Http::response(['ok' => true]),
        ]);

        $user = User::factory()->create();
        $infrastructure = $this->panelInfrastructure([
            'slug' => 'infra1',
            'dokploy_compose_id' => 'compose-1',
            'mariadb_volume_generation' => 0,
            'mariadb_volume_name' => null,
        ]);

        $this->actingAs($user)
            ->from(route('infrastructures.show', $infrastructure))
            ->post(route('infrastructures.mysql.reset', $infrastructure), [
                'slug' => 'infra1',
            ])
            ->assertRedirect(route('infrastructures.show', $infrastructure));

        $infrastructure->refresh();

        $this->assertSame(1, $infrastructure->mariadb_volume_generation);
        $this->assertSame('infra1_mariadb_v1', $infrastructure->mariadb_volume_name);

        Http::assertSent(fn (Request $request): bool => $request->url() === 'https://dokploy.test/api/compose.stop'
            && $request['composeId'] === 'compose-1');

        Http::assertSent(function (Request $request): bool {
            return $request->url() === 'https://dokploy.test/api/compose.update'
                && str_contains((string) $request['composeFile'], 'name: infra1_mariadb_v1');
        });

        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://dokploy.test/api/settings.cleanUnusedVolumes');
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://dokploy.test/api/compose.delete');
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'https://dokploy.test/api/project.remove');
    }

    public function test_reset_requires_matching_slug(): void
    {
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $infrastructure = $this->panelInfrastructure(['slug' => 'infra1']);

        $this->actingAs($user)
            ->from(route('infrastructures.show', $infrastructure))
            ->post(route('infrastructures.mysql.reset', $infrastructure), [
                'slug' => 'infra2',
            ])
            ->assertSessionHasErrors('slug');
    }

    public function test_reset_is_refused_while_site_databases_exist(): void
    {
        Http::preventStrayRequests();

        $user = User::factory()->create();
        $infrastructure = $this->panelInfrastructure(['slug' => 'infra1', 'mariadb_volume_generation' => 0]);
        DatabaseAccount::factory()->create([
            'infrastructure_id' => $infrastructure->id,
            'infra_slug' => $infrastructure->slug,
        ]);

        $this->actingAs($user)
            ->from(route('infrastructures.show', $infrastructure))
            ->post(route('infrastructures.mysql.reset', $infrastructure), [
                'slug' => 'infra1',
            ])
            ->assertSessionHasErrors('slug');

        $this->assertSame(0, $infrastructure->refresh()->mariadb_volume_generation);
        Http::assertNothingSent();
    }
}
