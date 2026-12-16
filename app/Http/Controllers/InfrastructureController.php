<?php

// InfrastructureController.php — InfrastructureController module.
//
// exports: InfrastructureController | InfrastructureController::index(): Response | InfrastructureController::create(): Response | InfrastructureController::store( StoreInfrastructureRequest $request, InfrastructureProvisioner $provisioner, ): RedirectResponse | InfrastructureController::show(Infrastructure $infrastructure, InfrastructureProvisioner $provisioner): Response | InfrastructureController::storeDatabaseUser( StoreInfrastructureDatabaseUserRequest $request, Infrastructure $infrastructure, AccessAccountManager $accounts, ): RedirectResponse | InfrastructureController::storeSftpUser( StoreInfrastructureSftpUserRequest $request, Infrastructure $infrastructure, AccessAccountManager $accounts, ): RedirectResponse | InfrastructureController::attachPhpmyadmin( AttachPhpmyadminDomainRequest $request, Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): RedirectResponse | InfrastructureController::attachPgadmin( AttachPgadminDomainRequest $request, Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): RedirectResponse | InfrastructureController::attachMinio( AttachMinioDomainRequest $request, Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): RedirectResponse | InfrastructureController::inspect( Infrastructure $infrastructure, ComposeRuntimeInspector $inspector, ): JsonResponse | InfrastructureController::deployStatus( Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): JsonResponse | InfrastructureController::previewStack( UpdateInfrastructureRequest $request, Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): JsonResponse | InfrastructureController::update( UpdateInfrastructureRequest $request, Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): RedirectResponse | InfrastructureController::resetMysqlDatadir( RecreateMysqlDatadirRequest $request, Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): RedirectResponse | InfrastructureController::destroy( DestroyInfrastructureRequest $request, Infrastructure $infrastructure, InfrastructureProvisioner $provisioner, ): RedirectResponse
// used_by: routes/web.php
// rules:   Panel owns infra CRUD UI; Dokploy owns Swarm/git/deploy/logs via Services\Dokploy + Services\Infra.
//          One infra = one Dokploy compose on shared dokploy-network; isolated_networks stays false on create.
//          Never print DOKPLOY_API_KEY / DB / SFTP secrets in responses or logs.
//          Prefer failed/pending + last_error over destructive cleanup; destroy only via DestroyInfrastructureRequest guards.
// agent:   codedna-cli (no-llm) | codedna-cli | 2026-09-21 | codedna-cli | initial CodeDNA annotation pass
//          composer | cursor | 2026-09-21 | s_20260921_codedna | added architecture rules for agents
//          composer | cursor | 2026-09-21 | s_20260921_shared_net | Drop isolated_networks create guidance
//          claude-opus-5-5 | anthropic | 2026-12-13 | s_20261213_tenant_grants | Pass mysql_datadir_reset_enabled to Show
//          claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_preview | previewStack JSON for the confirm dialog

namespace App\Http\Controllers;

use App\Enums\DatabasePrivilege;
use App\Http\Requests\AttachMinioDomainRequest;
use App\Http\Requests\AttachPgadminDomainRequest;
use App\Http\Requests\AttachPhpmyadminDomainRequest;
use App\Http\Requests\DestroyInfrastructureRequest;
use App\Http\Requests\RecreateMysqlDatadirRequest;
use App\Http\Requests\StoreInfrastructureDatabaseUserRequest;
use App\Http\Requests\StoreInfrastructureRequest;
use App\Http\Requests\StoreInfrastructureSftpUserRequest;
use App\Http\Requests\UpdateInfrastructureRequest;
use App\Models\Infrastructure;
use App\Services\Dokploy\DokployClient;
use App\Services\Hosting\AccessAccountManager;
use App\Services\Infra\ComposeRuntimeInspector;
use App\Services\Infra\ComposeTemplate;
use App\Services\Infra\InfrastructureEnvironmentProvisioner;
use App\Services\Infra\InfrastructureProvisioner;
use App\Services\Infra\MysqlCredentialHealer;
use App\Support\DokployDestinationPresentation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;
use RuntimeException;
use Throwable;

class InfrastructureController extends Controller
{
    public function __construct(private ComposeTemplate $composeTemplate) {}

