<?php

namespace App\Modules\Review\Services;

use App\Modules\Auth\Models\Account;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Menu\Models\Dish;
use App\Modules\Order\Models\Order;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ReviewService
{
    protected ReviewRepository $repository;
    protected ReviewModerationService $moderationService;

    public function __construct(ReviewRepository $repository, ReviewModerationService $moderationService)
    {
        $this->repository = $repository;
        $this->moderationService = $moderationService;
    }

    /**
     * Public: Lấy danh sách đánh giá đang hiển thị + thống kê sao của 1 món ăn (REV-01).
     *
     * @param int $dishId
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getDishReviews(int $dishId, array $params = []): array
    {
        $dish = Dish::where('ma_mon_an', $dishId)
            ->where('da_xoa', false)
            ->first();

        if (!$dish) {
            throw new HttpException(404, 'Món ăn không tồn tại.');
        }

        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($params['perPage'] ?? 10)));

        $filters = [
            'dishId' => $dishId,
            'status' => 'VISIBLE',
        ];

        if (isset($params['rating']) && is_numeric($params['rating'])) {
            $filters['rating'] = (int) $params['rating'];
        }

        if (isset($params['hasImages']) && $params['hasImages'] !== '') {
            $hasImages = filter_var($params['hasImages'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($hasImages !== null) {
                $filters['hasImages'] = $hasImages;
            }
        }

        $sort = match (strtolower(trim((string) ($params['sort'] ?? 'newest')))) {
            'oldest' => ['createdAt' => 1],
            'highest' => ['rating' => -1, 'createdAt' => -1],
            'lowest' => ['rating' => 1, 'createdAt' => -1],
            default => ['createdAt' => -1],
        };

        try {
            $summary = $this->repository->getDishSummary($dishId);
            $paginated = $this->repository->paginate($filters, $sort, $page, $perPage);

            return [
                'dishId' => $dishId,
                'dishName' => (string) $dish->ten_mon_an,
                'summary' => $summary,
                'items' => $paginated['items'],
                'pagination' => $paginated['pagination'],
            ];
        } catch (\Throwable $e) {
            Log::warning("MongoDB getDishReviews failed for dish #{$dishId}: " . $e->getMessage());

            return [
                'dishId' => $dishId,
                'dishName' => (string) $dish->ten_mon_an,
                'summary' => [
                    'averageRating' => 0.0,
                    'totalReviews' => 0,
                    'ratingBreakdown' => ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0],
                ],
                'items' => [],
                'pagination' => [
                    'currentPage' => $page,
                    'perPage' => $perPage,
                    'totalItems' => 0,
                    'lastPage' => 1,
                    'totalPages' => 1,
                ],
            ];
        }
    }

    /**
     * Customer: Tạo đánh giá mới cho món ăn (REV-02 - Phương án 1A).
     * Mọi khách đã đăng nhập được đánh giá (1 lần/món); tự gắn nhãn isVerifiedPurchase nếu đã có đơn COMPLETED chứa món.
     *
     * @param Account $account
     * @param int $dishId
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function createReview(Account $account, int $dishId, array $data): array
    {
        $dish = Dish::where('ma_mon_an', $dishId)
            ->where('da_xoa', false)
            ->where('hien_thi', true)
            ->first();

        if (!$dish) {
            throw new HttpException(404, 'Món ăn không tồn tại hoặc đã ngừng hiển thị.');
        }

        $accountId = (int) $account->ma_tai_khoan;

        try {
            $existing = $this->repository->findByAccountAndDish($accountId, $dishId);
            if ($existing) {
                throw new HttpException(409, 'Bạn đã đánh giá món ăn này rồi. Bạn có thể chỉnh sửa đánh giá hiện tại.');
            }

            // Kiểm tra lịch sử mua hàng trong MySQL để gắn huy hiệu "Đã mua hàng"
            $requestedOrderId = !empty($data['orderId']) ? (int) $data['orderId'] : null;
            $verifiedOrderId = $this->findVerifiedCompletedOrderId($accountId, $dishId, $requestedOrderId);

            if (!$account->relationLoaded('userProfile')) {
                $account->load('userProfile');
            }
            $customerName = $account->userProfile?->ho_ten ?: $account->ten_dang_nhap;

            $comment = trim((string) $data['comment']);
            $tags = $this->sanitizeStringArray($data['tags'] ?? []);
            $moderation = $this->moderationService->analyze($comment, $tags);
            $status = $this->moderationService->shouldAutoHide($moderation) ? 'HIDDEN' : 'VISIBLE';

            $nowIso = now()->toIso8601String();
            $payload = [
                'dishId' => $dishId,
                'dishName' => (string) $dish->ten_mon_an,
                'accountId' => $accountId,
                'customerName' => (string) $customerName,
                'orderId' => $verifiedOrderId,
                'isVerifiedPurchase' => $verifiedOrderId !== null,
                'rating' => (int) $data['rating'],
                'comment' => $comment,
                'tags' => $tags,
                'images' => $this->sanitizeStringArray($data['images'] ?? []),
                'status' => $status,
                'moderation' => $moderation,
                'adminReply' => null,
                'createdAt' => $nowIso,
                'updatedAt' => $nowIso,
            ];

            return $this->repository->create($payload);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('MongoDB createReview failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng. Vui lòng thử lại sau.');
        }
    }

    /**
     * Customer: Lấy lịch sử đánh giá của chính khách hàng (REV-03).
     *
     * @param Account $account
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getCustomerReviews(Account $account, array $params = []): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($params['perPage'] ?? 10)));

        try {
            return $this->repository->paginate(
                ['accountId' => (int) $account->ma_tai_khoan],
                ['createdAt' => -1],
                $page,
                $perPage
            );
        } catch (\Throwable $e) {
            Log::error('MongoDB getCustomerReviews failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Customer: Chỉnh sửa đánh giá của chính mình (REV-04).
     *
     * @param Account $account
     * @param string $reviewId
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateCustomerReview(Account $account, string $reviewId, array $data): array
    {
        try {
            $review = $this->repository->findById($reviewId);
            if (!$review) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }

            if ((int) $review['accountId'] !== (int) $account->ma_tai_khoan) {
                throw new HttpException(403, 'Bạn không có quyền chỉnh sửa đánh giá của người khác.');
            }

            $fields = ['updatedAt' => now()->toIso8601String()];

            $contentChanged = false;
            $effectiveComment = (string) ($review['comment'] ?? '');
            $effectiveTags = (array) ($review['tags'] ?? []);

            if (array_key_exists('rating', $data) && $data['rating'] !== null) {
                $fields['rating'] = (int) $data['rating'];
            }
            if (array_key_exists('comment', $data) && $data['comment'] !== null) {
                $effectiveComment = trim((string) $data['comment']);
                $fields['comment'] = $effectiveComment;
                $contentChanged = true;
            }
            if (array_key_exists('tags', $data)) {
                $effectiveTags = $this->sanitizeStringArray($data['tags'] ?? []);
                $fields['tags'] = $effectiveTags;
                $contentChanged = true;
            }
            if (array_key_exists('images', $data)) {
                $fields['images'] = $this->sanitizeStringArray($data['images'] ?? []);
            }

            if ($contentChanged) {
                $moderation = $this->moderationService->analyze($effectiveComment, $effectiveTags);
                $fields['moderation'] = $moderation;
                if ($this->moderationService->shouldAutoHide($moderation)) {
                    $fields['status'] = 'HIDDEN';
                }
            }

            $updated = $this->repository->update($reviewId, $fields);
            if (!$updated) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }

            return $updated;
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('MongoDB updateCustomerReview failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Customer: Xóa đánh giá của chính mình (REV-05).
     */
    public function deleteCustomerReview(Account $account, string $reviewId): void
    {
        try {
            $review = $this->repository->findById($reviewId);
            if (!$review) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }

            if ((int) $review['accountId'] !== (int) $account->ma_tai_khoan) {
                throw new HttpException(403, 'Bạn không có quyền xóa đánh giá của người khác.');
            }

            $this->repository->delete($reviewId);
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('MongoDB deleteCustomerReview failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Admin/Staff: Danh sách toàn bộ đánh giá kèm bộ lọc & thống kê tổng quan (REV-06).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getAdminReviews(array $params = []): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($params['perPage'] ?? 10)));

        $filters = [];
        if (!empty($params['dishId']) && is_numeric($params['dishId'])) {
            $filters['dishId'] = (int) $params['dishId'];
        }
        if (!empty($params['rating']) && is_numeric($params['rating'])) {
            $filters['rating'] = (int) $params['rating'];
        }
        if (!empty($params['status'])) {
            $statusUpper = strtoupper(trim((string) $params['status']));
            if (in_array($statusUpper, ['VISIBLE', 'HIDDEN'], true)) {
                $filters['status'] = $statusUpper;
            }
        }
        if (isset($params['hasReply']) && $params['hasReply'] !== '') {
            $hasReply = filter_var($params['hasReply'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($hasReply !== null) {
                $filters['hasReply'] = $hasReply;
            }
        }
        if (isset($params['isFlagged']) && $params['isFlagged'] !== '') {
            $isFlagged = filter_var($params['isFlagged'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
            if ($isFlagged !== null) {
                $filters['isFlagged'] = $isFlagged;
            }
        }
        if (!empty($params['severity'])) {
            $severities = $this->parseSeverities($params['severity']);
            if (!empty($severities)) {
                $filters['severity'] = count($severities) === 1 ? $severities[0] : $severities;
            }
        }
        if (!empty($params['category'])) {
            $catUpper = strtoupper(trim((string) $params['category']));
            if (in_array($catUpper, [
                ReviewModerationService::CATEGORY_PROFANITY,
                ReviewModerationService::CATEGORY_INSULT,
                ReviewModerationService::CATEGORY_SPAM,
            ], true)) {
                $filters['category'] = $catUpper;
            }
        }
        $search = $params['search'] ?? $params['keyword'] ?? null;
        if (!empty($search)) {
            $filters['search'] = trim((string) $search);
        }

        try {
            $this->syncUnmoderatedReviews();
            $paginated = $this->repository->paginate($filters, ['createdAt' => -1], $page, $perPage);
            $stats = $this->repository->getGlobalStats();

            return [
                'stats' => $stats,
                'items' => $paginated['items'],
                'pagination' => $paginated['pagination'],
            ];
        } catch (\Throwable $e) {
            Log::error('MongoDB getAdminReviews failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Admin/Staff: Lọc riêng danh sách bình luận tục tĩu / sử dụng ngôn từ không phù hợp (REV-10).
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    public function getFlaggedReviews(array $params = []): array
    {
        $page = max(1, (int) ($params['page'] ?? 1));
        $perPage = max(1, min(50, (int) ($params['perPage'] ?? 10)));

        $filters = [
            'isFlagged' => true,
        ];

        if (!empty($params['dishId']) && is_numeric($params['dishId'])) {
            $filters['dishId'] = (int) $params['dishId'];
        }
        if (!empty($params['severity'])) {
            $severities = $this->parseSeverities($params['severity']);
            if (!empty($severities)) {
                $filters['severity'] = count($severities) === 1 ? $severities[0] : $severities;
            }
        }
        if (!empty($params['category'])) {
            $catUpper = strtoupper(trim((string) $params['category']));
            if (in_array($catUpper, [
                ReviewModerationService::CATEGORY_PROFANITY,
                ReviewModerationService::CATEGORY_INSULT,
                ReviewModerationService::CATEGORY_SPAM,
            ], true)) {
                $filters['category'] = $catUpper;
            }
        }

        $onlyVisible = filter_var($params['onlyVisible'] ?? null, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        if ($onlyVisible === true) {
            $filters['status'] = 'VISIBLE';
        } elseif (!empty($params['status'])) {
            $statusUpper = strtoupper(trim((string) $params['status']));
            if (in_array($statusUpper, ['VISIBLE', 'HIDDEN'], true)) {
                $filters['status'] = $statusUpper;
            }
        }

        $search = $params['search'] ?? $params['keyword'] ?? null;
        if (!empty($search)) {
            $filters['search'] = trim((string) $search);
        }

        try {
            $this->syncUnmoderatedReviews();
            $paginated = $this->repository->paginate($filters, ['createdAt' => -1], $page, $perPage);
            $summary = $this->repository->getFlaggedSummary();

            return [
                'summary' => $summary,
                'items' => $paginated['items'],
                'pagination' => $paginated['pagination'],
            ];
        } catch (\Throwable $e) {
            Log::error('MongoDB getFlaggedReviews failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Admin/Staff: Ẩn hàng loạt toàn bộ bình luận tục tĩu/không phù hợp đang hiển thị (REV-11).
     *
     * @param mixed $severityInput
     * @return array<string, mixed>
     */
    public function autoHideFlaggedReviews(mixed $severityInput = null): array
    {
        $severities = $this->parseSeverities($severityInput);

        try {
            $this->syncUnmoderatedReviews();
            $hiddenCount = $this->repository->bulkHideFlagged(!empty($severities) ? $severities : null);
            $summary = $this->repository->getFlaggedSummary();

            return [
                'hiddenCount' => $hiddenCount,
                'appliedSeverities' => !empty($severities) ? $severities : ['HIGH', 'MEDIUM', 'LOW'],
                'summary' => $summary,
            ];
        } catch (\Throwable $e) {
            Log::error('MongoDB autoHideFlaggedReviews failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Tự động quét bổ sung cho các document cũ chưa có moderation hoặc khác phiên bản từ điển (dictHash).
     */
    protected function syncUnmoderatedReviews(): void
    {
        $currentDictHash = $this->moderationService->getDictionaryHash();
        $outdated = $this->repository->findUnmoderated($currentDictHash, 200);
        foreach ($outdated as $doc) {
            $reviewId = (string) ($doc['reviewId'] ?? '');
            if ($reviewId === '') {
                continue;
            }
            $moderation = $this->moderationService->analyze(
                (string) ($doc['comment'] ?? ''),
                (array) ($doc['tags'] ?? [])
            );
            $updateFields = ['moderation' => $moderation];
            if ($this->moderationService->shouldAutoHide($moderation) && ($doc['status'] ?? 'VISIBLE') === 'VISIBLE') {
                $updateFields['status'] = 'HIDDEN';
            }
            $this->repository->update($reviewId, $updateFields);
        }
    }

    /**
     * Chuẩn hóa danh sách mức độ vi phạm (hỗ trợ chuỗi "HIGH,MEDIUM" hoặc mảng ['HIGH', 'MEDIUM']).
     *
     * @return array<int, string>
     */
    protected function parseSeverities(mixed $input): array
    {
        if (empty($input)) {
            return [];
        }

        $rawList = is_array($input) ? $input : explode(',', (string) $input);
        $allowed = [
            ReviewModerationService::SEVERITY_HIGH,
            ReviewModerationService::SEVERITY_MEDIUM,
            ReviewModerationService::SEVERITY_LOW,
        ];

        $result = [];
        foreach ($rawList as $item) {
            $val = strtoupper(trim((string) $item));
            if (in_array($val, $allowed, true)) {
                $result[] = $val;
            }
        }

        return array_values(array_unique($result));
    }

    /**
     * Admin/Staff: Trả lời hoặc cập nhật phản hồi cho đánh giá của khách (REV-07).
     *
     * @return array<string, mixed>
     */
    public function replyReview(Account $staff, string $reviewId, string $content): array
    {
        try {
            $review = $this->repository->findById($reviewId);
            if (!$review) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }

            if (!$staff->relationLoaded('userProfile')) {
                $staff->load('userProfile');
            }
            $staffName = $staff->userProfile?->ho_ten ?: $staff->ten_dang_nhap;
            $nowIso = now()->toIso8601String();

            $updated = $this->repository->update($reviewId, [
                'adminReply' => [
                    'staffId' => (int) $staff->ma_tai_khoan,
                    'staffName' => (string) $staffName,
                    'content' => trim($content),
                    'repliedAt' => $nowIso,
                ],
                'updatedAt' => $nowIso,
            ]);

            if (!$updated) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }

            return $updated;
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('MongoDB replyReview failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Admin/Staff: Ẩn hoặc hiện đánh giá (REV-08).
     *
     * @return array<string, mixed>
     */
    public function toggleVisibility(string $reviewId, ?string $statusInput = null, ?bool $isVisibleInput = null): array
    {
        try {
            $review = $this->repository->findById($reviewId);
            if (!$review) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }

            if ($statusInput !== null && in_array(strtoupper($statusInput), ['VISIBLE', 'HIDDEN'], true)) {
                $newStatus = strtoupper($statusInput);
            } elseif ($isVisibleInput !== null) {
                $newStatus = $isVisibleInput ? 'VISIBLE' : 'HIDDEN';
            } else {
                $newStatus = ($review['status'] ?? 'VISIBLE') === 'VISIBLE' ? 'HIDDEN' : 'VISIBLE';
            }

            $updated = $this->repository->update($reviewId, [
                'status' => $newStatus,
                'updatedAt' => now()->toIso8601String(),
            ]);

            if (!$updated) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }

            return $updated;
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('MongoDB toggleVisibility failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Admin/Staff: Xóa vĩnh viễn đánh giá (REV-09).
     */
    public function deleteAdminReview(string $reviewId): void
    {
        try {
            $deleted = $this->repository->delete($reviewId);
            if (!$deleted) {
                throw new HttpException(404, 'Đánh giá không tồn tại.');
            }
        } catch (HttpException $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('MongoDB deleteAdminReview failed: ' . $e->getMessage());
            throw new HttpException(503, 'Dịch vụ đánh giá (MongoDB) tạm thời không khả dụng.');
        }
    }

    /**
     * Tìm đơn hàng COMPLETED gần nhất của khách có chứa món ăn này (để gắn nhãn Đã mua hàng).
     */
    protected function findVerifiedCompletedOrderId(int $accountId, int $dishId, ?int $requestedOrderId = null): ?int
    {
        $baseQuery = Order::where('ma_tai_khoan', $accountId)
            ->where('trang_thai', OrderStatus::COMPLETED->value)
            ->whereHas('dishes', function ($q) use ($dishId) {
                $q->where('MON_AN.ma_mon_an', $dishId);
            });

        if ($requestedOrderId !== null) {
            $specific = (clone $baseQuery)->where('ma_don_hang', $requestedOrderId)->first();
            if ($specific) {
                return (int) $specific->ma_don_hang;
            }
        }

        $latest = $baseQuery->orderByDesc('ma_don_hang')->first();

        return $latest ? (int) $latest->ma_don_hang : null;
    }

    /**
     * Chuẩn hóa mảng chuỗi (trim, loại rỗng, loại trùng).
     *
     * @param array<int, mixed> $items
     * @return array<int, string>
     */
    protected function sanitizeStringArray(array $items): array
    {
        $cleaned = [];
        foreach ($items as $item) {
            $val = trim((string) $item);
            if ($val !== '') {
                $cleaned[] = $val;
            }
        }

        return array_values(array_unique($cleaned));
    }
}
