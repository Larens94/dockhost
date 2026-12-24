<?php

// UpdateDomainBackupSettingsRequest.php — Validates the automatic backup settings of the domain.
//
// exports: UpdateDomainBackupSettingsRequest | UpdateDomainBackupSettingsRequest::authorize(): bool | UpdateDomainBackupSettingsRequest::rules(): array
// used_by: app/Http/Controllers/DomainController.php
// rules:   readonly members MUST get 403: they could switch backups off. The controller checks the cron with DomainBackupSchedule.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_roles | Role check that was missing

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesDomainHosting;
use Illuminate\Foundation\Http\FormRequest;

class UpdateDomainBackupSettingsRequest extends FormRequest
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
            'backup_enabled' => ['sometimes', 'boolean'],
            'backup_schedule' => ['required', 'string', 'max:32'],
            'backup_schedule_custom' => ['nullable', 'string', 'max:32'],
            'backup_retain_days' => ['required', 'integer', 'min:1', 'max:365'],
        ];
    }
}
