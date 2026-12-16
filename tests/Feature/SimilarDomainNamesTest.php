<?php

// SimilarDomainNamesTest.php — Similar domains never share a folder, a database or a database user.
//
// exports: SimilarDomainNamesTest
// used_by: none
// rules:   A shared database user means the new site resets the password of the old one, which then stops.
// agent:   claude-fable-5-2 | anthropic | 2026-12-17 | s_20261217_names | freeName and failed SFTP folders

namespace Tests\Feature;

use App\Enums\DatabaseEngine;
use App\Models\Domain;
use App\Models\SftpUser;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Infra\MysqlProvisioner;
use Illuminate\Support\Facades\Http;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SimilarDomainNamesTest extends TestCase
{
    /** @var list<array{0: string, 1: string}> database and user of each MariaDB call */
    private array $provisioned = [];

    private Subscription $subscription;

    /**
     * @param  list<string>  $failed
     */
    private function prepare(array $failed = []): void
    {
        Http::preventStrayRequests();
        Http::fake(['http://*-sftp-sync:8787/sync' => Http::response(['ok' => $failed === [], 'failed' => $failed])]);
        $this->fakeSftpSync();

        $mysql = Mockery::mock(MysqlProvisioner::class);
        $mysql->shouldReceive('provision')->andReturnUsing(function (string $database, string $username): void {
            $this->provisioned[] = [$database, $username];
        });
        $this->instance(MysqlProvisioner::class, $mysql);

        $this->panelInfrastructure();
        $this->subscription = Subscription::factory()->create();
        $this->actingAs(User::factory()->create());
    }

    private function createDomain(string $fqdn): ?Domain
    {
        $this->post(route('subscriptions.domains.store', $this->subscription), [
            'fqdn' => $fqdn,
            'create_database' => true,
            'engine' => DatabaseEngine::Mysql->value,
            'infra_slug' => 'infra1',
            'stack' => 'none',
        ]);

        return Domain::query()->where('fqdn', $fqdn)->first();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function similarDomains(): array
    {
        return [
            'dash and dot' => ['mio-negozio.it', 'mio.negozio.it'],
            'same long start' => ['ordini.negozio-clienti-esempio.it', 'ordini.negozio-clienti-esempio.com'],
        ];
    }

    #[DataProvider('similarDomains')]
    public function test_similar_domains_get_different_names(string $first, string $second): void
    {
        $this->prepare();

        $domains = [$this->createDomain($first), $this->createDomain($second)];

        $this->assertNotNull($domains[0]);
        $this->assertNotNull($domains[1]);
        $this->assertCount(2, array_unique(array_column($this->provisioned, 0)));
        $this->assertCount(2, array_unique(array_column($this->provisioned, 1)));

        $sftpUsers = array_map(fn (Domain $domain): SftpUser => $domain->sftpUsers()->sole(), $domains);

        $this->assertNotSame($sftpUsers[0]->username, $sftpUsers[1]->username);
        $this->assertNotSame($sftpUsers[0]->home_path, $sftpUsers[1]->home_path);

        foreach ([$this->provisioned[1][1], $sftpUsers[1]->username] as $name) {
            $this->assertLessThanOrEqual(32, strlen($name));
            $this->assertMatchesRegularExpression('/^[a-z][a-z0-9_]+$/', $name);
        }
    }

    public function test_a_domain_alone_keeps_the_usual_names(): void
    {
        $this->prepare();

        $domain = $this->createDomain('mio-negozio.it');

        $this->assertSame([['d_mio_negozio_it', 'u_mio_negozio_it']], $this->provisioned);
        $this->assertSame('sftp_mio_negozio_it', $domain?->sftpUsers()->sole()->username);
    }

    public function test_a_broken_folder_of_another_site_does_not_stop_the_new_one(): void
    {
        $this->prepare(['sftp_altro']);

        $this->assertNotNull($this->createDomain('nuovo.test'));
    }

    public function test_the_new_site_is_not_created_when_its_own_folder_fails(): void
    {
        $this->prepare(['sftp_nuovo_test']);

        $this->assertNull($this->createDomain('nuovo.test'));
        $this->assertSame(0, SftpUser::query()->count());
    }
}
