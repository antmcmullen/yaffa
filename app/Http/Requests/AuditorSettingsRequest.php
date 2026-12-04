<?php

namespace App\Http\Requests;

use App\Models\AccountEntity;
use App\Models\Category;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\Rule;

/**
 * The user's auditor settings. Paperless ids are plain positive integers; mapped YAFFA accounts
 * must be the user's own accounts. The statement title prefix is quoted before use, never run as
 * a regular expression.
 */
class AuditorSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        $id = ['nullable', 'integer', 'min:1', 'max:4294967295'];

        return [
            'enabled' => ['required', 'boolean'],
            'statements_only' => ['sometimes', 'boolean'],
            'paperless_token' => ['nullable', 'string', 'max:255'],
            'clear_token' => ['nullable', 'boolean'],
            'storage_path_id' => $id,
            'statement_document_type_id' => $id,
            'statement_account_field_id' => $id,
            'statement_closing_balance_field_id' => $id,
            'statement_title_prefix' => ['nullable', 'string', 'max:64'],
            'statement_accounts' => ['nullable', 'array', 'max:50'],
            'statement_accounts.*.label' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9 _-]+$/'],
            'statement_accounts.*.account_entity_id' => [
                'required',
                'integer',
                Rule::exists('account_entities', 'id')
                    ->where('user_id', $this->user()->id)
                    ->where('config_type', 'account'),
            ],
            'proof_document_type_id' => $id,
            'invoice_document_type_id' => $id,
            'order_field_id' => $id,
            'cost_centre_field_id' => $id,
            'split_cost_centre_labels' => ['nullable', 'array', 'max:20'],
            'split_cost_centre_labels.*' => ['string', 'max:64'],
            'late_claim_date_field_id' => $id,
            'yaffa_ids_field_name' => ['nullable', 'string', 'max:128'],
            'exemptions' => ['nullable', 'array', 'max:100'],
            'exemptions.*.match' => ['required', 'string', Rule::in(['payee', 'category'])],
            'exemptions.*.id' => ['required', 'integer', 'min:1'],
            'exemptions.*.applies_to' => ['required', 'string', Rule::in(['income', 'spend', 'both'])],
            'exemptions.*.note' => ['nullable', 'string', 'max:191'],
        ];
    }

    /**
     * Each exemption must name one of the user's own payees or categories.
     *
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                $userId = $this->user()->id;
                foreach ((array) $this->input('exemptions', []) as $index => $rule) {
                    if (! is_array($rule) || ! isset($rule['id'], $rule['match'])) {
                        continue;
                    }
                    $exists = $rule['match'] === 'payee'
                        ? AccountEntity::query()->where('user_id', $userId)->where('config_type', 'payee')->whereKey((int) $rule['id'])->exists()
                        : Category::query()->where('user_id', $userId)->whereKey((int) $rule['id'])->exists();
                    if (! $exists) {
                        $validator->errors()->add("exemptions.{$index}.id", __('Choose one of your own payees or categories.'));
                    }
                }
            },
        ];
    }
}
