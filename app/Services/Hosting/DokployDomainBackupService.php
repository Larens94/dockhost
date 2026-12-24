<?php

// DokployDomainBackupService.php — Sync domain DB backups with Dokploy schedules and S3.
//
// exports: DokployDomainBackupService | DokployDomainBackupService::ensureSchedule(Domain $domain): void | DokployDomainBackupService::runManualBackup(Domain $domain): DomainBackup | DokployDomainBackupService::syncSettings(Domain $domain): void | DokployDomainBackupService::listRemoteFiles(Domain $domain): array | DokployDomainBackupService::downloadDomainFile(Domain $domain, string $backupFile): string | DokployDomainBackupService::downloadBackup(DomainBackup $backup): string
// used_by: app/Services/Hosting/DomainBackupManager.php
//         app/Http/Controllers/DomainController.php
//         app/Console/Commands/ProvisionDokployDomainBackupsCommand.php
// rules:   One Dokploy backup schedule per domain DB, plus one per alias tenant database. Never log passwords or dump contents.
//          A file belongs to a domain only when its folder is exactly the domain prefix: never match by substring,
//          or the backup of shop.example.it can be restored over example.it.
//          backup.remove only when admin disables backups on domain — never on infra delete from this service alone.
// agent:   composer-2.5-fast | cursor | 2026-10-21 | s_dokploy_domain_backup | Dokploy API bridge for domain DB backups
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | Tenant DB schedules, exact file ownership, download for restore
// message:

namespace App\Services\Hosting;

