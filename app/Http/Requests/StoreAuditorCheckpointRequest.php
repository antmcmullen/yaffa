<?php

namespace App\Http\Requests;

/**
 * Add a balance checkpoint from a Paperless bank statement (auditor page). Only the document id is
 * taken from the request: the account, date and balance come from the statement itself.
 */
class StoreAuditorCheckpointRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'paperless_document_id' => ['required', 'integer', 'min:1'],
        ];
    }
}
