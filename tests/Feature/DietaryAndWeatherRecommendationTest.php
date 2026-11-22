<?php

namespace Tests\Feature;

use App\Modules\Auth\Models\Account;
use App\Modules\Auth\Models\Role;
use App\Modules\Auth\Models\UserProfile;
use App\Modules\Core\Enums\AccountStatus;
use App\Modules\Core\Enums\RoleType;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Dish;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class DietaryAndWeatherRecommendationTest extends TestCase
{
    use RefreshDatabase;

    protected function seedMenuFixtures(): void
    {
        $catMain = Category::create(['ten_danh_muc' => 'Món chính', 'hien_thi' => true, 'da_xoa' => false]);
        $catSalad = Category::create(['ten_danh_muc' => 'Khai vị', 'hien_thi' => true, 'da_xoa' => false]);
        $catDrink = Category::create(['ten_danh_muc' => 'Đồ uống', 'hien_thi' => true, 'da_xoa' => false]);

        Dish::create([
            'ten_mon_an' => 'Gỏi ngó sen tai heo tôm thịt',
            'gia_tien' => 75000,
            'mo_ta' => 'Ngó sen giòn rắc đậu phộng rang',
            'ma_danh_muc' => $catMain->ma_danh_muc,
            'nguyen_lieu' => ['Ngó sen', 'Tôm thẻ', 'Tai heo', 'Đậu phộng rang'],
            'chat_di_ung' => ['PEANUT', 'SHELLFISH'],
            'the_thoi_tiet' => ['HOT_SUNNY'],
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);

        Dish::create([
            'ten_mon_an' => 'Bún chả Hà Nội',
            'gia_tien' => 69000,
            'mo_ta' => 'Thịt nướng ăn kèm bún tươi',
            'ma_danh_muc' => $catMain->ma_danh_muc,
            'nguyen_lieu' => ['Bún lá', 'Thịt ba chỉ nướng', 'Nước mắm'],
            'chat_di_ung' => [],
            'the_thoi_tiet' => ['HOT_SUNNY'],
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);

        Dish::create([
            'ten_mon_an' => 'Salad rong nho mè rang',
            'gia_tien' => 49000,
            'mo_ta' => 'Rau xanh giòn mát organic',
            'ma_danh_muc' => $catSalad->ma_danh_muc,
            'nguyen_lieu' => ['Xà lách thủy canh', 'Rong nho tươi', 'Cà chua bi'],
            'chat_di_ung' => ['SESAME'],
            'the_thoi_tiet' => ['HOT_SUNNY'],
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);

        Dish::create([
            'ten_mon_an' => 'Chè khúc bạch long nhãn',
            'gia_tien' => 35000,
            'mo_ta' => 'Chè ngọt mát cùng nước đường phèn',
            'ma_danh_muc' => $catDrink->ma_danh_muc,
            'nguyen_lieu' => ['Khúc bạch sữa kem', 'Long nhãn', 'Nước đường phèn'],
            'chat_di_ung' => ['DAIRY'],
            'the_thoi_tiet' => ['HOT_SUNNY'],
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);

        Dish::create([
            'ten_mon_an' => 'Trà xanh tươi không đường',
            'gia_tien' => 28000,
            'mo_ta' => 'Trà xanh nguyên lá thanh mát',
            'ma_danh_muc' => $catDrink->ma_danh_muc,
            'nguyen_lieu' => ['Lá trà xanh', 'Chanh tươi'],
            'chat_di_ung' => [],
            'the_thoi_tiet' => ['HOT_SUNNY'],
            'con_ban' => true,
            'hien_thi' => true,
            'da_xoa' => false,
        ]);
    }

    protected function createCustomerWithProfile(array $allergies = [], array $dietary = []): array
    {
        $role = Role::firstOrCreate(['ten_vai_tro' => RoleType::CUSTOMER->value]);
        $profile = UserProfile::create([
            'ho_ten' => 'Khách Dinh Dưỡng',
            'so_dien_thoai' => '09' . random_int(10000000, 99999999),
            'di_ung' => $allergies,
            'che_do_an' => $dietary,
            'so_dia_chi' => [],
        ]);

        $account = Account::create([
            'ten_dang_nhap' => 'nutri_' . uniqid(),
            'mat_khau' => Hash::make('password123'),
            'email' => 'nutri_' . uniqid() . '@example.com',
            'trang_thai' => AccountStatus::ACTIVE,
            'ma_nguoi_dung' => $profile->ma_nguoi_dung,
            'ma_vai_tro' => $role->ma_vai_tro,
        ]);

        $token = $account->createToken('customer_token')->plainTextToken;

        return [$account, $token];
    }

    public function test_weather_recommendations_filter_allergies_and_vegetarian_diet(): void
    {
        $this->seedMenuFixtures();
        [$account, $token] = $this->createCustomerWithProfile(['DAIRY'], ['VEGETARIAN']);

        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/customer/recommendations/weather?lat=10.77&lon=106.70');

        $res->assertStatus(200)
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.excludedAllergens', ['DAIRY'])
            ->assertJsonPath('data.appliedDietaryPreferences', ['VEGETARIAN']);

        $names = collect($res->json('data.recommendedDishes'))->pluck('dishName')->all();

        // Must exclude DAIRY (Chè khúc bạch) and meat/seafood dishes (Gỏi ngó sen, Bún chả)
        $this->assertNotContains('Chè khúc bạch long nhãn', $names);
        $this->assertNotContains('Gỏi ngó sen tai heo tôm thịt', $names);
        $this->assertNotContains('Bún chả Hà Nội', $names);

        // Must include safe vegetarian dishes
        $this->assertContains('Salad rong nho mè rang', $names);
        $this->assertContains('Trà xanh tươi không đường', $names);
    }

    public function test_weather_recommendation_cache_updates_immediately_when_profile_changes(): void
    {
        $this->seedMenuFixtures();
        [$account, $token] = $this->createCustomerWithProfile([], []);

        // 1. Initially, no allergies -> Gỏi ngó sen appears in HOT_SUNNY
        $before = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/customer/recommendations/weather?lat=10.77&lon=106.70');
        $before->assertStatus(200);
        $beforeNames = collect($before->json('data.recommendedDishes'))->pluck('dishName')->all();
        $this->assertContains('Gỏi ngó sen tai heo tôm thịt', $beforeNames);

        // 2. Customer updates profile to add PEANUT allergy
        $this->withHeader('Authorization', "Bearer {$token}")
            ->putJson('/api/v1/customer/profile', [
                'fullName' => 'Khách Dinh Dưỡng',
                'phoneNumber' => $account->userProfile->so_dien_thoai,
                'email' => $account->email,
                'allergies' => ['PEANUT'],
                'dietaryPreferences' => ['LOW_CARB'],
            ])
            ->assertStatus(200);

        // 3. Re-query immediately at exact same coordinates -> must NOT serve stale cache
        $after = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/customer/recommendations/weather?lat=10.77&lon=106.70');
        $after->assertStatus(200)
            ->assertJsonPath('data.excludedAllergens', ['PEANUT'])
            ->assertJsonPath('data.appliedDietaryPreferences', ['LOW_CARB']);

        $afterNames = collect($after->json('data.recommendedDishes'))->pluck('dishName')->all();
        $this->assertNotContains('Gỏi ngó sen tai heo tôm thịt', $afterNames);
        $this->assertNotContains('Bún chả Hà Nội', $afterNames);
        $this->assertNotContains('Chè khúc bạch long nhãn', $afterNames);
    }

    public function test_personalized_recommendations_exclude_allergens_and_respect_dietary_profile(): void
    {
        $this->seedMenuFixtures();
        [$account, $token] = $this->createCustomerWithProfile(['PEANUT', 'SHELLFISH'], ['KETO', 'LOW_SUGAR']);

        $res = $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/v1/customer/recommendations/personalized?limit=4');

        $res->assertStatus(200)
            ->assertJsonPath('success', true);

        $names = collect($res->json('data'))->pluck('dishName')->all();

        // Hard-exclude allergens (PEANUT / SHELLFISH)
        $this->assertNotContains('Gỏi ngó sen tai heo tôm thịt', $names);
        // Must prioritize KETO (LOW_CARB) + LOW_SUGAR compliant items
        $this->assertContains('Salad rong nho mè rang', $names);
        $this->assertContains('Trà xanh tươi không đường', $names);
        $this->assertEquals('Salad rong nho mè rang', $names[0]);
    }
}
