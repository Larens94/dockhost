<?php

// RestoreDokployBackupFileRequest.php — Authorizes the restore of a Dokploy S3 dump into the domain database.
//
// exports: RestoreDokployBackupFileRequest | RestoreDokployBackupFileRequest::authorize(): bool | RestoreDokployBackupFileRequest::rules(): array
// used_by: app/Http/Controllers/DomainController.php
// rules:   readonly members MUST get 403. DokployDomainBackupService checks that the file belongs to the domain.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_restore | Role check on S3 restore

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesDomainHosting;
use Illuminate\Foundation\Http\FormRequest;

class RestoreDokployBackupFileRequest extends FormRequest
{
    use AuthorizesDomainHosting;

    public function authorize(): bool
    {
        return $this->userCanMutateDomainHosting();
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'backup_file' => ['required', 'string', 'max:2048'],
        ];
    }
}
