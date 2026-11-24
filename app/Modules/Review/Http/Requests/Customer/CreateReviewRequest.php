<?php

namespace App\Modules\Review\Http\Requests\Customer;

use Illuminate\Foundation\Http\FormRequest;

class CreateReviewRequest extends FormRequest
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
            'rating' => ['required', 'integer', 'min:1', 'max:5'],
            'comment' => ['required', 'string', 'min:3', 'max:1000'],
            'tags' => ['nullable', 'array', 'max:6'],
            'tags.*' => ['string', 'max:50'],
            'images' => ['nullable', 'array', 'max:5'],
            'images.*' => ['string', 'url', 'max:500'],
            'orderId' => ['nullable', 'integer', 'min:1'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'rating.required' => 'Vui lòng chọn số sao đánh giá từ 1 đến 5.',
            'rating.integer' => 'Số sao đánh giá phải là số nguyên.',
            'rating.min' => 'Số sao đánh giá tối thiểu là 1.',
            'rating.max' => 'Số sao đánh giá tối đa là 5.',
            'comment.required' => 'Vui lòng nhập nội dung nhận xét.',
            'comment.min' => 'Nội dung nhận xét phải có ít nhất 3 ký tự.',
            'comment.max' => 'Nội dung nhận xét không được vượt quá 1000 ký tự.',
            'tags.max' => 'Chỉ được chọn tối đa 6 thẻ cảm nhận.',
            'images.max' => 'Chỉ được đính kèm tối đa 5 ảnh.',
            'images.*.url' => 'Đường dẫn ảnh đính kèm không hợp lệ.',
        ];
    }
}
