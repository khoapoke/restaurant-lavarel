<?php

namespace App\Modules\Review\Services;

use App\Modules\Core\Services\MongoClientService;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\Collection;

class ReviewRepository
{
    public const COLLECTION_NAME = 'dish_reviews';

    protected MongoClientService $mongoClient;
    protected bool $indexesEnsured = false;

    public function __construct(MongoClientService $mongoClient)
    {
        $this->mongoClient = $mongoClient;
    }

    /**
     * Lấy đối tượng MongoDB Collection cho đánh giá món ăn.
     */
    protected function collection(): Collection
    {
        return $this->mongoClient->collection(self::COLLECTION_NAME);
    }

    /**
     * Đảm bảo các Index quan trọng tồn tại trên collection dish_reviews.
     */
    public function ensureIndexes(): void
    {
        if ($this->indexesEnsured) {
            return;
        }

        $col = $this->collection();
        $col->createIndex(
            ['dishId' => 1, 'status' => 1, 'createdAt' => -1],
            ['name' => 'idx_dish_status_created']
        );
        $col->createIndex(
            ['accountId' => 1, 'dishId' => 1],
            ['name' => 'uniq_account_dish', 'unique' => true]
        );
        $col->createIndex(
            ['createdAt' => -1],
            ['name' => 'idx_created_desc']
        );
        $col->createIndex(
            ['moderation.isFlagged' => 1, 'moderation.severity' => 1, 'createdAt' => -1],
            ['name' => 'idx_moderation_flagged']
        );

        $this->indexesEnsured = true;
    }

    /**
     * Kiểm tra chuỗi có phải MongoDB ObjectId hợp lệ (24 ký tự hex) không.
     */
    public function isValidId(string $id): bool
    {
        return preg_match('/^[a-f\d]{24}$/i', trim($id)) === 1;
    }

    /**
     * Tìm 1 đánh giá theo reviewId.
     *
     * @return array<string, mixed>|null
     */
    public function findById(string $reviewId): ?array
    {
        if (!$this->isValidId($reviewId)) {
            return null;
        }

        $doc = $this->collection()->findOne(['_id' => new ObjectId($reviewId)]);

        return $doc ? $this->normalizeDocument($doc) : null;
    }

    /**
     * Tìm đánh giá hiện có theo cặp (accountId, dishId) để chống đánh giá trùng.
     *
     * @return array<string, mixed>|null
     */
    public function findByAccountAndDish(int $accountId, int $dishId): ?array
    {
        $doc = $this->collection()->findOne([
            'accountId' => $accountId,
            'dishId' => $dishId,
        ]);

        return $doc ? $this->normalizeDocument($doc) : null;
    }

    /**
     * Tạo mới document đánh giá trong MongoDB.
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function create(array $payload): array
    {
        $this->ensureIndexes();

        $result = $this->collection()->insertOne($payload);
        $payload['_id'] = $result->getInsertedId();

        return $this->normalizeDocument($payload);
    }

    /**
     * Cập nhật một số trường của document theo reviewId.
     *
     * @param array<string, mixed> $fields
     * @return array<string, mixed>|null
     */
    public function update(string $reviewId, array $fields): ?array
    {
        if (!$this->isValidId($reviewId)) {
            return null;
        }

        $this->collection()->updateOne(
            ['_id' => new ObjectId($reviewId)],
            ['$set' => $fields]
        );

        return $this->findById($reviewId);
    }

    /**
     * Xóa document đánh giá theo reviewId.
     */
    public function delete(string $reviewId): bool
    {
        if (!$this->isValidId($reviewId)) {
            return false;
        }

        $result = $this->collection()->deleteOne(['_id' => new ObjectId($reviewId)]);

        return $result->getDeletedCount() > 0;
    }

