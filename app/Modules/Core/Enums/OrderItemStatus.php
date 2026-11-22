<?php

namespace App\Modules\Core\Enums;

enum OrderItemStatus: string
{
    case PENDING = 'Chờ chế biến';
    case COOKING = 'Đang nấu';
    case READY = 'Đã sẵn sàng';
    case SERVED = 'Đã phục vụ';

    /**
     * Resolve OrderItemStatus enum case from name or value.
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

