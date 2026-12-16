<?php

// OutdatedSftpSidecarTest.php — An old SFTP sidecar stops create and delete before anything changes.
//
// exports: OutdatedSftpSidecarTest
// used_by: none
// rules:   Nothing may be written (panel, Dokploy, sidecar) when the sidecar would re-own the files of every site.
// agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_sftp | Guard added after the outage of 2026-12-16

namespace Tests\Feature;

use App\Models\Domain;
use App\Models\SftpUser;
use App\Models\User;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class OutdatedSftpSidecarTest extends TestCase
{
    private function domainOnOutdatedSidecar(): Domain
    {
        Http::preventStrayRequests();
        Http::fake(['http://*-sftp-sync:8787/version' => Http::response('', 404)]);

        $infrastructure = $this->panelInfrastructure();

        $domain = Domain::factory()->create([
            'infrastructure_id' => $infrastructure->id,
            'infra_slug' => $infrastructure->slug,
        ]);
        SftpUser::factory()->count(2)->create([
            'domain_id' => $domain->id,
            'infrastructure_id' => $infrastructure->id,
        ]);

        return $domain;
    }

    private function assertNothingWritten(): void
    {
        Http::assertNotSent(fn (Request $request): bool => $request->method() !== 'GET');
    }

    public function test_domain_is_not_deleted(): void
    {
        $domain = $this->domainOnOutdatedSidecar();

        $this->actingAs(User::factory()->create())
            ->delete(route('domains.destroy', $domain), ['confirm_fqdn' => $domain->fqdn])
            ->assertSessionHasErrors('domain');

        $this->assertModelExists($domain);
        $this->assertNothingWritten();
    }

    public function test_sftp_user_is_neither_created_nor_deleted(): void
    {
        $domain = $this->domainOnOutdatedSidecar();
        $user = User::factory()->create();

        $this->actingAs($user)
            ->post(route('domains.sftp-users.store', $domain))
            ->assertSessionHasErrors('username');
        $this->actingAs($user)
            ->delete(route('domains.sftp-users.destroy', [$domain, $domain->sftpUsers()->first()]))
            ->assertSessionHasErrors('sftp_user');

        $this->assertSame(2, SftpUser::query()->where('domain_id', $domain->id)->count());
        $this->assertNothingWritten();
    }

    public function test_folder_is_not_created_from_the_panel(): void
    {
        $domain = $this->domainOnOutdatedSidecar();

        $this->actingAs(User::factory()->create())
            ->postJson(route('domains.sftp-files.mkdir', [$domain, $domain->sftpUsers()->first()]), ['path' => 'storage/x'])
            ->assertJsonValidationErrors('path');

        $this->assertNothingWritten();
    }
}
