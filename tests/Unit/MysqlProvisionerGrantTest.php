<?php

// MysqlProvisionerGrantTest.php — Asserts site GRANT is scoped to one database.
//
// exports: MysqlProvisionerGrantTest | MysqlProvisionerGrantTest::test_grant_user_issues_select_on_existing_database(): void | MysqlProvisionerGrantTest::test_grant_user_issues_all_privileges(): void | MysqlProvisionerGrantTest::test_replace_site_user_keeps_wildcard_user_and_grants_extra_databases(): void | MysqlProvisionerGrantTest::test_replace_site_user_rejects_bad_extra_database_before_touching_mariadb(): void
// used_by: none (PHPUnit entry)
// rules:   Statements MUST be GRANT … ON `db`.* TO `user`@'%' — never *.* for site users.
//          replaceSiteUser MUST NOT DROP user@'%' (it would wipe alias tenant DB grants); only other hosts.
// agent:   composer | cursor | 2026-09-21 | s_20260921_shared_net | Codify one-database GRANT expectation
//          grok-4.7 | cursor | 2026-09-22 | s_20260922_db_pass | Expect ALTER USER so an existing password is replaced
//          composer-2.5-fast | cursor | 2026-10-09 | s_db_user_replace | DROP/CREATE user for reliable phpMyAdmin auth
//          grok-4.7 | cursor | 2026-10-09 | s_pma_plain_by | Expect IDENTIFIED BY plain text for phpMyAdmin mysqli
//          claude-opus-5-5 | anthropic | 2026-12-13 | s_20261213_tenant_grants | Keep user@'%', extra tenant grants, validate first
// message:

namespace Tests\Unit;

use App\Enums\DatabasePrivilege;
use App\Models\Infrastructure;
use App\Services\Infra\MysqlProvisioner;
use InvalidArgumentException;
use Mockery;
use PDO;
use PDOStatement;
use Tests\TestCase;

class MysqlProvisionerGrantTest extends TestCase
{
    public function test_grant_user_issues_select_on_existing_database(): void
    {
        $statements = [];
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('quote')->andReturnUsing(fn (string $value): string => "'".$value."'");
        $pdo->shouldReceive('exec')->andReturnUsing(function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 1;
        });

        $globalPriv = Mockery::mock(PDOStatement::class);
        $globalPriv->shouldReceive('execute')->once()->with(['u_reader']);
        $globalPriv->shouldReceive('fetchColumn')->andReturn(false);

        $pdo->shouldReceive('prepare')->once()->with("SELECT Host FROM mysql.global_priv WHERE User = ? AND Host <> '%'")->andReturn($globalPriv);

        $infrastructure = Infrastructure::factory()->make(['slug' => 'infra1', 'mysql_host' => 'infra1-mariadb']);
        $provisioner = new MysqlProvisioner(
            fn (): PDO => $pdo,
            null,
            fn (): PDO => $pdo,
            function (string $dsn, string $username, string $password): void {
                $this->assertStringContainsString('infra1-mariadb', $dsn);
                $this->assertSame('u_reader', $username);
                $this->assertSame('secretpass', $password);
            },
        );
        $provisioner->grantUser('d_shop', 'u_reader', 'secretpass', DatabasePrivilege::Select, $infrastructure);

