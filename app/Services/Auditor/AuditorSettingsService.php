<?php

namespace App\Services\Auditor;

use App\Models\AccountEntity;
use App\Models\AuditorSetting;
use App\Models\Category;
use App\Models\User;
use App\Services\Paperless\PaperlessClient;
use App\Services\Paperless\PaperlessException;

/**
 * Reads, saves and tests a user's auditor settings (the Auditor settings page).
 */
class AuditorSettingsService
{
    /** Paperless permissions the auditor relies on, with what is missing without them. */
    private const PERMISSIONS = [
        'view_document' => 'documents',
        'view_customfield' => 'custom_fields',
        'view_tag' => 'tags',
        'change_document' => 'write_back',
    ];

    /**
     * The settings for the page: never the token itself, only whether one is stored.
     *
     * @return array<string, mixed>
     */
    public function forUser(User $user): array
    {
        $setting = $user->auditorSetting()->first() ?? new AuditorSetting();

        return [
            'paperless_url' => config('auditor.paperless_url') ?: null,
            'queue' => (string) config('auditor.queue', 'auditor'),
            'settings' => [
                'enabled' => (bool) $setting->enabled,
                'statements_only' => (bool) $setting->statements_only,
                'has_token' => $setting->hasToken(),
                'storage_path_id' => $setting->storage_path_id,
                'statement_document_type_id' => $setting->statement_document_type_id,
                'statement_account_field_id' => $setting->statement_account_field_id,
                'statement_closing_balance_field_id' => $setting->statement_closing_balance_field_id,
                'statement_title_prefix' => $setting->statement_title_prefix ?? AuditorSetting::DEFAULT_TITLE_PREFIX,
                'statement_accounts' => $setting->statement_accounts ?? [],
                'proof_document_type_id' => $setting->proof_document_type_id,
                'invoice_document_type_id' => $setting->invoice_document_type_id,
                'order_field_id' => $setting->order_field_id,
                'cost_centre_field_id' => $setting->cost_centre_field_id,
                'split_cost_centre_labels' => $setting->split_cost_centre_labels ?? AuditorSetting::DEFAULT_SPLIT_COST_CENTRE_LABELS,
                'late_claim_date_field_id' => $setting->late_claim_date_field_id,
                'yaffa_ids_field_name' => $setting->yaffa_ids_field_name ?? AuditorSetting::DEFAULT_YAFFA_IDS_FIELD_NAME,
                'exemptions' => $setting->exemptions ?? [],
            ],
            'payees' => AccountEntity::query()
                ->where('user_id', $user->id)
                ->where('config_type', 'payee')
                ->orderBy('name')
                ->get(['id', 'name', 'active'])
                ->map(fn (AccountEntity $payee) => ['id' => $payee->id, 'name' => $payee->name, 'active' => (bool) $payee->active])
                ->all(),
            'categories' => Category::query()
                ->where('user_id', $user->id)
                ->with('parent')
                ->get()
                ->map(fn (Category $category) => ['id' => $category->id, 'name' => $category->full_name, 'active' => (bool) $category->active])
                ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
                ->values()
                ->all(),
            'accounts' => AccountEntity::query()
                ->where('user_id', $user->id)
                ->where('config_type', 'account')
                ->orderBy('name')
                ->get(['id', 'name', 'active'])
                ->map(fn (AccountEntity $account) => ['id' => $account->id, 'name' => $account->name, 'active' => (bool) $account->active])
                ->all(),
        ];
    }

