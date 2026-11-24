<?php

namespace App\Modules\Reservation\Services\Admin;

use App\Modules\Core\Enums\OrderFulfillmentType;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Core\Enums\PaymentMethod;
use App\Modules\Core\Enums\PaymentStatus;
use App\Modules\Core\Enums\ReservationStatus;
use App\Modules\Core\Enums\TableStatus;
use App\Modules\Order\Models\Order;
use App\Modules\Payment\Models\Payment;
use App\Modules\Reservation\Models\Reservation;
use Carbon\Carbon;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\HttpException;

class ReservationService
{
    private const CACHE_KEY_TIME_SLOTS = 'restaurant_time_slots_config';

    /**
     * Get configured time slots for reservations (BKG-07).
     *
     * @return array<string, mixed>
     */
    public function getTimeSlots(): array
    {
        return Cache::get(self::CACHE_KEY_TIME_SLOTS, [
            'openingTime' => '08:00',
            'closingTime' => '22:00',
            'slotDurationMinutes' => 120,
            'advanceNoticeMinutes' => 30,
            'specialRequestNoticeMinutes' => 120,
            'timeSlots' => [
                '09:00', '11:00', '13:00', '17:00', '19:00', '21:00'
            ],
        ]);
    }

    /**
     * Update configured time slots for reservations (BKG-07).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateTimeSlots(array $data): array
    {
        $current = $this->getTimeSlots();

        $updated = [
            'openingTime' => $data['openingTime'] ?? $current['openingTime'],
            'closingTime' => $data['closingTime'] ?? $current['closingTime'],
            'slotDurationMinutes' => isset($data['slotDurationMinutes']) ? (int) $data['slotDurationMinutes'] : $current['slotDurationMinutes'],
            'advanceNoticeMinutes' => isset($data['advanceNoticeMinutes']) ? (int) $data['advanceNoticeMinutes'] : $current['advanceNoticeMinutes'],
            'specialRequestNoticeMinutes' => isset($data['specialRequestNoticeMinutes']) ? (int) $data['specialRequestNoticeMinutes'] : $current['specialRequestNoticeMinutes'],
            'timeSlots' => $data['timeSlots'] ?? $current['timeSlots'],
        ];

        Cache::forever(self::CACHE_KEY_TIME_SLOTS, $updated);

        return $updated;
    }

    /**
     * Get paginated reservations list with search and filters (BKG-08).
     *
     * @param array<string, mixed> $params
     * @return LengthAwarePaginator
     */
    public function getReservations(array $params = []): LengthAwarePaginator
    {
        $query = Reservation::with(['diningTable', 'account.userProfile']);

        // Filter by status
        if (!empty($params['status'])) {
            $statusInput = trim((string) $params['status']);
            $matched = ReservationStatus::fromName($statusInput);
            if ($matched) {
                $query->where('trang_thai', $matched->value);
            }
        }

        // Filter by date (YYYY-MM-DD)
        if (!empty($params['date'])) {
            $query->whereDate('thoi_gian', trim((string) $params['date']));
        }

        // Filter by table ID
        if (!empty($params['tableId'])) {
            $query->where('ma_ban', (int) $params['tableId']);
        }

        // Search by customer name, username, phone or note
        if (!empty($params['search'])) {
            $search = trim((string) $params['search']);
            $query->where(function ($q) use ($search) {
                $q->where('ghi_chu', 'LIKE', "%{$search}%")
                  ->orWhereHas('account', function ($sub) use ($search) {
                      $sub->where('ten_dang_nhap', 'LIKE', "%{$search}%")
                          ->orWhereHas('userProfile', function ($pSub) use ($search) {
                              $pSub->where('ho_ten', 'LIKE', "%{$search}%")
                                   ->orWhere('so_dien_thoai', 'LIKE', "%{$search}%");
                          });
                  });
            });
        }

        $query->orderByDesc('thoi_gian');

        $perPage = (int) ($params['perPage'] ?? 10);
        return $query->paginate($perPage);
    }

    /**
     * Get reservation detail by ID.
     *
     * @param int $reservationId
     * @return Reservation
     * @throws HttpException
     */
    public function getReservation(int $reservationId): Reservation
    {
        $reservation = Reservation::with(['diningTable', 'account.userProfile'])
            ->where('ma_dat_ban', $reservationId)
            ->first();

        if (!$reservation) {
            throw new HttpException(404, 'Reservation not found');
        }

        return $reservation;
    }

