<?php

namespace App\Modules\Review\Http\Requests\Admin;

use Illuminate\Foundation\Http\FormRequest;

class ReplyReviewRequest extends FormRequest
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
            'content' => ['required', 'string', 'min:2', 'max:1000'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'content.required' => 'Vui lòng nhập nội dung phản hồi cho khách hàng.',
            'content.min' => 'Nội dung phản hồi phải có ít nhất 2 ký tự.',
            'content.max' => 'Nội dung phản hồi không được vượt quá 1000 ký tự.',
        ];
    }
}
