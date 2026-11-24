<?php

namespace App\Modules\Review\Http\Controllers\Customer;

use App\Modules\Core\Http\Controllers\BaseController;
use App\Modules\Review\Http\Requests\Customer\CreateReviewRequest;
use App\Modules\Review\Http\Requests\Customer\UpdateReviewRequest;
use App\Modules\Review\Services\ReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewController extends BaseController
{
    protected ReviewService $reviewService;

    public function __construct(ReviewService $reviewService)
    {
        $this->reviewService = $reviewService;
    }

    /**
     * Public: Lấy danh sách đánh giá đang hiển thị + thống kê điểm sao của món ăn (REV-01).
     */
    public function indexByDish(int $dishId, Request $request): JsonResponse
    {
        $result = $this->reviewService->getDishReviews($dishId, $request->all());

        return $this->successResponse(
            $result,
            'Lấy danh sách đánh giá món ăn thành công.',
            200
        );
    }

    /**
     * Customer: Gửi đánh giá mới cho món ăn (REV-02).
     */
    public function store(int $dishId, CreateReviewRequest $request): JsonResponse
    {
        $review = $this->reviewService->createReview(
            $request->user(),
            $dishId,
            $request->validated()
        );

        $isAutoHidden = ($review['status'] ?? 'VISIBLE') === 'HIDDEN'
            && !empty($review['moderation']['isFlagged']);

        return $this->successResponse(
            $review,
            $isAutoHidden
                ? 'Đánh giá đã được ghi nhận và tạm ẩn để quản trị viên kiểm duyệt do chứa ngôn từ chưa phù hợp.'
                : 'Gửi đánh giá món ăn thành công.',
            201
        );
    }

    /**
     * Customer: Lấy lịch sử các đánh giá của chính khách hàng (REV-03).
     */
    public function myReviews(Request $request): JsonResponse
    {
        $result = $this->reviewService->getCustomerReviews(
            $request->user(),
            $request->all()
        );

        return $this->successResponse(
            $result,
            'Lấy danh sách đánh giá của bạn thành công.',
            200
        );
    }

    /**
     * Customer: Chỉnh sửa đánh giá của chính mình (REV-04).
     */
    public function update(string $reviewId, UpdateReviewRequest $request): JsonResponse
    {
        $review = $this->reviewService->updateCustomerReview(
            $request->user(),
            $reviewId,
            $request->validated()
        );

        $isAutoHidden = ($review['status'] ?? 'VISIBLE') === 'HIDDEN'
            && !empty($review['moderation']['isFlagged']);

        return $this->successResponse(
            $review,
            $isAutoHidden
                ? 'Đánh giá đã được cập nhật và tạm ẩn để quản trị viên kiểm duyệt do chứa ngôn từ chưa phù hợp.'
                : 'Cập nhật đánh giá thành công.',
            200
        );
    }

    /**
     * Customer: Xóa đánh giá của chính mình (REV-05).
     */
    public function destroy(string $reviewId, Request $request): JsonResponse
    {
        $this->reviewService->deleteCustomerReview($request->user(), $reviewId);

        return $this->successResponse(
            ['reviewId' => $reviewId, 'deleted' => true],
            'Xóa đánh giá thành công.',
            200
        );
    }
}
