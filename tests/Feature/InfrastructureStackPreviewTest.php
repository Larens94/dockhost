<?php

// InfrastructureStackPreviewTest.php — The preview says what «Aggiorna stack» restarts, and touches nothing.
//
// exports: InfrastructureStackPreviewTest
// used_by: none
// rules:   The baseline is the file pushed by a real updateStack, so preview and update cannot drift apart.
// agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_preview | Preview before «Aggiorna stack»

namespace Tests\Feature;

use App\Models\Infrastructure;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class InfrastructureStackPreviewTest extends TestCase
{
    /** @var list<string> */
    private const SERVICES = ['mariadb', 'postgres', 'sftp', 'phpmyadmin'];

    private string $deployedStack = '';

    /** @var list<array<string, string>> */
    private array $containers = [];

    private function deployedInfrastructure(): Infrastructure
    {
        Http::preventStrayRequests();
        Http::fake([
            ...$this->dokployComposeStatusFakes(),
            'https://dokploy.test/api/compose.one*' => fn () => Http::response([
                'composeId' => 'compose-1',
                'appName' => 'infra1-7guive',
                'composeStatus' => 'done',
                'composeFile' => $this->deployedStack,
            ]),
            'https://dokploy.test/api/docker.getContainers' => fn () => Http::response($this->containers),
            'https://dokploy.test/api/compose.*' => Http::response(['ok' => true]),
        ]);

        $infrastructure = $this->panelInfrastructure([
            'dokploy_compose_id' => 'compose-1',
            'sftp_host_port' => 2222,
            'sftp_sync_token' => 'token-sync',
            'phpmyadmin_domain' => 'pma.example.test',
            'enabled_services' => self::SERVICES,
        ]);

        $this->actingAs(User::factory()->create())
            ->put(route('infrastructures.update', $infrastructure), ['enabled_services' => self::SERVICES])
            ->assertSessionHasNoErrors();

        Http::assertSent(function (Request $request): bool {
            if (! str_ends_with($request->url(), '/compose.update')) {
                return false;
            }

            $this->deployedStack = (string) $request['composeFile'];

            return true;
        });

        return $infrastructure->refresh();
    }

    /**
     * @param  list<string>  $services
     */
    private function preview(Infrastructure $infrastructure, array $services = self::SERVICES): TestResponse
    {
        return $this->getJson(route('infrastructures.stack-preview', [$infrastructure, 'enabled_services' => $services]));
    }

    /**
     * @return array<string, string>
     */
    private function statuses(TestResponse $response): array
    {
        return collect($response->assertOk()->json('services'))->pluck('status', 'key')->all();
    }

    public function test_nothing_changes_right_after_an_update(): void
    {
        $response = $this->preview($this->deployedInfrastructure());

        $this->assertSame(['unchanged'], array_values(array_unique($this->statuses($response))));
        $this->assertArrayHasKey('mariadb', $this->statuses($response));
        $response->assertJsonPath('shared', [])->assertJsonPath('orphans', []);
    }

    public function test_an_old_sftp_script_restarts_only_the_sidecar(): void
    {
        $infrastructure = $this->deployedInfrastructure();
        $this->deployedStack = str_replace('keeps_site_files', 'versione_vecchia', $this->deployedStack);

        $response = $this->preview($infrastructure);

        $this->assertSame(['sftp-sync'], array_keys($this->statuses($response), 'changed', true));
        $this->assertNotContains('added', $this->statuses($response));
        $this->assertNotContains('removed', $this->statuses($response));
        $this->assertSame(['command'], collect($response->json('services'))->firstWhere('key', 'sftp-sync')['parts']);
    }

    public function test_a_changed_database_is_reported_without_its_password(): void
    {
        $infrastructure = $this->deployedInfrastructure();
        $infrastructure->update(['mysql_root_password' => 'NuovaPasswordRoot']);

        $response = $this->preview($infrastructure);

        $this->assertSame('changed', $this->statuses($response)['mariadb']);
        $this->assertSame('unchanged', $this->statuses($response)['postgres']);
        $this->assertStringNotContainsString('NuovaPasswordRoot', $response->content());
        $this->assertStringNotContainsString('token-sync', $response->content());
    }

    public function test_a_deselected_service_and_an_old_container_are_reported(): void
    {
        $infrastructure = $this->deployedInfrastructure();
        $this->containers = [
            ['name' => 'infra1-vecchio-mariadb-1', 'containerId' => 'ghost', 'state' => 'running'],
            ['name' => 'infra1-7guive-mariadb-1', 'containerId' => 'vivo', 'state' => 'running'],
        ];

        $response = $this->preview($infrastructure, ['mariadb', 'postgres', 'sftp']);

        $this->assertSame('removed', $this->statuses($response)['phpmyadmin']);
        $response->assertJsonPath('orphans', ['infra1-vecchio-mariadb-1']);
        $this->assertContains('phpmyadmin', $infrastructure->refresh()->enabled_services);
    }

    public function test_preview_only_reads(): void
    {
        $infrastructure = $this->deployedInfrastructure();
        $before = $infrastructure->getAttributes();
        $writes = fn (): int => Http::recorded(fn (Request $request): bool => $request->method() !== 'GET')->count();
        $sent = $writes();

        $this->preview($infrastructure)->assertOk();

        $this->assertSame($sent, $writes());
        $this->assertSame($before, $infrastructure->refresh()->getAttributes());
    }

    public function test_missing_stack_is_an_error_and_not_an_empty_preview(): void
    {
        $infrastructure = $this->deployedInfrastructure();
        $this->deployedStack = '';

        $this->preview($infrastructure)->assertUnprocessable()->assertJsonStructure(['message']);
    }

    public function test_guests_cannot_see_the_preview(): void
    {
        $this->preview($this->panelInfrastructure())->assertUnauthorized();
    }
}
