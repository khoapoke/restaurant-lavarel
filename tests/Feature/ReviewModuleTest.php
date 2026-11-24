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
            $sum += (int) $doc['rating'];
        }

        return [
            'totalReviews' => $total,
            'visibleCount' => $visible,
            'hiddenCount' => $hidden,
            'repliedCount' => $replied,
            'averageRating' => $total > 0 ? round($sum / $total, 1) : 0.0,
        ];
    }
}