        $this->assertContains('SET old_passwords=0', $statements);
        $this->assertContains(
            "CREATE USER IF NOT EXISTS `u_reader`@'%' IDENTIFIED BY 'secretpass'",
            $statements,
        );
        $this->assertContains(
            "ALTER USER `u_reader`@'%' IDENTIFIED BY 'secretpass'",
            $statements,
        );
        $this->assertContains("GRANT SELECT ON `d_shop`.* TO `u_reader`@'%'", $statements);
        $this->assertContains('FLUSH PRIVILEGES', $statements);
        $this->assertFalse(
            collect($statements)->contains(fn (string $sql): bool => str_contains($sql, 'CREATE DATABASE')),
        );
        $this->assertFalse(
            collect($statements)->contains(fn (string $sql): bool => str_starts_with($sql, 'DROP USER')),
        );
    }

    public function test_replace_site_user_keeps_wildcard_user_and_grants_extra_databases(): void
    {
        $statements = [];
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('quote')->andReturnUsing(fn (string $value): string => "'".$value."'");
        $pdo->shouldReceive('exec')->andReturnUsing(function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 1;
        });

        $otherHosts = Mockery::mock(PDOStatement::class);
        $otherHosts->shouldReceive('execute')->once()->with(['u_shop']);
        $otherHosts->shouldReceive('fetchColumn')->andReturn('localhost', false);

        $pdo->shouldReceive('prepare')->once()->with("SELECT Host FROM mysql.global_priv WHERE User = ? AND Host <> '%'")->andReturn($otherHosts);

        $infrastructure = Infrastructure::factory()->make(['slug' => 'infra1', 'mysql_host' => 'infra1-mariadb']);
        $provisioner = new MysqlProvisioner(fn (): PDO => $pdo, null, fn (): PDO => $pdo, fn (): null => null);
        $provisioner->replaceSiteUser(
            'd_shop',
            'u_shop',
            'secretpass',
            DatabasePrivilege::All,
            $infrastructure,
            ['shop-one.it', 'shop-two.com', 'd_shop'],
        );

        $this->assertContains("DROP USER IF EXISTS `u_shop`@'localhost'", $statements);
        $this->assertNotContains("DROP USER IF EXISTS `u_shop`@'%'", $statements);
        $this->assertContains("ALTER USER `u_shop`@'%' IDENTIFIED BY 'secretpass'", $statements);
        $this->assertSame(
            [
                "GRANT ALL PRIVILEGES ON `d_shop`.* TO `u_shop`@'%'",
                "GRANT ALL PRIVILEGES ON `shop-one.it`.* TO `u_shop`@'%'",
                "GRANT ALL PRIVILEGES ON `shop-two.com`.* TO `u_shop`@'%'",
            ],
            array_values(array_filter($statements, fn (string $sql): bool => str_starts_with($sql, 'GRANT'))),
        );
    }

    public function test_replace_site_user_rejects_bad_extra_database_before_touching_mariadb(): void
    {
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldNotReceive('exec');
        $pdo->shouldNotReceive('prepare');

        $infrastructure = Infrastructure::factory()->make(['slug' => 'infra1', 'mysql_host' => 'infra1-mariadb']);
        $provisioner = new MysqlProvisioner(fn (): PDO => $pdo, null, fn (): PDO => $pdo, fn (): null => null);

        $this->expectException(InvalidArgumentException::class);

        $provisioner->replaceSiteUser('d_shop', 'u_shop', 'secretpass', DatabasePrivilege::All, $infrastructure, ['bad`name']);
    }

    public function test_grant_user_issues_all_privileges(): void
    {
        $statements = [];
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('quote')->andReturnUsing(fn (string $value): string => "'".$value."'");
        $pdo->shouldReceive('exec')->andReturnUsing(function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 1;
        });

        $globalPriv = Mockery::mock(PDOStatement::class);
        $globalPriv->shouldReceive('execute')->once()->with(['u_owner']);
        $globalPriv->shouldReceive('fetchColumn')->andReturn(false);

        $pdo->shouldReceive('prepare')->once()->andReturn($globalPriv);

        $infrastructure = Infrastructure::factory()->make(['slug' => 'infra1', 'mysql_host' => 'infra1-mariadb']);
        $provisioner = new MysqlProvisioner(
            fn (): PDO => $pdo,
            null,
            fn (): PDO => $pdo,
            fn (): null => null,
        );
        $provisioner->grantUser('d_shop', 'u_owner', 'secretpass', DatabasePrivilege::All, $infrastructure);

        $this->assertContains("GRANT ALL PRIVILEGES ON `d_shop`.* TO `u_owner`@'%'", $statements);
    }

    public function test_grant_existing_user_on_database_does_not_recreate_user(): void
    {
        $statements = [];
        $pdo = Mockery::mock(PDO::class);
        $pdo->shouldReceive('quote')->andReturnUsing(fn (string $value): string => "'".$value."'");
        $pdo->shouldReceive('exec')->andReturnUsing(function (string $sql) use (&$statements): int {
            $statements[] = $sql;

            return 1;
        });

        $exists = Mockery::mock(PDOStatement::class);
        $exists->shouldReceive('execute')->once()->with(['u_site']);
        $exists->shouldReceive('fetchColumn')->once()->andReturn('1');

        $pdo->shouldReceive('prepare')->once()->with('SELECT 1 FROM mysql.global_priv WHERE User = ? LIMIT 1')->andReturn($exists);

        $infrastructure = Infrastructure::factory()->make(['slug' => 'infra1', 'mysql_host' => 'infra1-mariadb']);
        $provisioner = new MysqlProvisioner(
            fn (): PDO => $pdo,
            null,
            fn (): PDO => $pdo,
        );
        $provisioner->grantExistingUserOnDatabase('demoeforge1.it', 'u_site', DatabasePrivilege::All, $infrastructure);

        $this->assertContains("GRANT ALL PRIVILEGES ON `demoeforge1.it`.* TO `u_site`@'%'", $statements);
        $this->assertContains('FLUSH PRIVILEGES', $statements);
        $this->assertFalse(
            collect($statements)->contains(fn (string $sql): bool => str_contains($sql, 'CREATE USER')),
        );
    }
}
