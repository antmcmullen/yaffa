<?php

namespace App\Http\Requests;

/**
 * Date range and refresh flag for the auditor page.
 */
class AuditorReportRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'refresh' => ['nullable', 'boolean'],
            'show_matched' => ['nullable', 'boolean'],
        ];
    }
}
