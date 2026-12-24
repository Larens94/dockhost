<?php

// DokployBackupRestoreTest.php — S3 restore from the panel and backups of alias tenant databases.
//
// exports: DokployBackupRestoreTest
// used_by: none
// rules:   Http fakes only — no live Dokploy. Every refusal must happen before the site database is opened.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | Route order, ownership, cut dumps, tenant schedules

namespace Tests\Feature;

use App\Enums\DomainMemberRole;
use App\Models\DatabaseAccount;
use App\Models\Domain;
use App\Models\DomainAlias;
use App\Models\User;
use App\Services\Hosting\DokployDomainBackupService;
use App\Services\Hosting\DomainBackupManager;
use Illuminate\Foundation\Testing\LazilyRefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Illuminate\Validation\ValidationException;
use Mockery;
use Tests\TestCase;

class DokployBackupRestoreTest extends TestCase
{
    use LazilyRefreshDatabase;

    private const ROOT = 'infra1-7guive_mariadb/infra1/';

    public function test_restore_route_reaches_the_remote_restore(): void
    {
        $domain = $this->domain();
        $manager = Mockery::mock(DomainBackupManager::class);
        $manager->shouldReceive('restoreRemoteFile')->once()
            ->with(Mockery::on(fn (Domain $d): bool => $d->is($domain)), self::ROOT.'example.it/a.sql.gz');
        $this->app->instance(DomainBackupManager::class, $manager);

        $this->actingAs(User::factory()->create())
            ->post(route('domains.backups.dokploy.restore', $domain), ['backup_file' => self::ROOT.'example.it/a.sql.gz'])
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('domains.show', ['domain' => $domain, 'tab' => 'database']));
    }

    public function test_readonly_member_cannot_restore(): void
    {
        $domain = $this->domain();
        $member = User::factory()->member()->create();
        $member->domains()->attach($domain, ['role' => DomainMemberRole::Readonly->value]);

        $this->actingAs($member)
            ->post(route('domains.backups.dokploy.restore', $domain), ['backup_file' => 'x'])
            ->assertForbidden();
    }

    public function test_backups_of_similar_domains_are_neither_listed_nor_restored(): void
    {
        $domain = $this->domain();
        $own = self::ROOT.'example.it/2026-12-24.sql.gz';
        $foreign = [
            self::ROOT.'shop.example.it/2026-12-24.sql.gz',
            self::ROOT.'tenants/example.it/shop.example.it/2026-12-24.sql.gz',
        ];
        $this->fakeDokploy([$own, ...$foreign]);

        $files = app(DokployDomainBackupService::class)->listRemoteFiles($domain);
        $this->assertSame([$own], array_column($files, 'Path'));

        foreach ($foreign as $path) {
            $this->restore($domain, $path)->assertSessionHasErrors('backup');
        }

        Http::assertNotSent(fn (Request $request): bool => str_contains($request->url(), 'getDownloadUrl'));
    }

    public function test_cut_dump_is_refused_and_the_temporary_file_is_removed(): void
    {
        $domain = $this->domain();
        $path = self::ROOT.'example.it/2026-12-24.sql.gz';
        $this->fakeDokploy([$path], gzencode("DROP TABLE IF EXISTS `t`;\n"));
        $before = glob(sys_get_temp_dir().'/dokhosts-restore-*');

        $this->restore($domain, $path)->assertSessionHasErrors([
            'backup' => __('panel.domains.show.backup_restore_failed', ['error' => __('panel.domains.show.backup_file_incomplete')]),
        ]);

        $this->assertSame($before, glob(sys_get_temp_dir().'/dokhosts-restore-*'));
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'getDownloadUrl')
            && $request['backupId'] === 'bk-main' && $request['fileName'] === '2026-12-24.sql.gz');
    }

    public function test_failed_download_does_not_reveal_the_signed_link(): void
    {
        $domain = $this->domain();
        $path = self::ROOT.'example.it/2026-12-24.sql.gz';
        $this->fakeDokploy([$path], 'denied', 403);

        $response = $this->restore($domain, $path)->assertSessionHasErrors('backup');
        $this->assertStringNotContainsString('firma-segreta', (string) json_encode(session('errors')?->all()));
    }

    public function test_every_tenant_database_gets_its_own_schedule(): void
    {
        $domain = $this->domain(['dokploy_backup_id' => null]);
        $first = $this->tenantAlias($domain, 'uno.it');
        $second = $this->tenantAlias($domain, 'due.it');
        DomainAlias::factory()->create(['domain_id' => $domain->id, 'fqdn' => 'senza-db.it']);

        Http::fake([
            '*/compose.one*' => Http::response(['composeId' => 'compose-1', 'backups' => []]),
            '*/backup.create' => fn (Request $request) => $request['database'] === 'due.it'
                ? Http::response(['message' => 'no'], 500)
                : Http::response(['backupId' => 'bk-'.$request['database']]),
            '*/backup.update' => Http::response(['ok' => true]),
        ]);

        try {
            app(DokployDomainBackupService::class)->syncSettings($domain);
            $this->fail('A failed tenant schedule must be reported.');
        } catch (ValidationException) {
        }

        $this->assertSame('bk-d_example_it', $domain->fresh()->dokploy_backup_id);
        $this->assertSame('bk-uno.it', $first->fresh()->dokploy_backup_id);
        $this->assertNull($second->fresh()->dokploy_backup_id);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'backup.create')
            && $request['database'] === 'uno.it' && $request['prefix'] === 'infra1/tenants/example.it/uno.it');

        $domain->refresh()->update(['backup_enabled' => false]);
        app(DokployDomainBackupService::class)->syncSettings($domain);
        Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), 'backup.update')
            && $request['backupId'] === 'bk-uno.it' && $request['enabled'] === false);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function domain(array $attributes = []): Domain
    {
        $infrastructure = $this->panelInfrastructure([
            'slug' => 'infra1',
            'dokploy_compose_id' => 'compose-1',
            'dokploy_backup_destination_id' => 'dest-1',
            'mysql_root_password' => 'root-secret',
        ]);
        $domain = Domain::factory()->create([
            'infrastructure_id' => $infrastructure->id,
            'infra_slug' => 'infra1',
            'fqdn' => 'example.it',
            'backup_enabled' => true,
            'dokploy_backup_id' => 'bk-main',
            ...$attributes,
        ]);
        DatabaseAccount::factory()->create([
            'domain_id' => $domain->id,
            'infrastructure_id' => $infrastructure->id,
            'infra_slug' => 'infra1',
            'database_name' => 'd_example_it',
        ]);

        return $domain->refresh();
    }

    private function tenantAlias(Domain $domain, string $fqdn): DomainAlias
    {
        return DomainAlias::factory()->create([
            'domain_id' => $domain->id,
            'fqdn' => $fqdn,
            'tenant_database_name' => $fqdn,
        ]);
    }

    /**
     * @param  list<string>  $paths
     */
    private function fakeDokploy(array $paths, string $dump = '', int $status = 200): void
    {
        Http::preventStrayRequests();
        Http::fake([
            '*/compose.one*' => Http::response(['composeId' => 'compose-1', 'appName' => 'infra1-7guive']),
            '*/backup.listBackupFiles*' => Http::response(array_map(fn (string $path): array => [
                'Name' => basename($path), 'Path' => $path, 'IsDir' => false, 'Size' => 10,
            ], $paths)),
            '*/backup.getDownloadUrl' => Http::response(['url' => 'https://s3.test/file?X-Amz-Signature=firma-segreta']),
            'https://s3.test/*' => Http::response($dump, $status),
        ]);
    }

    private function restore(Domain $domain, string $path): TestResponse
    {
        return $this->actingAs(User::factory()->create())
            ->post(route('domains.backups.dokploy.restore', $domain), ['backup_file' => $path]);
    }
}