    /**
     * Lấy danh sách đánh giá có lọc, sắp xếp và phân trang.
     *
     * @param array<string, mixed> $filters
     * @param array<string, int> $sort
     * @return array{items: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    public function paginate(array $filters = [], array $sort = ['createdAt' => -1], int $page = 1, int $perPage = 10): array
    {
        $page = max(1, $page);
        $perPage = max(1, min(50, $perPage));
        $mongoFilter = $this->buildMongoFilter($filters);

        $col = $this->collection();
        $totalItems = (int) $col->countDocuments($mongoFilter);
        $lastPage = max(1, (int) ceil($totalItems / $perPage));

        $cursor = $col->find($mongoFilter, [
            'sort' => $sort,
            'skip' => ($page - 1) * $perPage,
            'limit' => $perPage,
        ]);

        $items = [];
        foreach ($cursor as $doc) {
            $items[] = $this->normalizeDocument($doc);
        }

        return [
            'items' => $items,
            'pagination' => [
                'currentPage' => $page,
                'perPage' => $perPage,
                'totalItems' => $totalItems,
                'lastPage' => $lastPage,
                'totalPages' => $lastPage,
            ],
        ];
    }

    /**
     * Tính thống kê điểm trung bình & phân bổ 1-5 sao cho 1 món bằng MongoDB Aggregation Pipeline.
     *
     * @return array{averageRating: float, totalReviews: int, ratingBreakdown: array<string, int>}
     */
    public function getDishSummary(int $dishId): array
    {
        $breakdown = ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0];
        $totalReviews = 0;
        $weightedSum = 0;

        $cursor = $this->collection()->aggregate([
            [
                '$match' => [
                    'dishId' => $dishId,
                    'status' => 'VISIBLE',
                ],
            ],
            [
                '$group' => [
                    '_id' => '$rating',
                    'count' => ['$sum' => 1],
                ],
            ],
        ]);

        foreach ($cursor as $row) {
            $star = (int) ($row['_id'] ?? 0);
            $count = (int) ($row['count'] ?? 0);
            if ($star >= 1 && $star <= 5) {
                $breakdown[(string) $star] = $count;
                $totalReviews += $count;
                $weightedSum += ($star * $count);
            }
        }

        $averageRating = $totalReviews > 0 ? round($weightedSum / $totalReviews, 1) : 0.0;

