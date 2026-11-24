<?php

namespace App\Modules\Reservation\Http\Resources\Admin;

use App\Modules\Core\Enums\OrderFulfillmentType;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Core\Enums\ReservationStatus;
use App\Modules\Core\Enums\TableStatus;
use App\Modules\Order\Models\Order;
use App\Modules\Reservation\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminTableResource extends JsonResource
{
    /**
     * Transform the resource into an array for Admin.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusName = $this->status instanceof TableStatus
            ? $this->status->name
            : (TableStatus::tryFrom($this->status)?->name ?? (string) $this->status);

        $activeOrder = Order::where('ma_ban', $this->tableId)
            ->where('loai_don_hang', OrderFulfillmentType::DINE_IN->value)
            ->whereNotIn('trang_thai', [
                OrderStatus::COMPLETED->value,
                OrderStatus::CANCELLED->value,
            ])
            ->latest('ma_don_hang')
            ->first();

        $activeOrderData = null;
        if ($activeOrder) {
            $oStatus = $activeOrder->status instanceof OrderStatus
                ? $activeOrder->status->name
                : (OrderStatus::tryFrom($activeOrder->status)?->name ?? (string) $activeOrder->status);
            $activeOrderData = [
                'orderId' => (int) $activeOrder->orderId,
                'qrToken' => $activeOrder->ma_truy_cap_ban,
                'qrCodeToken' => $activeOrder->ma_truy_cap_ban,
                'status' => $oStatus,
                'totalAmount' => (float) $activeOrder->totalAmount,
            ];
        }

        $upcomingRes = Reservation::where('ma_ban', $this->tableId)
            ->where(function ($q) {
                $q->whereIn('trang_thai', [
                    ReservationStatus::PENDING->value,
                    ReservationStatus::CONFIRMED->value,
                ])->orWhere(function ($depositQ) {
                    $depositQ->where('trang_thai', ReservationStatus::PENDING_DEPOSIT->value)
                        ->where('han_chot_coc', '>', now());
                });
            })
            ->whereBetween('thoi_gian', [now()->subMinutes(59), now()->addMinutes(119)])
            ->orderBy('thoi_gian')
            ->first();

        $upcomingReservationData = null;
        if ($upcomingRes) {
            $rStatus = $upcomingRes->trang_thai instanceof ReservationStatus
                ? $upcomingRes->trang_thai->name
                : (ReservationStatus::tryFrom((string) $upcomingRes->trang_thai)?->name ?? (string) $upcomingRes->trang_thai);
            $upcomingReservationData = [
                'reservationId' => (int) $upcomingRes->ma_dat_ban,
                'status' => $rStatus,
                'reservationTime' => Carbon::parse($upcomingRes->thoi_gian)->toIso8601String(),
                'timeFormatted' => Carbon::parse($upcomingRes->thoi_gian)->format('H:i'),
                'guestCount' => (int) $upcomingRes->so_luong_khach,
            ];
        }

        return [
            'tableId' => (int) $this->tableId,
            'tableName' => $this->tableName,
            'capacity' => (int) $this->capacity,
            'status' => $statusName,
            'location' => $this->location,
            'activeOrder' => $activeOrderData,
            'upcomingReservation' => $upcomingReservationData,
        ];
    }
}

