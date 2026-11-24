<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\Account;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\UserProfile;
use App\Modules\Core\Enums\AccountStatus;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Core\Enums\RoleType;
use App\Modules\Core\Services\MongoClientService;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Dish;
use App\Modules\Order\Models\Order;
use App\Modules\Review\Services\ReviewRepository;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ReviewModuleTest extends TestCase
{
    use RefreshDatabase;

    protected InMemoryReviewRepository $fakeRepo;

    protected function setUp(): void
    {
        parent::setUp();

        // Đảm bảo thứ tự ID vai trò chuẩn (1: ADMIN, 2: STAFF, 3: CUSTOMER) khớp RoleSeeder
        Role::firstOrCreate(['ten_vai_tro' => RoleType::ADMIN->value]);
        Role::firstOrCreate(['ten_vai_tro' => RoleType::STAFF->value]);
        Role::firstOrCreate(['ten_vai_tro' => RoleType::CUSTOMER->value]);

        $this->fakeRepo = new InMemoryReviewRepository(new MongoClientService());
        $this->app->instance(ReviewRepository::class, $this->fakeRepo);
    }

    protected function withBearer(string $token): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withHeader('Authorization', "Bearer {$token}");
    }

    protected function createUser(RoleType $roleType, string $fullName): array
    {
        $role = Role::firstOrCreate(['ten_vai_tro' => $roleType->value]);
        $profile = UserProfile::create([
            'ho_ten' => $fullName,
            'so_dien_thoai' => '09' . random_int(10000000, 99999999),
        ]);

        $account = Account::create([
            'ten_dang_nhap' => strtolower($roleType->name) . '_' . uniqid(),
            'mat_khau' => Hash::make('password123'),
            'email' => strtolower($roleType->name) . '_' . uniqid() . '@example.com',
            'trang_thai' => AccountStatus::ACTIVE,
            'ma_nguoi_dung' => $profile->ma_nguoi_dung,
            'ma_vai_tro' => $role->ma_vai_tro,
        ]);

        $token = $account->createToken('test_token')->plainTextToken;

        return [$account, $token];
    }

    protected function createSampleDish(string $name = 'Phở bò đặc biệt'): Dish
    {
        $category = Category::firstOrCreate(['ten_danh_muc' => 'Món chính']);

        return Dish::create([
            'ten_mon_an' => $name,
            'gia_tien' => 79000,
            'mo_ta' => 'Nước dùng xương ống đậm đà',
            'ma_danh_muc' => $category->ma_danh_muc,
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);
    }

    public function test_customer_can_create_review_and_auto_detect_verified_purchase(): void
    {
        [$custWithOrder, $token1] = $this->createUser(RoleType::CUSTOMER, 'Nguyễn Văn Mua');
        [$custNoOrder, $token2] = $this->createUser(RoleType::CUSTOMER, 'Trần Văn Xem');
        $dish = $this->createSampleDish();

        // Khách 1 có đơn COMPLETED chứa món ăn này
        $order = Order::create([
            'ngay_dat_hang' => now()->subDay(),
            'tong_tien' => 79000,
            'trang_thai' => OrderStatus::COMPLETED,
            'dia_chi_giao_hang' => '[DELIVERY] Quận 1',
            'ma_tai_khoan' => $custWithOrder->ma_tai_khoan,
        ]);
        $order->dishes()->attach($dish->ma_mon_an, ['so_luong' => 1, 'don_gia' => 79000]);

        // 1. Khách 1 gửi đánh giá -> isVerifiedPurchase = true
        $res1 = $this->withBearer($token1)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 5,
                'comment' => 'Phở rất ngon, nước trong đậm vị!',
                'tags' => ['Ngon miệng', 'Nóng hổi'],
            ]);

        $res1->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.isVerifiedPurchase', true)
            ->assertJsonPath('data.orderId', $order->ma_don_hang)
            ->assertJsonPath('data.rating', 5)
            ->assertJsonPath('data.status', 'VISIBLE');

        // 2. Khách 1 gửi trùng lần 2 cho cùng món -> 409 Conflict
        $dupRes = $this->withBearer($token1)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 4,
                'comment' => 'Gửi lại lần nữa',
            ]);
        $dupRes->assertStatus(409);

        // 3. Khách 2 chưa mua hàng vẫn được đánh giá (Phương án 1A) -> isVerifiedPurchase = false
        $res2 = $this->withBearer($token2)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 3,
                'comment' => 'Hơi nhạt với khẩu vị của mình.',
            ]);

        $res2->assertStatus(201)
            ->assertJsonPath('data.isVerifiedPurchase', false)
            ->assertJsonPath('data.orderId', null);

        // 4. Public endpoint REV-01 trả về summary trung bình (5+3)/2 = 4.0 và đủ 2 items
        $listRes = $this->getJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews");
        $listRes->assertStatus(200)
            ->assertJsonPath('data.summary.averageRating', 4)
            ->assertJsonPath('data.summary.totalReviews', 2)
            ->assertJsonPath('data.summary.ratingBreakdown.5', 1)
            ->assertJsonPath('data.summary.ratingBreakdown.3', 1)
            ->assertJsonCount(2, 'data.items');
    }

    public function test_customer_can_view_update_delete_own_review_and_idor_is_blocked(): void
    {
        [$cust1, $token1] = $this->createUser(RoleType::CUSTOMER, 'Chủ Đánh Giá');
        [$cust2, $token2] = $this->createUser(RoleType::CUSTOMER, 'Người Lạ');
        $dish = $this->createSampleDish('Cơm tấm sườn bì chả');

        $created = $this->withBearer($token1)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 4,
                'comment' => 'Sườn nướng thơm, cơm dẻo.',
            ]);
        $reviewId = $created->json('data.reviewId');

        // REV-03: Lấy danh sách đánh giá của tôi
        $myRes = $this->withBearer($token1)
            ->getJson('/api/v1/customer/reviews/my');
        $myRes->assertStatus(200)
            ->assertJsonCount(1, 'data.items');

        // IDOR: Khách 2 không được sửa hay xóa đánh giá của Khách 1 -> 403
        $this->withBearer($token2)
            ->putJson("/api/v1/customer/reviews/{$reviewId}", ['rating' => 1, 'comment' => 'Hack'])
            ->assertStatus(403);

        $this->withBearer($token2)
            ->deleteJson("/api/v1/customer/reviews/{$reviewId}")
            ->assertStatus(403);

        // REV-04: Khách 1 sửa đánh giá của chính mình
        $updateRes = $this->withBearer($token1)
            ->putJson("/api/v1/customer/reviews/{$reviewId}", [
                'rating' => 5,
                'comment' => 'Ăn thêm lần nữa thấy cực kỳ xuất sắc!',
                'tags' => ['Xuất sắc'],
            ]);
        $updateRes->assertStatus(200)
            ->assertJsonPath('data.rating', 5)
            ->assertJsonPath('data.tags.0', 'Xuất sắc');

        // REV-05: Khách 1 xóa đánh giá của chính mình
        $delRes = $this->withBearer($token1)
            ->deleteJson("/api/v1/customer/reviews/{$reviewId}");
        $delRes->assertStatus(200)
            ->assertJsonPath('data.deleted', true);

        $this->getJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews")
            ->assertStatus(200)
            ->assertJsonPath('data.summary.totalReviews', 0);
    }

    public function test_admin_and_staff_can_moderate_reply_hide_and_delete_reviews(): void
    {
        [$customer, $custToken] = $this->createUser(RoleType::CUSTOMER, 'Khách Review');
        [$staff, $staffToken] = $this->createUser(RoleType::STAFF, 'Nhân Viên CSKH');
        $dish = $this->createSampleDish('Bún chả Hà Nội');

        $created = $this->withBearer($custToken)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 2,
                'comment' => 'Giao hơi nguội một chút.',
            ]);
        $reviewId = $created->json('data.reviewId');

        // Khách không được gọi endpoint admin -> 403
        $this->withBearer($custToken)
            ->getJson('/api/v1/admin/reviews')
            ->assertStatus(403);

        // REV-06: Staff xem danh sách & stats
        $adminList = $this->withBearer($staffToken)
            ->getJson('/api/v1/admin/reviews');
        $adminList->assertStatus(200)
            ->assertJsonPath('data.stats.totalReviews', 1)
            ->assertJsonPath('data.stats.repliedCount', 0);

        // REV-07: Staff phản hồi đánh giá
        $replyRes = $this->withBearer($staffToken)
            ->postJson("/api/v1/admin/reviews/{$reviewId}/reply", [
                'content' => 'Nhà hàng rất xin lỗi về trải nghiệm này và sẽ cải thiện khâu giữ nhiệt!',
            ]);
        $replyRes->assertStatus(200)
            ->assertJsonPath('data.adminReply.staffName', 'Nhân Viên CSKH');

        // REV-08: Staff ẩn đánh giá -> không còn hiển thị ở public REV-01
        $hideRes = $this->withBearer($staffToken)
            ->patchJson("/api/v1/admin/reviews/{$reviewId}/visibility", [
                'status' => 'HIDDEN',
            ]);
        $hideRes->assertStatus(200)
            ->assertJsonPath('data.status', 'HIDDEN');

        $this->getJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews")
            ->assertStatus(200)
            ->assertJsonPath('data.summary.totalReviews', 0)
            ->assertJsonCount(0, 'data.items');

        // REV-09: Staff xóa đánh giá
        $this->withBearer($staffToken)
            ->deleteJson("/api/v1/admin/reviews/{$reviewId}")
            ->assertStatus(200)
            ->assertJsonPath('data.deleted', true);
    }

    public function test_invalid_review_id_returns_404_and_validation_errors_return_422(): void
    {
        [, $custToken] = $this->createUser(RoleType::CUSTOMER, 'Khách Kiểm Thử');
        $dish = $this->createSampleDish();

        // Validation lỗi rating > 5 và comment quá ngắn -> 422
        $this->withBearer($custToken)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 6,
                'comment' => 'Hi',
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        // Invalid ObjectId -> 404 (không crash 500)
        $this->withBearer($custToken)
            ->putJson('/api/v1/customer/reviews/not-a-valid-object-id', [
                'rating' => 5,
                'comment' => 'Test invalid id',
            ])
            ->assertStatus(404);
    }

    public function test_profanity_moderation_auto_hides_high_severity_and_avoids_false_positives(): void
    {
        $dish = $this->createSampleDish('Bún chả Hà Nội');
        [, $cleanToken] = $this->createUser(RoleType::CUSTOMER, 'Khách Lịch Sự');
        [, $highToken] = $this->createUser(RoleType::CUSTOMER, 'Khách Chửi Thề');
        [, $medToken] = $this->createUser(RoleType::CUSTOMER, 'Khách Xúc Phạm');

        // 1. Câu khen ẩm thực chứa các từ dễ bị bắt nhầm (bún, đủ, lớn, cắt, đặt, 500cc) -> KHÔNG bị gắn cờ
        $cleanResp = $this->withBearer($cleanToken)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 5,
                'comment' => 'Bún chả ngon, phần thịt lớn đủ no, cắt nhỏ dễ ăn, đặt kèm 500cc trà đào buổi trưa rất tuyệt!',
                'tags' => ['Ngon miệng', 'Đầy đặn'],
            ]);

        $cleanResp->assertStatus(201)
            ->assertJsonPath('data.status', 'VISIBLE')
            ->assertJsonPath('data.moderation.isFlagged', false)
            ->assertJsonPath('data.moderation.severity', 'NONE');
        $cleanReviewId = $cleanResp->json('data.reviewId');

        // 2. Bình luận tục tĩu nặng + lách luật dấu chấm ("đ.m", "như cứt") -> tự động ẩn HIDDEN (1A)
        $highResp = $this->withBearer($highToken)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 1,
                'comment' => 'Đồ ăn đ.m quá dở, nấu như cứt vậy!',
                'tags' => ['Tệ'],
            ]);

        $highResp->assertStatus(201)
            ->assertJsonPath('data.status', 'HIDDEN')
            ->assertJsonPath('data.moderation.isFlagged', true)
            ->assertJsonPath('data.moderation.severity', 'HIGH');

        // 3. Bình luận xúc phạm mức MEDIUM -> giữ VISIBLE nhưng gắn cờ isFlagged = true cho Admin lọc
        $medResp = $this->withBearer($medToken)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 1,
                'comment' => 'Quán lừa đảo khách hàng, đồ ăn như rác rưởi.',
            ]);

        $medResp->assertStatus(201)
            ->assertJsonPath('data.status', 'VISIBLE')
            ->assertJsonPath('data.moderation.isFlagged', true)
            ->assertJsonPath('data.moderation.severity', 'MEDIUM');

        // 4. Public GET /dishes/{id}/reviews chỉ thấy 2 bài VISIBLE (clean + medium), KHÔNG hiện bài HIGH bị tự ẩn
        $this->getJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews")
            ->assertStatus(200)
            ->assertJsonPath('data.summary.totalReviews', 2);

        // 5. Nếu khách sửa bài sạch thành chửi thề mức HIGH (f*ck) -> tự động ẩn ngay lập tức
        $this->withBearer($cleanToken)
            ->putJson("/api/v1/customer/reviews/{$cleanReviewId}", [
                'comment' => 'Ăn lại thấy dở f*ck quá luôn',
            ])
            ->assertStatus(200)
            ->assertJsonPath('data.status', 'HIDDEN')
            ->assertJsonPath('data.moderation.isFlagged', true)
            ->assertJsonPath('data.moderation.severity', 'HIGH');
    }

    public function test_admin_can_filter_flagged_reviews_and_bulk_auto_hide(): void
    {
        $dish = $this->createSampleDish('Cơm tấm sườn nướng');
        [, $c1] = $this->createUser(RoleType::CUSTOMER, 'Khách 1');
        [, $c2] = $this->createUser(RoleType::CUSTOMER, 'Khách 2');
        [, $c3] = $this->createUser(RoleType::CUSTOMER, 'Khách 3');
        [, $c4] = $this->createUser(RoleType::CUSTOMER, 'Khách 4');
        [, $adminToken] = $this->createUser(RoleType::ADMIN, 'Admin Kiểm Duyệt');

        // 1 clean + 1 HIGH (auto-hidden) + 1 MEDIUM (visible) + 1 LOW spam (visible)
        $this->withBearer($c1)->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
            'rating' => 5,
            'comment' => 'Cơm dẻo sườn thơm ngon tuyệt vời.',
        ])->assertStatus(201);

        $this->withBearer($c2)->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
            'rating' => 1,
            'comment' => 'Món này dở vcl, phục vụ vô học.',
        ])->assertStatus(201);

        $this->withBearer($c3)->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
            'rating' => 1,
            'comment' => 'Đồ ngu nấu ăn như rác rưởi.',
        ])->assertStatus(201);

        $this->withBearer($c4)->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
            'rating' => 2,
            'comment' => 'Đồ ăn hơi nhạt, inbox zalo nhận ưu đãi tại https://spam.example.com',
        ])->assertStatus(201);

        // Customer không có quyền gọi API lọc bình luận tục tĩu -> 403
        $this->withBearer($c1)
            ->getJson('/api/v1/admin/reviews/flagged')
            ->assertStatus(403);

        // Admin gọi REV-10: lọc toàn bộ bình luận bị gắn cờ (3/4 bài)
        $this->withBearer($adminToken)
            ->getJson('/api/v1/admin/reviews/flagged')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.totalFlagged', 3)
            ->assertJsonPath('data.summary.highCount', 1)
            ->assertJsonPath('data.summary.mediumCount', 2)
            ->assertJsonPath('data.summary.visibleFlaggedCount', 2)
            ->assertJsonPath('data.summary.hiddenFlaggedCount', 1)
            ->assertJsonPath('data.pagination.totalItems', 3);

        // Lọc chỉ mức HIGH
        $this->withBearer($adminToken)
            ->getJson('/api/v1/admin/reviews/flagged?severity=HIGH')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.totalItems', 1);

        // Lọc chỉ vi phạm đang VISIBLE
        $this->withBearer($adminToken)
            ->getJson('/api/v1/admin/reviews/flagged?onlyVisible=true')
            ->assertStatus(200)
            ->assertJsonPath('data.pagination.totalItems', 2);

        // REV-06 mở rộng: hỗ trợ ?isFlagged=true và thống kê flaggedCount
        $this->withBearer($adminToken)
            ->getJson('/api/v1/admin/reviews?isFlagged=true')
            ->assertStatus(200)
            ->assertJsonPath('data.stats.totalReviews', 4)
            ->assertJsonPath('data.stats.flaggedCount', 3)
            ->assertJsonPath('data.pagination.totalItems', 3);

        // REV-11: Admin ẩn hàng loạt toàn bộ bình luận vi phạm đang VISIBLE
        $this->withBearer($adminToken)
            ->postJson('/api/v1/admin/reviews/flagged/auto-hide')
            ->assertStatus(200)
            ->assertJsonPath('data.hiddenCount', 2)
            ->assertJsonPath('data.summary.visibleFlaggedCount', 0)
            ->assertJsonPath('data.summary.hiddenFlaggedCount', 3);

        // Kiểm tra lại chỉ còn 1 bài sạch hiển thị công khai cho khách hàng
        $this->getJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews")
            ->assertStatus(200)
            ->assertJsonPath('data.summary.totalReviews', 1);
    }

    public function test_updating_moderation_dictionary_auto_rescans_existing_reviews(): void
    {
        $dish = $this->createSampleDish('Bún bò Huế');
        [, $custToken] = $this->createUser(RoleType::CUSTOMER, 'Khách Phản Hồi');
        [, $adminToken] = $this->createUser(RoleType::ADMIN, 'Admin Quản Trị');

        // 1. Khách gửi bình luận có từ chưa nằm trong từ điển hiện tại -> ban đầu sạch
        $this->withBearer($custToken)
            ->postJson("/api/v1/customer/dishes/{$dish->ma_mon_an}/reviews", [
                'rating' => 2,
                'comment' => 'Nước dùng hôm nay hơi nhạt nhẽo thất vọng.',
            ])
            ->assertStatus(201)
            ->assertJsonPath('data.moderation.isFlagged', false);

        // 2. Chủ quán bổ sung từ mới vào config/review_moderation.php (runtime config update)
        $lowTerms = (array) config('review_moderation.vietnamese_accented.LOW.PROFANITY', []);
        $lowTerms[] = 'nhạt nhẽo';
        config()->set('review_moderation.vietnamese_accented.LOW.PROFANITY', $lowTerms);

        // 3. Admin gọi API lọc -> hệ thống phát hiện dictHash thay đổi, tự động re-scan & lọc ra ngay lập tức
        $this->withBearer($adminToken)
            ->getJson('/api/v1/admin/reviews/flagged')
            ->assertStatus(200)
            ->assertJsonPath('data.summary.totalFlagged', 1)
            ->assertJsonPath('data.summary.lowCount', 1)
            ->assertJsonPath('data.items.0.moderation.isFlagged', true)
            ->assertJsonPath('data.items.0.moderation.severity', 'LOW')
            ->assertJsonPath('data.items.0.moderation.matchedTerms.0', 'nhạt nhẽo');
    }
}

