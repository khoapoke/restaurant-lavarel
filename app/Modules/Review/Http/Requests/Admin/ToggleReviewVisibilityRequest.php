<?php

namespace App\Modules\Review\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ToggleReviewVisibilityRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'status' => ['nullable', 'string', 'in:VISIBLE,HIDDEN'],
            'isVisible' => ['nullable', 'boolean'],
        ];
    }
}
