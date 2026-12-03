<?php

namespace App\Http\Requests;

use Illuminate\Validation\Rule;

class UserRequest extends FormRequest
{
    /**
     * Get the validation rules that apply to the request.
     */
    public function rules(): array
    {
        return [
            'language' => [
                'required',
                Rule::in(array_keys(config('app.available_languages'))),
            ],
            'locale' => [
                'required',
                Rule::in(array_keys(config('app.available_locales'))),
            ],
            'start_date' => [
                'required',
                'date',
                'before:end_date',
                'before:today',
            ],
            'end_date' => [
                'required',
                'date',
                'after:start_date',
            ],
            // Optional, so clients that do not know this setting keep working
            'financial_year_start' => [
                'sometimes',
                'nullable',
                'date_format:Y-m-d',
                // It repeats every year, so it must be a day that every year has
                'not_regex:/-02-29$/',
            ],
            'account_details_date_range' => [
                'required',
                'string',
                Rule::in(
                    collect(config('yaffa.account_date_presets'))
                        ->pluck('options')
                        ->flatten(1)
                        ->pluck('value')
                        ->prepend('none')
                        ->all()
                )
            ],
            'auto_merge_standard_transaction_items' => [
                'required',
                'boolean',
            ],
            // Optional, so clients that do not know these settings keep working
            'recharge_tags_enabled' => [
                'sometimes',
                'boolean',
            ],
            'recharge_backstop_date' => [
                'sometimes',
                'nullable',
                'date',
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'financial_year_start.not_regex' => __('The financial year must start on a day that every year has.'),
        ];
    }
}