    /**
     * Save validated settings. A token is only replaced when a new one is given, or removed with clear_token.
     *
     * @param  array<string, mixed>  $validated
     */
    public function save(User $user, array $validated): AuditorSetting
    {
        $setting = $user->auditorSetting()->first() ?? new AuditorSetting(['user_id' => $user->id]);
        $setting->user_id = $user->id;

        $token = $validated['paperless_token'] ?? null;
        $clearToken = (bool) ($validated['clear_token'] ?? false);
        unset($validated['paperless_token'], $validated['clear_token']);

        $validated['statement_accounts'] = array_values(array_map(fn (array $row) => [
            'label' => mb_trim((string) $row['label']),
            'account_entity_id' => (int) $row['account_entity_id'],
        ], $validated['statement_accounts'] ?? []));
        $validated['split_cost_centre_labels'] = array_values(array_filter(array_map(
            fn ($label) => mb_trim((string) $label),
            $validated['split_cost_centre_labels'] ?? [],
        )));

        $validated['exemptions'] = array_values(array_map(fn (array $rule) => [
            'match' => (string) $rule['match'],
            'id' => (int) $rule['id'],
            'applies_to' => (string) $rule['applies_to'],
            'note' => isset($rule['note']) && mb_trim((string) $rule['note']) !== '' ? mb_trim((string) $rule['note']) : null,
        ], $validated['exemptions'] ?? []));

        $setting->fill($validated);
        if ($clearToken) {
            $setting->paperless_token = null;
        } elseif (is_string($token) && $token !== '') {
            $setting->paperless_token = $token;
        }
        $setting->save();

        return $setting;
    }

    /**
     * Check a token against the server's Paperless and list what it can see, for the settings pickers.
     *
     * @return array<string, mixed>
     */
    public function test(string $token, ?int $storagePathId): array
    {
        $url = (string) config('auditor.paperless_url');
        if ($url === '') {
            return ['ok' => false, 'message' => __('No Paperless URL is set on this server (PAPERLESS_URL).')];
        }

        $paperless = new PaperlessClient($url, $token, (bool) config('auditor.verify_ssl', true));

        try {
            $user = $paperless->currentUser();
        } catch (PaperlessException $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }

        $missing = [];
        foreach (self::PERMISSIONS as $permission => $what) {
            if (! in_array($permission, $user['permissions'], true)) {
                $missing[] = $what;
            }
        }

        // Each list is optional: a token may see some and not others.
        $list = function (callable $read): mixed {
            try {
                return $read();
            } catch (PaperlessException) {
                return null;
            }
        };

        $customFields = $list(fn () => $paperless->customFields());
        $tags = $list(fn () => $paperless->tags());

        return [
            'ok' => true,
            'username' => $user['username'],
            'missing_permissions' => $missing,
            'storage_paths' => $this->named($list(fn () => $paperless->listNamed('storage_paths/'))),
            'document_types' => $this->named($list(fn () => $paperless->listNamed('document_types/'))),
            'custom_fields' => $customFields === null ? null : array_map(
                fn (int $id, array $field) => ['id' => $id, 'name' => $field['name'], 'data_type' => $field['data_type'], 'options' => array_values($field['options'])],
                array_keys($customFields),
                $customFields,
            ),
            'inbox_tags' => $tags === null ? null : $this->inboxTags($tags),
            'storage_path_documents' => $storagePathId === null
                ? null
                : $list(fn () => $paperless->countDocuments(['storage_path__id' => $storagePathId])),
        ];
    }

    /**
     * @param  array<int, array{name: string, is_inbox_tag: bool}>  $tags
     * @return list<array{id: int, name: string}>
     */
    private function inboxTags(array $tags): array
    {
        $result = [];
        foreach ($tags as $id => $tag) {
            if ($tag['is_inbox_tag']) {
                $result[] = ['id' => $id, 'name' => $tag['name']];
            }
        }

        return $result;
    }

    /**
     * @param  array<int, array{name: string, document_count: int|null}>|null  $rows
     * @return list<array{id: int, name: string, document_count: int|null}>|null
     */
    private function named(?array $rows): ?array
    {
        if ($rows === null) {
            return null;
        }

        $result = [];
        foreach ($rows as $id => $row) {
            $result[] = ['id' => $id, ...$row];
        }

        return $result;
    }
}
