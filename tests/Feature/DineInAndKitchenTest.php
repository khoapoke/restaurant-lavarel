<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\Account;
use App\Modules\Auth\Models\Role;
use App\Modules\Core\Enums\AccountStatus;
use App\Modules\Core\Enums\OrderFulfillmentType;
use App\Modules\Core\Enums\OrderItemStatus;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Core\Enums\RoleType;
use App\Modules\Core\Enums\TableStatus;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Dish;
use App\Modules\Order\Models\Order;
use App\Modules\Reservation\Models\DiningTable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DineInAndKitchenTest extends TestCase
{
    use RefreshDatabase;

    protected function createStaffUser(): array
    {
        $role = Role::firstOrCreate(['ten_vai_tro' => RoleType::STAFF->value]);
        $account = Account::create([
            'ten_dang_nhap' => 'staff_' . uniqid(),
            'mat_khau' => Hash::make('password123'),
            'email' => 'staff_' . uniqid() . '@restaurant.com',
            'trang_thai' => AccountStatus::ACTIVE,
            'ma_vai_tro' => $role->ma_vai_tro,
        ]);

        $token = $account->createToken('staff_token')->plainTextToken;

        return [$account, $token];
    }

    protected function setupSampleDishesAndTable(): array
    {
        $category = Category::create([
            'ten_danh_muc' => 'Món chính',
            'mo_ta' => 'Các món ăn chính của quán',
        ]);

        $dish1 = Dish::create([
            'ten_mon_an' => 'Phở Bò Đặc Biệt',
            'gia_tien' => 75000,
            'mo_ta' => 'Nhiều thịt bò tươi ngon',
            'ma_danh_muc' => $category->ma_danh_muc,
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);

        $dish2 = Dish::create([
            'ten_mon_an' => 'Trà Đào Cam Sả',
            'gia_tien' => 35000,
            'mo_ta' => 'Thanh mát giải nhiệt',
            'ma_danh_muc' => $category->ma_danh_muc,
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);

        $table = DiningTable::create([
            'ten_ban' => 'Bàn 05',
            'suc_chua' => 4,
            'trang_thai' => TableStatus::AVAILABLE,
            'vi_tri' => 'Tầng 1 - Cửa sổ',
        ]);

        return [$category, $dish1, $dish2, $table];
    }

    public function test_staff_can_open_dine_in_table_and_generate_qr_token(): void
    {
        [$staff, $staffToken] = $this->createStaffUser();
        [, , , $table] = $this->setupSampleDishesAndTable();

        $response = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $table->ma_ban,
                'guestCount' => 2,
            ]);

        $response->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tableId', $table->ma_ban)
            ->assertJsonPath('data.status', 'CONFIRMED');

        $this->assertNotEmpty($response->json('data.qrToken'));
        $this->assertStringContainsString('/dine-in/', $response->json('data.qrUrl'));

        // Table status must become OCCUPIED
        $table->refresh();
        $this->assertEquals(TableStatus::OCCUPIED, $table->status);

        $firstOrderId = (int) $response->json('data.orderId');
        $firstQrToken = $response->json('data.qrToken');

        // Re-opening an already occupied table with an active dine-in order is idempotent
        $reopenResponse = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $table->ma_ban,
            ]);

        $reopenResponse->assertStatus(201)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.orderId', $firstOrderId)
            ->assertJsonPath('data.qrToken', $firstQrToken);

        $this->assertEquals(1, Order::where('ma_ban', $table->ma_ban)->count());

        // Cannot open a table currently under maintenance
        $maintenanceTable = DiningTable::create([
            'ten_ban' => 'Bàn Bảo Trì',
            'suc_chua' => 4,
            'trang_thai' => TableStatus::MAINTENANCE,
            'vi_tri' => 'Tầng 2',
        ]);

        $failResponse = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $maintenanceTable->ma_ban,
            ]);

        $failResponse->assertStatus(400)
            ->assertJsonPath('success', false);
    }

    public function test_customer_can_order_dishes_with_notes_via_qr_token(): void
    {
        [$staff, $staffToken] = $this->createStaffUser();
        [, $dish1, $dish2, $table] = $this->setupSampleDishesAndTable();

        $openRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $table->ma_ban,
            ]);

        $qrToken = $openRes->json('data.qrToken');

        // Customer submits dishes via QR token
        $orderRes = $this->postJson("/api/v1/dine-in/{$qrToken}/items", [
            'items' => [
                [
                    'dishId' => $dish1->ma_mon_an,
                    'quantity' => 2,
                    'note' => 'Không hành tây, nhiều nước béo',
                ],
                [
                    'dishId' => $dish2->ma_mon_an,
                    'quantity' => 1,
                    'note' => 'Ít đá, ít ngọt',
                ],
            ],
        ]);

        $orderRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tableId', $table->ma_ban)
            ->assertJsonPath('data.totalAmount', 75000 * 2 + 35000); // 185,000

        $items = $orderRes->json('data.items');
        $this->assertCount(2, $items);
        $this->assertEquals('PENDING', $items[0]['itemStatus']);
        $this->assertEquals('Không hành tây, nhiều nước béo', $items[0]['note']);

        // Customer calls another round (extra drinks)
        $secondRoundRes = $this->postJson("/api/v1/dine-in/{$qrToken}/items", [
            'items' => [
                [
                    'dishId' => $dish2->ma_mon_an,
                    'quantity' => 2,
                    'note' => 'Thêm 2 ly đá riêng',
                ],
            ],
        ]);

        $secondRoundRes->assertStatus(200);
        // dish2 quantity should now be 1 + 2 = 3
        $tableDishes = Order::find($openRes->json('data.orderId'))->dishes;
        $drink = $tableDishes->firstWhere('ma_mon_an', $dish2->ma_mon_an);
        $this->assertEquals(3, (int) $drink->pivot->so_luong);
    }

    public function test_customer_can_track_order_progress_in_real_time(): void
    {
        [$staff, $staffToken] = $this->createStaffUser();
        [, $dish1, , $table] = $this->setupSampleDishesAndTable();

        $openRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $table->ma_ban,
            ]);

        $qrToken = $openRes->json('data.qrToken');

        $this->postJson("/api/v1/dine-in/{$qrToken}/items", [
            'items' => [
                ['dishId' => $dish1->ma_mon_an, 'quantity' => 1, 'note' => 'Ăn liền'],
            ],
        ]);

        $trackingRes = $this->getJson("/api/v1/dine-in/{$qrToken}/tracking");

        $trackingRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.tableName', 'Bàn 05')
            ->assertJsonPath('data.items.0.dishName', 'Phở Bò Đặc Biệt')
            ->assertJsonPath('data.items.0.itemStatus', 'PENDING');
    }

    public function test_kitchen_kds_can_update_dish_status_and_auto_sync_order_fsm(): void
    {
        [$staff, $staffToken] = $this->createStaffUser();
        [, $dish1, $dish2, $table] = $this->setupSampleDishesAndTable();

        $openRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $table->ma_ban,
            ]);

        $orderId = (int) $openRes->json('data.orderId');
        $qrToken = $openRes->json('data.qrToken');

        $this->postJson("/api/v1/dine-in/{$qrToken}/items", [
            'items' => [
                ['dishId' => $dish1->ma_mon_an, 'quantity' => 1],
                ['dishId' => $dish2->ma_mon_an, 'quantity' => 1],
            ],
        ]);

        // Kitchen views active orders
        $kitchenOrders = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->getJson('/api/v1/kitchen/orders');

        $kitchenOrders->assertStatus(200)
            ->assertJsonPath('success', true);

        // Chef sets dish1 to COOKING
        $cookRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->putJson("/api/v1/kitchen/orders/{$orderId}/items/{$dish1->ma_mon_an}/status", [
                'status' => 'COOKING',
            ]);

        $cookRes->assertStatus(200)
            ->assertJsonPath('data.itemStatus', 'COOKING')
            ->assertJsonPath('data.orderStatus', 'PREPARING'); // Auto-synced to PREPARING!

        // Chef sets dish1 to READY
        $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->putJson("/api/v1/kitchen/orders/{$orderId}/items/{$dish1->ma_mon_an}/status", [
                'status' => 'READY',
            ]);

        // Chef sets dish2 to READY -> All items ready, order must become READY!
        $readyRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->putJson("/api/v1/kitchen/orders/{$orderId}/items/{$dish2->ma_mon_an}/status", [
                'status' => 'READY',
            ]);

        $readyRes->assertStatus(200)
            ->assertJsonPath('data.itemStatus', 'READY')
            ->assertJsonPath('data.orderStatus', 'READY'); // Auto-synced to READY!

        // Waiter serves dish1
        $serveRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->putJson("/api/v1/kitchen/orders/{$orderId}/items/{$dish1->ma_mon_an}/serve");

        $serveRes->assertStatus(200)
            ->assertJsonPath('data.itemStatus', 'SERVED');
    }

    public function test_completing_dine_in_order_releases_table_to_available(): void
    {
        [$staff, $staffToken] = $this->createStaffUser();
        [, $dish1, , $table] = $this->setupSampleDishesAndTable();

        $openRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $table->ma_ban,
            ]);

        $orderId = (int) $openRes->json('data.orderId');
        $qrToken = $openRes->json('data.qrToken');

        $this->postJson("/api/v1/dine-in/{$qrToken}/items", [
            'items' => [['dishId' => $dish1->ma_mon_an, 'quantity' => 1]],
        ]);

        // Kitchen moves dish to ready
        $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->putJson("/api/v1/kitchen/orders/{$orderId}/items/{$dish1->ma_mon_an}/status", [
                'status' => 'READY',
            ]);

        // Cannot complete dine-in order before staff confirms payment
        $blockedCompleteRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->patchJson("/api/v1/admin/orders/{$orderId}/status", [
                'targetStatus' => 'COMPLETED',
            ]);

        $blockedCompleteRes->assertStatus(400)
            ->assertJsonPath('success', false);

        // Staff manually confirms payment received (cash or QR)
        $confirmPayRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson("/api/v1/admin/orders/{$orderId}/confirm-payment", [
                'note' => 'Khách thanh toán tiền mặt tại bàn',
            ]);

        $confirmPayRes->assertStatus(200)
            ->assertJsonPath('data.paymentStatus', 'PAID');

        // Complete order after payment confirmed
        $completeRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->patchJson("/api/v1/admin/orders/{$orderId}/status", [
                'targetStatus' => 'COMPLETED',
            ]);

        $completeRes->assertStatus(200)
            ->assertJsonPath('data.currentStatus', 'COMPLETED');

        // Verify table is released to AVAILABLE
        $table->refresh();
        $this->assertEquals(TableStatus::AVAILABLE, $table->status);
    }

    public function test_frontend_direct_dine_in_and_kitchen_routes(): void
    {
        [$staff, $staffToken] = $this->createStaffUser();
        [, $dish1, , $table] = $this->setupSampleDishesAndTable();

        $openRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->postJson('/api/v1/admin/orders/dine-in/open-table', [
                'tableId' => $table->ma_ban,
                'note' => 'Ghi chú mở bàn',
            ]);

        $orderId = (int) $openRes->json('data.orderId');
        $qrToken = $openRes->json('data.qrToken');

        // FE calls POST /customer/orders/dine-in/{orderId}/items with { token, items }
        $addRes = $this->postJson("/api/v1/customer/orders/dine-in/{$orderId}/items", [
            'token' => $qrToken,
            'items' => [
                ['dishId' => $dish1->ma_mon_an, 'quantity' => 2, 'note' => 'Ăn nóng'],
            ],
        ]);

        $addRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.totalAmount', 75000 * 2);

        // FE calls GET /customer/orders/dine-in/{orderId}?token={token}
        $trackRes = $this->getJson("/api/v1/customer/orders/dine-in/{$orderId}?token={$qrToken}");

        $trackRes->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.orderId', $orderId)
            ->assertJsonPath('data.items.0.dishName', 'Phở Bò Đặc Biệt');

        // Kitchen calls PATCH /kitchen/orders/{orderId}/dishes/{dishId}/status
        $cookRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->patchJson("/api/v1/kitchen/orders/{$orderId}/dishes/{$dish1->ma_mon_an}/status", [
                'status' => 'COOKING',
            ]);

        $cookRes->assertStatus(200)
            ->assertJsonPath('data.itemStatus', 'COOKING');

        // Kitchen calls PATCH /kitchen/orders/{orderId}/status
        $statusRes = $this->withHeader('Authorization', "Bearer {$staffToken}")
            ->patchJson("/api/v1/kitchen/orders/{$orderId}/status", [
                'targetStatus' => 'READY',
            ]);

        $statusRes->assertStatus(200)
            ->assertJsonPath('data.currentStatus', 'READY');
    }
}

