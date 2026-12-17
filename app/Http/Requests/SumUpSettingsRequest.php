<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;
use Closure;

/**
 * The user's SumUp import settings. The account, payees and categories must be the user's own; the
 * category rules are plain text matched without regard to case, never run as regular expressions.
 * Turning the import on needs every setting, including a stored or new API key.
 */
class SumUpSettingsRequest extends FormRequest
{
    public function rules(): array
    {
        $userId = $this->user()->id;
        $requiredWhenEnabled = $this->boolean('enabled') ? 'required' : 'nullable';

        $owned = fn (string $type) => Rule::exists('account_entities', 'id')
            ->where('user_id', $userId)
            ->where('config_type', $type);
        $ownedCategory = Rule::exists('categories', 'id')->where('user_id', $userId);

        return [
            'enabled' => [
                'required',
                'boolean',
                function (string $attribute, mixed $value, Closure $fail) {
                    if ($value && ! $this->keepsApiKey()) {
                        $fail(__('Enter a SumUp API key before turning the import on.'));
                    }
                },
            ],
            'api_key' => ['nullable', 'string', 'max:255'],
            'clear_api_key' => ['nullable', 'boolean'],
            'merchant_code' => [$requiredWhenEnabled, 'string', 'max:32', 'regex:/^[A-Za-z0-9]+$/'],
            'account_entity_id' => [$requiredWhenEnabled, 'integer', $owned('account')],
            'sale_payee_id' => [$requiredWhenEnabled, 'integer', $owned('payee')],
            'fee_payee_id' => [$requiredWhenEnabled, 'integer', $owned('payee')],
            'default_category_id' => [$requiredWhenEnabled, 'integer', $ownedCategory],
            'fee_category_id' => [$requiredWhenEnabled, 'integer', $ownedCategory],
            'import_from' => [$requiredWhenEnabled, 'date_format:Y-m-d', 'after_or_equal:2012-01-01', 'before_or_equal:today'],
            'category_rules' => ['nullable', 'array', 'max:50'],
            'category_rules.*.match' => ['required', 'string', 'max:64'],
            'category_rules.*.category_id' => ['required', 'integer', $ownedCategory],
        ];
    }

    /**
     * Whether a key will be stored after saving: a new one is sent, or the stored one is kept.
     */
    private function keepsApiKey(): bool
    {
        if (filled($this->input('api_key'))) {
            return true;
        }

        $hasStoredKey = $this->user()->sumUpConnection()->first()?->hasApiKey() ?? false;

        return $hasStoredKey && ! $this->boolean('clear_api_key');
    }
}
