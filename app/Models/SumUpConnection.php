<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A user's SumUp connection (one per user): their SumUp API key (encrypted, never serialized), the
 * merchant code, and where SumUp's card sales and fees are recorded in YAFFA.
 *
 * @property int $id
 * @property int $user_id
 * @property bool $enabled
 * @property string|null $merchant_code
 * @property string|null $api_key
 * @property int|null $account_entity_id  the YAFFA account that stands for the SumUp balance
 * @property int|null $sale_payee_id  payee the sales come from (and refunds go back to)
 * @property int|null $fee_payee_id  payee the fees are paid to
 * @property int|null $default_category_id  category for a sale no rule matches
 * @property int|null $fee_category_id
 * @property list<array{match: string, category_id: int}>|null $category_rules  first match wins
 * @property \Illuminate\Support\Carbon|null $import_from  first day to import
 * @property \Illuminate\Support\Carbon|null $last_run_at
 * @property array<string, mixed>|null $last_run_summary
 * @property string|null $last_error
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read User $user
 * @property-read AccountEntity|null $account
 * @property-read \Illuminate\Database\Eloquent\Collection<int, SumUpImportedItem> $importedItems
 */
#[Table('sumup_connections')]
#[Hidden('api_key')]
#[Fillable(
    'enabled',
    'merchant_code',
    'api_key',
    'account_entity_id',
    'sale_payee_id',
    'fee_payee_id',
    'default_category_id',
    'fee_category_id',
    'category_rules',
    'import_from',
)]
class SumUpConnection extends Model
{
    protected function casts(): array
    {
        return [
            'enabled' => 'boolean',
            'api_key' => 'encrypted',
            'category_rules' => 'array',
            'import_from' => 'date',
            'last_run_at' => 'datetime',
            'last_run_summary' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<AccountEntity, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(AccountEntity::class, 'account_entity_id');
    }

    /**
     * @return HasMany<SumUpImportedItem, $this>
     */
    public function importedItems(): HasMany
    {
        return $this->hasMany(SumUpImportedItem::class, 'sumup_connection_id');
    }

    public function hasApiKey(): bool
    {
        return $this->api_key !== null && $this->api_key !== '';
    }

    /**
     * Whether everything an import needs is set.
     */
    public function isComplete(): bool
    {
        return $this->hasApiKey()
            && $this->merchant_code !== null && $this->merchant_code !== ''
            && $this->account_entity_id !== null
            && $this->sale_payee_id !== null
            && $this->fee_payee_id !== null
            && $this->default_category_id !== null
            && $this->fee_category_id !== null
            && $this->import_from !== null;
    }
}
