<?php

namespace App\Modules\Order\Services\Customer;

use App\Modules\Core\Enums\OrderFulfillmentType;
use App\Modules\Core\Enums\OrderItemStatus;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Core\Enums\PaymentMethod;
use App\Modules\Core\Enums\PaymentStatus;
use App\Modules\Cart\Models\Cart;
use App\Modules\Menu\Models\Dish;
use App\Modules\Order\Models\Order;
use App\Modules\Payment\Models\Payment;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;


class OrderService
{
    /**
     * Checkout active cart to create order (ORD-01, ORD-02, ORD-03).
     *
     * @param int $accountId
     * @param array<string, mixed> $data
     * @return Order
     * @throws HttpException
     */
    public function checkout(int $accountId, array $data): Order
    {
        $lock = Cache::lock("lock:order:checkout:{$accountId}", 10);

        try {
            return $lock->block(5, function () use ($accountId, $data) {
                return DB::transaction(function () use ($accountId, $data) {
                    // STEP 1: Khóa bản ghi Giỏ hàng để chống Race Condition (Double-click Checkout)
                    $cart = Cart::with('dishes')
                        ->where('ma_tai_khoan', $accountId)
                        ->lockForUpdate()
                        ->first();

                    if (!$cart || $cart->dishes->isEmpty()) {
                        throw new HttpException(400, 'Cannot checkout an empty cart');
                    }

                    // STEP 2: Kiểm tra lại trạng thái từng món & Tính tổng tiền kèm Snapshot Đơn giá
                    $totalAmount = 0.0;
                    $orderPivotData = [];

                    foreach ($cart->dishes as $dish) {
                        if (!$dish->isAvailable || !$dish->isVisible || $dish->isDeleted) {
                            throw new HttpException(400, "Dish '{$dish->dishName}' has just sold out");
                        }

                        $qty = (int) $dish->pivot->so_luong;
                        if ($qty <= 0) {
                            continue;
                        }

                        $unitPrice = (float) $dish->gia_tien; // Chốt cứng đơn giá tại thời điểm đặt
                        $totalAmount += ($unitPrice * $qty);

                        $orderPivotData[$dish->ma_mon_an] = [
                            'so_luong' => $qty,
                            'don_gia' => $unitPrice,
                        ];
                    }

                    if (empty($orderPivotData)) {
                        throw new HttpException(400, 'Cannot checkout an empty cart');
                    }

                    // STEP 3: Chuẩn hóa chuỗi địa chỉ nhận hàng theo Hình thức nhận (ORD-01, ORD-02)
                    $fulfillmentType = $data['fulfillmentType'] ?? 'DELIVERY';
                    $recipientName = trim($data['recipientName'] ?? '');
                    $recipientPhone = trim($data['recipientPhone'] ?? '');
                    $orderNote = trim($data['orderNote'] ?? '');

                    if ($fulfillmentType === 'PICKUP') {
                        $shippingAddress = "[PICKUP] Nhận tại nhà hàng - KH: {$recipientName} - SĐT: {$recipientPhone}";
                    } else {
                        $address = trim($data['shippingAddress'] ?? '');
                        $shippingAddress = "[DELIVERY] {$recipientName} - {$recipientPhone} | {$address}";
                    }

                    if (!empty($orderNote)) {
                        $shippingAddress .= " | Note: {$orderNote}";
                    }

                    // STEP 4: Tạo bản ghi DON_HANG
                    $ftEnum = $fulfillmentType === 'PICKUP'
                        ? OrderFulfillmentType::PICKUP
                        : OrderFulfillmentType::DELIVERY;

                    $order = Order::create([
                        'ngay_dat_hang' => now(),
                        'tong_tien' => $totalAmount,
                        'trang_thai' => OrderStatus::PENDING_CONFIRMATION,
                        'dia_chi_giao_hang' => $shippingAddress,
                        'ma_tai_khoan' => $accountId,
                        'loai_don_hang' => $ftEnum,
                    ]);

                    // STEP 5: Chèn toàn bộ chi tiết món vào CHI_TIET_DON_HANG qua hàm attach()
                    $order->dishes()->attach($orderPivotData);

                    // STEP 6: Khởi tạo bản ghi THANH_TOAN (1-1 với DON_HANG) (ORD-03)
                    $paymentMethodInput = $data['paymentMethod'] ?? 'CASH';
                    $paymentMethod = match ($paymentMethodInput) {
                        'BANK_TRANSFER_QR', PaymentMethod::BANK_TRANSFER_QR->value => PaymentMethod::BANK_TRANSFER_QR,
                        'CASH', PaymentMethod::CASH->value => PaymentMethod::CASH,
                        default => PaymentMethod::CASH,
                    };

                    $transactionCode = null;
                    if ($paymentMethod === PaymentMethod::CASH) {
                        $transactionCode = 'CASH-' . $order->ma_don_hang;
                    }

                    Payment::create([
                        'so_tien' => $totalAmount,
                        'phuong_thuc' => $paymentMethod,
                        'trang_thai' => PaymentStatus::UNPAID,
                        'ma_don_hang' => $order->ma_don_hang,
                        'ma_giao_dich' => $transactionCode,
                    ]);

                    // STEP 7: Làm rỗng bảng MON_AN_GIO_HANG của khách
                    $cart->dishes()->detach();

                    // STEP 8: Real-time Graph Sync sang Neo4j (non-blocking)
                    try {
                        $itemsForGraph = [];
                        foreach ($orderPivotData as $dId => $pivotVal) {
                            $itemsForGraph[] = [
                                'dishId' => (int) $dId,
                                'quantity' => (int) ($pivotVal['so_luong'] ?? 1),
                                'price' => (float) ($pivotVal['don_gia'] ?? 0),
                            ];
                        }
                        app(\App\Modules\Recommendation\Services\DishRecommendationService::class)->recordOrder(
                            (int) $order->ma_don_hang,
                            (int) $accountId,
                            $itemsForGraph,
                            now()->toIso8601String(),
                            (float) $totalAmount
                        );
                    } catch (\Throwable $graphEx) {
                        \Illuminate\Support\Facades\Log::warning('Graph sync failed for order: ' . $graphEx->getMessage());
                    }

                    return $order->load(['dishes', 'payment']);
                });
            });
        } catch (LockTimeoutException $e) {
            throw new HttpException(429, 'Order is currently being processed. Please wait a moment.');
        }
    }

