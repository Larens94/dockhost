<?php

// DatabaseUserKeepsTenantGrantsTest.php — Reset/resync of a site DB user keep the alias tenant databases.
//
// exports: DatabaseUserKeepsTenantGrantsTest | DatabaseUserKeepsTenantGrantsTest::test_only_the_first_mysql_account_holds_alias_tenant_databases(): void | DatabaseUserKeepsTenantGrantsTest::test_reset_password_passes_alias_tenant_databases(): void | DatabaseUserKeepsTenantGrantsTest::test_second_reset_within_cooldown_is_refused(): void | DatabaseUserKeepsTenantGrantsTest::test_failed_reset_does_not_start_the_cooldown(): void | DatabaseUserKeepsTenantGrantsTest::test_the_site_database_user_cannot_be_deleted(): void | DatabaseUserKeepsTenantGrantsTest::test_resync_regrants_alias_tenant_databases_without_dropping_the_user(): void
// used_by: none (PHPUnit entry)
// rules:   Regression for the 2026-12-13 outage: DokHosts reset/resync dropped the user and every tenant DB of a
//          multi-tenant Laravel site (stancl/tenancy) got 1044. Reset and resync must re-grant every
//          domain_aliases.tenant_database_name and never DROP user@'%'.
// agent:   claude-opus-5-5 | anthropic | 2026-12-13 | s_20261213_tenant_grants | Regression coverage for tenant grants
// message:

namespace Tests\Feature;

use App\Enums\DatabaseEngine;
use App\Enums\DatabasePrivilege;
use App\Models\DatabaseAccount;
use App\Models\Domain;
use App\Models\DomainAlias;
use App\Models\Infrastructure;
use App\Models\User;
use App\Services\Infra\MysqlProvisioner;
use Illuminate\Validation\ValidationException;
use Mockery;
use PDO;
use PDOStatement;
use Tests\TestCase;

class DatabaseUserKeepsTenantGrantsTest extends TestCase
{
    public function test_only_the_first_mysql_account_holds_alias_tenant_databases(): void
    {
        [$domain, $primary] = $this->multiTenantDomain();
        $extra = $this->mysqlAccount($domain, 'u_shop_extra', DatabasePrivilege::Select);

        $this->assertSame(['shop-one.it', 'shop-two.com'], $primary->aliasTenantDatabaseNames());
        $this->assertSame([], $extra->aliasTenantDatabaseNames());
    }

    public function test_reset_password_passes_alias_tenant_databases(): void
    {
        [$domain, $account] = $this->multiTenantDomain();

        $mysql = Mockery::mock(MysqlProvisioner::class);
        $mysql->shouldReceive('replaceSiteUser')
            ->once()
            ->withArgs(fn (
                string $database,
                string $username,
                string $password,
                DatabasePrivilege $privilege,
                Infrastructure $infrastructure,
                array $extraDatabases,
            ): bool => $database === 'd_shop'
                && $username === 'u_shop'
                && $extraDatabases === ['shop-one.it', 'shop-two.com']);
        $this->instance(MysqlProvisioner::class, $mysql);

        $this->actingAs(User::factory()->create())
            ->post(route('domains.database-users.reset-password', [$domain, $account]))
            ->assertRedirect(route('domains.show', ['domain' => $domain, 'tab' => 'database']));
    }

    public function test_second_reset_within_cooldown_is_refused(): void
    {
        [$domain, $account] = $this->multiTenantDomain();

        $mysql = Mockery::mock(MysqlProvisioner::class);
        $mysql->shouldReceive('replaceSiteUser')->once();
        $this->instance(MysqlProvisioner::class, $mysql);

        $user = User::factory()->create();
        $url = route('domains.database-users.reset-password', [$domain, $account]);

        $this->actingAs($user)->post($url)->assertSessionHasNoErrors();
        $this->actingAs($user)->post($url)->assertSessionHasErrors('database_account');
    }

