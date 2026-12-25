<?php

// SiteIsolationTest.php — A site gets only its own files, and never disappears from the panel while still online.
//
// exports: SiteIsolationTest
// used_by: none
// rules:   No request in these tests may mount the whole {slug}_data volume on a site.
// agent:   claude-opus-5-6 | anthropic | 2026-12-25 | s_20261225_folder | Own folder only, refused deletions, duplicate names

namespace Tests\Feature;

use App\Models\DokployApplication;
use App\Models\Domain;
use App\Models\Infrastructure;
use App\Models\SftpUser;
use App\Models\StorageShare;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SiteIsolationTest extends TestCase
{
    use LazilyRefreshDatabase;

    /**
     * @return array<string, array{string}>
     */
    public static function applicationStacks(): array
    {
        return ['generic' => ['generic'], 'static' => ['static'], 'php' => ['php'], 'laravel' => ['laravel'], 'node' => ['node']];
    }

    #[DataProvider('applicationStacks')]
    public function test_a_new_site_mounts_only_its_own_folder(string $stack): void
    {
        Http::preventStrayRequests();
        $this->fakeLaravelDokployAttach();
        $this->panelInfrastructure(['storage_root' => '/data', 'dokploy_environment_id' => 'env-infra-1']);

        $this->createDomain('shop.acme.test', $stack)->assertSessionHasNoErrors();

        Http::assertSent(fn (Request $request): bool => $this->isCall($request, 'mounts.create')
            && $request['type'] === 'bind'
            && $request['hostPath'] === '/var/lib/docker/volumes/infra1_data/_data/sftp_shop_acme_test'
            && $request['mountPath'] === '/data/sftp_shop_acme_test');
        Http::assertNotSent(fn (Request $request): bool => $this->isCall($request, 'mounts.create')
            && (isset($request['volumeName']) || $request['mountPath'] === '/data'));
        Http::assertSent(fn (Request $request): bool => $this->isCall($request, 'application.saveEnvironment')
            && str_contains((string) $request['env'], "DOKHOSTS_STORAGE_PATH=/data/sftp_shop_acme_test\n"));
    }

    public function test_the_folder_exists_before_the_site_mounts_it(): void
    {
        Http::preventStrayRequests();
        $this->fakeLaravelDokployAttach();
        $this->panelInfrastructure(['storage_root' => '/data', 'dokploy_environment_id' => 'env-infra-1']);

        $this->createDomain('shop.acme.test', 'generic');

        $calls = Http::recorded()->map(fn (array $pair): string => $pair[0]->url())->values();
        $sync = $calls->search('http://infra1-sftp-sync:8787/sync');
        $mount = $calls->search('https://dokploy.test/api/mounts.create');

        $this->assertIsInt($sync);
        $this->assertIsInt($mount);
        $this->assertLessThan($mount, $sync);
        Http::assertSent(fn (Request $request): bool => $request->url() === 'http://infra1-sftp-sync:8787/sync'
            && in_array('/data/sftp_shop_acme_test', $request['directories'], true));
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafeFolders(): array
    {
        return [
            'the whole volume' => ['/data'],
            'the whole volume with slash' => ['/data/'],
            'parent' => ['/data/..'],
            'another site through parent' => ['/data/shop/../other'],
            'current folder' => ['/data/.'],
            'double slash' => ['/data//other'],
            'outside' => ['/etc'],
            'similar root' => ['/data-other/shop'],
            'line break' => ["/data/shop\n"],
        ];
    }

    #[DataProvider('unsafeFolders')]
    public function test_a_folder_that_is_not_of_one_site_creates_nothing(string $path): void
    {
        Http::preventStrayRequests();
        $this->fakeLaravelDokployAttach();
        $domain = $this->hostingDomain($this->panelInfrastructure(['storage_root' => '/data', 'dokploy_environment_id' => 'env-infra-1']));
        StorageShare::factory()->create(['domain_id' => $domain->id, 'path' => $path]);

        $this->actingAs(User::factory()->create())
            ->post(route('domains.service.store', $domain))
            ->assertSessionHasErrors('attach_service');

        $this->assertSame('none', $domain->fresh()->stack->value);
        Http::assertNotSent(fn (Request $request): bool => $this->isCall($request, 'application.create'));
        Http::assertNotSent(fn (Request $request): bool => $this->isCall($request, 'mounts.create'));
    }

    /**
     * @return array<string, array{int, array<string, string>|string}>
     */
    public static function refusedDeletions(): array
    {
        return [
            'server error' => [500, ['message' => 'Docker is not responding']],
            'key refused' => [401, ['message' => 'Unauthorized']],
            'generic 404' => [404, ['message' => 'Not found']],
            'proxy 404' => [404, '404 page not found'],
        ];
    }

    /**
     * @param  array<string, string>|string  $body
     */
    #[DataProvider('refusedDeletions')]
    public function test_the_domain_stays_when_dokploy_does_not_delete_the_application(int $status, array|string $body): void
    {
        Http::preventStrayRequests();
        $domain = $this->siteWithApplication($status, $body);

        $this->actingAs(User::factory()->create())
            ->delete(route('domains.destroy', $domain))
            ->assertSessionHasErrors('domain');

        $this->assertDatabaseHas('domains', ['id' => $domain->id]);
        $this->assertDatabaseHas('dokploy_applications', ['dokploy_application_id' => 'app-shop']);
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'http://infra1-sftp-sync:8787/sync');
    }

    public function test_the_domain_goes_away_when_the_application_is_already_gone(): void
    {
        Http::preventStrayRequests();
        $domain = $this->siteWithApplication(404, ['message' => 'Application not found', 'code' => 'NOT_FOUND']);

        $this->actingAs(User::factory()->create())
            ->delete(route('domains.destroy', $domain))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseMissing('domains', ['id' => $domain->id]);
    }

    public function test_deleting_a_space_stops_when_dokploy_refuses(): void
    {
        Http::preventStrayRequests();
        $domain = $this->siteWithApplication(500, ['message' => 'Docker is not responding']);

        $this->actingAs(User::factory()->create())
            ->delete(route('subscriptions.destroy', $domain->subscription_id), ['confirmation' => $domain->fqdn])
            ->assertSessionHasErrors('confirmation');

        $this->assertDatabaseHas('subscriptions', ['id' => $domain->subscription_id]);
        $this->assertDatabaseHas('domains', ['id' => $domain->id]);
    }

    public function test_a_new_domain_does_not_duplicate_an_application_made_on_dokploy(): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://dokploy.test/api/project.all' => Http::response([
                ['environments' => [['applications' => [['name' => 'shop.acme.test']]]]],
            ]),
        ]);
        $this->fakeLaravelDokployAttach();
        $this->panelInfrastructure(['storage_root' => '/data', 'dokploy_environment_id' => 'env-infra-1']);

        $this->createDomain('shop.acme.test', 'generic')->assertSessionHasErrors('stack');

        $this->assertDatabaseCount('domains', 0);
        Http::assertNotSent(fn (Request $request): bool => $this->isCall($request, 'application.create'));
        Http::assertNotSent(fn (Request $request): bool => $request->url() === 'http://infra1-sftp-sync:8787/sync');
    }

    private function createDomain(string $fqdn, string $stack): TestResponse
    {
        return $this->actingAs(User::factory()->create())
            ->post(route('subscriptions.domains.store', Subscription::factory()->create()), [
                'fqdn' => $fqdn,
                'infra_slug' => 'infra1',
                'stack' => $stack,
            ]);
    }

    private function hostingDomain(Infrastructure $infrastructure): Domain
    {
        return Domain::factory()->create([
            'infrastructure_id' => $infrastructure->id,
            'infra_slug' => $infrastructure->slug,
            'fqdn' => 'shop.acme.test',
            'stack' => 'none',
        ]);
    }

    /**
     * @param  array<string, string>|string  $body
     */
    private function siteWithApplication(int $status, array|string $body): Domain
    {
        Http::fake(['https://dokploy.test/api/application.delete' => Http::response($body, $status)]);
        $this->fakeLaravelDokployAttach();
        $domain = $this->hostingDomain($this->panelInfrastructure());
        DokployApplication::factory()->create(['domain_id' => $domain->id, 'dokploy_application_id' => 'app-shop']);
        SftpUser::factory()->create(['domain_id' => $domain->id, 'infrastructure_id' => $domain->infrastructure_id]);

        return $domain;
    }

    private function isCall(Request $request, string $procedure): bool
    {
        return $request->url() === 'https://dokploy.test/api/'.$procedure;
    }
}
