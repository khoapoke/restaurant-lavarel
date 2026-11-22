<?php

namespace App\Modules\Menu\Services;

use App\Modules\Menu\Models\Dish;
use Illuminate\Support\Collection;

class DietaryProfileFilter
{
    /**
     * Từ khóa nhận diện món không ăn chay (thịt, hải sản, nước mắm...).
     *
     * @var array<int, string>
     */
    protected const NON_VEGETARIAN_KEYWORDS = [
        'thịt',
        'bò',
        'heo',
        'lợn',
        'gà',
        'vịt',
        'tôm',
        'cua',
        'cá',
        'mực',
        'hải sản',
        'sườn',
        'ba rọi',
        'ba chỉ',
        'tai heo',
        'bì da',
        'bì sợi',
        'tép mỡ',
        'mỡ hành',
        'xương ống',
        'xương bò',
        'xương heo',
        'nạm gầu',
        'chả',
        'nước mắm',
    ];

    /**
     * Từ khóa nhận diện món giàu tinh bột / đường (không phù hợp LOW_CARB / KETO).
     *
     * @var array<int, string>
     */
    protected const HIGH_CARB_KEYWORDS = [
        'cơm',
        'gạo',
        'bún',
        'phở',
        'bánh phở',
        'bánh tráng',
        'bánh mì',
        'mì ',
        'miến',
        'hủ tiếu',
        'xôi',
        'chè',
        'bánh flan',
        'flan',
        'caramen',
        'đường phèn',
        'nước đường',
    ];

    /**
     * Từ khóa nhận diện món nhiều đường / đồ ngọt (không phù hợp LOW_SUGAR).
     *
     * @var array<int, string>
     */
    protected const HIGH_SUGAR_KEYWORDS = [
        'đường',
        'chè',
        'flan',
        'caramen',
        'mật ong',
        'sữa đặc',
        'đào ngâm',
        'trà sữa',
        'siro',
        'syrup',
        'bánh ngọt',
        'kem béo',
    ];

    /**
     * Từ khóa nhận diện món giàu đạm (ưu tiên cho HIGH_PROTEIN).
     *
     * @var array<int, string>
     */
    protected const HIGH_PROTEIN_KEYWORDS = [
        'thịt',
        'bò',
        'ức gà',
        'gà',
        'tôm',
        'cua',
        'cá',
        'sườn',
        'trứng',
        'chả',
        'đậu hũ',
        'hạnh nhân',
        'tai heo',
    ];

    /**
     * Chuẩn hóa danh sách mã dị ứng (viết hoa, loại trùng, sắp xếp ổn định).
     *
     * @param array<int, mixed> $allergies
     * @return array<int, string>
     */
    public function normalizeAllergies(array $allergies): array
    {
        $normalized = [];
        foreach ($allergies as $item) {
            $code = strtoupper(trim((string) $item));
            if ($code !== '') {
                $normalized[] = $code;
            }
        }

        $normalized = array_values(array_unique($normalized));
        sort($normalized);

        return $normalized;
    }

    /**
     * Chuẩn hóa danh sách chế độ dinh dưỡng (tương thích KETO -> LOW_CARB).
     *
     * @param array<int, mixed> $preferences
     * @return array<int, string>
     */
    public function normalizeDietaryPreferences(array $preferences): array
    {
        $normalized = [];
        foreach ($preferences as $item) {
            $code = strtoupper(trim((string) $item));
            if ($code === '') {
                continue;
            }
            if ($code === 'KETO') {
                $code = 'LOW_CARB';
            }
            $normalized[] = $code;
        }

        $normalized = array_values(array_unique($normalized));
        sort($normalized);

        return $normalized;
    }