/**
 * In-memory fake repository để Feature Tests chạy nhanh, độc lập và không làm bẩn MongoDB thật.
 */
class InMemoryReviewRepository extends ReviewRepository
{
    /** @var array<string, array<string, mixed>> */
    protected array $store = [];

    public function ensureIndexes(): void
    {
        // No-op in memory
    }

    public function findById(string $reviewId): ?array
    {
        if (!$this->isValidId($reviewId)) {
            return null;
        }

        return $this->store[$reviewId] ?? null;
    }

    public function findByAccountAndDish(int $accountId, int $dishId): ?array
    {
        foreach ($this->store as $doc) {
            if ((int) $doc['accountId'] === $accountId && (int) $doc['dishId'] === $dishId) {
                return $doc;
            }
        }

        return null;
    }

    public function create(array $payload): array
    {
        $id = bin2hex(random_bytes(12));
        $payload['_id'] = $id;
        $normalized = $this->normalizeDocument($payload);
        $this->store[$id] = $normalized;

        return $normalized;
    }

    public function update(string $reviewId, array $fields): ?array
    {
        if (!isset($this->store[$reviewId])) {
            return null;
        }

        $merged = array_merge($this->store[$reviewId], $fields);
        $merged['_id'] = $reviewId;
        $this->store[$reviewId] = $this->normalizeDocument($merged);

        return $this->store[$reviewId];
    }

