<?php

// DomainController.php — DomainController module.
//
// exports: DomainController | DomainController::create(Subscription $subscription): Response | DomainController::store( StoreDomainRequest $request, Subscription $subscription, DomainProvisioner $provisioner, AccessAccountManager $accounts, ): RedirectResponse | DomainController::show(Domain $domain): Response | DomainController::storeDatabase( StoreDomainDatabaseRequest $request, Domain $domain, DomainProvisioner $provisioner, AccessAccountManager $accounts, ): RedirectResponse | DomainController::storeDatabaseUser( StoreDomainDatabaseUserRequest $request, Domain $domain, AccessAccountManager $accounts, ): RedirectResponse | DomainController::storeSftpUser( StoreDomainSftpUserRequest $request, Domain $domain, AccessAccountManager $accounts, ): RedirectResponse | DomainController::attachLaravel( AttachLaravelRequest $request, Domain $domain, DomainProvisioner $provisioner, ): RedirectResponse | DomainController::alignLaravelEnv( AlignLaravelBootEnvRequest $request, Domain $domain, DokployApplicationAttacher $attacher, ): RedirectResponse | DomainController::applyStackPreset( ApplyDomainStackPresetRequest $request, Domain $domain, DokployApplicationAttacher $attacher, ): RedirectResponse | DomainController::applyLaravelDeployConfig( ApplyDomainStackPresetRequest $request, Domain $domain, DokployApplicationAttacher $attacher, ): RedirectResponse | DomainController::update( UpdateDomainRequest $request, Domain $domain, ): RedirectResponse | DomainController::destroy( DestroyDomainRequest $request, Domain $domain, DomainProvisioner $provisioner, ): RedirectResponse
// used_by: routes/web.php
// rules:   Domain wizard: customer space → domain → optional DB/SFTP → optional Laravel attach.
//          Flash revealed_credential once only; never re-read plaintext secrets from DB for display.
//          Attach Laravel uses infrastructure.dokploy_environment_id — not a pasted env ID from UI.
//          Every action that changes a domain needs a FormRequest with AuthorizesDomainHosting (DomainReadonlyRoleTest checks all routes).
//          DB password reset: one per account every DB_RESET_COOLDOWN_SECONDS (each reset redeploys the site).
// agent:   composer-2.5-fast | cursor | 2026-10-11 | s_domain_tabs_ia | App env/PHP redirects land on laravel/sito tab
//          composer-2.5-fast | cursor | 2026-10-11 | s_db_import | Import SQL dump into domain database
//          composer-2.5-fast | cursor | 2026-10-12 | s_domain_alias | Alias/subdomain hosts for multi-tenancy
//          composer-2.5-fast | cursor | 2026-10-12 | s_reveal_flash | Always flash new DB password even if Dokploy sync fails
//          claude-opus-5-5 | anthropic | 2026-12-13 | s_20261213_tenant_grants | Cooldown between DB password resets
//          grok-4.7 | cursor | 2026-10-21 | s_generic_service | Hosting-only domains can create a generic Dokploy service
//          claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_roles | Role check on backups and align

namespace App\Http\Controllers;