        return [
            'averageRating' => $averageRating,
            'totalReviews' => $totalReviews,
            'ratingBreakdown' => $breakdown,
        ];
    }

    /**
     * Thống kê tổng quan đánh giá toàn hệ thống cho Admin bằng MongoDB Aggregation Pipeline.
     *
     * @return array{totalReviews: int, visibleCount: int, hiddenCount: int, repliedCount: int, flaggedCount: int, averageRating: float}
     */
    public function getGlobalStats(): array
    {
        $cursor = $this->collection()->aggregate([
            [
                '$group' => [
                    '_id' => null,
                    'totalReviews' => ['$sum' => 1],
                    'visibleCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$status', 'VISIBLE']], 1, 0]],
                    ],
                    'hiddenCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$status', 'HIDDEN']], 1, 0]],
                    ],
                    'repliedCount' => [
                        '$sum' => ['$cond' => [['$ne' => ['$adminReply', null]], 1, 0]],
                    ],
                    'flaggedCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$moderation.isFlagged', true]], 1, 0]],
                    ],
                    'averageRating' => ['$avg' => '$rating'],
                ],
            ],
        ]);

        foreach ($cursor as $row) {
            return [
                'totalReviews' => (int) ($row['totalReviews'] ?? 0),
                'visibleCount' => (int) ($row['visibleCount'] ?? 0),
                'hiddenCount' => (int) ($row['hiddenCount'] ?? 0),
                'repliedCount' => (int) ($row['repliedCount'] ?? 0),
                'flaggedCount' => (int) ($row['flaggedCount'] ?? 0),
                'averageRating' => round((float) ($row['averageRating'] ?? 0), 1),
            ];
        }

        return [
            'totalReviews' => 0,
            'visibleCount' => 0,
            'hiddenCount' => 0,
            'repliedCount' => 0,
            'flaggedCount' => 0,
            'averageRating' => 0.0,
        ];
    }

    /**
     * Thống kê chi tiết các bình luận bị gắn cờ tục tĩu/không phù hợp bằng MongoDB Aggregation Pipeline.
     *
     * @return array{
     *   totalFlagged: int,
     *   highCount: int,
     *   mediumCount: int,
     *   lowCount: int,
     *   visibleFlaggedCount: int,
     *   hiddenFlaggedCount: int
     * }
     */
    public function getFlaggedSummary(): array
    {
        $cursor = $this->collection()->aggregate([
            [
                '$match' => [
                    'moderation.isFlagged' => true,
                ],
            ],
            [
                '$group' => [
                    '_id' => null,
                    'totalFlagged' => ['$sum' => 1],
                    'highCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$moderation.severity', 'HIGH']], 1, 0]],
                    ],
                    'mediumCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$moderation.severity', 'MEDIUM']], 1, 0]],
                    ],
                    'lowCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$moderation.severity', 'LOW']], 1, 0]],
                    ],
                    'visibleFlaggedCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$status', 'VISIBLE']], 1, 0]],
                    ],
                    'hiddenFlaggedCount' => [
                        '$sum' => ['$cond' => [['$eq' => ['$status', 'HIDDEN']], 1, 0]],
                    ],
                ],
            ],
        ]);

        foreach ($cursor as $row) {
            return [
                'totalFlagged' => (int) ($row['totalFlagged'] ?? 0),
                'highCount' => (int) ($row['highCount'] ?? 0),
                'mediumCount' => (int) ($row['mediumCount'] ?? 0),
                'lowCount' => (int) ($row['lowCount'] ?? 0),
                'visibleFlaggedCount' => (int) ($row['visibleFlaggedCount'] ?? 0),
                'hiddenFlaggedCount' => (int) ($row['hiddenFlaggedCount'] ?? 0),
            ];
        }

        return [
            'totalFlagged' => 0,
            'highCount' => 0,
            'mediumCount' => 0,
            'lowCount' => 0,
            'visibleFlaggedCount' => 0,
            'hiddenFlaggedCount' => 0,
        ];
    }

    /**
     * Tìm các bình luận cũ trong MongoDB chưa có trường moderation hoặc đã chấm bằng
     * phiên bản từ điển cũ (dictHash khác hiện tại) để tự động quét lại.
     *
     * @return array<int, array<string, mixed>>
     */
    public function findUnmoderated(?string $currentDictHash = null, int $limit = 200): array
    {
        $filter = ['moderation' => ['$exists' => false]];
        if (!empty($currentDictHash)) {
            $filter = [
                '$or' => [
                    ['moderation' => ['$exists' => false]],
                    ['moderation.dictHash' => ['$ne' => $currentDictHash]],
                ],
            ];
        }

        $cursor = $this->collection()->find(
            $filter,
            ['limit' => max(1, $limit)]
        );

        $items = [];
        foreach ($cursor as $doc) {
            $items[] = $this->normalizeDocument($doc);
        }

        return $items;
    }

    /**
     * Ẩn hàng loạt (VISIBLE -> HIDDEN) các bình luận bị gắn cờ vi phạm.
     *
     * @param array<int, string>|null $severities
     */
    public function bulkHideFlagged(?array $severities = null): int
    {
        $filter = [
            'moderation.isFlagged' => true,
            'status' => 'VISIBLE',
        ];

        if (!empty($severities)) {
            $filter['moderation.severity'] = [
                '$in' => array_values(array_unique(array_map('strtoupper', $severities))),
            ];
        }

        $result = $this->collection()->updateMany(
            $filter,
            [
                '$set' => [
                    'status' => 'HIDDEN',
                    'updatedAt' => now()->toIso8601String(),
                ],
            ]
        );

        return (int) $result->getModifiedCount();
    }

    /**
     * Chuyển bộ lọc ứng dụng sang bộ lọc MongoDB query chuẩn.
     *
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    protected function buildMongoFilter(array $filters): array
    {
        $query = [];

        if (isset($filters['dishId']) && $filters['dishId'] !== null) {
            $query['dishId'] = (int) $filters['dishId'];
        }

        if (isset($filters['accountId']) && $filters['accountId'] !== null) {
            $query['accountId'] = (int) $filters['accountId'];
        }

        if (!empty($filters['status'])) {
            $query['status'] = strtoupper(trim((string) $filters['status']));
        }

        if (isset($filters['rating']) && is_numeric($filters['rating'])) {
            $rating = (int) $filters['rating'];
            if ($rating >= 1 && $rating <= 5) {
                $query['rating'] = $rating;
            }
        }

        if (array_key_exists('hasImages', $filters) && $filters['hasImages'] !== null) {
            if ((bool) $filters['hasImages']) {
                $query['images.0'] = ['$exists' => true];
            } else {
                $query['images.0'] = ['$exists' => false];
            }
        }

        if (array_key_exists('hasReply', $filters) && $filters['hasReply'] !== null) {
            if ((bool) $filters['hasReply']) {
                $query['adminReply'] = ['$ne' => null];
            } else {
                $query['adminReply'] = null;
            }
        }

        if (array_key_exists('isFlagged', $filters) && $filters['isFlagged'] !== null) {
            if ((bool) $filters['isFlagged']) {
                $query['moderation.isFlagged'] = true;
            } else {
                $query['moderation.isFlagged'] = ['$ne' => true];
            }
        }

        if (!empty($filters['severity'])) {
            if (is_array($filters['severity'])) {
                $query['moderation.severity'] = [
                    '$in' => array_values(array_unique(array_map('strtoupper', $filters['severity']))),
                ];
            } else {
                $query['moderation.severity'] = strtoupper(trim((string) $filters['severity']));
            }
        }

        if (!empty($filters['category'])) {
            $query['moderation.categories'] = strtoupper(trim((string) $filters['category']));
        }

        if (!empty($filters['search'])) {
            $escaped = preg_quote(trim((string) $filters['search']), '/');
            $regex = new Regex($escaped, 'i');
            $query['$or'] = [
                ['comment' => $regex],
                ['dishName' => $regex],
                ['customerName' => $regex],
            ];
        }

        return $query;
    }

    /**
     * Chuẩn hóa BSON document sang mảng JSON camelCase thống nhất cho API.
     *
     * @param array<string, mixed>|object $doc
     * @return array<string, mixed>
     */
    public function normalizeDocument(array|object $doc): array
    {
        $raw = (array) $doc;
        $rawId = $raw['_id'] ?? $raw['reviewId'] ?? '';

        $tagsRaw = $raw['tags'] ?? [];
        $imagesRaw = $raw['images'] ?? [];

        $adminReply = null;
        if (!empty($raw['adminReply'])) {
            $replyArr = (array) $raw['adminReply'];
            $adminReply = [
                'staffId' => isset($replyArr['staffId']) ? (int) $replyArr['staffId'] : null,
                'staffName' => (string) ($replyArr['staffName'] ?? 'Quản trị viên'),
                'content' => (string) ($replyArr['content'] ?? ''),
                'repliedAt' => (string) ($replyArr['repliedAt'] ?? ''),
            ];
        }

        $modArr = !empty($raw['moderation']) ? (array) $raw['moderation'] : [];
        $moderation = [
            'isFlagged' => (bool) ($modArr['isFlagged'] ?? false),
            'severity' => (string) ($modArr['severity'] ?? ReviewModerationService::SEVERITY_NONE),
            'categories' => array_values(array_map('strval', (array) ($modArr['categories'] ?? []))),
            'matchedTerms' => array_values(array_map('strval', (array) ($modArr['matchedTerms'] ?? []))),
            'reason' => isset($modArr['reason']) && $modArr['reason'] !== null ? (string) $modArr['reason'] : null,
            'checkedBy' => (string) ($modArr['checkedBy'] ?? 'RULE_ENGINE'),
            'dictHash' => (string) ($modArr['dictHash'] ?? ''),
            'checkedAt' => (string) ($modArr['checkedAt'] ?? ''),
        ];

        return [
            'reviewId' => (string) $rawId,
            'dishId' => (int) ($raw['dishId'] ?? 0),
            'dishName' => (string) ($raw['dishName'] ?? ''),
            'accountId' => (int) ($raw['accountId'] ?? 0),
            'customerName' => (string) ($raw['customerName'] ?? 'Khách hàng'),
            'orderId' => isset($raw['orderId']) && $raw['orderId'] !== null ? (int) $raw['orderId'] : null,
            'isVerifiedPurchase' => (bool) ($raw['isVerifiedPurchase'] ?? false),
            'rating' => (int) ($raw['rating'] ?? 5),
            'comment' => (string) ($raw['comment'] ?? ''),
            'tags' => array_values(array_map('strval', (array) $tagsRaw)),
            'images' => array_values(array_map('strval', (array) $imagesRaw)),
            'status' => (string) ($raw['status'] ?? 'VISIBLE'),
            'moderation' => $moderation,
            'adminReply' => $adminReply,
            'createdAt' => (string) ($raw['createdAt'] ?? ''),
            'updatedAt' => (string) ($raw['updatedAt'] ?? ''),
        ];
    }
}
