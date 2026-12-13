<?php

// RecreateMysqlDatadirRequest.php — RecreateMysqlDatadirRequest module.
//
// exports: RecreateMysqlDatadirRequest | RecreateMysqlDatadirRequest::authorize(): bool | RecreateMysqlDatadirRequest::rules(): array | RecreateMysqlDatadirRequest::after(): array | RecreateMysqlDatadirRequest::messages(): array
// used_by: app/Http/Controllers/InfrastructureController.php
// rules:   Off unless config infra.mysql_datadir_reset_enabled (404).
//          Refuse while the infrastructure has database accounts: the new datadir is empty and every site would go down.
// agent:   codedna-cli (no-llm) | codedna-cli | 2026-09-21 | codedna-cli | initial CodeDNA annotation pass
//          claude-opus-5-5 | anthropic | 2026-12-13 | s_20261213_tenant_grants | Block datadir reset while site databases exist
// message:

namespace App\Http\Requests;

use App\Models\Infrastructure;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class RecreateMysqlDatadirRequest extends FormRequest
{
    public function authorize(): bool
    {
        // Rules: disabled by default (config infra.mysql_datadir_reset_enabled): answer 404 as if the action did not exist.
        abort_unless((bool) config('infra.mysql_datadir_reset_enabled'), 404);

        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $infrastructure = $this->route('infrastructure');
        $slug = $infrastructure instanceof Infrastructure ? $infrastructure->slug : '';

        return [
            'slug' => ['required', 'string', Rule::in([$slug])],
        ];
    }

    /**
     * Refuse while sites still have databases on this MariaDB: a new datadir starts empty.
     *
     * Rules:   NEVER let a new datadir go live under existing site databases. Use «Ripara credenziali MariaDB»
     *          (heal-mysql) for an admin password mismatch.
     *
     * @return array<int, Closure(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $infrastructure = $this->route('infrastructure');

                if (! $infrastructure instanceof Infrastructure) {
                    return;
                }

                $count = $infrastructure->databaseAccounts()->count();

                if ($count > 0) {
                    $validator->errors()->add(
                        'slug',
                        __('panel.validation.mysql_reset_has_databases', ['count' => $count]),
                    );
                }
            },
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'slug.required' => __('panel.validation.mysql_slug_required'),
            'slug.in' => __('panel.validation.slug_mismatch'),
        ];
    }
}