    /**
     * Update reservation status and synchronize table status (BKG-09 -> BKG-12).
     *
     * @param int $reservationId
     * @param string $targetStatusInput
     * @param string|null $adminNote
     * @param int|null $newTableId
     * @param string|null $tableStatusInput
     * @return array<string, mixed>
     * @throws HttpException
     */
    public function updateStatus(
        int $reservationId,
        string $targetStatusInput,
        ?string $adminNote = null,
        ?int $newTableId = null,
        ?string $tableStatusInput = null
    ): array {
        $reservation = Reservation::with('diningTable')
            ->where('ma_dat_ban', $reservationId)
            ->first();

        if (!$reservation) {
            throw new HttpException(404, 'Reservation not found');
        }

        $targetStatus = ReservationStatus::fromName($targetStatusInput);
        if (!$targetStatus) {
            throw new HttpException(400, "Invalid target status: {$targetStatusInput}");
        }

        $oldTable = $reservation->diningTable;
        $oldTableId = $reservation->ma_ban ? (int) $reservation->ma_ban : null;

        // 1. Cập nhật đổi bàn ăn nếu có truyền newTableId
        if ($newTableId && $newTableId !== $oldTableId) {
            $newTable = \App\Modules\Reservation\Models\DiningTable::find($newTableId);
            if (!$newTable) {
                throw new HttpException(404, "Selected table #{$newTableId} not found");
            }
            if ($newTable->trang_thai === TableStatus::MAINTENANCE) {
                throw new HttpException(400, "Selected table #{$newTableId} is currently under maintenance");
            }
            $reservation->ma_ban = $newTableId;
            $table = $newTable;

            // Giải phóng bàn cũ nếu trước đó là RESERVED/OCCUPIED và không còn đơn CONFIRMED/OCCUPIED nào khác
            if ($oldTable && in_array($oldTable->trang_thai, [TableStatus::RESERVED, TableStatus::OCCUPIED])) {
                $hasOtherActive = Reservation::where('ma_ban', $oldTableId)
                    ->where('ma_dat_ban', '!=', $reservation->ma_dat_ban)
                    ->whereIn('trang_thai', [
                        ReservationStatus::CONFIRMED->value,
                        ReservationStatus::OCCUPIED->value,
                    ])
                    ->exists();
                if (!$hasOtherActive) {
                    $oldTable->trang_thai = TableStatus::AVAILABLE;
                    $oldTable->save();
                }
            }
        } else {
            $table = $oldTable;
        }

        // 2. Khi Admin duyệt đặt bàn (CONFIRMED)
        if ($targetStatus === ReservationStatus::CONFIRMED) {
            if (!$reservation->ma_ban) {
                throw new HttpException(422, 'Vui lòng chọn bàn ăn để duyệt đặt bàn');
            }

            $resTime = Carbon::parse($reservation->thoi_gian);
            $startTime = $resTime->copy()->subMinutes(119);
            $endTime = $resTime->copy()->addMinutes(119);
            $diffFromNow = now()->diffInMinutes($resTime, false);

            // Kiểm tra nếu bàn đang OCCUPIED (có khách vãng lai đang ngồi ăn) và giờ đặt nằm trong vòng ±119 phút so với hiện tại
            $hasActiveWalkInOrder = Order::where('ma_ban', $reservation->ma_ban)
                ->where('loai_don_hang', OrderFulfillmentType::DINE_IN->value)
                ->whereNotIn('trang_thai', [
                    OrderStatus::COMPLETED->value,
                    OrderStatus::CANCELLED->value,
                ])
                ->exists();

            if ((($table && $table->trang_thai === TableStatus::OCCUPIED) || $hasActiveWalkInOrder) && $diffFromNow <= 119 && $diffFromNow >= -119) {
                throw new HttpException(
                    409,
                    "Bàn #{$reservation->ma_ban} hiện đang có khách ngồi dùng bữa (OCCUPIED), không thể duyệt gán cho lịch đặt lúc " . $resTime->format('H:i d/m') . " (cách dưới 2 tiếng). Vui lòng chọn gán sang một bàn trống khác!"
                );
            }

            // Kiểm tra trùng khung giờ với lượt đặt CONFIRMED hoặc OCCUPIED khác
            $hasOverlappingConfirmed = Reservation::where('ma_ban', $reservation->ma_ban)
                ->where('ma_dat_ban', '!=', $reservation->ma_dat_ban)
                ->whereIn('trang_thai', [
                    ReservationStatus::CONFIRMED->value,
                    ReservationStatus::OCCUPIED->value,
                ])
                ->whereBetween('thoi_gian', [$startTime, $endTime])
                ->exists();

            if ($hasOverlappingConfirmed) {
                throw new HttpException(409, "Bàn #{$reservation->ma_ban} đã có lượt đặt bàn khác được xác nhận trong khoảng thời gian này");
            }

            // Đồng bộ trạng thái bàn sang RESERVED hoặc trạng thái chỉ định
            if ($table && $table->trang_thai !== TableStatus::MAINTENANCE) {
                if ($tableStatusInput) {
                    $matched = TableStatus::fromName($tableStatusInput);
                    if ($matched) {
                        $table->trang_thai = $matched;
                    }
                } elseif ($table->trang_thai !== TableStatus::OCCUPIED) {
                    $table->trang_thai = TableStatus::RESERVED;
                }
                $table->save();
            }
        }

        // 3. Khi khách đến nhận bàn (OCCUPIED) -> Tự động đồng bộ bàn ăn sang OCCUPIED & khởi tạo phiên DINE_IN + QR nếu chưa có
        $activeOrderData = null;
        if ($targetStatus === ReservationStatus::OCCUPIED) {
            if ($reservation->ma_ban) {
                $existingActiveOrder = Order::where('ma_ban', $reservation->ma_ban)
                    ->where('loai_don_hang', OrderFulfillmentType::DINE_IN->value)
                    ->whereNotIn('trang_thai', [
                        OrderStatus::COMPLETED->value,
                        OrderStatus::CANCELLED->value,
                    ])
                    ->latest('ma_don_hang')
                    ->first();

                // Nếu đơn đặt bàn này chưa ở trạng thái OCCUPIED mà bàn đã OCCUPIED hoặc đã có đơn DINE_IN của khách khác -> Chặn gộp nhầm đơn
                if ($reservation->trang_thai !== ReservationStatus::OCCUPIED && (($table && $table->trang_thai === TableStatus::OCCUPIED) || $existingActiveOrder)) {
                    throw new HttpException(
                        409,
                        "Bàn #{$reservation->ma_ban} hiện đang có khách khác ngồi dùng bữa chưa thanh toán. Vui lòng hoàn tất trả bàn đó hoặc đổi sang bàn trống khác trước khi cho khách nhận bàn!"
                    );
                }
            }

            if ($table && $table->trang_thai !== TableStatus::MAINTENANCE) {
                $table->trang_thai = TableStatus::OCCUPIED;
                $table->save();
            }

            if ($reservation->ma_ban) {
                $activeOrder = Order::where('ma_ban', $reservation->ma_ban)
                    ->where('loai_don_hang', OrderFulfillmentType::DINE_IN->value)
                    ->whereNotIn('trang_thai', [
                        OrderStatus::COMPLETED->value,
                        OrderStatus::CANCELLED->value,
                    ])
                    ->latest('ma_don_hang')
                    ->first();

                if (!$activeOrder) {
                    $qrToken = bin2hex(random_bytes(16));
                    $activeOrder = Order::create([
                        'ngay_dat_hang' => now(),
                        'tong_tien' => 0,
                        'trang_thai' => OrderStatus::CONFIRMED,
                        'dia_chi_giao_hang' => 'Tại bàn: ' . ($table?->tableName ?? $table?->ten_ban ?? ("Bàn #{$reservation->ma_ban}")),
                        'ma_tai_khoan' => $reservation->ma_tai_khoan,
                        'ma_ban' => $reservation->ma_ban,
                        'loai_don_hang' => OrderFulfillmentType::DINE_IN,
                        'ma_truy_cap_ban' => $qrToken,
                    ]);

                    Payment::create([
                        'so_tien' => 0,
                        'phuong_thuc' => PaymentMethod::CASH,
                        'trang_thai' => PaymentStatus::UNPAID,
                        'ma_don_hang' => $activeOrder->ma_don_hang,
                        'ma_giao_dich' => 'DINEIN-' . $activeOrder->ma_don_hang,
                    ]);
                }

                $activeOrderData = [
                    'orderId' => (int) $activeOrder->orderId,
                    'qrToken' => $activeOrder->ma_truy_cap_ban,
                    'qrCodeToken' => $activeOrder->ma_truy_cap_ban,
                ];
            }
        }

        // 4. Cập nhật trạng thái bàn nếu có yêu cầu trực tiếp
        if ($tableStatusInput && $table && $table->trang_thai !== TableStatus::MAINTENANCE) {
            $matchedTableStatus = TableStatus::fromName($tableStatusInput);
            if ($matchedTableStatus) {
                $table->trang_thai = $matchedTableStatus;
                $table->save();
            }
        }

        // 5. BKG-10, BKG-11, BKG-12: Khi chuyển sang REJECTED, CANCELLED, COMPLETED -> Kiểm tra đơn DINE_IN & Giải phóng bàn về AVAILABLE
        if (in_array($targetStatus, [
            ReservationStatus::REJECTED,
            ReservationStatus::CANCELLED,
            ReservationStatus::COMPLETED,
        ])) {
            if ($reservation->ma_ban) {
                $activeOrder = Order::with('payment')
                    ->where('ma_ban', $reservation->ma_ban)
                    ->where('loai_don_hang', OrderFulfillmentType::DINE_IN->value)
                    ->whereNotIn('trang_thai', [
                        OrderStatus::COMPLETED->value,
                        OrderStatus::CANCELLED->value,
                    ])
                    ->latest('ma_don_hang')
                    ->first();

                if ($activeOrder) {
                    if ((float) $activeOrder->tong_tien > 0 && $targetStatus === ReservationStatus::COMPLETED) {
                        $pStatus = $activeOrder->payment?->trang_thai instanceof PaymentStatus
                            ? $activeOrder->payment->trang_thai
                            : ($activeOrder->payment ? PaymentStatus::tryFrom((string) $activeOrder->payment->trang_thai) : null);
                        if ($pStatus !== PaymentStatus::PAID) {
                            throw new HttpException(
                                400,
                                "Bàn này đang có đơn gọi món #{$activeOrder->ma_don_hang} (" . number_format((float) $activeOrder->tong_tien, 0, ',', '.') . "đ) chưa thanh toán. Vui lòng hoàn tất thanh toán bên Quản lý Đơn hàng!"
                            );
                        }
                        $activeOrder->trang_thai = OrderStatus::COMPLETED;
                        $activeOrder->save();
                    } else {
                        // Đơn rỗng (0đ) hoặc hủy bàn -> tự động đóng phiên đơn rỗng
                        $activeOrder->trang_thai = $targetStatus === ReservationStatus::COMPLETED
                            ? OrderStatus::COMPLETED
                            : OrderStatus::CANCELLED;
                        $activeOrder->save();
                    }
                }
            }

            if ($table && $table->trang_thai !== TableStatus::MAINTENANCE) {
                // Kiểm tra xem bàn có còn lượt CONFIRMED hoặc OCCUPIED nào khác không
                $hasOtherActive = Reservation::where('ma_ban', $reservation->ma_ban)
                    ->where('ma_dat_ban', '!=', $reservation->ma_dat_ban)
                    ->whereIn('trang_thai', [
                        ReservationStatus::CONFIRMED->value,
                        ReservationStatus::OCCUPIED->value,
                    ])
                    ->whereDate('thoi_gian', Carbon::parse($reservation->thoi_gian)->toDateString())
                    ->exists();

                if (!$hasOtherActive) {
                    $table->trang_thai = TableStatus::AVAILABLE;
                    $table->save();
                }
            }
        }

        $reservation->trang_thai = $targetStatus;

        if ($adminNote) {
            $reservation->ghi_chu = $reservation->ghi_chu
                ? ($reservation->ghi_chu . ' | Admin: ' . $adminNote)
                : $adminNote;
        }

        $reservation->save();

        // Reload table status
        $tableStatusName = $table ? ($table->trang_thai instanceof TableStatus
            ? $table->trang_thai->name
            : (TableStatus::tryFrom($table->trang_thai)?->name ?? (string) $table->trang_thai)) : 'AVAILABLE';

        return [
            'reservationId' => (int) $reservation->reservationId,
            'status' => $targetStatus->name,
            'tableId' => (int) $reservation->ma_ban,
            'tableStatus' => $tableStatusName,
            'activeOrder' => $activeOrderData,
        ];
    }

    /**
     * Confirm received deposit manually by Admin/Staff (BKG-14).
     *
     * @param int $reservationId
     * @return Reservation
     * @throws HttpException
     */
    public function confirmDeposit(int $reservationId): Reservation
    {
        $reservation = Reservation::with(['diningTable', 'account.userProfile'])
            ->where('ma_dat_ban', $reservationId)
            ->first();

        if (!$reservation) {
            throw new HttpException(404, 'Reservation not found');
        }

        $reservation->da_thanh_toan_coc = true;
        $reservation->trang_thai = ReservationStatus::CONFIRMED;
        $reservation->save();

        $table = $reservation->diningTable;
        if ($table && $table->trang_thai !== TableStatus::MAINTENANCE && $table->trang_thai !== TableStatus::OCCUPIED) {
            $table->trang_thai = TableStatus::RESERVED;
            $table->save();
        }

        return $reservation;
    }
}

