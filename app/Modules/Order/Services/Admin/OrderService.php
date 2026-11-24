<?php

namespace App\Modules\Order\Services\Admin;

use App\Modules\Core\Enums\OrderFulfillmentType;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Core\Enums\PaymentMethod;
use App\Modules\Core\Enums\PaymentStatus;
use App\Modules\Core\Enums\TableStatus;
use App\Modules\Order\Models\Order;
use App\Modules\Reservation\Models\DiningTable;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class OrderService
{
    /**
     * Get paginated orders list with search and status filters (ORD-07).
     *
     * @param array<string, mixed> $params
     * @return LengthAwarePaginator
     */
    public function getOrders(array $params = []): LengthAwarePaginator
    {
        $query = Order::with(['dishes', 'payment', 'account.userProfile', 'diningTable']);

        // Filter by status if provided (support English enum key or Vietnamese value)
        if (!empty($params['status'])) {
            $statusInput = trim((string) $params['status']);
            $matchedStatus = OrderStatus::fromName($statusInput);
            if ($matchedStatus) {
                $query->where('trang_thai', $matchedStatus->value);
            }
        }

        // Filter by fulfillmentType (DELIVERY, PICKUP, DINE_IN)
        if (!empty($params['fulfillmentType'])) {
            $ftInput = strtoupper(trim((string) $params['fulfillmentType']));
            $matchedFt = OrderFulfillmentType::fromName($ftInput);
            if ($matchedFt) {
                $query->where(function ($q) use ($matchedFt, $ftInput) {
                    $q->where('loai_don_hang', $matchedFt->value);
                    if ($ftInput === 'DINE_IN') {
                        $q->orWhereNotNull('ma_ban')->orWhere('dia_chi_giao_hang', 'LIKE', 'Tại bàn%');
                    } elseif ($ftInput === 'PICKUP') {
                        $q->orWhere('dia_chi_giao_hang', 'LIKE', '[PICKUP]%');
                    } elseif ($ftInput === 'DELIVERY') {
                        $q->orWhere(function ($sub) {
                            $sub->whereNull('ma_ban')
                                ->where('dia_chi_giao_hang', 'LIKE', '[DELIVERY]%');
                        });
                    }
                });
            }
        }

        // Filter by date (YYYY-MM-DD)
        if (!empty($params['date'])) {
            $query->whereDate('ngay_dat_hang', trim((string) $params['date']));
        }

        // Search by orderId, recipient address, customer username, or customer full name/phone
        if (!empty($params['search'])) {
            $search = trim((string) $params['search']);
            $query->where(function ($q) use ($search) {
                if (is_numeric($search)) {
                    $q->orWhere('ma_don_hang', (int) $search);
                }
                $q->orWhere('dia_chi_giao_hang', 'LIKE', "%{$search}%")
                    ->orWhereHas('account', function ($sub) use ($search) {
                        $sub->where('ten_dang_nhap', 'LIKE', "%{$search}%")
                            ->orWhereHas('userProfile', function ($pSub) use ($search) {
                                $pSub->where('ho_ten', 'LIKE', "%{$search}%")
                                    ->orWhere('so_dien_thoai', 'LIKE', "%{$search}%");
                            });
                    });
            });
        }

        $query->orderByDesc('ma_don_hang');

        $perPage = (int) ($params['perPage'] ?? 10);
        return $query->paginate($perPage);
    }

    /**
     * Get order details by ID for Admin.
     *
     * @param int $orderId
     * @return Order
     * @throws HttpException
     */
    public function getOrderDetail(int $orderId): Order
    {
        $order = Order::with(['dishes', 'payment', 'account.userProfile'])
            ->where('ma_don_hang', $orderId)
            ->first();

        if (!$order) {
            throw new HttpException(404, 'Order not found');
        }

        return $order;
    }

    /**
     * Update order status sequentially according to State Machine (ORD-08 -> ORD-11).
     *
     * @param int $orderId
     * @param string $targetStatusInput
     * @return array<string, mixed>
     * @throws HttpException
     */
    public function updateStatus(int $orderId, string $targetStatusInput): array
    {
        $order = Order::with('payment')
            ->where('ma_don_hang', $orderId)
            ->first();

        if (!$order) {
            throw new HttpException(404, 'Order not found');
        }

        $targetStatus = OrderStatus::fromName($targetStatusInput);
        if (!$targetStatus) {
            throw new HttpException(400, "Invalid target status: {$targetStatusInput}");
        }

        $currentStatus = $order->trang_thai instanceof OrderStatus
            ? $order->trang_thai
            : OrderStatus::fromName((string) $order->trang_thai);

        if (!$currentStatus) {
            throw new HttpException(400, 'Current order status is invalid');
        }

        // Validate state machine transition
        if (!$currentStatus->canTransitionTo($targetStatus)) {
            throw new HttpException(400, "Invalid status transition from {$currentStatus->name} to {$targetStatus->name}");
        }

        // ORD-11: Thống nhất 1 quy tắc thủ công duy nhất cho mọi phương thức (CASH, QR, Online & Dine-in)
        // Bắt buộc Thu ngân / Admin / Staff phải bấm xác nhận đã nhận tiền (PAID) trước khi hoàn tất đơn có giá trị > 0đ
        if ($targetStatus === OrderStatus::COMPLETED) {
            $payment = $order->payment;
            $orderTotal = (float) $order->tong_tien;

            if ($orderTotal > 0) {
                $pStatus = $payment?->trang_thai instanceof PaymentStatus
                    ? $payment->trang_thai
                    : ($payment ? PaymentStatus::tryFrom((string) $payment->trang_thai) : null);

                if (!$payment || $pStatus !== PaymentStatus::PAID) {
                    throw new HttpException(
                        400,
                        'Đơn hàng chưa được xác nhận thanh toán. Vui lòng kiểm tra và xác nhận đã nhận tiền trước khi hoàn tất đơn.'
                    );
                }

                if (abs((float) $payment->so_tien - $orderTotal) >= 0.01) {
                    $payment->so_tien = $orderTotal;
                    $payment->save();
                }
            }
        }

        $previousStatusName = $currentStatus->name;
        $order->trang_thai = $targetStatus;
        $order->save();

        // Release dining table & sync active reservation if dine-in order is COMPLETED or CANCELLED
        if (in_array($targetStatus, [OrderStatus::COMPLETED, OrderStatus::CANCELLED], true) && $order->ma_ban) {
            DiningTable::where('ma_ban', $order->ma_ban)->update(['trang_thai' => TableStatus::AVAILABLE->value]);
            \App\Modules\Reservation\Models\Reservation::where('ma_ban', $order->ma_ban)
                ->where('trang_thai', \App\Modules\Core\Enums\ReservationStatus::OCCUPIED->value)
                ->update([
                    'trang_thai' => $targetStatus === OrderStatus::COMPLETED
                        ? \App\Modules\Core\Enums\ReservationStatus::COMPLETED->value
                        : \App\Modules\Core\Enums\ReservationStatus::CANCELLED->value,
                ]);
        }

        return [
            'orderId' => (int) $order->orderId,
            'previousStatus' => $previousStatusName,
            'currentStatus' => $targetStatus->name,
        ];
    }

    /**
     * Admin cancels order with optional reason (ORD-12).
     *
     * @param int $orderId
     * @param string|null $cancelReason
     * @return array<string, mixed>
     * @throws HttpException
     */
    public function cancelOrder(int $orderId, ?string $cancelReason = null): array
    {
        $order = Order::with('payment')
            ->where('ma_don_hang', $orderId)
            ->first();

        if (!$order) {
            throw new HttpException(404, 'Order not found');
        }

        $currentStatus = $order->trang_thai instanceof OrderStatus
            ? $order->trang_thai
            : OrderStatus::fromName((string) $order->trang_thai);

        if (!$currentStatus || !$currentStatus->canTransitionTo(OrderStatus::CANCELLED)) {
            $prevName = $currentStatus?->name ?? 'UNKNOWN';
            throw new HttpException(400, "Invalid status transition from {$prevName} to CANCELLED");
        }

        $order->trang_thai = OrderStatus::CANCELLED;
        $order->save();

        // Release dining table & sync active reservation if table is attached
        if ($order->ma_ban) {
            DiningTable::where('ma_ban', $order->ma_ban)->update(['trang_thai' => TableStatus::AVAILABLE->value]);
            \App\Modules\Reservation\Models\Reservation::where('ma_ban', $order->ma_ban)
                ->where('trang_thai', \App\Modules\Core\Enums\ReservationStatus::OCCUPIED->value)
                ->update([
                    'trang_thai' => \App\Modules\Core\Enums\ReservationStatus::CANCELLED->value,
                ]);
        }

        if ($order->payment && $cancelReason) {
            $order->payment->ly_do_hoan_tien = $cancelReason;
            $order->payment->save();
        }

        return [
            'orderId' => (int) $order->orderId,
            'status' => 'CANCELLED',
        ];
    }

    /**
     * Staff/Admin opens a dining table and generates a dine-in order with QR token (ORD-DINE-01).
     * Idempotent: if an active dine-in order already exists for this table, returns it directly.
     *
     * @param int $tableId
     * @param int|null $guestCount
     * @param int $staffId
     * @return Order
     * @throws HttpException
     */
    public function openDineInTable(int $tableId, ?int $guestCount, int $staffId): Order
    {
        return DB::transaction(function () use ($tableId, $guestCount, $staffId) {
            $table = DiningTable::find($tableId);
            if (!$table) {
                throw new HttpException(404, 'Bàn ăn không tồn tại trong hệ thống.');
            }

            if ($table->trang_thai === TableStatus::MAINTENANCE) {
                throw new HttpException(400, 'Bàn ăn hiện đang bảo trì, không thể mở phục vụ.');
            }

            // Check if table already has an active dine-in order -> return it idempotently
            $activeOrder = Order::where('ma_ban', $tableId)
                ->where('loai_don_hang', OrderFulfillmentType::DINE_IN->value)
                ->whereNotIn('trang_thai', [OrderStatus::COMPLETED->value, OrderStatus::CANCELLED->value])
                ->latest('ma_don_hang')
                ->first();

            if ($activeOrder) {
                if ($table->trang_thai !== TableStatus::OCCUPIED) {
                    $table->trang_thai = TableStatus::OCCUPIED;
                    $table->save();
                }
                if (empty($activeOrder->ma_truy_cap_ban)) {
                    $activeOrder->ma_truy_cap_ban = bin2hex(random_bytes(16));
                    $activeOrder->save();
                }
                return $activeOrder->load('diningTable');
            }

            // Chặn mở bàn vãng lai nếu bàn đang có đơn đặt bàn (PENDING / PENDING_DEPOSIT / CONFIRMED) trong vòng 2 tiếng tới
            $windowStart = now()->subMinutes(59);
            $windowEnd = now()->addMinutes(119);
            $imminentReservation = \App\Modules\Reservation\Models\Reservation::where('ma_ban', $tableId)
                ->where(function ($q) {
                    $q->whereIn('trang_thai', [
                        \App\Modules\Core\Enums\ReservationStatus::PENDING->value,
                        \App\Modules\Core\Enums\ReservationStatus::CONFIRMED->value,
                    ])->orWhere(function ($depositQ) {
                        $depositQ->where('trang_thai', \App\Modules\Core\Enums\ReservationStatus::PENDING_DEPOSIT->value)
                            ->where('han_chot_coc', '>', now());
                    });
                })
                ->whereBetween('thoi_gian', [$windowStart, $windowEnd])
                ->orderBy('thoi_gian')
                ->first();

            if ($imminentReservation) {
                $resStatus = $imminentReservation->trang_thai instanceof \App\Modules\Core\Enums\ReservationStatus
                    ? $imminentReservation->trang_thai
                    : \App\Modules\Core\Enums\ReservationStatus::tryFrom((string) $imminentReservation->trang_thai);
                $statusLabel = match ($resStatus) {
                    \App\Modules\Core\Enums\ReservationStatus::CONFIRMED => 'đã duyệt giữ chỗ',
                    \App\Modules\Core\Enums\ReservationStatus::PENDING_DEPOSIT => 'đang chờ thanh toán cọc',
                    default => 'đang chờ duyệt',
                };
                $timeStr = \Carbon\Carbon::parse($imminentReservation->thoi_gian)->format('H:i d/m/Y');

                throw new HttpException(
                    409,
                    "Không thể mở bàn vãng lai! Bàn này đang có đơn đặt bàn #{$imminentReservation->ma_dat_ban} ({$statusLabel}) lúc {$timeStr}. Vui lòng vào Quản lý Đặt bàn để xử lý (Duyệt/Đổi bàn/Từ chối) trước."
                );
            }

            if ($table->trang_thai === TableStatus::RESERVED) {
                throw new HttpException(
                    409,
                    'Bàn này đang ở trạng thái Đã đặt trước (RESERVED). Nếu khách đặt bàn đã đến, vui lòng bấm "Vào bàn" tại màn hình Quản lý Đặt bàn.'
                );
            }

            // Update table status to OCCUPIED
            $table->trang_thai = TableStatus::OCCUPIED;
            $table->save();

            // Generate secure unique 32-char hex token
            $qrToken = bin2hex(random_bytes(16));

            // Create Order
            $order = Order::create([
                'ngay_dat_hang' => now(),
                'tong_tien' => 0,
                'trang_thai' => OrderStatus::CONFIRMED,
                'dia_chi_giao_hang' => 'Tại bàn: ' . ($table->tableName ?? $table->ten_ban),
                'ma_tai_khoan' => $staffId,
                'ma_ban' => $tableId,
                'loai_don_hang' => OrderFulfillmentType::DINE_IN,
                'ma_truy_cap_ban' => $qrToken,
            ]);

            \App\Modules\Payment\Models\Payment::create([
                'so_tien' => 0,
                'phuong_thuc' => PaymentMethod::CASH,
                'trang_thai' => PaymentStatus::UNPAID,
                'ma_don_hang' => $order->ma_don_hang,
                'ma_giao_dich' => 'DINEIN-' . $order->ma_don_hang,
            ]);

            return $order->load('diningTable');
        });
    }

    /**
     * Staff/Admin confirms payment received for order (ORD-13).
     *
     * @param int $orderId
     * @param string|null $note
     * @param int|null $staffId
     * @return array<string, mixed>
     * @throws HttpException
     */
    public function confirmPayment(int $orderId, ?string $note = null, ?int $staffId = null): array
    {
        $order = Order::with('payment')
            ->where('ma_don_hang', $orderId)
            ->first();

        if (!$order) {
            throw new HttpException(404, 'Order not found');
        }

        if ($order->trang_thai === OrderStatus::CANCELLED) {
            throw new HttpException(400, 'Không thể xác nhận thanh toán cho đơn hàng đã hủy.');
        }

        $payment = $order->payment;
        if ($payment && $payment->trang_thai === PaymentStatus::REFUNDED) {
            throw new HttpException(400, 'Cannot confirm a refunded payment');
        }

        if (!$payment) {
            $payment = \App\Modules\Payment\Models\Payment::create([
                'so_tien' => (float) $order->tong_tien,
                'phuong_thuc' => $order->ma_ban ? PaymentMethod::CASH : PaymentMethod::BANK_TRANSFER_QR,
                'trang_thai' => PaymentStatus::PAID,
                'ma_don_hang' => $order->ma_don_hang,
                'ma_giao_dich' => 'MANUAL-' . strtoupper(uniqid()),
            ]);
        } else {
            $payment->so_tien = (float) $order->tong_tien;
            $payment->trang_thai = PaymentStatus::PAID;
            if (empty($payment->ma_giao_dich)) {
                $payment->ma_giao_dich = 'MANUAL-' . strtoupper(uniqid());
            }
        }

        $payment->log_callback = json_encode([
            'type' => 'manual_confirmation',
            'confirmed_by' => $staffId ? "staff_{$staffId}" : 'staff_or_admin',
            'note' => $note ?? 'Confirmed manually by restaurant staff',
            'time' => now()->toIso8601String(),
        ]);
        $payment->save();

        if ($order->trang_thai === OrderStatus::PENDING_CONFIRMATION) {
            $order->trang_thai = OrderStatus::CONFIRMED;
            $order->save();
        }

        return [
            'orderId' => (int) $order->orderId,
            'paymentId' => (int) $payment->paymentId,
            'paymentStatus' => 'PAID',
            'orderStatus' => $order->trang_thai instanceof OrderStatus ? $order->trang_thai->name : (string) $order->trang_thai,
            'amount' => (float) $payment->so_tien,
        ];
    }
}