    public function delete(string $reviewId): bool
    {
        if (!isset($this->store[$reviewId])) {
            return false;
        }
        unset($this->store[$reviewId]);

        return true;
    }

    public function paginate(array $filters = [], array $sort = ['createdAt' => -1], int $page = 1, int $perPage = 10): array
    {
        $filtered = array_values(array_filter($this->store, function (array $doc) use ($filters) {
            if (isset($filters['dishId']) && (int) $doc['dishId'] !== (int) $filters['dishId']) {
                return false;
            }
            if (isset($filters['accountId']) && (int) $doc['accountId'] !== (int) $filters['accountId']) {
                return false;
            }
            if (!empty($filters['status']) && $doc['status'] !== strtoupper((string) $filters['status'])) {
                return false;
            }
            if (isset($filters['rating']) && (int) $doc['rating'] !== (int) $filters['rating']) {
                return false;
            }
            if (array_key_exists('hasImages', $filters) && $filters['hasImages'] !== null) {
                $has = !empty($doc['images']);
                if ($has !== (bool) $filters['hasImages']) {
                    return false;
                }
            }
            if (array_key_exists('hasReply', $filters) && $filters['hasReply'] !== null) {
                $has = $doc['adminReply'] !== null;
                if ($has !== (bool) $filters['hasReply']) {
                    return false;
                }
            }
            if (array_key_exists('isFlagged', $filters) && $filters['isFlagged'] !== null) {
                $flagged = !empty($doc['moderation']['isFlagged']);
                if ($flagged !== (bool) $filters['isFlagged']) {
                    return false;
                }
            }
            if (!empty($filters['severity'])) {
                $docSeverity = strtoupper((string) ($doc['moderation']['severity'] ?? 'NONE'));
                $allowed = is_array($filters['severity'])
                    ? array_map('strtoupper', $filters['severity'])
                    : [strtoupper((string) $filters['severity'])];
                if (!in_array($docSeverity, $allowed, true)) {
                    return false;
                }
            }
            if (!empty($filters['category'])) {
                $cats = (array) ($doc['moderation']['categories'] ?? []);
                if (!in_array(strtoupper((string) $filters['category']), $cats, true)) {
                    return false;
                }
            }
            if (!empty($filters['search'])) {
                $needle = mb_strtolower((string) $filters['search'], 'UTF-8');
                $haystack = mb_strtolower($doc['comment'] . ' ' . $doc['dishName'] . ' ' . $doc['customerName'], 'UTF-8');
                if (!str_contains($haystack, $needle)) {
                    return false;
                }
            }

            return true;
        }));

        usort($filtered, function (array $a, array $b) use ($sort) {
            foreach ($sort as $field => $dir) {
                $cmp = ($a[$field] ?? '') <=> ($b[$field] ?? '');
                if ($cmp !== 0) {
                    return $dir < 0 ? -$cmp : $cmp;
                }
            }
            return 0;
        });

        $total = count($filtered);
        $lastPage = max(1, (int) ceil($total / $perPage));
        $slice = array_slice($filtered, ($page - 1) * $perPage, $perPage);

        return [
            'items' => array_values($slice),
            'pagination' => [
                'currentPage' => $page,
                'perPage' => $perPage,
                'totalItems' => $total,
                'lastPage' => $lastPage,
                'totalPages' => $lastPage,
            ],
        ];
    }