    /**
     * Get paginated customer order history with status filter (ORD-04).
     *
     * @param int $accountId
     * @param array<string, mixed> $params
     * @return LengthAwarePaginator
     */
    public function getCustomerOrders(int $accountId, array $params = []): LengthAwarePaginator
    {
        $query = Order::with(['dishes', 'payment'])
            ->where('ma_tai_khoan', $accountId);

        // Filter by status if provided (support English enum key or Vietnamese value)
        if (!empty($params['status'])) {
            $statusInput = trim($params['status']);
            $matchedStatus = null;
            foreach (OrderStatus::cases() as $case) {
                if ($case->name === $statusInput || $case->value === $statusInput) {
                    $matchedStatus = $case;
                    break;
                }
            }
            if ($matchedStatus) {
                $query->where('trang_thai', $matchedStatus->value);
            }
        }

        $query->orderByDesc('ma_don_hang');

        $perPage = (int) ($params['perPage'] ?? 10);
        return $query->paginate($perPage);
    }

    /**
     * Get detailed order by ID belonging to customer (ORD-05).
     *
     * @param int $accountId
     * @param int $orderId
     * @return Order
     * @throws HttpException
     */
    public function getCustomerOrderDetail(int $accountId, int $orderId): Order
    {
        $order = Order::with(['dishes', 'payment'])
            ->where('ma_don_hang', $orderId)
            ->where('ma_tai_khoan', $accountId)
            ->first();

        if (!$order) {
            throw new HttpException(404, 'Order not found');
        }

        return $order;
    }

    /**
     * Customer cancels order (ORD-06). Only allowed when status is PENDING_CONFIRMATION.
     *
     * @param int $accountId
     * @param int $orderId
     * @param string|null $cancelReason
     * @return Order
     * @throws HttpException
     */
    public function cancelCustomerOrder(int $accountId, int $orderId, ?string $cancelReason = null): Order
    {
        $order = Order::with('payment')
            ->where('ma_don_hang', $orderId)
            ->where('ma_tai_khoan', $accountId)
            ->first();

        if (!$order) {
            throw new HttpException(404, 'Order not found');
        }

        // Quy tắc: Khách hàng chỉ có thể hủy đơn khi đơn hàng đang ở trạng thái PENDING_CONFIRMATION
        if ($order->trang_thai !== OrderStatus::PENDING_CONFIRMATION) {
            throw new HttpException(409, 'Order cannot be cancelled because it is already being prepared by the kitchen');
        }

        $order->trang_thai = OrderStatus::CANCELLED;
        $order->save();

        if ($order->payment && $cancelReason && empty($order->payment->ly_do_hoan_tien)) {
            $order->payment->ly_do_hoan_tien = $cancelReason;
            $order->payment->save();
        }

        return $order;
    }