    public function index(): Response
    {
        return Inertia::render('Infrastructures/Index', [
            'infrastructures' => Infrastructure::query()
                ->orderBy('slug')
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function create(): Response
    {
        return Inertia::render('Infrastructures/Create', [
            'suggested_slug' => Infrastructure::nextSlug(),
            'catalog' => $this->composeTemplate->pickerCatalog(),
        ]);
    }

    public function store(
        StoreInfrastructureRequest $request,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $infrastructure = $provisioner->provision($request->validated());

        return $this->redirectToShow($infrastructure);
    }

    public function show(Infrastructure $infrastructure, InfrastructureProvisioner $provisioner): Response
    {
        $enabled = $this->composeTemplate->normalizeEnabled($infrastructure->enabled_services);
        $infrastructure->setRelation(
            'domains',
            $infrastructure->domains()->orWhere('infra_slug', $infrastructure->slug)->orderBy('fqdn')->orderBy('id')->get(),
        );
        $infrastructure->setRelation(
            'databaseAccounts',
            $infrastructure->databaseAccounts()->orWhere('infra_slug', $infrastructure->slug)->orderBy('database_name')->orderBy('username')->get(),
        );
        $infrastructure->setRelation(
            'sftpUsers',
            $infrastructure->sftpUsers()->orderBy('username')->get(),
        );
        $infrastructure->loadCount('domains');
        $infrastructure->load(['environments' => fn ($query) => $query->orderByDesc('is_default')->orderBy('slug')]);
        $infrastructure->databaseAccounts->each->revealPassword();
        $infrastructure->sftpUsers->each->revealPassword();
        $infrastructure->makeVisible([
            'mysql_admin_password',
            'mysql_root_password',
            'postgres_admin_password',
            'sftp_bootstrap_password',
            'pgadmin_password',
            'minio_root_password',
        ]);

        $backupDestinations = [];

        if (filled(config('dokploy.url')) && filled(config('dokploy.api_key'))) {
            try {
                $backupDestinations = DokployDestinationPresentation::forSelect(
                    app(DokployClient::class)->allDestinations(),
                );
            } catch (Throwable) {
                $backupDestinations = [];
            }
        }

        return Inertia::render('Infrastructures/Show', [
            'infrastructure' => $infrastructure,
            'dokployBackupDestinations' => $backupDestinations,
            'credentials' => $infrastructure->stackCredentials(),
            'mysql_datadir_reset_enabled' => (bool) config('infra.mysql_datadir_reset_enabled'),
            'phpmyadmin_suggested_host' => $this->composeTemplate->phpmyadminHostname($infrastructure->slug),
            'pgadmin_suggested_host' => $this->composeTemplate->pgadminHostname($infrastructure->slug),
            'minio_suggested_host' => $this->composeTemplate->minioHostname($infrastructure->slug),
            'services' => collect($this->composeTemplate->pickerCatalog())
                ->map(fn (array $service): array => [
                    ...$service,
                    'enabled' => in_array($service['key'], $enabled, true),
                    'hostname' => $service['hostname_suffix'] !== null
                        ? $infrastructure->slug.'-'.$service['hostname_suffix']
                        : null,
                ])
                ->all(),
        ]);
    }

    public function storeDatabaseUser(
        StoreInfrastructureDatabaseUserRequest $request,
        Infrastructure $infrastructure,
        AccessAccountManager $accounts,
    ): RedirectResponse {
        $account = $accounts->createDatabaseUserForInfrastructure(
            $infrastructure,
            $request->sourceAccount(),
            DatabasePrivilege::from($request->validated('privilege')),
        );

        return $this->redirectToShow($infrastructure)
            ->with('revealed_credential', $accounts->revealDatabase($account, $account->password_encrypted));
    }

    public function storeSftpUser(
        StoreInfrastructureSftpUserRequest $request,
        Infrastructure $infrastructure,
        AccessAccountManager $accounts,
    ): RedirectResponse {
        $user = $accounts->createSftpUserForInfrastructure($infrastructure, $request->domain());

        return $this->redirectToShow($infrastructure)
            ->with('revealed_credential', $accounts->revealSftp($user, $user->password_encrypted));
    }

    public function attachPhpmyadmin(
        AttachPhpmyadminDomainRequest $request,
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $request->validated();
        $provisioner->attachPhpmyadminDomain($infrastructure);

        return $this->redirectToShow($infrastructure);
    }

    public function attachPgadmin(
        AttachPgadminDomainRequest $request,
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $request->validated();
        $provisioner->attachPgadminDomain($infrastructure);

        return $this->redirectToShow($infrastructure);
    }

    public function attachMinio(
        AttachMinioDomainRequest $request,
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $request->validated();
        $provisioner->attachMinioDomain($infrastructure);

        return $this->redirectToShow($infrastructure);
    }

    public function inspect(
        Infrastructure $infrastructure,
        ComposeRuntimeInspector $inspector,
    ): JsonResponse {
        try {
            $service = request()->query('service');
            $services = is_string($service) && $service !== ''
                ? array_values(array_filter(array_map(trim(...), explode(',', $service))))
                : null;

            return response()->json($inspector->inspect(
                $infrastructure,
                max(1, min(10000, (int) request()->integer('tail', 300))),
                $services,
                request()->boolean('all'),
            ));
        } catch (RuntimeException $exception) {
            return response()->json([
                'message' => $exception->getMessage(),
            ], 422);
        }
    }

    public function deployStatus(
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): JsonResponse {
        try {
            return response()->json($provisioner->refreshDeployStatus($infrastructure));
        } catch (RuntimeException $exception) {
            return response()->json([
                'status' => $infrastructure->status,
                'last_error' => $exception->getMessage(),
                'compose_status' => null,
                'app_name' => null,
                'last_deployment' => null,
                'containers' => [],
            ], 422);
        }
    }

    public function previewStack(
        UpdateInfrastructureRequest $request,
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): JsonResponse {
        try {
            return response()->json($provisioner->previewStack(
                $infrastructure,
                $request->validated('enabled_services'),
            ));
        } catch (RuntimeException $exception) {
            return response()->json(['message' => $exception->getMessage()], 422);
        }
    }

    public function update(
        UpdateInfrastructureRequest $request,
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $validated = $request->validated();

        if (array_key_exists('enabled_services', $validated)) {
            $provisioner->updateStack($infrastructure, $validated['enabled_services']);
        }

        if (array_key_exists('dokploy_backup_destination_id', $validated)) {
            $destinationId = $validated['dokploy_backup_destination_id'];
            $infrastructure->update([
                'dokploy_backup_destination_id' => is_string($destinationId) && $destinationId !== ''
                    ? $destinationId
                    : null,
            ]);
        }

        $redirect = $this->redirectToShow($infrastructure);

        if (array_key_exists('dokploy_backup_destination_id', $validated)) {
            return $redirect->with('success', __('panel.infrastructures.backup_destination_saved'));
        }

        return $redirect;
    }

    public function resetMysqlDatadir(
        RecreateMysqlDatadirRequest $request,
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $request->validated();
        $provisioner->resetMysqlDatadir($infrastructure);

        return $this->redirectToShow($infrastructure);
    }

    public function healMysqlCredentials(
        Infrastructure $infrastructure,
        MysqlCredentialHealer $healer,
    ): RedirectResponse {
        $result = $healer->heal($infrastructure);

        return $this->redirectToShow($infrastructure)
            ->with('success', $result['message']);
    }

    public function storeEnvironment(
        Request $request,
        Infrastructure $infrastructure,
        InfrastructureEnvironmentProvisioner $environments,
    ): RedirectResponse {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:64'],
        ]);

        $environments->ensureDefaultProduction($infrastructure);
        $environments->create($infrastructure, $validated['name']);

        return $this->redirectToShow($infrastructure)
            ->with('success', __('panel.infrastructures.environment_created', ['name' => $validated['name']]));
    }

    public function destroy(
        DestroyInfrastructureRequest $request,
        Infrastructure $infrastructure,
        InfrastructureProvisioner $provisioner,
    ): RedirectResponse {
        $request->validated();
        $provisioner->destroy($infrastructure);

        return redirect()->route('infrastructures.index');
    }

    private function redirectToShow(Infrastructure $infrastructure): RedirectResponse
    {
        $tab = request()->query('tab');
        $allowed = ['generale', 'servizi', 'domini', 'accessi', 'volumi', 'ambienti', 'dokploy', 'pericolo'];

        return redirect()->route('infrastructures.show', [
            'infrastructure' => $infrastructure,
            ...(is_string($tab) && in_array($tab, $allowed, true) && $tab !== 'generale' ? ['tab' => $tab] : []),
        ]);
    }
}
