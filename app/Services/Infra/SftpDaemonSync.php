<?php

// SftpDaemonSync.php — SftpDaemonSync module.
//
// exports: SftpDaemonSync | SftpDaemonSync::assertKeepsSiteFiles(Infrastructure $infrastructure, string $field = 'username'): void | SftpDaemonSync::syncToContainer(SftpUser $user): void | SftpDaemonSync::writeUsersFile(?Infrastructure $infrastructure, ?SftpUser $fallbackUser = null): void
// used_by: app/Services/Hosting/AccessAccountManager.php
//         app/Services/Hosting/DomainProvisioner.php
//         tests/Unit/SftpDaemonSyncTest.php
// rules:   POST to {slug}-sftp-sync:8787 only — panel MUST NOT mount infra {slug}_data volumes.
//          Never log Bearer sftp_sync_token or user passwords.
//          NEVER sync through a sidecar without GET /version: it changes the owner of existing files on every site (outage of 2026-12-16).
//          Jail path is /data/{username} (atmoz ChrootDirectory /home/%u); unique uid per user; relocate legacy customer/fqdn homes.
// agent:   codedna-cli (no-llm) | codedna-cli | 2026-09-21 | codedna-cli | initial CodeDNA annotation pass
//          composer | cursor | 2026-09-21 | s_20260921_codedna | sidecar + secrets rules
//          composer-2.5-fast | cursor | 2026-10-11 | s_sftp_jail | Per-user uid + directory relocate into /data/{username}
//          claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_sftp | assertKeepsSiteFiles: refuse sidecars that re-own the files of every site
//          claude-fable-5-2 | anthropic | 2026-12-17 | s_20261217_names | Read the users the sidecar could not prepare

namespace App\Services\Infra;

