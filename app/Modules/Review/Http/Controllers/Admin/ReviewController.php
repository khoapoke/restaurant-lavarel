<?php

namespace App\Modules\Review\Http\Controllers\Admin;

use App\Modules\Core\Http\Controllers\BaseController;
use App\Modules\Review\Http\Requests\Admin\ReplyReviewRequest;
use App\Modules\Review\Http\Requests\Admin\ToggleReviewVisibilityRequest;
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
     * Admin/Staff: Danh sách toàn bộ đánh giá kèm bộ lọc & thống kê (REV-06).
     */
    public function index(Request $request): JsonResponse
    {
        $result = $this->reviewService->getAdminReviews($request->all());

        return $this->successResponse(
            $result,
            'Lấy danh sách đánh giá toàn hệ thống thành công.',
            200
        );
    }

    /**
     * Admin/Staff: Lọc riêng danh sách bình luận tục tĩu / sử dụng ngôn từ không phù hợp (REV-10).
     */
    public function flagged(Request $request): JsonResponse
    {
        $result = $this->reviewService->getFlaggedReviews($request->all());

        return $this->successResponse(
            $result,
            'Lọc danh sách bình luận chứa ngôn từ không phù hợp thành công.',
            200
        );
    }

    /**
     * Admin/Staff: Ẩn hàng loạt toàn bộ bình luận tục tĩu/không phù hợp đang hiển thị (REV-11).
     */
    public function autoHideFlagged(Request $request): JsonResponse
    {
        $severityInput = $request->input('severities', $request->input('severity'));
        $result = $this->reviewService->autoHideFlaggedReviews($severityInput);

        return $this->successResponse(
            $result,
            $result['hiddenCount'] > 0
                ? "Đã tự động ẩn {$result['hiddenCount']} bình luận chứa ngôn từ không phù hợp."
                : 'Không có bình luận vi phạm nào đang hiển thị cần ẩn.',
            200
        );
    }

    /**
     * Admin/Staff: Phản hồi đánh giá của khách hàng (REV-07).
     */
    public function reply(string $reviewId, ReplyReviewRequest $request): JsonResponse
    {
        $review = $this->reviewService->replyReview(
            $request->user(),
            $reviewId,
            (string) $request->validated()['content']
        );

        return $this->successResponse(
            $review,
            'Gửi phản hồi đánh giá thành công.',
            200
        );
    }

    /**
     * Admin/Staff: Ẩn hoặc hiện đánh giá (REV-08).
     */
    public function toggleVisibility(string $reviewId, ToggleReviewVisibilityRequest $request): JsonResponse
    {
        $validated = $request->validated();
        $status = $validated['status'] ?? null;
        $isVisible = array_key_exists('isVisible', $validated) && $validated['isVisible'] !== null
            ? (bool) $validated['isVisible']
            : null;

        $review = $this->reviewService->toggleVisibility($reviewId, $status, $isVisible);

        return $this->successResponse(
            $review,
            'Cập nhật trạng thái hiển thị đánh giá thành công.',
            200
        );
    }

    /**
     * Admin/Staff: Xóa vĩnh viễn đánh giá (REV-09).
     */
    public function destroy(string $reviewId): JsonResponse
    {
        $this->reviewService->deleteAdminReview($reviewId);

        return $this->successResponse(
            ['reviewId' => $reviewId, 'deleted' => true],
            'Xóa đánh giá thành công.',
            200
        );
    }
}
