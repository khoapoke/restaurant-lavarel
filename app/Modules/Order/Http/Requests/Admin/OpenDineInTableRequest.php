<?php

namespace App\Modules\Order\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class OpenDineInTableRequest extends FormRequest
{
    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, \Illuminate\Contracts\Validation\ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'tableId' => ['required', 'integer', 'exists:BAN_AN,ma_ban'],
            'guestCount' => ['nullable', 'integer', 'min:1'],
            'note' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Custom messages for validation errors.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'tableId.required' => 'Mã bàn ăn (tableId) là bắt buộc.',
            'tableId.integer' => 'Mã bàn ăn phải là số nguyên.',
            'tableId.exists' => 'Bàn ăn không tồn tại trong hệ thống.',
            'guestCount.integer' => 'Số lượng khách phải là số nguyên.',
            'guestCount.min' => 'Số lượng khách phải ít nhất là 1.',
        ];
    }
}