use App\Enums\DatabaseEngine;
use App\Enums\DatabasePrivilege;
use App\Enums\DomainMemberRole;
use App\Enums\DomainStack;
use App\Http\Requests\AlignDomainDatabaseRequest;
use App\Http\Requests\AlignLaravelBootEnvRequest;
use App\Http\Requests\ApplyDomainStackPresetRequest;
use App\Http\Requests\AttachGenericServiceRequest;
use App\Http\Requests\AttachLaravelRequest;
use App\Http\Requests\DeployDomainSiteRequest;
use App\Http\Requests\DestroyDomainAliasRequest;
use App\Http\Requests\DestroyDomainRequest;
use App\Http\Requests\ImportDomainDatabaseDumpRequest;
use App\Http\Requests\MutateDomainBackupRequest;
use App\Http\Requests\MutateDomainDatabaseAccountRequest;
use App\Http\Requests\MutateDomainSftpUserRequest;
use App\Http\Requests\RestoreDokployBackupFileRequest;
use App\Http\Requests\ResyncDomainDatabaseUsersRequest;
use App\Http\Requests\StoreDomainAliasRequest;
use App\Http\Requests\StoreDomainDatabaseRequest;
use App\Http\Requests\StoreDomainDatabaseUserRequest;
use App\Http\Requests\StoreDomainRequest;
use App\Http\Requests\StoreDomainSftpUserRequest;
use App\Http\Requests\UpdateDomainBackupSettingsRequest;
use App\Http\Requests\UpdateDomainPhpSettingsRequest;
use App\Http\Requests\UpdateDomainRequest;
use App\Http\Requests\UpdateDomainRuntimeEnvRequest;
use App\Http\Requests\UpdateDomainSiteEnvRequest;
use App\Http\Requests\WireDomainStorageRequest;
use App\Models\DatabaseAccount;
use App\Models\Domain;
use App\Models\DomainAlias;
use App\Models\DomainBackup;
use App\Models\Infrastructure;
use App\Models\SftpUser;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Dokploy\DokployApplicationAttacher;
use App\Services\Hosting\AccessAccountManager;
use App\Services\Hosting\DokployDomainBackupService;
use App\Services\Hosting\DomainAliasManager;
use App\Services\Hosting\DomainBackupManager;
use App\Services\Hosting\DomainProvisioner;
use App\Services\Hosting\DomainSiteEnvManager;
use App\Services\Hosting\DomainStorageWiringService;
use App\Services\Hosting\EnvironmentAligner;
use App\Services\Infra\MysqlProvisioner;
use App\Services\Panel\DomainAccessMailer;
use App\Support\DomainBackupSchedule;
use App\Support\DomainPhpSettings;
use App\Support\PanelDatabaseImportLimits;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class DomainController extends Controller
{
    private const DB_RESET_COOLDOWN_SECONDS = 180;

    public function index(Request $request): Response
    {
        $user = $request->user();
        abort_unless($user instanceof User, 404);

        $query = Domain::query()
            ->with(['customer', 'subscription.servicePlan'])
            ->orderBy('fqdn');

        if (! $user->isAdmin()) {
            $query->whereIn('domains.id', $user->domains()->pluck('domains.id'));
        }

        return Inertia::render('Domains/Index', [
            'domains' => $query->get(),
            'isAdmin' => $user->isAdmin(),
        ]);
    }

    public function create(Subscription $subscription): Response
    {
        $subscription->load(['customer', 'servicePlan']);

        return Inertia::render('Domains/Create', [
            'subscription' => $subscription,
            'infrastructures' => Infrastructure::assignablePayloads(),
            'stacks' => collect(DomainStack::choices())->map(fn (DomainStack $stack): array => [
                'value' => $stack->value,
                'label' => $stack->label(),
                'mark' => $stack->mark(),
                'creates_application' => $stack->createsApplication(),
                'is_laravel' => $stack->isLaravel(),
            ])->values()->all(),
        ]);
    }

    public function store(
        StoreDomainRequest $request,
        Subscription $subscription,
        DomainProvisioner $provisioner,
        AccessAccountManager $accounts,
    ): RedirectResponse {
        $domain = $provisioner->provision($subscription, $request->validated());

        return $this->redirectToDomain($domain)
            ->with('revealed_credential', $accounts->revealInitialDomainAccess($domain));
    }

    public function show(Domain $domain, DokployDomainBackupService $dokployBackups): Response
    {
        $user = request()->user();
        abort_unless($user instanceof User, 404);

        $dokployBackupCatalog = $dokployBackups->isEnabled()
            && filled($domain->infrastructure?->dokploy_compose_id)
            && filled($domain->infrastructure?->dokploy_backup_destination_id);

        $domain->load([
            'customer',
            'subscription.customer',
            'subscription.servicePlan',
            'databaseAccounts',
            'storageShares',
            'sftpUsers',
            'aliases',
            'dokployApplication',
            'infrastructure',
            'infrastructureEnvironment',
            'backups' => fn ($query) => $dokployBackupCatalog
                ? $query->where('storage_provider', 'local')->latest()->limit(20)
                : $query->latest()->limit(20),
        ]);

        $canManageAccess = $user->canManageDomainMembers($domain);

        if ($canManageAccess) {
            $domain->load([
                'members' => fn ($query) => $query->orderBy('name'),
            ]);
        }

        $infrastructures = $user->isAdmin()
            ? Infrastructure::assignablePayloads()
            : collect([$domain->infrastructure?->domainMemberPayload()])->filter()->values();

        $alignTargets = Domain::query()
            ->where('infrastructure_id', $domain->infrastructure_id)
            ->where('id', '!=', $domain->id)
            ->orderBy('fqdn')
            ->get(['id', 'fqdn', 'infrastructure_environment_id']);

        return Inertia::render('Domains/Show', [
            'domain' => $this->domainPayloadForPanel($domain, $user),
            'alignTargets' => $alignTargets,
            'domainMembers' => $canManageAccess
                ? $domain->members->map(fn (User $member): array => [
                    'id' => $member->id,
                    'name' => $member->name,
                    'email' => $member->email,
                    'role' => $member->pivot->role ?? 'developer',
                    'role_label' => DomainMemberRole::tryFrom($member->pivot->role ?? 'developer')?->label() ?? 'Sviluppatore',
                ])->values()->all()
                : [],
            'canManageAccess' => $canManageAccess,
            'canViewSubscription' => $user->isAdmin(),
            'canMutateHosting' => $user->canMutateDomainHosting($domain),
            'canOpenDokploy' => $user->isAdmin(),
            'canEditFqdn' => $user->isAdmin(),
            'canDestroyDomain' => $user->isAdmin(),
            'dokployAccessNote' => $user->isAdmin()
                ? null
                : 'La console Dokploy condivide il progetto infrastruttura: non invitiamo gli utenti hosting al progetto Dokploy. Usa questo pannello per database, SFTP e Laravel Toolkit sul tuo dominio.',
            'infrastructures' => $infrastructures,
            'stackPresets' => app(DokployApplicationAttacher::class)->nixpacksPreset(
                $domain->stack ?? DomainStack::None,
            ),
            'laravelDeployPreset' => ($domain->stack ?? DomainStack::None)->isLaravel()
                ? app(DokployApplicationAttacher::class)->laravelDeployPreset()
                : [],
            'phpSettings' => DomainPhpSettings::resolved($domain->php_settings),
            'phpSettingsApplicable' => ($domain->stack ?? DomainStack::None)->createsApplication(),
            'siteHosting' => app(DomainSiteEnvManager::class)->panelState($domain),
            'storageWiring' => app(DomainStorageWiringService::class)->panelState($domain),
            'databaseImport' => PanelDatabaseImportLimits::inertiaPayload(),
            'dokployBackups' => $this->dokployBackupPanelState($domain, $dokployBackups),
            'backupSchedulePresets' => DomainBackupSchedule::presetsForInertia(),
        ]);
    }

    public function updateSiteEnv(
        UpdateDomainSiteEnvRequest $request,
        Domain $domain,
        DomainSiteEnvManager $siteEnv,
        AuditLogger $audit,
    ): RedirectResponse {
        $result = $siteEnv->mergeEntries($domain, $request->normalizedEntries());

        $audit->record('domain.site_env.save', $domain, [
            'fqdn' => $domain->fqdn,
            'added' => $result['added'],
            'updated' => $result['updated'],
        ]);

        $keys = [...$result['added'], ...$result['updated']];
        $message = $keys === []
            ? __('panel.domains.flash.site_env_unchanged')
            : __('panel.domains.flash.site_env_updated', ['keys' => implode(', ', $keys)]);

        return $this->redirectToDomain($domain, $this->appTabFor($domain))->with('success', $message);
    }

    public function updateRuntimeEnv(
        UpdateDomainRuntimeEnvRequest $request,
        Domain $domain,
        DomainSiteEnvManager $siteEnv,
        AuditLogger $audit,
    ): RedirectResponse {
        $result = $siteEnv->mergeEntries($domain, $request->runtimeEntries());

        $audit->record('domain.runtime_env.save', $domain, [
            'fqdn' => $domain->fqdn,
            'app_env' => $request->validated('app_env'),
            'app_debug' => (bool) ($request->validated('app_debug') ?? false),
            'log_level' => $request->validated('log_level'),
            'deploy' => $request->shouldDeploy(),
            'added' => $result['added'],
            'updated' => $result['updated'],
        ]);

        if ($request->shouldDeploy()) {
            $siteEnv->deploy($domain);
            $audit->record('domain.deploy', $domain, [
                'fqdn' => $domain->fqdn,
                'trigger' => 'runtime_env',
            ]);

            return $this->redirectToDomain($domain, $this->appTabFor($domain))
                ->with('success', __('panel.domains.flash.runtime_env_deployed'));
        }

        $keys = [...$result['added'], ...$result['updated']];
        $message = $keys === []
            ? __('panel.domains.flash.runtime_env_unchanged')
            : __('panel.domains.flash.runtime_env_updated', ['keys' => implode(', ', $keys)]);

        return $this->redirectToDomain($domain, $this->appTabFor($domain))->with('success', $message);
    }

    public function deploySite(
        DeployDomainSiteRequest $request,
        Domain $domain,
        DomainSiteEnvManager $siteEnv,
        AuditLogger $audit,
    ): RedirectResponse {
        $request->validated();
        $siteEnv->deploy($domain);

        $audit->record('domain.deploy', $domain, [
            'fqdn' => $domain->fqdn,
            'trigger' => 'panel',
        ]);

        return $this->redirectToDomain($domain, $this->appTabFor($domain))
            ->with('success', __('panel.domains.flash.deploy_started'));
    }

    public function updatePhpSettings(
        UpdateDomainPhpSettingsRequest $request,
        Domain $domain,
        DokployApplicationAttacher $attacher,
        AuditLogger $audit,
    ): RedirectResponse {
        $validated = $request->validated();
        $deployNow = (bool) ($validated['deploy_now'] ?? false);
        unset($validated['deploy_now']);

        $domain->update(['php_settings' => $validated]);

        $sync = $attacher->syncPhpSettings($domain->fresh(), $deployNow);

        $audit->record('domain.php_settings.save', $domain, [
            'fqdn' => $domain->fqdn,
            'deploy_now' => $deployNow,
            'settings' => $validated,
        ]);

        if ($sync['deployed'] ?? false) {
            $audit->record('domain.deploy', $domain, [
                'fqdn' => $domain->fqdn,
                'trigger' => 'php_settings',
            ]);
        }

        if ($sync['env_synced']) {
            $message = $deployNow
                ? __('panel.domains.flash.php_deployed')
                : __('panel.domains.flash.php_needs_deploy');
        } else {
            $message = __('panel.domains.flash.php_no_app');
        }

        return $this->redirectToDomain($domain, $this->appTabFor($domain))->with('success', $message);
    }

    public function storeDatabase(
        StoreDomainDatabaseRequest $request,
        Domain $domain,
        DomainProvisioner $provisioner,
        AccessAccountManager $accounts,
        DomainAccessMailer $accessMailer,
    ): RedirectResponse {
        $account = $provisioner->provisionDatabase(
            $domain,
            DatabaseEngine::from($request->validated('engine')),
            $request->validated('infra_slug'),
        );

        $revealed = $accounts->revealDatabase($account, $account->password_encrypted);
        $this->emailSiteCredentialIfPossible($request, $domain, $accessMailer, $revealed);

        return $this->redirectToDomain($domain, 'database')
            ->with('revealed_credential', $revealed);
    }

    public function storeDatabaseUser(
        StoreDomainDatabaseUserRequest $request,
        Domain $domain,
        AccessAccountManager $accounts,
        DomainAccessMailer $accessMailer,
    ): RedirectResponse {
        $account = $accounts->createDatabaseUserForDomain(
            $domain,
            DatabasePrivilege::from($request->validated('privilege')),
        );

        $revealed = $accounts->revealDatabase($account, $account->password_encrypted);
        $this->emailSiteCredentialIfPossible($request, $domain, $accessMailer, $revealed);

        return $this->redirectToDomain($domain, 'database')
            ->with('revealed_credential', $revealed);
    }

    public function resyncDatabaseUsers(
        ResyncDomainDatabaseUsersRequest $request,
        Domain $domain,
        MysqlProvisioner $mysql,
    ): RedirectResponse {
        $domain->load('databaseAccounts.infrastructure');

        $synced = 0;

        foreach ($domain->databaseAccounts as $account) {
            if ($account->engine !== DatabaseEngine::Mysql) {
                continue;
            }

            $mysql->resyncDatabaseAccount($account);
            $synced++;
        }

        if ($synced === 0) {
            throw ValidationException::withMessages([
                'database' => __('panel.domains.show.resync_mysql_users_none'),
            ]);
        }

        return $this->redirectToDomain($domain, 'database')
            ->with('success', __('panel.domains.show.resync_mysql_users_done', ['count' => $synced]));
    }

    public function resetDatabaseAccountPassword(
        MutateDomainDatabaseAccountRequest $request,
        Domain $domain,
        DatabaseAccount $databaseAccount,
        AccessAccountManager $accounts,
        DomainAccessMailer $accessMailer,
        DokployApplicationAttacher $attacher,
    ): RedirectResponse {
        $request->accountBelongsToDomain($domain, $databaseAccount);

        // Rules: one reset per account every DB_RESET_COOLDOWN_SECONDS. Each reset changes the password and
        //        redeploys the site: repeated clicks restart it over and over with a password still in flight.
        $cooldownKey = 'db-password-reset:'.$databaseAccount->id;

        if (! Cache::add($cooldownKey, now()->addSeconds(self::DB_RESET_COOLDOWN_SECONDS)->getTimestamp(), self::DB_RESET_COOLDOWN_SECONDS)) {
            $retryAt = (int) Cache::get($cooldownKey, 0);

            throw ValidationException::withMessages([
                'database_account' => __('panel.validation.db_reset_too_soon', [
                    'seconds' => max(1, $retryAt - now()->getTimestamp()),
                ]),
            ]);
        }

        try {
            [$account, $password] = $accounts->resetDatabaseAccountPassword($databaseAccount);
        } catch (Throwable $exception) {
            // MariaDB refused the change: nothing was redeployed, so a retry must not wait.
            Cache::forget($cooldownKey);

            throw $exception;
        }

        $revealed = $accounts->revealDatabase($account, $password);

        $syncError = null;

        try {
            $attacher->syncDatabaseCredentials($domain, $account);
        } catch (ValidationException $exception) {
            $syncError = collect($exception->errors())->flatten()->filter()->first()
                ?: __('panel.domains.show.reset_db_user_password_sync_failed');
        }

        try {
            $this->emailSiteCredentialIfPossible($request, $domain, $accessMailer, $revealed);
        } catch (Throwable) {
            // Password must still be shown once in the panel even if mail fails.
        }

        $redirect = $this->redirectToDomain($domain, 'database')
            ->with('revealed_credential', $revealed);

        if (is_string($syncError) && $syncError !== '') {
            return $redirect
                ->with('success', __('panel.domains.show.reset_db_user_password_done_local'))
                ->with('error', $syncError);
        }

        return $redirect->with('success', __('panel.domains.show.reset_db_user_password_done'));
    }

    public function destroyDatabaseAccount(
        MutateDomainDatabaseAccountRequest $request,
        Domain $domain,
        DatabaseAccount $databaseAccount,
        AccessAccountManager $accounts,
    ): RedirectResponse {
        $request->accountBelongsToDomain($domain, $databaseAccount);

        $accounts->deleteDatabaseAccount($databaseAccount);

        return $this->redirectToDomain($domain, 'database')
            ->with('success', __('panel.domains.show.delete_db_user_done'));
    }

    public function storeDatabaseBackup(
        MutateDomainBackupRequest $request,
        Domain $domain,
        DomainBackupManager $backups,
    ): RedirectResponse {
        $backup = $backups->createDatabaseBackup($domain);

        $message = $backup->storage_provider === 'dokploy'
            && $backup->status === 'completed'
            && ! filled($backup->meta['backup_file'] ?? null)
            ? __('panel.domains.show.backup_triggered', ['id' => $backup->id])
            : __('panel.domains.show.backup_created', ['id' => $backup->id]);

        return $this->redirectToDomain($domain, 'database')
            ->with('success', $message);
    }

    public function updateBackupSettings(
        UpdateDomainBackupSettingsRequest $request,
        Domain $domain,
        DokployDomainBackupService $dokployBackups,
    ): RedirectResponse {
        $validated = $request->validated();

        $schedule = $validated['backup_schedule'] === '__custom__'
            ? trim((string) ($validated['backup_schedule_custom'] ?? ''))
            : trim($validated['backup_schedule']);

        if (! DomainBackupSchedule::isAllowed($schedule)) {
            throw ValidationException::withMessages([
                'backup_schedule' => __('panel.domains.show.backup_schedule_invalid'),
            ]);
        }

        $legacyFrequency = in_array($schedule, ['0 3 * * 0', '0 0 * * 0'], true) ? 'weekly' : 'daily';

        $domain->update([
            'backup_enabled' => (bool) ($validated['backup_enabled'] ?? false),
            'backup_schedule' => $schedule,
            'backup_frequency' => $legacyFrequency,
            'backup_retain_days' => (int) $validated['backup_retain_days'],
        ]);

        try {
            $dokployBackups->syncSettings($domain->refresh());
        } catch (Throwable) {
            // Dokploy sync is best-effort; panel settings are already saved.
        }

        return $this->redirectToDomain($domain, 'database')
            ->with('success', __('panel.domains.show.backup_settings_saved'));
    }

    public function restoreDokployBackupFile(
        RestoreDokployBackupFileRequest $request,
        Domain $domain,
        DomainBackupManager $backups,
        AuditLogger $audit,
    ): RedirectResponse {
        $backupFile = $request->validated('backup_file');
        $backups->restoreRemoteFile($domain, $backupFile);

        $audit->record('domain.backup.restore_remote', $domain, [
            'fqdn' => $domain->fqdn,
            'backup_file' => $backupFile,
        ]);

        return $this->redirectToDomain($domain, 'database')
            ->with('success', __('panel.domains.show.backup_restored_remote'));
    }

    public function restoreDatabaseBackup(
        MutateDomainBackupRequest $request,
        Domain $domain,
        DomainBackup $backup,
        DomainBackupManager $backups,
    ): RedirectResponse {
        abort_unless((int) $backup->domain_id === (int) $domain->id, 404);

        $backups->restoreDatabaseBackup($backup, $domain);

        return $this->redirectToDomain($domain, 'database')
            ->with('success', __('panel.domains.show.backup_restored', ['id' => $backup->id]));
    }

    public function storeAlias(
        StoreDomainAliasRequest $request,
        Domain $domain,
        DomainAliasManager $aliases,
        AuditLogger $audit,
    ): RedirectResponse {
        $alias = $aliases->create($domain, $request->aliasAttributes());

        $audit->record('domain.alias.create', $domain, [
            'fqdn' => $domain->fqdn,
            'alias_fqdn' => $alias->fqdn,
            'kind' => $alias->kind->value,
            'web_service' => $alias->web_service,
            'redirect_301' => $alias->redirect_301,
            'tenant_database_name' => $alias->tenant_database_name,
        ]);

        $message = filled($alias->tenant_database_name)
            ? __('panel.domains.aliases.created_with_database', [
                'fqdn' => $alias->fqdn,
                'database' => $alias->tenant_database_name,
            ])
            : __('panel.domains.aliases.created', ['fqdn' => $alias->fqdn]);

        return $this->redirectToDomain($domain, 'hosts')->with('success', $message);
    }

    public function destroyAlias(
        DestroyDomainAliasRequest $request,
        Domain $domain,
        DomainAlias $alias,
        DomainAliasManager $aliases,
        AuditLogger $audit,
    ): RedirectResponse {
        $request->validated();
        abort_unless((int) $alias->domain_id === (int) $domain->id, 404);

        $fqdn = $alias->fqdn;
        $aliases->delete($alias);

        $audit->record('domain.alias.delete', $domain, [
            'fqdn' => $domain->fqdn,
            'alias_fqdn' => $fqdn,
        ]);

        return $this->redirectToDomain($domain, 'hosts')
            ->with('success', __('panel.domains.aliases.deleted', ['fqdn' => $fqdn]));
    }

    public function importDatabaseDump(
        ImportDomainDatabaseDumpRequest $request,
        Domain $domain,
        DomainBackupManager $backups,
        AuditLogger $audit,
    ): RedirectResponse {
        $backup = $backups->importSqlDump(
            $domain,
            $request->dumpFile(),
            $request->allowOverwriteProduction(),
        );

        $audit->record('domain.database.import', $domain, [
            'fqdn' => $domain->fqdn,
            'backup_id' => $backup->id,
            'original_name' => $backup->meta['original_name'] ?? null,
            'bytes' => $backup->bytes,
        ]);

        return $this->redirectToDomain($domain, 'database')
            ->with('success', __('panel.domains.show.import_dump_done', ['id' => $backup->id]));
    }

    public function alignFromDomain(
        AlignDomainDatabaseRequest $request,
        Domain $domain,
        EnvironmentAligner $aligner,
    ): RedirectResponse {
        $validated = $request->validated();

        $source = Domain::query()->findOrFail($validated['source_domain_id']);

        abort_unless(
            (int) $source->infrastructure_id === (int) $domain->infrastructure_id,
            422,
            'Sorgente e destinazione devono condividere la stessa infrastruttura.',
        );

        $backup = $aligner->alignDatabase(
            $source,
            $domain,
            (bool) ($validated['allow_overwrite_production'] ?? false),
        );

        return $this->redirectToDomain($domain, 'database')
            ->with('success', __('panel.domains.show.aligned_from', [
                'source' => $source->fqdn,
                'id' => $backup->id,
            ]));
    }

    public function storeSftpUser(
        StoreDomainSftpUserRequest $request,
        Domain $domain,
        AccessAccountManager $accounts,
        DomainAccessMailer $accessMailer,
    ): RedirectResponse {
        $request->validated();
        $user = $accounts->createSftpUserForDomain($domain);

        $revealed = $accounts->revealSftp($user, $user->password_encrypted);
        $this->emailSiteCredentialIfPossible($request, $domain, $accessMailer, $revealed);

        return $this->redirectToDomain($domain, 'sftp')
            ->with('revealed_credential', $revealed);
    }

    public function destroySftpUser(
        MutateDomainSftpUserRequest $request,
        Domain $domain,
        SftpUser $sftpUser,
        AccessAccountManager $accounts,
    ): RedirectResponse {
        $request->userBelongsToDomain($domain, $sftpUser);

        $accounts->deleteSftpUser($sftpUser);

        return $this->redirectToDomain($domain, 'sftp')
            ->with('success', __('panel.domains.show.delete_sftp_user_done'));
    }

    public function attachLaravel(
        AttachLaravelRequest $request,
        Domain $domain,
        DomainProvisioner $provisioner,
    ): RedirectResponse {
        try {
            $provisioner->attachLaravel($domain, $request->validated());
        } catch (ValidationException $exception) {
            $messages = $exception->errors();

            if (isset($messages['stack'])) {
                throw ValidationException::withMessages([
                    'attach_laravel' => $messages['stack'],
                ]);
            }

            throw $exception;
        }

        return $this->redirectToDomain($domain, 'laravel');
    }

    public function attachGeneric(
        AttachGenericServiceRequest $request,
        Domain $domain,
        DomainProvisioner $provisioner,
    ): RedirectResponse {
        try {
            $provisioner->attachGeneric($domain);
        } catch (ValidationException $exception) {
            $messages = $exception->errors();

            if (isset($messages['stack'])) {
                throw ValidationException::withMessages([
                    'attach_service' => $messages['stack'],
                ]);
            }

            throw $exception;
        }

        return $this->redirectToDomain($domain, 'sito')
            ->with('success', __('panel.site.service_created'));
    }

    public function alignLaravelEnv(
        AlignLaravelBootEnvRequest $request,
        Domain $domain,
        DokployApplicationAttacher $attacher,
    ): RedirectResponse {
        $request->validated();
        $result = $attacher->alignBootEnv($domain);

        $message = $result['generated_app_key']
            ? __('panel.domains.flash.boot_generated')
            : ($result['added'] === []
                ? __('panel.domains.flash.boot_already')
                : __('panel.domains.flash.boot_aligned'));

        return $this->redirectToDomain($domain, 'laravel')->with('success', $message);
    }

    public function applyStackPreset(
        ApplyDomainStackPresetRequest $request,
        Domain $domain,
        DokployApplicationAttacher $attacher,
    ): RedirectResponse {
        $request->validated();
        $result = $attacher->applyStackPreset($domain);

        $message = $result['added'] === []
            ? __('panel.domains.flash.preset_already')
            : __('panel.domains.flash.preset_applied', ['keys' => implode(', ', $result['added'])]);

        return $this->redirectToDomain($domain, 'sito')->with('success', $message);
    }

    public function applyLaravelDeployConfig(
        ApplyDomainStackPresetRequest $request,
        Domain $domain,
        DokployApplicationAttacher $attacher,
    ): RedirectResponse {
        $request->validated();
        $result = $attacher->applyLaravelDeployConfig($domain);

        $written = [...$result['updated'], ...$result['added']];
        $message = $written === []
            ? __('panel.domains.flash.deploy_config_already')
            : __('panel.domains.flash.deploy_config_written', ['keys' => implode(', ', $written)]);

        return redirect()->route('domains.show', [
            'domain' => $domain,
            'tab' => 'laravel',
            'section' => 'deploy',
        ])->with('success', $message);
    }

    public function wireStorage(
        WireDomainStorageRequest $request,
        Domain $domain,
        DomainStorageWiringService $storageWiring,
        AuditLogger $audit,
    ): RedirectResponse {
        $request->validated();
        $result = $storageWiring->wire($domain, $request->deployNow());

        $audit->record('domain.storage.wire', $domain, [
            'fqdn' => $domain->fqdn,
            'deployed' => $result['deployed'],
            'env_updated' => $result['env_updated'],
            'keys' => $result['keys'],
        ]);

        if ($result['env_updated']) {
            $message = $result['deployed']
                ? __('panel.domains.flash.storage_wired_deployed', ['keys' => implode(', ', $result['keys'])])
                : __('panel.domains.flash.storage_wired', ['keys' => implode(', ', $result['keys'])]);
        } else {
            $message = $result['deployed']
                ? __('panel.domains.flash.storage_sftp_deployed')
                : __('panel.domains.flash.storage_sftp_synced');
        }

        return $this->redirectToDomain($domain, 'sftp')->with('success', $message);
    }

    public function update(
        UpdateDomainRequest $request,
        Domain $domain,
    ): RedirectResponse {
        $domain->update($request->validated());

        return $this->redirectToDomain($domain);
    }

    public function destroy(
        DestroyDomainRequest $request,
        Domain $domain,
        DomainProvisioner $provisioner,
    ): RedirectResponse {
        $request->validated();
        $subscriptionId = $domain->subscription_id;
        $provisioner->decommission($domain);

        return redirect()->route('subscriptions.show', $subscriptionId);
    }

    /**
     * @param  array{kind: string, username: string, password: string, privilege?: string, database_name?: string}  $revealed
     */
    private function emailSiteCredentialIfPossible(
        Request $request,
        Domain $domain,
        DomainAccessMailer $accessMailer,
        array $revealed,
    ): void {
        $actor = $request->user();

        if (! $actor instanceof User) {
            return;
        }

        $accessMailer->sendSiteCredentialToOwners($domain, $revealed, $actor);
    }

    private function appTabFor(Domain $domain): string
    {
        return $domain->stack === DomainStack::Laravel ? 'laravel' : 'sito';
    }

    private function redirectToDomain(Domain $domain, ?string $preferredTab = null): RedirectResponse
    {
        $tab = request()->query('tab', $preferredTab);
        $allowed = ['generale', 'hosts', 'database', 'sftp', 'laravel', 'sito', 'accessi', 'pericolo'];

        return redirect()->route('domains.show', [
            'domain' => $domain,
            ...(is_string($tab) && in_array($tab, $allowed, true) && $tab !== 'generale' ? ['tab' => $tab] : []),
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function domainPayloadForPanel(Domain $domain, User $user): array
    {
        $payload = $domain->toArray();

        if (! $user->isAdmin()) {
            $payload['dokploy_application_url'] = null;
        }

        return $payload;
    }

    /**
     * @return array{enabled: bool, configured: bool, remote_files: list<array<string, mixed>>}
     */
    private function dokployBackupPanelState(Domain $domain, DokployDomainBackupService $dokployBackups): array
    {
        $enabled = $dokployBackups->isEnabled();
        $infrastructure = $domain->infrastructure;
        $configured = $enabled
            && filled($infrastructure?->dokploy_compose_id)
            && filled($infrastructure?->dokploy_backup_destination_id);

        $remoteFiles = $configured ? $dokployBackups->listRemoteFiles($domain) : [];

        return [
            'enabled' => $enabled,
            'configured' => $configured,
            'remote_files' => $remoteFiles,
            'prefix' => $configured ? $dokployBackups->storageBrowsePrefix($domain) : null,
        ];
    }
}
