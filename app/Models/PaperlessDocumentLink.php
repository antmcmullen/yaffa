<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A confirmed link between a transaction, or one line (item) of it, and a supporting
 * Paperless NGX document (auditor page). `transaction_item_id` NULL means the whole transaction.
 *
 * @property int $id
 * @property int $user_id
 * @property int $transaction_id
 * @property int|null $transaction_item_id
 * @property int $paperless_document_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Transaction $transaction
 * @property-read TransactionItem|null $transactionItem
 * @property-read User $user
 */
class PaperlessDocumentLink extends Model
{
    protected $fillable = [
        'user_id',
        'transaction_id',
        'transaction_item_id',
        'paperless_document_id',
    ];

    protected function casts(): array
    {
        return [
            'transaction_item_id' => 'integer',
            'paperless_document_id' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    public function transactionItem(): BelongsTo
    {
        return $this->belongsTo(TransactionItem::class);
    }
}
