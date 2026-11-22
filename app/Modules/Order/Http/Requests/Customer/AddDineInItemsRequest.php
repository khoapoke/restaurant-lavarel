<?php

namespace App\Modules\Order\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

class AddDineInItemsRequest extends FormRequest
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
            'items' => ['required', 'array', 'min:1'],
            'items.*.dishId' => ['required', 'integer', 'exists:MON_AN,ma_mon_an'],
            'items.*.quantity' => ['required', 'integer', 'min:1'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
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
            'items.required' => 'Danh sách món gọi (items) là bắt buộc.',
            'items.array' => 'Danh sách món gọi phải là mảng.',
            'items.min' => 'Vui lòng chọn ít nhất 1 món ăn.',
            'items.*.dishId.required' => 'Mã món ăn là bắt buộc.',
            'items.*.dishId.exists' => 'Món ăn không tồn tại trong thực đơn.',
            'items.*.quantity.required' => 'Số lượng món là bắt buộc.',
            'items.*.quantity.min' => 'Số lượng món phải tối thiểu là 1.',
            'items.*.note.max' => 'Ghi chú món không được vượt quá 255 ký tự.',
        ];
    }
}