    public function getDishSummary(int $dishId): array
    {
        $breakdown = ['5' => 0, '4' => 0, '3' => 0, '2' => 0, '1' => 0];
        $total = 0;
        $sum = 0;

        foreach ($this->store as $doc) {
            if ((int) $doc['dishId'] === $dishId && $doc['status'] === 'VISIBLE') {
                $star = (int) $doc['rating'];
                $breakdown[(string) $star]++;
                $total++;
                $sum += $star;
            }
        }

        return [
            'averageRating' => $total > 0 ? round($sum / $total, 1) : 0.0,
            'totalReviews' => $total,
            'ratingBreakdown' => $breakdown,
        ];
    }

    public function getGlobalStats(): array
    {
        $total = count($this->store);
        $visible = 0;
        $hidden = 0;
        $replied = 0;
        $flagged = 0;
        $sum = 0;

        foreach ($this->store as $doc) {
            if ($doc['status'] === 'VISIBLE') {
                $visible++;
            } else {
                $hidden++;
            }
            if ($doc['adminReply'] !== null) {
                $replied++;
            }
            if (!empty($doc['moderation']['isFlagged'])) {
                $flagged++;
            }
            $sum += (int) $doc['rating'];
        }

        return [
            'totalReviews' => $total,
            'visibleCount' => $visible,
            'hiddenCount' => $hidden,
            'repliedCount' => $replied,
            'flaggedCount' => $flagged,
            'averageRating' => $total > 0 ? round($sum / $total, 1) : 0.0,
        ];
    }