use App\Enums\DatabaseEngine;
use App\Models\DatabaseAccount;
use App\Models\Domain;
use App\Models\DomainAlias;
use App\Models\DomainBackup;
use App\Models\Infrastructure;
use App\Services\Dokploy\DokployClient;
use App\Support\DomainBackupSchedule;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class DokployDomainBackupService
{
    public function __construct(private DokployClient $dokploy) {}

    public function isEnabled(): bool
    {
        return (bool) config('dokploy.domain_backups_enabled');
    }

    /**
     * Rules: a failing tenant database never stops the others; the first error is reported at the end.
     */
    public function ensureSchedule(Domain $domain): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        $context = $this->resolveContext($domain);

        if ($context === null) {
            return;
        }

        $failure = null;

        try {
            $this->ensureBackup($domain, $this->schedulePayload($domain, $context));
        } catch (Throwable $exception) {
            $failure = $exception;
        }

        foreach ($this->tenantAliases($domain) as $alias) {
            try {
                $this->ensureBackup($alias, $this->tenantSchedulePayload($domain, $alias, $context));
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure instanceof Throwable) {
            $this->failBackup($failure);
        }
    }

    public function syncSettings(Domain $domain): void
    {
        if (! $this->isEnabled()) {
            return;
        }

        if (! $domain->backup_enabled) {
            $context = $this->resolveContext($domain);

            if ($context !== null) {
                $this->disableBackup($domain, $this->schedulePayload($domain, $context));

                foreach ($this->tenantAliases($domain) as $alias) {
                    $this->disableBackup($alias, $this->tenantSchedulePayload($domain, $alias, $context));
                }
            }

            return;
        }

        $this->ensureSchedule($domain);
    }

    /**
     * Create or update the Dokploy schedule whose id is stored on the domain or on the alias.
     *
     * @param  array<string, mixed>  $payload
     */
    private function ensureBackup(Domain|DomainAlias $owner, array $payload): void
    {
        DB::transaction(function () use ($owner, $payload): void {
            $locked = $owner->newQuery()->whereKey($owner->getKey())->lockForUpdate()->firstOrFail();

            $backupId = filled($locked->dokploy_backup_id)
                ? (string) $locked->dokploy_backup_id
                : $this->findExistingComposeBackupId($payload);

            if ($backupId !== null) {
                if (! filled($locked->dokploy_backup_id)) {
                    $locked->update(['dokploy_backup_id' => $backupId]);
                }

                $this->dokploy->updateBackup([
                    ...$payload,
                    'backupId' => $backupId,
                ]);

                return;
            }

            $created = $this->dokploy->createBackup($payload);

            try {
                $newId = $this->dokploy->idFrom($created, 'backupId');
            } catch (Throwable) {
                $newId = $this->findExistingComposeBackupId($payload);
            }

            if (! is_string($newId) || $newId === '') {
                throw new \RuntimeException('Dokploy did not return backupId after create.');
            }

            $locked->update(['dokploy_backup_id' => $newId]);
        });

        $owner->refresh();
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function disableBackup(Domain|DomainAlias $owner, array $payload): void
    {
        if (! filled($owner->dokploy_backup_id)) {
            return;
        }

        try {
            $this->dokploy->updateBackup([
                ...$payload,
                'backupId' => (string) $owner->dokploy_backup_id,
                'enabled' => false,
            ]);
        } catch (Throwable) {
            // Best-effort when disabling automatic backups.
        }
    }

    /**
     * @return Collection<int, DomainAlias>
     */
    private function tenantAliases(Domain $domain): Collection
    {
        return $domain->aliases()
            ->whereNotNull('tenant_database_name')
            ->where('tenant_database_name', '!=', '')
            ->orderBy('id')
            ->get();
    }

    public function runManualBackup(Domain $domain): DomainBackup
    {
        $context = $this->requireContext($domain);

        try {
            $this->ensureBackup($domain, $this->schedulePayload($domain->refresh(), $context));
        } catch (Throwable $exception) {
            $this->failBackup($exception);
        }

        if (! filled($domain->dokploy_backup_id)) {
            throw ValidationException::withMessages([
                'backup' => __('panel.domains.show.backup_dokploy_not_configured'),
            ]);
        }

        $scheduleId = (string) $domain->dokploy_backup_id;

        $record = DomainBackup::query()->create([
            'domain_id' => $domain->id,
            'infrastructure_environment_id' => $domain->infrastructure_environment_id,
            'kind' => 'database',
            'storage_provider' => 'dokploy',
            'dokploy_backup_id' => $scheduleId,
            'status' => 'running',
            'meta' => [
                'database_name' => $context['database_name'],
                'prefix' => $this->backupPrefix($domain),
            ],
        ]);

        try {
            $this->dokploy->manualBackupCompose($scheduleId);
        } catch (Throwable $exception) {
            $record->update([
                'status' => 'failed',
                'error' => $this->dokploy->errorMessage($exception),
            ]);

            throw ValidationException::withMessages([
                'backup' => __('panel.domains.show.backup_dokploy_failed', [
                    'error' => $this->dokploy->errorMessage($exception),
                ]),
            ]);
        }

        $domain->update(['backup_last_ran_at' => now()]);

        $latest = $this->pollLatestRemoteFile($domain, $context);

        $record->update([
            'status' => 'completed',
            'bytes' => is_int($latest['Size'] ?? null) ? $latest['Size'] : null,
            'error' => null,
            'meta' => [
                ...($record->meta ?? []),
                'backup_file' => $latest['Path'] ?? null,
                'backup_name' => $latest['Name'] ?? null,
                'triggered' => true,
            ],
        ]);

        return $record->refresh();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function storagePrefix(Domain $domain): string
    {
        return $this->backupPrefix($domain);
    }

    public function storageBrowsePrefix(Domain $domain): string
    {
        $context = $this->resolveContext($domain);

        if ($context === null) {
            return $this->backupPrefix($domain);
        }

        $searches = $this->s3DirectoryListingSearches($domain, $context);
        $panelPrefix = $this->backupPrefix($domain);

        foreach ($searches as $search) {
            if (str_contains(rtrim($search, '/'), $panelPrefix)) {
                return rtrim($search, '/');
            }
        }

        return $panelPrefix;
    }

    public function listRemoteFiles(Domain $domain): array
    {
        $context = $this->resolveContext($domain);

        if ($context === null) {
            return [];
        }

        return $this->discoverRemoteSqlFiles($domain, $context);
    }

    /**
     * Download one of the domain's own backup files. The caller deletes the returned temporary file.
     *
     * Rules:   NEVER accept a path that is not in listRemoteFiles(): the value comes from the browser.
     */
    public function downloadDomainFile(Domain $domain, string $backupFile): string
    {
        $this->requireContext($domain);

        $owned = array_map(
            fn (array $file): string => (string) ($file['Path'] ?? $file['Name'] ?? ''),
            $this->listRemoteFiles($domain),
        );

        if ($backupFile === '' || ! in_array($backupFile, $owned, true)) {
            $this->failRestore(__('panel.domains.show.backup_file_not_owned'));
        }

        return $this->download((string) $domain->dokploy_backup_id, $backupFile);
    }

    /**
     * Download the file recorded for a backup run. The caller deletes the returned temporary file.
     */
    public function downloadBackup(DomainBackup $backup): string
    {
        $path = $backup->meta['backup_file'] ?? null;

        if (! is_string($path) || $path === '') {
            $this->failRestore('No S3 file path recorded for this backup run.');
        }

        return $this->download((string) $backup->dokploy_backup_id, $path);
    }

    /**
     * Rules: the link is signed and HTTP client errors contain it: NEVER forward those messages.
     */
    private function download(string $backupId, string $backupFile): string
    {
        if ($backupId === '') {
            $this->failRestore(__('panel.domains.show.backup_dokploy_not_configured'));
        }

        try {
            $url = $this->dokploy->backupDownloadUrl($backupId, basename($backupFile));
        } catch (Throwable) {
            $url = '';
        }

        if ($url === '') {
            $this->failRestore(__('panel.domains.show.backup_download_unavailable'));
        }

        $target = tempnam(sys_get_temp_dir(), 'dokhosts-restore-');

        if ($target === false) {
            $this->failRestore(__('panel.domains.show.backup_download_failed'));
        }

        try {
            Http::timeout(600)->sink($target)->get($url)->throw();
        } catch (Throwable) {
            @unlink($target);
            $this->failRestore(__('panel.domains.show.backup_download_failed'));
        }

        return $target;
    }

    private function failRestore(string $error): never
    {
        throw ValidationException::withMessages([
            'backup' => __('panel.domains.show.backup_restore_failed', ['error' => $error]),
        ]);
    }

    /**
     * @return array{database_name: string, destination_id: string, compose_id: string, root_password: string}|null
     */
    private function resolveContext(Domain $domain): ?array
    {
        $account = $domain->databaseAccounts()->orderBy('id')->first();

        if (! $account instanceof DatabaseAccount || $account->engine !== DatabaseEngine::Mysql) {
            return null;
        }

        $infrastructure = $domain->infrastructure
            ?? Infrastructure::query()->where('slug', $domain->infra_slug)->first();

        if (! $infrastructure instanceof Infrastructure) {
            return null;
        }

        $destinationId = $infrastructure->dokploy_backup_destination_id;
        $composeId = $infrastructure->dokploy_compose_id;

        if (! is_string($destinationId) || $destinationId === ''
            || ! is_string($composeId) || $composeId === '') {
            return null;
        }

        return [
            'database_name' => (string) $account->database_name,
            'destination_id' => $destinationId,
            'compose_id' => $composeId,
            'root_password' => (string) ($infrastructure->mysql_root_password ?? ''),
        ];
    }

    /**
     * @return array{database_name: string, destination_id: string, compose_id: string, root_password: string}
     */
    private function requireContext(Domain $domain): array
    {
        $context = $this->resolveContext($domain);

        if ($context === null) {
            throw ValidationException::withMessages([
                'backup' => __('panel.domains.show.backup_dokploy_not_configured'),
            ]);
        }

        $expected = $context['database_name'];
        $actual = $this->databaseName($domain);

        if ($actual !== $expected) {
            throw ValidationException::withMessages([
                'backup' => __('panel.domains.show.backup_restore_failed', ['error' => 'Database name mismatch.']),
            ]);
        }

        return $context;
    }

    /**
     * @param  array{database_name: string, destination_id: string, compose_id: string, root_password: string}  $context
     * @return array<string, mixed>
     */
    private function schedulePayload(Domain $domain, array $context): array
    {
        $serviceName = $this->mariadbServiceName();

        return [
            'schedule' => $this->cronFor($domain),
            'enabled' => (bool) $domain->backup_enabled,
            'prefix' => $this->backupPrefix($domain),
            'destinationId' => $context['destination_id'],
            'keepLatestCount' => $this->keepLatestCount($domain),
            'database' => $context['database_name'],
            'databaseType' => 'mariadb',
            'backupType' => 'compose',
            'composeId' => $context['compose_id'],
            'serviceName' => $serviceName,
            'metadata' => $this->composeMetadata($context),
        ];
    }

    /**
     * @param  array{database_name: string, destination_id: string, compose_id: string, root_password: string}  $context
     * @return array<string, mixed>
     */
    private function tenantSchedulePayload(Domain $domain, DomainAlias $alias, array $context): array
    {
        $database = (string) $alias->tenant_database_name;

        return [
            ...$this->schedulePayload($domain, $context),
            'database' => $database,
            'prefix' => $this->infraPrefix($domain).'/tenants/'.Str::lower((string) $domain->fqdn).'/'.Str::lower($database),
        ];
    }

    /**
     * @param  array{database_name: string, destination_id: string, compose_id: string, root_password: string}  $context
     * @return array<string, mixed>
     */
    private function composeMetadata(array $context): array
    {
        $metadata = [
            'serviceName' => $this->mariadbServiceName(),
        ];

        if ($context['root_password'] !== '') {
            $metadata['mariadb'] = [
                'databaseUser' => 'root',
                'databasePassword' => $context['root_password'],
            ];
        }

        return $metadata;
    }

    private function mariadbServiceName(): string
    {
        return (string) config('dokploy.compose_mariadb_service_name', 'mariadb');
    }

    private function failBackup(Throwable $exception): void
    {
        throw ValidationException::withMessages([
            'backup' => __('panel.domains.show.backup_dokploy_failed', [
                'error' => $this->dokploy->errorMessage($exception),
            ]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function findExistingComposeBackupId(array $payload): ?string
    {
        try {
            $backups = $this->dokploy->backupsOnCompose((string) $payload['composeId']);
        } catch (Throwable) {
            return null;
        }

        $wantedDatabase = (string) ($payload['database'] ?? '');
        $wantedPrefix = (string) ($payload['prefix'] ?? '');
        $wantedDestination = (string) ($payload['destinationId'] ?? '');

        $matches = [];

        foreach ($backups as $backup) {
            if (($backup['database'] ?? null) !== $wantedDatabase) {
                continue;
            }

            if (($backup['prefix'] ?? null) !== $wantedPrefix) {
                continue;
            }

            if ($wantedDestination !== ''
                && ($backup['destinationId'] ?? null) !== $wantedDestination) {
                continue;
            }

            $backupType = $backup['backupType'] ?? null;

            if ($backupType !== null && $backupType !== 'compose') {
                continue;
            }

            $id = $backup['backupId'] ?? $backup['id'] ?? null;

            if (is_string($id) && $id !== '') {
                $matches[] = $backup;
            }
        }

        if ($matches === []) {
            return null;
        }

        usort($matches, fn (array $a, array $b): int => strcmp(
            (string) ($b['createdAt'] ?? $b['backupId'] ?? ''),
            (string) ($a['createdAt'] ?? $a['backupId'] ?? ''),
        ));

        $chosen = $matches[0];
        $id = $chosen['backupId'] ?? $chosen['id'] ?? null;

        return is_string($id) && $id !== '' ? $id : null;
    }

    /**
     * @param  array{database_name: string, destination_id: string, compose_id: string, root_password: string}  $context
     * @return array<string, mixed>
     */
    private function pollLatestRemoteFile(Domain $domain, array $context): array
    {
        for ($attempt = 0; $attempt < 6; $attempt++) {
            $latest = $this->latestRemoteFile($domain, $context);

            if ($latest !== []) {
                return $latest;
            }

            if ($attempt < 5) {
                sleep(2);
            }
        }

        return [];
    }

    private function backupPrefix(Domain $domain): string
    {
        return $this->infraPrefix($domain).'/'.Str::lower((string) $domain->fqdn);
    }

    private function infraPrefix(Domain $domain): string
    {
        return Str::slug((string) ($domain->infra_slug ?: 'infra'), '-');
    }

    private function cronFor(Domain $domain): string
    {
        return DomainBackupSchedule::normalize(
            is_string($domain->backup_schedule) ? $domain->backup_schedule : null,
            is_string($domain->backup_frequency) ? $domain->backup_frequency : null,
        );
    }

    private function keepLatestCount(Domain $domain): int
    {
        return max(1, min(365, (int) $domain->backup_retain_days));
    }

    private function databaseName(Domain $domain): string
    {
        $account = $domain->databaseAccounts()->orderBy('id')->first();

        if (! $account instanceof DatabaseAccount) {
            return '';
        }

        return (string) $account->database_name;
    }

    private function destinationId(Domain $domain): string
    {
        $infrastructure = $domain->infrastructure;

        return is_string($infrastructure?->dokploy_backup_destination_id)
            ? $infrastructure->dokploy_backup_destination_id
            : '';
    }

    /**
     * @param  array{database_name: string, destination_id: string, compose_id: string, root_password: string}  $context
     * @return array<string, mixed>
     */
    private function latestRemoteFile(Domain $domain, array $context): array
    {
        $sqlFiles = $this->discoverRemoteSqlFiles($domain, $context);

        return $sqlFiles[0] ?? [];
    }

    /**
     * @param  array{database_name: string, destination_id: string, compose_id: string, root_password: string}  $context
     * @return list<array<string, mixed>>
     */
    private function discoverRemoteSqlFiles(Domain $domain, array $context): array
    {
        $byPath = [];
        $directories = $this->s3DirectoryListingSearches($domain, $context);

        foreach ($directories as $directory) {
            $this->mergeListedBackupEntries(
                $byPath,
                $this->listBackupDirectory($context['destination_id'], $directory),
            );
        }

        $owned = array_map(fn (string $directory): string => strtolower(rtrim($directory, '/')), $directories);

        $filtered = array_values(array_filter(
            $byPath,
            function (array $file) use ($owned): bool {
                if (($file['IsDir'] ?? true) === true) {
                    return false;
                }

                $path = (string) ($file['Path'] ?? '');

                return $this->looksLikeSqlDump($path)
                    && in_array(strtolower(dirname($path)), $owned, true);
            },
        ));

        usort($filtered, fn (array $a, array $b): int => strcmp(
            (string) ($b['Name'] ?? $b['Path'] ?? ''),
            (string) ($a['Name'] ?? $a['Path'] ?? ''),
        ));

        return $filtered;
    }

    /**
     * Dokploy stores compose DB dumps at `{composeAppName}_{service}/{backup.prefix}{file}` on S3.
     * listBackupFiles lists one directory level; the search string must end with `/` to list files inside the domain folder.
     *
     * @param  array{database_name: string, destination_id: string, compose_id: string, root_password: string}  $context
     * @return list<string>
     */
    private function s3DirectoryListingSearches(Domain $domain, array $context): array
    {
        $panelPrefix = $this->backupPrefix($domain);
        $searches = [
            $this->ensureTrailingSlash($panelPrefix),
        ];

        try {
            $compose = $this->dokploy->getCompose($context['compose_id']);
            $appName = $compose['appName'] ?? $compose['name'] ?? null;

            if (is_string($appName) && $appName !== '') {
                $serviceName = $this->mariadbServiceName();
                $s3Root = $serviceName !== '' ? "{$appName}_{$serviceName}" : $appName;
                $searches[] = $this->ensureTrailingSlash("{$s3Root}/{$panelPrefix}");
            }
        } catch (Throwable) {
            // Fall back to panel prefix searches when compose metadata is unavailable.
        }

        return array_values(array_unique(array_filter($searches)));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function listBackupDirectory(string $destinationId, string $directory): array
    {
        $directory = $this->ensureTrailingSlash(trim($directory));

        if ($directory === '') {
            return [];
        }

        try {
            return $this->dokploy->listBackupFiles($destinationId, $directory);
        } catch (Throwable) {
            return [];
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $byPath
     * @param  list<array<string, mixed>>  $batch
     */
    private function mergeListedBackupEntries(array &$byPath, array $batch): void
    {
        foreach ($batch as $file) {
            if (! is_array($file)) {
                continue;
            }

            $pathKey = is_string($file['Path'] ?? null)
                ? $file['Path']
                : (is_string($file['Name'] ?? null) ? $file['Name'] : null);

            if ($pathKey === null || $pathKey === '') {
                continue;
            }

            $byPath[$pathKey] = $file;
        }
    }

    private function ensureTrailingSlash(string $path): string
    {
        $path = trim($path, '/');

        return $path === '' ? '' : $path.'/';
    }

    private function looksLikeSqlDump(string $name): bool
    {
        $lower = strtolower($name);

        return str_contains($lower, '.sql')
            || str_ends_with($lower, '.sql.gz')
            || str_ends_with($lower, '.gz');
    }
}
