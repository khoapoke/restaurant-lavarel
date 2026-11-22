<?php

namespace App\Modules\Core\Enums;

enum OrderFulfillmentType: string
{
    case DELIVERY = 'Giao tận nơi';
    case PICKUP = 'Tự đến lấy';
    case DINE_IN = 'Tại bàn';

    /**
     * Resolve OrderFulfillmentType enum case from name or value.
     */
    public static function fromName(string $name): ?self
    {
        foreach (self::cases() as $case) {
            if ($case->name === $name || $case->value === $name) {
                return $case;
            }
        }
        return null;
    }
}

