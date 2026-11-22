<?php

namespace App\Modules\Order\Http\Resources\DineIn;

use App\Modules\Core\Enums\OrderStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class DineInOpenTableResource extends JsonResource
{
    /**
     * Transform the resource into an array for waiter after opening a table.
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
        $qrToken = $this->ma_truy_cap_ban;
        $frontendUrl = env('FRONTEND_URL', config('app.url', 'http://localhost:3000'));
        $qrUrl = rtrim($frontendUrl, '/') . '/dine-in/' . $qrToken;

        return [
            'orderId' => (int) $this->orderId,
            'tableId' => (int) $this->tableId,
            'tableName' => $table?->tableName ?? ("Bàn " . $this->tableId),
            'qrToken' => $qrToken,
            'qrUrl' => $qrUrl,
            'status' => $statusName,
            'orderDate' => $orderDate,
        ];
    }
}