    public function getFlaggedSummary(): array
    {
        $total = 0;
        $high = 0;
        $medium = 0;
        $low = 0;
        $visible = 0;
        $hidden = 0;

        foreach ($this->store as $doc) {
            if (empty($doc['moderation']['isFlagged'])) {
                continue;
            }
            $total++;
            match ($doc['moderation']['severity'] ?? 'NONE') {
                'HIGH' => $high++,
                'MEDIUM' => $medium++,
                'LOW' => $low++,
                default => null,
            };
            if ($doc['status'] === 'VISIBLE') {
                $visible++;
            } else {
                $hidden++;
            }
        }

        return [
            'totalFlagged' => $total,
            'highCount' => $high,
            'mediumCount' => $medium,
            'lowCount' => $low,
            'visibleFlaggedCount' => $visible,
            'hiddenFlaggedCount' => $hidden,
        ];
    }

    public function findUnmoderated(?string $currentDictHash = null, int $limit = 200): array
    {
        $items = [];
        foreach ($this->store as $doc) {
            $docHash = (string) ($doc['moderation']['dictHash'] ?? '');
            if ($currentDictHash === null) {
                if (empty($doc['moderation'])) {
                    $items[] = $doc;
                }
            } elseif ($docHash !== $currentDictHash) {
                $items[] = $doc;
            }

            if (count($items) >= $limit) {
                break;
            }
        }

        return $items;
    }

    public function bulkHideFlagged(?array $severities = null): int
    {
        $allowed = !empty($severities) ? array_map('strtoupper', $severities) : null;
        $modified = 0;

        foreach ($this->store as $id => $doc) {
            if (empty($doc['moderation']['isFlagged']) || $doc['status'] !== 'VISIBLE') {
                continue;
            }
            if ($allowed !== null && !in_array(strtoupper((string) ($doc['moderation']['severity'] ?? '')), $allowed, true)) {
                continue;
            }
            $this->store[$id]['status'] = 'HIDDEN';
            $this->store[$id]['updatedAt'] = now()->toIso8601String();
            $modified++;
        }

        return $modified;
    }
}
