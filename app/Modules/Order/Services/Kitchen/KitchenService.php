<?php

namespace App\Modules\Order\Services\Kitchen;

use App\Modules\Core\Enums\OrderItemStatus;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Order\Models\Order;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class KitchenService
{
    /**
     * Get list of active orders for Kitchen Display System (KDS) (KTC-01).
     * Ordered by oldest first (FIFO).
     *
     * @return Collection<int, Order>
     */
    public function getActiveOrders(): Collection
    {
        return Order::with(['dishes', 'diningTable'])
            ->whereHas('dishes')
            ->whereIn('trang_thai', [
                OrderStatus::CONFIRMED->value,
                OrderStatus::PREPARING->value,
                OrderStatus::READY->value,
            ])
            ->orderBy('ngay_dat_hang', 'asc')
            ->get();
    }

    /**
     * Kitchen chef updates preparation status for a specific dish in an order (KTC-02).
     * Automatically synchronizes overall order status.
     *
     * @param int $orderId
     * @param int $dishId
     * @param string $statusInput
     * @return array<string, mixed>
     * @throws HttpException
     */
    public function updateItemStatus(int $orderId, int $dishId, string $statusInput): array
    {
        return DB::transaction(function () use ($orderId, $dishId, $statusInput) {
            $order = Order::where('ma_don_hang', $orderId)->first();
            if (!$order) {
                throw new HttpException(404, 'Đơn hàng không tồn tại.');
            }

            $targetStatus = OrderItemStatus::fromName($statusInput);
            if (!$targetStatus) {
                throw new HttpException(400, "Trạng thái món không hợp lệ: {$statusInput}");
            }

            $pivot = DB::table('CHI_TIET_DON_HANG')
                ->where('ma_don_hang', $orderId)
                ->where('ma_mon_an', $dishId)
                ->first();

            if (!$pivot) {
                throw new HttpException(404, 'Món ăn không tồn tại trong đơn hàng này.');
            }

            // Update item status in pivot table
            DB::table('CHI_TIET_DON_HANG')
                ->where('ma_don_hang', $orderId)
                ->where('ma_mon_an', $dishId)
                ->update(['trang_thai_mon' => $targetStatus->value]);

            // Automatic Order FSM synchronization
            $allStatuses = DB::table('CHI_TIET_DON_HANG')
                ->where('ma_don_hang', $orderId)
                ->pluck('trang_thai_mon')
                ->toArray();

            $hasCooking = in_array(OrderItemStatus::COOKING->value, $allStatuses, true);
            $allServed = !empty($allStatuses) && collect($allStatuses)->every(function ($s) {
                return $s === OrderItemStatus::SERVED->value;
            });
            $allReadyOrServed = !empty($allStatuses) && collect($allStatuses)->every(function ($s) {
                return in_array($s, [OrderItemStatus::READY->value, OrderItemStatus::SERVED->value], true);
            });

            if ($allServed) {
                if (!in_array($order->trang_thai, [OrderStatus::DELIVERING, OrderStatus::COMPLETED, OrderStatus::CANCELLED], true)) {
                    $order->trang_thai = OrderStatus::DELIVERING;
                    $order->save();
                }
            } elseif ($allReadyOrServed) {
                if ($order->trang_thai !== OrderStatus::READY) {
                    $order->trang_thai = OrderStatus::READY;
                    $order->save();
                }
            } elseif ($hasCooking) {
                if (in_array($order->trang_thai, [OrderStatus::CONFIRMED, OrderStatus::READY, OrderStatus::DELIVERING], true)) {
                    $order->trang_thai = OrderStatus::PREPARING;
                    $order->save();
                }
            }

            return [
                'orderId' => (int) $order->orderId,
                'dishId' => (int) $dishId,
                'itemStatus' => $targetStatus->name,
                'itemStatusName' => $targetStatus->value,
                'orderStatus' => $order->status->name,
            ];
        });
    }

    /**
     * Waiter marks dish as served to the table (KTC-03).
     *
     * @param int $orderId
     * @param int $dishId
     * @return array<string, mixed>
     */
    public function markItemServed(int $orderId, int $dishId): array
    {
        return $this->updateItemStatus($orderId, $dishId, OrderItemStatus::SERVED->name);
    }
}

