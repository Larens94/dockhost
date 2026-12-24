<?php

// AlignDomainDatabaseRequest.php — Validates copying another domain database into this one.
//
// exports: AlignDomainDatabaseRequest | AlignDomainDatabaseRequest::authorize(): bool | AlignDomainDatabaseRequest::rules(): array
// used_by: app/Http/Controllers/DomainController.php
// rules:   readonly members MUST get 403. Checks the role on the target only, not on the source domain.
// agent:   claude-opus-5-6 | anthropic | 2026-12-24 | s_20261224_backup_roles | Role check that was missing

namespace App\Http\Requests;

use App\Http\Requests\Concerns\AuthorizesDomainHosting;
use Illuminate\Foundation\Http\FormRequest;

class AlignDomainDatabaseRequest extends FormRequest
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
            'source_domain_id' => ['required', 'integer', 'exists:domains,id'],
            'allow_overwrite_production' => ['sometimes', 'boolean'],
        ];
    }
}
