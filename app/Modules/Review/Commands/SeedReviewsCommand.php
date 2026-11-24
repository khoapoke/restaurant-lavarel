<?php

namespace App\Modules\Review\Commands;

use App\Modules\Auth\Models\Account;
use App\Modules\Core\Services\MongoClientService;
use App\Modules\Menu\Models\Dish;
use App\Modules\Review\Services\ReviewModerationService;
use App\Modules\Review\Services\ReviewRepository;
use Illuminate\Console\Command;

class SeedReviewsCommand extends Command
{
    protected $signature = 'mongodb:seed-reviews
        {--fresh : Xóa toàn bộ đánh giá cũ trên MongoDB trước khi tạo dữ liệu mẫu}
        {--with-flagged : Tạo thêm 2 bình luận mẫu chứa ngôn từ không phù hợp để demo API lọc kiểm duyệt}';

    protected $description = 'Tạo dữ liệu mẫu đánh giá món ăn trên MongoDB khớp với các món và tài khoản trong MySQL';

    public function handle(
        MongoClientService $mongoClient,
        ReviewRepository $repository,
        ReviewModerationService $moderationService
    ): int {
        $ping = $mongoClient->ping();
        if (!$ping['connected']) {
            $this->error('Không thể kết nối MongoDB: ' . ($ping['error'] ?? 'Unknown error'));
            return Command::FAILURE;
        }

        if ($this->option('fresh')) {
            $mongoClient->collection(ReviewRepository::COLLECTION_NAME)->deleteMany([]);
            $this->warn('Đã xóa toàn bộ đánh giá cũ trong collection dish_reviews.');
        }

        $repository->ensureIndexes();

        $dishes = Dish::where('da_xoa', false)->where('hien_thi', true)->orderBy('ma_mon_an')->get();
        if ($dishes->isEmpty()) {
            $this->error('Chưa có món ăn trong MySQL. Hãy chạy php artisan db:seed trước.');
            return Command::FAILURE;
        }

        $kh1 = Account::with('userProfile')->where('ten_dang_nhap', 'kh1')->first();
        $kh2 = Account::with('userProfile')->where('ten_dang_nhap', 'kh2')->first();
        $bian = Account::with('userProfile')->where('ten_dang_nhap', 'bian')->first();
        $admin = Account::with('userProfile')->whereIn('ten_dang_nhap', ['admin1', 'admin'])->first();

        $customers = collect([$kh1, $kh2, $bian])->filter()->values();
        if ($customers->isEmpty()) {
            $this->error('Chưa có tài khoản khách hàng mẫu trong MySQL.');
            return Command::FAILURE;
        }

        $findDish = function (string $keyword, int $fallbackIndex) use ($dishes): Dish {
            $matched = $dishes->first(fn (Dish $d) => str_contains(mb_strtolower($d->ten_mon_an, 'UTF-8'), mb_strtolower($keyword, 'UTF-8')));
            return $matched ?? $dishes[$fallbackIndex % $dishes->count()];
        };

        $pho = $findDish('phở bò', 0);
        $comTam = $findDish('cơm tấm', 1);
        $bunCha = $findDish('bún chả', 2);
        $salad = $findDish('salad', 3);
        $traDao = $findDish('trà đào', 4);

        $c1 = $customers[0];
        $c2 = $customers[1 % $customers->count()];
        $c3 = $customers[2 % $customers->count()];

        $adminId = $admin ? (int) $admin->ma_tai_khoan : 1;
        $adminName = $admin?->userProfile?->ho_ten ?? 'Quản trị viên T-ResMK';

        $samples = [
            [
                'dish' => $pho,
                'account' => $c1,
                'rating' => 5,
                'comment' => 'Nước dùng phở ninh rất trong và đậm vị quế hồi, thịt bò tái mềm ngọt, giao tới vẫn còn nóng hổi!',
                'tags' => ['Ngon miệng', 'Nóng hổi', 'Đóng gói kỹ'],
                'isVerifiedPurchase' => true,
                'daysAgo' => 3,
                'reply' => 'Cảm ơn anh/chị đã dành lời khen cho món Phở bò đặc biệt của T-ResMK ạ!',
            ],
            [
                'dish' => $pho,
                'account' => $c2,
                'rating' => 4,
                'comment' => 'Hương vị chuẩn vị Bắc, phần thịt đầy đặn. Mình muốn thêm chút rau thơm nữa sẽ tuyệt vời hơn.',
                'tags' => ['Đầy đặn', 'Chuẩn vị'],
                'isVerifiedPurchase' => true,
                'daysAgo' => 2,
                'reply' => null,
            ],
            [
                'dish' => $comTam,
                'account' => $c1,
                'rating' => 5,
                'comment' => 'Sườn nướng thơm mùi mật ong, chả trứng béo bùi, nước mắm pha vừa miệng lắm.',
                'tags' => ['Sườn mềm', 'Vừa miệng'],
                'isVerifiedPurchase' => true,
                'daysAgo' => 2,
                'reply' => 'Dạ T-ResMK rất vui khi anh/chị hài lòng với món Cơm tấm. Hẹn gặp lại anh/chị ạ!',
            ],
            [
                'dish' => $comTam,
                'account' => $c3,
                'rating' => 4,
                'comment' => 'Cơm dẻo thơm, sườn hơi cháy cạnh nhẹ nhưng ăn rất ngon, giao hàng nhanh.',
                'tags' => ['Giao nhanh', 'Thơm ngon'],
                'isVerifiedPurchase' => false,
                'daysAgo' => 1,
                'reply' => null,
            ],
            [
                'dish' => $bunCha,
                'account' => $c2,
                'rating' => 5,
                'comment' => 'Chả nướng than hoa thơm nức, đồ chua giòn thanh ăn không hề bị ngán.',
                'tags' => ['Ngon miệng', 'Đáng tiền'],
                'isVerifiedPurchase' => true,
                'daysAgo' => 1,
                'reply' => null,
            ],
            [
                'dish' => $salad,
                'account' => $c2,
                'rating' => 5,
                'comment' => 'Rau xanh tươi giòn, rong nho sạch không bị tanh, sốt mè rang béo thơm rất hợp cho người ăn chay và healthy!',
                'tags' => ['Tươi ngon', 'Healthy'],
                'isVerifiedPurchase' => true,
                'daysAgo' => 1,
                'reply' => 'Cảm ơn chị đã tin chọn món Salad rong nho mè rang của nhà hàng ạ!',
            ],
            [
                'dish' => $traDao,
                'account' => $c1,
                'rating' => 5,
                'comment' => 'Trà thanh mát, hương sả nhẹ tự nhiên, miếng đào giòn rất giải nhiệt ngày nắng.',
                'tags' => ['Thanh mát', 'Đúng gu'],
                'isVerifiedPurchase' => true,
                'daysAgo' => 0,
                'reply' => null,
            ],
            [
                'dish' => $traDao,
                'account' => $c3,
                'rating' => 3,
                'comment' => 'Vị trà ổn nhưng hôm mình đặt hơi ngọt một chút, lần sau sẽ ghi chú ít đường.',
                'tags' => ['Hơi ngọt'],
                'isVerifiedPurchase' => false,
                'daysAgo' => 0,
                'reply' => null,
            ],
        ];

        if ($this->option('with-flagged')) {
            $samples[] = [
                'dish' => $bunCha,
                'account' => $c3,
                'rating' => 1,
                'comment' => 'Quán lừa đảo, phục vụ tệ như rác rưởi, không bao giờ quay lại.',
                'tags' => ['Thất vọng'],
                'isVerifiedPurchase' => false,
                'daysAgo' => 0,
                'reply' => null,
            ];
            $samples[] = [
                'dish' => $salad,
                'account' => $c3,
                'rating' => 1,
                'comment' => 'Đồ ăn đ.m quá dở, giao hàng lâu vcl.',
                'tags' => ['Kém'],
                'isVerifiedPurchase' => false,
                'daysAgo' => 0,
                'reply' => null,
            ];
        }

        $inserted = 0;
        $skipped = 0;

        foreach ($samples as $item) {
            /** @var Dish $dish */
            $dish = $item['dish'];
            /** @var Account $acc */
            $acc = $item['account'];

            $exists = $repository->findByAccountAndDish((int) $acc->ma_tai_khoan, (int) $dish->ma_mon_an);
            if ($exists) {
                $skipped++;
                continue;
            }

            $createdAt = now()->subDays($item['daysAgo'])->toIso8601String();
            $adminReply = $item['reply'] ? [
                'staffId' => $adminId,
                'staffName' => $adminName,
                'content' => $item['reply'],
                'repliedAt' => now()->toIso8601String(),
            ] : null;

            $moderation = $moderationService->analyze((string) $item['comment'], (array) $item['tags']);
            $status = $moderationService->shouldAutoHide($moderation) ? 'HIDDEN' : 'VISIBLE';

            $repository->create([
                'dishId' => (int) $dish->ma_mon_an,
                'dishName' => (string) $dish->ten_mon_an,
                'accountId' => (int) $acc->ma_tai_khoan,
                'customerName' => (string) ($acc->userProfile?->ho_ten ?? $acc->ten_dang_nhap),
                'orderId' => null,
                'isVerifiedPurchase' => (bool) $item['isVerifiedPurchase'],
                'rating' => (int) $item['rating'],
                'comment' => (string) $item['comment'],
                'tags' => $item['tags'],
                'images' => [],
                'status' => $status,
                'moderation' => $moderation,
                'adminReply' => $adminReply,
                'createdAt' => $createdAt,
                'updatedAt' => $createdAt,
            ]);

            $inserted++;
        }

        $this->info("Hoàn tất seed MongoDB dish_reviews: thêm mới {$inserted} đánh giá, bỏ qua {$skipped} bản ghi đã tồn tại.");
        $this->line('Xem trực quan tại Mongo Express: http://localhost:8081');

        return Command::SUCCESS;
    }
}
