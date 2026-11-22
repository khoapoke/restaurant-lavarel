<?php

namespace App\Modules\Order\Http\Resources\DineIn;

use App\Modules\Core\Enums\OrderItemStatus;
use App\Modules\Core\Enums\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DineInTrackingResource extends JsonResource
{
    /**
     * Transform the resource into an array for guest real-time tracking.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusEnum = $this->status instanceof OrderStatus
            ? $this->status
            : (OrderStatus::tryFrom($this->status) ?? OrderStatus::fromName((string) $this->status));

        $statusName = $statusEnum?->name ?? (string) $this->status;
        $statusValue = $statusEnum?->value ?? (string) $this->status;

        $table = $this->relationLoaded('diningTable') ? $this->diningTable : $this->diningTable()->first();
        $dishes = $this->relationLoaded('dishes') ? $this->dishes : $this->dishes()->get();

        $items = $dishes->map(function ($dish) {
            $quantity = (int) ($dish->pivot?->so_luong ?? 0);
            $unitPrice = (float) ($dish->pivot?->don_gia ?? $dish->price ?? 0);
            $subTotal = round($quantity * $unitPrice, 2);

            $itemStatusRaw = $dish->pivot?->trang_thai_mon ?? 'Chờ chế biến';
            $itemStatusEnum = $itemStatusRaw instanceof OrderItemStatus
                ? $itemStatusRaw
                : (OrderItemStatus::tryFrom($itemStatusRaw) ?? OrderItemStatus::fromName((string) $itemStatusRaw));

            $itemStatusName = $itemStatusEnum?->name ?? 'PENDING';
            $itemStatusValue = $itemStatusEnum?->value ?? 'Chờ chế biến';

            return [
                'dishId' => (int) $dish->dishId,
                'dishName' => $dish->dishName,
                'imageUrl' => $dish->imageUrl,
                'quantity' => $quantity,
                'unitPrice' => $unitPrice,
                'subTotal' => $subTotal,
                'note' => $dish->pivot?->ghi_chu,
                'itemStatus' => $itemStatusName,
                'itemStatusName' => $itemStatusValue,
            ];
        });

        return [
            'orderId' => (int) $this->orderId,
            'tableId' => (int) $this->tableId,
            'tableName' => $table?->tableName ?? ("Bàn " . $this->tableId),
            'status' => $statusName,
            'statusName' => $statusValue,
            'totalAmount' => (float) $this->totalAmount,
            'items' => $items,
        ];
    }
}

