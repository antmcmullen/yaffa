<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A user's auditor settings (one row per user): their Paperless NGX token and how their Paperless
 * documents map to the auditor's checks. The token is encrypted and never serialized.
 *
 * @property int $id
 * @property int $user_id
 * @property bool $enabled
 * @property string|null $paperless_token
 * @property int|null $storage_path_id
 * @property int|null $statement_document_type_id
 * @property int|null $statement_account_field_id
 * @property int|null $statement_closing_balance_field_id
 * @property string|null $statement_title_prefix
 * @property list<array{label: string, account_entity_id: int}>|null $statement_accounts
 * @property int|null $proof_document_type_id
 * @property int|null $invoice_document_type_id
 * @property int|null $order_field_id
 * @property int|null $ward_field_id
 * @property list<string>|null $split_ward_labels
 * @property int|null $late_claim_date_field_id
 * @property string|null $yaffa_ids_field_name
 * @property list<array<string, mixed>>|null $exemptions  {match: payee|category, id, applies_to: income|spend|both, note} (stored JSON)
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read User $user
 */
#[Hidden('paperless_token')]
#[Fillable(
    'enabled',
    'paperless_token',
    'storage_path_id',
    'statement_document_type_id',
    'statement_account_field_id',
    'statement_closing_balance_field_id',
    'statement_title_prefix',
    'statement_accounts',
    'proof_document_type_id',
    'invoice_document_type_id',
    'order_field_id',
    'ward_field_id',
    'split_ward_labels',
    'late_claim_date_field_id',
    'yaffa_ids_field_name',
    'exemptions',
)]
class AuditorSetting extends Model
{
    public const DEFAULT_TITLE_PREFIX = 'statement-';

    public const DEFAULT_YAFFA_IDS_FIELD_NAME = 'YAFFA Transactions';

    public const DEFAULT_SPLIT_WARD_LABELS = ['SPLIT'];

    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'paperless_token' => 'encrypted',
            'storage_path_id' => 'integer',
            'statement_document_type_id' => 'integer',
            'statement_account_field_id' => 'integer',
            'statement_closing_balance_field_id' => 'integer',
            'statement_accounts' => 'array',
            'proof_document_type_id' => 'integer',
            'invoice_document_type_id' => 'integer',
            'order_field_id' => 'integer',
            'ward_field_id' => 'integer',
            'split_ward_labels' => 'array',
            'late_claim_date_field_id' => 'integer',
            'exemptions' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function hasToken(): bool
    {
        return $this->paperless_token !== null && $this->paperless_token !== '';
    }

    /**
     * The statement title pattern built from the prefix: "<prefix><account>-<YYYY-MM-DD>".
     * The prefix is quoted, so no user-supplied regular expression is ever run.
     */
    public function statementTitlePattern(): string
    {
        $prefix = $this->statement_title_prefix ?? self::DEFAULT_TITLE_PREFIX;

        return '/^' . preg_quote($prefix, '/') . '(?<account>[A-Za-z0-9]+)-(?<date>\d{4}-\d{2}-\d{2})/i';
    }
}