    public function test_failed_reset_does_not_start_the_cooldown(): void
    {
        [$domain, $account] = $this->multiTenantDomain();

        $mysql = Mockery::mock(MysqlProvisioner::class);
        $mysql->shouldReceive('replaceSiteUser')
            ->once()
            ->andThrow(ValidationException::withMessages(['database_account' => 'MariaDB down']));
        $mysql->shouldReceive('replaceSiteUser')->once();
        $this->instance(MysqlProvisioner::class, $mysql);

        $user = User::factory()->create();
        $url = route('domains.database-users.reset-password', [$domain, $account]);

        $this->actingAs($user)->post($url)->assertSessionHasErrors('database_account');
        $this->actingAs($user)->post($url)->assertSessionHasNoErrors();
    }

    public function test_the_site_database_user_cannot_be_deleted(): void
    {
        [$domain, $primary] = $this->multiTenantDomain();
        $extra = $this->mysqlAccount($domain, 'u_shop_extra', DatabasePrivilege::Select);

        $mysql = Mockery::mock(MysqlProvisioner::class);
        $mysql->shouldReceive('dropSiteUser')->once()->with('u_shop_extra', Mockery::any());
        $this->instance(MysqlProvisioner::class, $mysql);

        $user = User::factory()->create();

        $this->actingAs($user)
            ->delete(route('domains.database-users.destroy', [$domain, $primary]))
            ->assertSessionHasErrors('database_account');
        $this->assertModelExists($primary);

        $this->actingAs($user)
            ->delete(route('domains.database-users.destroy', [$domain, $extra]))
            ->assertSessionHasNoErrors();
        $this->assertModelMissing($extra);
    }

    public function test_resync_regrants_alias_tenant_databases_without_dropping_the_user(): void
    {
        [, $account] = $this->multiTenantDomain();

        $statements = [];
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('quote')->andReturnUsing(fn (string $value): string => "'".$value."'");
        $pdo->shouldReceive('exec')->andReturnUsing(function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 1;
        });
        $otherHosts = Mockery::mock(PDOStatement::class);
        $otherHosts->shouldReceive('execute')->once()->with(['u_shop']);
        $otherHosts->shouldReceive('fetchColumn')->andReturn(false);
        $pdo->shouldReceive('prepare')->once()->andReturn($otherHosts);

        $provisioner = new MysqlProvisioner(fn (): PDO => $pdo, null, fn (): PDO => $pdo, fn (): null => null);
        $provisioner->resyncDatabaseAccount($account);

        $this->assertFalse(
            collect($statements)->contains(fn (string $sql): bool => str_starts_with($sql, 'DROP USER')),
        );
        $this->assertContains("GRANT ALL PRIVILEGES ON `d_shop`.* TO `u_shop`@'%'", $statements);
        $this->assertContains("GRANT ALL PRIVILEGES ON `shop-one.it`.* TO `u_shop`@'%'", $statements);
        $this->assertContains("GRANT ALL PRIVILEGES ON `shop-two.com`.* TO `u_shop`@'%'", $statements);
    }

    /**
     * @return array{0: Domain, 1: DatabaseAccount}
     */
    private function multiTenantDomain(): array
    {
        $infrastructure = $this->panelInfrastructure();
        $domain = Domain::factory()->create([
            'infrastructure_id' => $infrastructure->id,
            'infra_slug' => $infrastructure->slug,
        ]);
        $primary = $this->mysqlAccount($domain, 'u_shop', DatabasePrivilege::All);

        DomainAlias::factory()->create(['domain_id' => $domain->id, 'fqdn' => 'shop-one.it', 'tenant_database_name' => 'shop-one.it']);
        DomainAlias::factory()->create(['domain_id' => $domain->id, 'fqdn' => 'shop-two.com', 'tenant_database_name' => 'shop-two.com']);
        DomainAlias::factory()->create(['domain_id' => $domain->id, 'fqdn' => 'www.shop.test', 'tenant_database_name' => null]);

        return [$domain, $primary];
    }

    private function mysqlAccount(Domain $domain, string $username, DatabasePrivilege $privilege): DatabaseAccount
    {
        return DatabaseAccount::factory()->create([
            'domain_id' => $domain->id,
            'infrastructure_id' => $domain->infrastructure_id,
            'infra_slug' => $domain->infra_slug,
            'engine' => DatabaseEngine::Mysql,
            'database_name' => 'd_shop',
            'username' => $username,
            'privilege' => $privilege,
            'password_encrypted' => 'secret-'.$username,
        ]);
    }
}
