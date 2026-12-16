<?php

// SftpSyncServerTest.php — Runs the SFTP sidecar for real and checks it leaves the files of running sites alone.
//
// exports: SftpSyncServerTest
// used_by: none
// rules:   Needs python3 on the machine; skipped otherwise.
// agent:   claude-fable-5-2 | anthropic | 2026-12-16 | s_20261216_sftp | Regression test for the outage of 2026-12-16

namespace Tests\Unit;

use Illuminate\Support\Facades\Process;
use Tests\TestCase;

class SftpSyncServerTest extends TestCase
{
    public function test_sync_never_changes_the_files_of_the_other_sites(): void
    {
        if (Process::run(['python3', '--version'])->failed()) {
            $this->markTestSkipped('python3 non disponibile.');
        }

        $process = Process::timeout(60)->run([
            'python3',
            base_path('tests/Unit/sftp_sync_server_check.py'),
            base_path('infra/sftp-sync/server.py'),
        ]);

        $this->assertTrue($process->successful(), $process->errorOutput());

        $result = json_decode($process->output(), true);

        $this->assertTrue($result['version']['keeps_site_files']);
        $this->assertSame(200, $result['sync']);
        $this->assertSame([], $result['shop_changed_on_create']);
        $this->assertSame([], $result['shop_changed_on_delete']);
        $this->assertSame(10002, $result['new_public_owner']);
        $this->assertSame(['shop:pw:10001:10001', 'new:pw:10002:10002'], $result['conf']);
        $this->assertSame([200, 200], [$result['mkdir'], $result['upload']]);
        $this->assertSame(
            ['storage/app/public/uploads/b', 'storage/app/public/uploads/c.txt'],
            $result['shop_changed_by_files'],
        );
        $this->assertSame([10003, '0o664'], [$result['late_owner'], $result['late_mode']]);
        $this->assertTrue($result['outside_untouched']);

        $this->assertTrue($result['broken_link_listed']);
        $this->assertSame(['ok' => false, 'failed' => ['bad']], $result['failed']);
        $this->assertSame(['shop', 'late', 'fresh'], $result['conf_after_failure']);
        $this->assertTrue($result['shop_still_there']);
        $this->assertSame([500, true], [$result['crash_status'], $result['conf_survives_crash']]);
        $this->assertSame(200, $result['sync_while_stalled']);
        $this->assertTrue($result['half_upload_removed']);
        $this->assertSame([400, 'x'], $result['existing_upload']);
        $this->assertSame(401, $result['wrong_token']);
        $this->assertSame([401, 401, 401], $result['empty_token']);
    }

    public function test_script_survives_compose_interpolation(): void
    {
        $this->assertStringNotContainsString('$', (string) file_get_contents(base_path('infra/sftp-sync/server.py')));
    }
}
