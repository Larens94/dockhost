<?php

// MutateDomainBackupRequest.php — Authorizes creating or restoring a database backup of the domain.
//
// exports: MutateDomainBackupRequest | MutateDomainBackupRequest::authorize(): bool | MutateDomainBackupRequest::rules(): array
// used_by: app/Http/Controllers/DomainController.php
// rules:   readonly members MUST get 403.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_roles | Role check that was missing

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesDomainHosting;
use Illuminate\Foundation\Http\FormRequest;

class MutateDomainBackupRequest extends FormRequest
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
        return [];
    }
}