    /**
     * Customer orders dishes via table QR access token (ORD-DINE-02).
     * Supports multiple ordering rounds, dish notes, and automatic total recalculation.
     *
     * @param string $qrToken
     * @param array<int, array{dishId: int, quantity: int, note?: string|null}> $items
     * @return Order
     * @throws HttpException
     */
    public function addDineInItems(string $qrToken, array $items): Order
    {
        return DB::transaction(function () use ($qrToken, $items) {
            $order = Order::with(['dishes', 'diningTable'])
                ->where('ma_truy_cap_ban', $qrToken)
                ->where('loai_don_hang', OrderFulfillmentType::DINE_IN->value)
                ->first();

            if (!$order) {
                throw new HttpException(404, 'Phiên bàn hoặc mã QR không tồn tại.');
            }

            $currentStatus = $order->trang_thai instanceof OrderStatus
                ? $order->trang_thai
                : OrderStatus::fromName((string) $order->trang_thai);

            if (in_array($currentStatus, [OrderStatus::COMPLETED, OrderStatus::CANCELLED], true)) {
                throw new HttpException(400, 'Đơn hàng tại bàn này đã kết thúc, không thể đặt thêm món.');
            }

            foreach ($items as $item) {
                $dishId = (int) $item['dishId'];
                $quantity = (int) $item['quantity'];
                $note = isset($item['note']) && trim($item['note']) !== '' ? trim($item['note']) : null;

                $dish = Dish::find($dishId);
                if (!$dish || !$dish->isAvailable || !$dish->isVisible || $dish->isDeleted) {
                    $dishName = $dish ? $dish->dishName : ("#" . $dishId);
                    throw new HttpException(422, "Món '{$dishName}' hiện đã hết hàng hoặc ngừng phục vụ.");
                }

                $existingPivot = DB::table('CHI_TIET_DON_HANG')
                    ->where('ma_don_hang', $order->ma_don_hang)
                    ->where('ma_mon_an', $dishId)
                    ->first();

                if ($existingPivot) {
                    $newQty = $existingPivot->so_luong + $quantity;
                    $combinedNote = $existingPivot->ghi_chu;
                    if ($note) {
                        $combinedNote = $combinedNote ? ($combinedNote . '; ' . $note) : $note;
                    }

                    DB::table('CHI_TIET_DON_HANG')
                        ->where('ma_don_hang', $order->ma_don_hang)
                        ->where('ma_mon_an', $dishId)
                        ->update([
                            'so_luong' => $newQty,
                            'ghi_chu' => $combinedNote,
                            'trang_thai_mon' => OrderItemStatus::PENDING->value,
                        ]);
                } else {
                    DB::table('CHI_TIET_DON_HANG')->insert([
                        'ma_don_hang' => $order->ma_don_hang,
                        'ma_mon_an' => $dishId,
                        'so_luong' => $quantity,
                        'don_gia' => $dish->gia_tien,
                        'ghi_chu' => $note,
                        'trang_thai_mon' => OrderItemStatus::PENDING->value,
                    ]);
                }
            }

            // Recalculate total amount
            $newTotal = DB::table('CHI_TIET_DON_HANG')
                ->where('ma_don_hang', $order->ma_don_hang)
                ->sum(DB::raw('so_luong * don_gia'));

            $order->tong_tien = (float) $newTotal;

            // Nếu khách gọi thêm món đợt mới khi đơn đã READY hoặc DELIVERING -> đưa về PREPARING để Bếp KDS nhận món mới
            if (in_array($currentStatus, [OrderStatus::READY, OrderStatus::DELIVERING], true)) {
                $order->trang_thai = OrderStatus::PREPARING;
            }
            $order->save();

            // Đồng bộ số tiền sang bảng THANH_TOAN (1-1 với DON_HANG) để Thu ngân & Báo cáo doanh thu chính xác 100%
            $payment = Payment::where('ma_don_hang', $order->ma_don_hang)->first();
            if ($payment) {
                $payment->so_tien = (float) $newTotal;
                $payment->save();
            } else {
                Payment::create([
                    'so_tien' => (float) $newTotal,
                    'phuong_thuc' => PaymentMethod::CASH,
                    'trang_thai' => PaymentStatus::UNPAID,
                    'ma_don_hang' => $order->ma_don_hang,
                    'ma_giao_dich' => 'DINEIN-' . $order->ma_don_hang,
                ]);
            }

            return $order->fresh(['dishes', 'diningTable', 'payment']);
        });
    }

    /**
     * Customer views real-time order and dish status via table QR token (ORD-DINE-03).
     *
     * @param string $qrToken
     * @return Order
     * @throws HttpException
     */
    public function getDineInTracking(string $qrToken): Order
    {
        $order = Order::with(['dishes', 'diningTable'])
            ->where('ma_truy_cap_ban', $qrToken)
            ->first();

        if (!$order) {
            throw new HttpException(404, 'Mã QR bàn không hợp lệ hoặc không tìm thấy đơn hàng.');
        }

        return $order;
    }
}