use App\Models\Infrastructure;
use App\Models\SftpUser;
use App\Services\Dokploy\DokployClient;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class SftpDaemonSync
{
    public function __construct(private DokployClient $dokploy) {}

    /**
     * Refuse to work with a sidecar that changes the owner of files already on the volume.
     *
     * Rules:   Call it before any write (panel rows, Dokploy, MariaDB), so a refusal leaves nothing half done.
     *          No token means no sidecar at all: writeUsersFile reports that case.
     */
    public function assertKeepsSiteFiles(Infrastructure $infrastructure, string $field = 'username'): void
    {
        if (! filled($infrastructure->sftp_sync_token)) {
            return;
        }

        try {
            $response = Http::timeout(10)->acceptJson()->get($infrastructure->sftpSyncApiBaseUrl().'/version');
        } catch (Throwable) {
            throw ValidationException::withMessages([
                $field => __('panel.validation.sftp_unreachable', ['slug' => $infrastructure->slug]),
            ]);
        }

        if ($response->json('keeps_site_files') !== true) {
            throw ValidationException::withMessages([
                $field => __('panel.validation.sftp_outdated', ['slug' => $infrastructure->slug]),
            ]);
        }
    }

    /**
     * Push users.conf and storage directories to the infra sidecar (not the panel filesystem).
     */
    public function syncToContainer(SftpUser $user): void
    {
        $infrastructure = $this->resolveInfrastructure($user);

        if (! $infrastructure instanceof Infrastructure) {
            throw ValidationException::withMessages([
                'username' => 'Infrastruttura SFTP non trovata.',
            ]);
        }

        $this->writeUsersFile($infrastructure, $user);
    }

    public function writeUsersFile(?Infrastructure $infrastructure, ?SftpUser $fallbackUser = null): void
    {
        if (! $infrastructure instanceof Infrastructure) {
            throw ValidationException::withMessages([
                'username' => 'Infrastruttura SFTP non trovata.',
            ]);
        }

        $token = (string) ($infrastructure->sftp_sync_token ?? '');

        if ($token === '') {
            throw ValidationException::withMessages([
                'username' => 'Questa infrastruttura non ha ancora il sidecar SFTP. Usa «Aggiorna stack» e riprova.',
            ]);
        }

        $this->assertKeepsSiteFiles($infrastructure);

        $query = SftpUser::query()->orderBy('id')->where('infrastructure_id', $infrastructure->id);

        $users = $query->get();

        if ($users->isEmpty() && $fallbackUser instanceof SftpUser) {
            $users = collect([$fallbackUser]);
        }

        $payload = [
            'users' => $users
                ->map(fn (SftpUser $sftpUser): array => [
                    'username' => $sftpUser->username,
                    'password' => $sftpUser->password_encrypted,
                    'uid' => $this->uidFor($sftpUser),
                    'directory' => $this->containerPath($infrastructure, $sftpUser->home_path),
                ])
                ->values()
                ->all(),
            'directories' => $this->directoriesFor($infrastructure, $users),
        ];

        try {
            $response = Http::timeout(15)
                ->withToken($token)
                ->acceptJson()
                ->post($infrastructure->sftpSyncUrl(), $payload)
                ->throw();
        } catch (RequestException $exception) {
            throw ValidationException::withMessages([
                'username' => 'Il sidecar SFTP di '.$infrastructure->slug.' ha rifiutato il sync. Aggiorna lo stack e verifica che sftp-sync sia su.',
            ]);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'username' => 'Impossibile raggiungere '.$infrastructure->slug.'-sftp-sync. Lo stack deve essere deployato sulla stessa rete Dokploy del pannello.',
            ]);
        }

        // Rules: one broken folder must not stop the sync of the other sites: only its own user gets the error.
        $failed = array_filter((array) $response->json('failed'), is_string(...));

        if ($failed !== []) {
            Log::warning('sftp-sync: cartelle non preparate', [
                'infrastructure' => $infrastructure->slug,
                'usernames' => array_values($failed),
            ]);
        }

        if ($fallbackUser instanceof SftpUser && in_array($fallbackUser->username, $failed, true)) {
            throw ValidationException::withMessages([
                'username' => __('panel.validation.sftp_failed', ['username' => $fallbackUser->username]),
            ]);
        }

        $this->alignHomesToJail(
            $infrastructure,
            $users->reject(fn (SftpUser $sftpUser): bool => in_array($sftpUser->username, $failed, true)),
        );
        $this->restartSftpDaemon($infrastructure);
    }

    /**
     * @param  Collection<int, SftpUser>  $users
     */
    private function alignHomesToJail(Infrastructure $infrastructure, $users): void
    {
        foreach ($users as $user) {
            $jail = rtrim($infrastructure->storage_root, '/').'/'.$user->username;

            if ($user->home_path === $jail) {
                continue;
            }

            $user->update(['home_path' => $jail]);

            if ($user->domain_id) {
                $user->domain?->storageShares()->orderBy('id')->limit(1)->update(['path' => $jail]);
            }
        }
    }

    private function uidFor(SftpUser $user): int
    {
        return 10000 + max(1, (int) $user->id);
    }

    /**
     * @param  Collection<int, SftpUser>  $users
     * @return list<string>
     */
    private function directoriesFor(Infrastructure $infrastructure, $users): array
    {
        $paths = [];

        foreach ($users as $user) {
            $paths[] = $this->containerPath($infrastructure, $user->home_path);
            $paths[] = '/data/'.$user->username;
            $paths[] = '/data/'.$user->username.'/storage';
            $paths[] = '/data/'.$user->username.'/storage/app';
            $paths[] = '/data/'.$user->username.'/storage/app/public';
        }

        return array_values(array_unique(array_filter($paths)));
    }

    private function containerPath(Infrastructure $infrastructure, string $path): string
    {
        $root = rtrim((string) $infrastructure->storage_root, '/');

        if ($root !== '' && str_starts_with($path, $root.'/')) {
            return '/data/'.ltrim(substr($path, strlen($root)), '/');
        }

        if ($root !== '' && $path === $root) {
            return '/data';
        }

        $slugPrefix = '/data/'.$infrastructure->slug.'/';

        if (str_starts_with($path, $slugPrefix)) {
            return '/data/'.substr($path, strlen($slugPrefix));
        }

        if (str_starts_with($path, '/data/')) {
            return $path;
        }

        return '/data/'.ltrim($path, '/');
    }

    private function restartSftpDaemon(Infrastructure $infrastructure): void
    {
        if (! filled($infrastructure->dokploy_compose_id)) {
            return;
        }

        $containerId = $this->resolveSftpContainerId($infrastructure);

        if (! is_string($containerId) || $containerId === '') {
            return;
        }

        try {
            $this->dokploy->restartContainer($containerId);
        } catch (Throwable) {
            throw ValidationException::withMessages([
                'username' => 'Utenti scritti, ma il container SFTP di '.$infrastructure->slug.' non si è riavviato. Riavvialo da Dokploy.',
            ]);
        }
    }

    private function resolveSftpContainerId(Infrastructure $infrastructure): ?string
    {
        try {
            $payload = $this->dokploy->containersByAppName($infrastructure->slug);
        } catch (Throwable) {
            $payload = [];
        }

        $containerId = $this->sftpContainerId(is_array($payload) ? $payload : []);

        if (is_string($containerId) && $containerId !== '') {
            return $containerId;
        }

        try {
            $containers = $this->dokploy->listContainers();
        } catch (Throwable) {
            return null;
        }

        $slug = Str::lower($infrastructure->slug);

        foreach ($containers as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = Str::lower(ltrim((string) ($item['name'] ?? $item['Name'] ?? ''), '/'));

            if ($name === '' || ! str_starts_with($name, $slug) || ! str_contains($name, 'sftp')) {
                continue;
            }

            if (str_contains($name, 'sftp-sync') || str_contains($name, 'sftp-users-init')) {
                continue;
            }

            $rawId = ltrim((string) ($item['containerId'] ?? $item['Id'] ?? $item['id'] ?? ''), '/');

            if ($rawId !== '' && preg_match('/^[a-zA-Z0-9.\-_]+$/', $rawId) === 1) {
                return $rawId;
            }
        }

        return null;
    }

    /**
     * @param  array<int|string, mixed>  $payload
     */
    private function sftpContainerId(array $payload): ?string
    {
        $rows = $payload;

        if ($payload !== [] && ! array_is_list($payload)) {
            foreach (['result.data', 'data', 'containers', 'items'] as $path) {
                $nested = data_get($payload, $path);

                if (is_array($nested) && array_is_list($nested)) {
                    $rows = $nested;

                    break;
                }
            }
        }

        foreach ($rows as $item) {
            if (! is_array($item)) {
                continue;
            }

            $name = strtolower(ltrim((string) ($item['Name'] ?? $item['name'] ?? ''), '/'));

            if ($name === '' || str_contains($name, 'sftp-sync') || str_contains($name, 'sftp-users-init')) {
                continue;
            }

            if (! str_contains($name, 'sftp')) {
                continue;
            }

            $rawId = ltrim((string) ($item['Id'] ?? $item['ID'] ?? $item['id'] ?? $item['containerId'] ?? ''), '/');

            foreach ([$rawId, $name] as $candidate) {
                if ($candidate !== '' && preg_match('/^[a-zA-Z0-9.\-_]+$/', $candidate) === 1) {
                    return $candidate;
                }
            }
        }

        return null;
    }

    private function resolveInfrastructure(SftpUser $user): ?Infrastructure
    {
        if ($user->infrastructure instanceof Infrastructure) {
            return $user->infrastructure;
        }

        if ($user->infrastructure_id) {
            return Infrastructure::query()->find($user->infrastructure_id);
        }

        $user->loadMissing('domain.infrastructure');

        return $user->domain?->infrastructure;
    }
}
