<?php

// add_dokploy_backup_id_to_domain_aliases_table — Dokploy backup schedule of the alias tenant database.
//
// exports: migration
// used_by: app/Models/DomainAlias.php
// rules:   Filled only for aliases with tenant_database_name.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | One schedule per tenant database
// message:

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('domain_aliases', function (Blueprint $table) {
            $table->string('dokploy_backup_id')->nullable()->after('tenant_database_name');
        });
    }

    public function down(): void
    {
        Schema::table('domain_aliases', function (Blueprint $table) {
            $table->dropColumn('dokploy_backup_id');
        });
    }
};
