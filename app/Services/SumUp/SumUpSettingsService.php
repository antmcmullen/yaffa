<?php

namespace App\Services\SumUp;

use App\Models\AccountEntity;
use App\Models\Category;
use App\Models\SumUpConnection;
use App\Models\User;

/**
 * Reads, saves and tests a user's SumUp connection (the SumUp import settings page).
 */
class SumUpSettingsService
{
    /**
     * The settings for the page: never the API key itself, only whether one is stored.
     *
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $connection = $user->sumUpConnection()->first() ?? new SumUpConnection();

        return [
            'timezone' => SumUpImportService::timezone(),
            'settings' => [
                'enabled' => (bool) $connection->enabled,
                'has_api_key' => $connection->hasApiKey(),
                'merchant_code' => $connection->merchant_code,
                'account_entity_id' => $connection->account_entity_id,
                'sale_payee_id' => $connection->sale_payee_id,
                'fee_payee_id' => $connection->fee_payee_id,
                'default_category_id' => $connection->default_category_id,
                'fee_category_id' => $connection->fee_category_id,
                'category_rules' => $connection->category_rules ?? [],
                'import_from' => $connection->import_from?->toDateString(),
            ],
            'last_run' => [
                'at' => $connection->last_run_at?->toIso8601String(),
                'summary' => $connection->last_run_summary,
                'error' => $connection->last_error,
            ],
            'accounts' => $this->entities($user, 'account'),
            'payees' => $this->entities($user, 'payee'),
            'categories' => Category::query()
                ->where('user_id', $user->id)
                ->with('parent')
                ->get()
                ->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->full_name, 'active' => (bool) $category->active])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all(),
        ];
    }

    /**
     * Saves the settings. The API key is replaced only when a new one is sent, or removed with clear_api_key.
     *
     * @param  array<string, mixed>  $validated
     */
    public function save(User $user, array $validated): SumUpConnection
    {
        $connection = $user->sumUpConnection()->first() ?? new SumUpConnection();
        $connection->user_id = $user->id;

        $apiKey = $validated['api_key'] ?? null;
        $clear = (bool) ($validated['clear_api_key'] ?? false);
        unset($validated['api_key'], $validated['clear_api_key']);

        $validated['merchant_code'] = isset($validated['merchant_code']) ? mb_strtoupper(mb_trim((string) $validated['merchant_code'])) : null;
        $validated['category_rules'] = array_values(array_map(fn (array $rule) => [
            'match' => mb_trim((string) $rule['match']),
            'category_id' => (int) $rule['category_id'],
        ], $validated['category_rules'] ?? []));

        $connection->fill($validated);
        if ($apiKey !== null && $apiKey !== '') {
            $connection->api_key = mb_trim((string) $apiKey);
        } elseif ($clear) {
            $connection->api_key = null;
        }
        if (! $connection->hasApiKey()) {
            $connection->enabled = false;
        }
        $connection->save();

        return $connection;
    }

    /**
     * Checks the API key against SumUp and that it belongs to the merchant code given.
     *
     * @return array{ok: bool, message: string, merchant_code?: string|null, name?: string|null}
     */
    public function test(string $apiKey, ?string $merchantCode): array
    {
        try {
            $merchant = (new SumUpClient($apiKey))->merchant();
        } catch (SumUpException $exception) {
            return ['ok' => false, 'message' => $exception->getMessage()];
        }

        $merchantCode = $merchantCode !== null ? mb_strtoupper(mb_trim($merchantCode)) : null;
        if ($merchantCode !== null && $merchantCode !== '' && $merchant['merchant_code'] !== null
            && mb_strtoupper($merchant['merchant_code']) !== $merchantCode) {
            return [
                'ok' => false,
                'message' => __('The API key belongs to merchant :code, not :expected.', [
                    'code' => $merchant['merchant_code'],
                    'expected' => $merchantCode,
                ]),
                ...$merchant,
            ];
        }

        return [
            'ok' => true,
            'message' => __('Connected to SumUp merchant :code.', ['code' => $merchant['merchant_code'] ?? '?']),
            ...$merchant,
        ];
    }

    /**
     * @return list<array{id: int, name: string, active: bool}>
     */
    private function entities(User $user, string $type): array
    {
        return AccountEntity::query()
            ->where('user_id', $user->id)
            ->where('config_type', $type)
            ->orderBy('name')
            ->get(['id', 'name', 'active'])
            ->map(fn (AccountEntity $entity) => ['id' => $entity->id, 'name' => $entity->name, 'active' => (bool) $entity->active])
            ->values()
            ->all();
    }
}
