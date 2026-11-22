<?php

namespace App\Modules\Order\Http\Requests\Kitchen;

use App\Modules\Core\Enums\OrderItemStatus;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class UpdateOrderItemStatusRequest extends FormRequest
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
        $allowed = array_merge(
            array_column(OrderItemStatus::cases(), 'name'),
            array_column(OrderItemStatus::cases(), 'value')
        );

        return [
            'status' => ['required', 'string', Rule::in($allowed)],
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
            'status.required' => 'Trạng thái món (status) là bắt buộc.',
            'status.in' => 'Trạng thái món không hợp lệ (hỗ trợ PENDING, COOKING, READY, SERVED).',
        ];
    }
}

