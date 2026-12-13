<?php

// DatabaseAccount.php — DatabaseAccount module.
//
// exports: DatabaseAccount | attr:Fillable | attr:Hidden | DatabaseAccount::domain(): BelongsTo | DatabaseAccount::infrastructure(): BelongsTo | DatabaseAccount::revealPassword(): static | DatabaseAccount::aliasTenantDatabaseNames(): array
// used_by: app/Http/Requests/StoreInfrastructureDatabaseUserRequest.php
//         app/Services/Hosting/AccessAccountManager.php
//         app/Services/Hosting/DomainProvisioner.php
//         app/Services/Infra/MysqlProvisioner.php
//         database/factories/DatabaseAccountFactory.php
//         tests/Feature/AccessAccountTest.php
//         tests/Feature/DomainUiTest.php
// rules:   aliasTenantDatabaseNames() is non-empty only for the domain's first MySQL account (lowest id), the one
//          DomainAliasTenantDatabaseProvisioner grants on alias tenant DBs. Reset and resync re-grant exactly this list.
// agent:   codedna-cli (no-llm) | codedna-cli | 2026-09-21 | codedna-cli | initial CodeDNA annotation pass
//          claude-opus-5-5 | anthropic | 2026-12-13 | s_20261213_tenant_grants | aliasTenantDatabaseNames() for reset/resync
// message:

namespace App\Models;

use App\Enums\DatabaseEngine;
use App\Enums\DatabasePrivilege;
use Database\Factories\DatabaseAccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'domain_id',
    'infrastructure_id',
    'engine',
    'infra_slug',
    'host',
    'port',
    'database_name',
    'username',
    'privilege',
    'password_encrypted',
])]
#[Hidden(['password_encrypted'])]
class DatabaseAccount extends Model
{
    /** @use HasFactory<DatabaseAccountFactory> */
    use HasFactory;

    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    public function infrastructure(): BelongsTo
    {
        return $this->belongsTo(Infrastructure::class);
    }

    public function revealPassword(): static
    {
        $this->setAttribute('password', $this->password_encrypted);

        return $this;
    }

    /**
     * Tenant databases created for the domain's aliases, which this MySQL user must keep.
     *
     * Rules:   Mirrors DomainAliasTenantDatabaseProvisioner: only the domain's first MySQL account (lowest id)
     *          holds the alias tenant databases. Any other account, or a non-MySQL one, gets an empty list.
     *
     * @return list<string>
     */
    public function aliasTenantDatabaseNames(): array
    {
        if ($this->domain_id === null || $this->engine !== DatabaseEngine::Mysql) {
            return [];
        }

        $primaryId = self::query()
            ->where('domain_id', $this->domain_id)
            ->where('engine', DatabaseEngine::Mysql)
            ->orderBy('id')
            ->value('id');

        if ((int) $primaryId !== (int) $this->id) {
            return [];
        }

        return DomainAlias::query()
            ->where('domain_id', $this->domain_id)
            ->whereNotNull('tenant_database_name')
            ->where('tenant_database_name', '!=', '')
            ->orderBy('id')
            ->pluck('tenant_database_name')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'engine' => DatabaseEngine::class,
            'privilege' => DatabasePrivilege::class,
            'port' => 'integer',
            'password_encrypted' => 'encrypted',
        ];
    }
}
