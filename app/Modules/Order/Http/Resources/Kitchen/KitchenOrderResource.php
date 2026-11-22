<?php

namespace App\Modules\Order\Http\Resources\Kitchen;

use App\Modules\Core\Enums\OrderItemStatus;
use App\Modules\Core\Enums\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class KitchenOrderResource extends JsonResource
{
    /**
     * Transform the resource into an array for Kitchen Display System (KDS).
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusName = $this->status instanceof OrderStatus
            ? $this->status->name
            : (OrderStatus::tryFrom($this->status)?->name ?? (string) $this->status);

        $orderDate = null;
        if ($this->ngay_dat_hang) {
            $orderDate = is_string($this->ngay_dat_hang)
                ? $this->ngay_dat_hang
                : $this->ngay_dat_hang->format('Y-m-d\TH:i:s');
        }

        $table = $this->relationLoaded('diningTable') ? $this->diningTable : $this->diningTable()->first();
        $dishes = $this->relationLoaded('dishes') ? $this->dishes : $this->dishes()->get();

        $items = $dishes->map(function ($dish) {
            $quantity = (int) ($dish->pivot?->so_luong ?? 0);
            $itemStatusRaw = $dish->pivot?->trang_thai_mon ?? 'Chờ chế biến';
            $itemStatusEnum = $itemStatusRaw instanceof OrderItemStatus
                ? $itemStatusRaw
                : (OrderItemStatus::tryFrom($itemStatusRaw) ?? OrderItemStatus::fromName((string) $itemStatusRaw));

            $itemStatusName = $itemStatusEnum?->name ?? 'PENDING';
            $itemStatusValue = $itemStatusEnum?->value ?? 'Chờ chế biến';

            return [
                'dishId' => (int) $dish->dishId,
                'dishName' => $dish->dishName,
                'quantity' => $quantity,
                'note' => $dish->pivot?->ghi_chu,
                'itemStatus' => $itemStatusName,
                'itemStatusName' => $itemStatusValue,
            ];
        });

        $waitingMinutes = 0;
        if ($this->ngay_dat_hang) {
            try {
                $waitingMinutes = max(0, (int) \Carbon\Carbon::parse($this->ngay_dat_hang)->diffInMinutes(now()));
            } catch (\Throwable $e) {
                $waitingMinutes = 0;
            }
        }

        $rawType = $this->loai_don_hang;
        $ftEnum = $rawType instanceof \App\Modules\Core\Enums\OrderFulfillmentType
            ? $rawType
            : ($rawType ? \App\Modules\Core\Enums\OrderFulfillmentType::fromName((string) $rawType) : null);
        $fulfillmentType = $ftEnum?->name ?? ($this->tableId ? 'DINE_IN' : 'DELIVERY');

        return [
            'orderId' => (int) $this->orderId,
            'orderDate' => $orderDate,
            'orderTime' => $orderDate,
            'waitingMinutes' => $waitingMinutes,
            'fulfillmentType' => $fulfillmentType,
            'tableId' => (int) $this->tableId,
            'tableName' => $table?->tableName ?? ($this->tableId ? ("Bàn " . $this->tableId) : 'Đơn Mang Đi'),
            'status' => $statusName,
            'orderStatus' => $statusName,
            'items' => $items,
        ];
    }
}