    /**
     * Tạo mã băm ngắn đại diện cho hồ sơ dị ứng & dinh dưỡng dùng làm cache key.
     *
     * @param array<int, string> $allergies
     * @param array<int, string> $dietaryPreferences
     * @return string
     */
    public function buildProfileHash(array $allergies, array $dietaryPreferences): string
    {
        $payload = [
            'a' => $this->normalizeAllergies($allergies),
            'd' => $this->normalizeDietaryPreferences($dietaryPreferences),
        ];

        return substr(md5(json_encode($payload) ?: ''), 0, 12);
    }

    /**
     * Kiểm tra món ăn có chứa bất kỳ chất gây dị ứng nào của khách hàng không.
     *
     * @param Dish $dish
     * @param array<int, string> $allergies
     * @return bool
     */
    public function containsAnyAllergen(Dish $dish, array $allergies): bool
    {
        $userAllergies = $this->normalizeAllergies($allergies);
        if (empty($userAllergies)) {
            return false;
        }

        $dishAllergens = $this->normalizeAllergies(is_array($dish->allergens) ? $dish->allergens : []);
        if (empty($dishAllergens)) {
            return false;
        }

        return count(array_intersect($userAllergies, $dishAllergens)) > 0;
    }

    /**
     * Lọc cứng theo dị ứng và lọc/xếp hạng theo chế độ dinh dưỡng trên dữ liệu có sẵn của món.
     *
     * @param Collection<int, Dish> $dishes
     * @param array<int, mixed> $allergies
     * @param array<int, mixed> $dietaryPreferences
     * @param int $limit
     * @return Collection<int, Dish>
     */
    public function filterAndRank(
        Collection $dishes,
        array $allergies = [],
        array $dietaryPreferences = [],
        int $limit = 6
    ): Collection {
        $normAllergies = $this->normalizeAllergies($allergies);
        $normPreferences = $this->normalizeDietaryPreferences($dietaryPreferences);

        // BƯỚC 1: Lọc cứng 100% các món chứa chất gây dị ứng (không bao giờ fallback trả lại món dị ứng)
        $safeDishes = $dishes
            ->filter(fn (Dish $dish) => !$this->containsAnyAllergen($dish, $normAllergies))
            ->values();

        if ($safeDishes->isEmpty() || empty($normPreferences)) {
            return $safeDishes->take($limit)->values();
        }

        // BƯỚC 2: Chấm điểm phù hợp theo chế độ dinh dưỡng
        $isVegetarianRequested = in_array('VEGETARIAN', $normPreferences, true);
        $isLowCarbRequested = in_array('LOW_CARB', $normPreferences, true);
        $isLowSugarRequested = in_array('LOW_SUGAR', $normPreferences, true);
        $isHighProteinRequested = in_array('HIGH_PROTEIN', $normPreferences, true);

        $scored = $safeDishes->values()->map(function (Dish $dish, int $originalIndex) use (
            $isVegetarianRequested,
            $isLowCarbRequested,
            $isLowSugarRequested,
            $isHighProteinRequested
        ) {
            $searchableText = $this->buildDishSearchableText($dish);
            $dishAllergens = $this->normalizeAllergies(is_array($dish->allergens) ? $dish->allergens : []);

            $isExplicitVegetarian = str_contains($searchableText, 'chay');
            $isNonVegetarian = !$isExplicitVegetarian
                && (in_array('SHELLFISH', $dishAllergens, true)
                    || $this->containsAnyKeyword($searchableText, self::NON_VEGETARIAN_KEYWORDS));

            $sugarCheckText = str_replace(
                ['không đường', 'ít đường', 'không có đường', 'zero đường'],
                '',
                $searchableText
            );

            $violations = 0;
            if ($isVegetarianRequested && $isNonVegetarian) {
                $violations += 10; // Mức phạt cao để tuyệt đối tránh trộn món mặn vào chế độ ăn chay
            }
            if ($isLowCarbRequested && $this->containsAnyKeyword($searchableText, self::HIGH_CARB_KEYWORDS)) {
                $violations += 1;
            }
            if ($isLowSugarRequested && $this->containsAnyKeyword($sugarCheckText, self::HIGH_SUGAR_KEYWORDS)) {
                $violations += 1;
            }

            $boost = 0;
            if ($isHighProteinRequested && $this->containsAnyKeyword($searchableText, self::HIGH_PROTEIN_KEYWORDS)) {
                $boost += 1;
            }

            return [
                'dish' => $dish,
                'index' => $originalIndex,
                'isNonVegetarian' => $isNonVegetarian,
                'violations' => $violations,
                'boost' => $boost,
            ];
        });

        // Ưu tiên món không vi phạm chế độ ăn (violations === 0), sau đó sắp theo boost DESC và thứ tự gốc ASC
        $perfect = $scored
            ->filter(fn (array $item) => $item['violations'] === 0)
            ->sort(function (array $a, array $b) {
                if ($a['boost'] !== $b['boost']) {
                    return $b['boost'] <=> $a['boost'];
                }
                return $a['index'] <=> $b['index'];
            })
            ->values();

        // Nếu đã có ít nhất 1 món thỏa 100% chế độ dinh dưỡng -> trả đúng các món khớp chuẩn (không trộn món vi phạm vào)
        if ($perfect->isNotEmpty()) {
            return $perfect->take($limit)->pluck('dish')->values();
        }

        // Fallback mềm chỉ khi KHÔNG có món nào thỏa 100% (luôn giữ an toàn dị ứng; với ăn chay vẫn loại món mặn trước)
        $remaining = $scored
            ->filter(function (array $item) use ($isVegetarianRequested) {
                if ($item['violations'] === 0) {
                    return false;
                }
                if ($isVegetarianRequested && $item['isNonVegetarian']) {
                    return false;
                }
                return true;
            })
            ->sort(function (array $a, array $b) {
                if ($a['violations'] !== $b['violations']) {
                    return $a['violations'] <=> $b['violations'];
                }
                if ($a['boost'] !== $b['boost']) {
                    return $b['boost'] <=> $a['boost'];
                }
                return $a['index'] <=> $b['index'];
            })
            ->values();

        $combined = $perfect->concat($remaining)->take($limit);

        return $combined->pluck('dish')->values();
    }

