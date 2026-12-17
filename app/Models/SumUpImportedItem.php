<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One SumUp sale, refund or day's fees that has been imported. `reference` is the SumUp transaction
 * id for a sale or refund, and the day (plus "+n" for a later top-up) for fees. The row stays when its
 * YAFFA transaction is deleted, so a deleted import is not brought back.
 *
 * @property int $id
 * @property int $sumup_connection_id
 * @property string $kind  sale|refund|fee
 * @property string $reference
 * @property \Illuminate\Support\Carbon $booked_on
 * @property string $amount
 * @property string $fee_amount  SumUp's fee on a sale (0 for refunds and fee rows)
 * @property int|null $transaction_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read SumUpConnection $connection
 * @property-read Transaction|null $transaction
 */
#[Table('sumup_imported_items')]
#[Fillable('kind', 'reference', 'booked_on', 'amount', 'fee_amount', 'transaction_id')]
class SumUpImportedItem extends Model
{
    public const string KIND_SALE = 'sale';

    public const string KIND_REFUND = 'refund';

    public const string KIND_FEE = 'fee';

    protected function casts(): array
    {
        return [
            'booked_on' => 'date',
        ];
    }

    /**
     * @return BelongsTo<SumUpConnection, $this>
     */
    public function connection(): BelongsTo
    {
        return $this->belongsTo(SumUpConnection::class, 'sumup_connection_id');
    }

    /**
     * @return BelongsTo<Transaction, $this>
     */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }
}
