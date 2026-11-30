<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

/**
 * Link one of the user's withdrawals, or one line of it, to a Paperless document (auditor page).
 * The controller also checks that the document is in the client's storage path.
 */
class StorePaperlessDocumentLinkRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'transaction_id' => [
                'required',
                'integer',
                Rule::exists('transactions', 'id')->where('user_id', $this->user()->id),
            ],
            'transaction_item_id' => [
                'nullable',
                'integer',
                Rule::exists('transaction_items', 'id')->where('transaction_id', (int) $this->input('transaction_id')),
            ],
            'paperless_document_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