    /**
     * Định dạng nhãn tiếng Việt thân thiện cho các mã chế độ dinh dưỡng.
     *
     * @param array<int, mixed> $preferences
     * @return array<int, string>
     */
    public function formatDietaryLabels(array $preferences): array
    {
        $labels = [
            'VEGETARIAN' => 'Ăn chay',
            'LOW_CARB' => 'Ít tinh bột (Low Carb / Keto)',
            'LOW_SUGAR' => 'Ít đường',
            'HIGH_PROTEIN' => 'Nhiều đạm',
        ];

        $result = [];
        foreach ($this->normalizeDietaryPreferences($preferences) as $code) {
            $result[] = $labels[$code] ?? $code;
        }

        return $result;
    }

    /**
     * Ghép tên món, mô tả và danh sách nguyên liệu thành chuỗi chữ thường để phân tích từ khóa.
     */
    protected function buildDishSearchableText(Dish $dish): string
    {
        $ingredients = is_array($dish->ingredients) ? implode(' ', $dish->ingredients) : '';
        $combined = trim(($dish->ten_mon_an ?? '') . ' ' . ($dish->mo_ta ?? '') . ' ' . $ingredients);

        return mb_strtolower($combined, 'UTF-8');
    }

    /**
     * Kiểm tra chuỗi có chứa ít nhất 1 từ khóa trong danh sách hay không.
     *
     * @param string $text
     * @param array<int, string> $keywords
     * @return bool
     */
    protected function containsAnyKeyword(string $text, array $keywords): bool
    {
        foreach ($keywords as $keyword) {
            if (str_contains($text, $keyword)) {
                return true;
            }
        }

        return false;
    }
}
