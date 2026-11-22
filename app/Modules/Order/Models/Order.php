<?php

namespace App\Modules\Order\Models;

use App\Modules\Auth\Models\Account;
use App\Modules\Core\Enums\OrderFulfillmentType;
use App\Modules\Core\Enums\OrderStatus;
use App\Modules\Menu\Models\Dish;
use App\Modules\Payment\Models\Payment;
use App\Modules\Reservation\Models\DiningTable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Order extends Model
{
    protected $table = 'DON_HANG';
    protected $primaryKey = 'ma_don_hang';
    public $timestamps = false;

    protected $fillable = [
        'ngay_dat_hang',
        'tong_tien',
        'trang_thai',
        'dia_chi_giao_hang',
        'ma_tai_khoan',
        'ma_ban',
        'loai_don_hang',
        'ma_truy_cap_ban',
    ];

    protected $casts = [
        'ngay_dat_hang' => 'datetime',
        'tong_tien' => 'decimal:2',
        'trang_thai' => OrderStatus::class,
    ];

    // Accessors / Mutators
    protected function orderId(): Attribute
    {
        return Attribute::make(get: fn () => $this->ma_don_hang);
    }

    protected function orderDate(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->ngay_dat_hang,
            set: fn ($value) => ['ngay_dat_hang' => $value]
        );
    }

    protected function totalAmount(): Attribute
    {
        return Attribute::make(
            get: fn () => (float) $this->tong_tien,
            set: fn ($value) => ['tong_tien' => $value]
        );
    }

    protected function status(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->trang_thai,
            set: fn (OrderStatus|string $value) => ['trang_thai' => $value]
        );
    }

    protected function shippingAddress(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->dia_chi_giao_hang,
            set: fn (?string $value) => ['dia_chi_giao_hang' => $value]
        );
    }

    protected function accountId(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->ma_tai_khoan,
            set: fn ($value) => ['ma_tai_khoan' => $value]
        );
    }

    protected function tableId(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->ma_ban ? (int) $this->ma_ban : null,
            set: fn ($value) => ['ma_ban' => $value]
        );
    }

    protected function fulfillmentType(): Attribute
    {
        return Attribute::make(
            get: function () {
                $raw = $this->attributes['loai_don_hang'] ?? null;
                if (!$raw) {
                    return OrderFulfillmentType::DELIVERY;
                }
                return OrderFulfillmentType::fromName((string) $raw) ?? OrderFulfillmentType::DELIVERY;
            },
            set: fn (OrderFulfillmentType|string $value) => [
                'loai_don_hang' => $value instanceof OrderFulfillmentType ? $value->value : (OrderFulfillmentType::fromName((string) $value)?->value ?? $value)
            ]
        );
    }

    protected function tableAccessToken(): Attribute
    {
        return Attribute::make(
            get: fn () => $this->ma_truy_cap_ban,
            set: fn (?string $value) => ['ma_truy_cap_ban' => $value]
        );
    }

    // Relationships
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class, 'ma_tai_khoan', 'ma_tai_khoan');
    }

    public function diningTable(): BelongsTo
    {
        return $this->belongsTo(DiningTable::class, 'ma_ban', 'ma_ban');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class, 'ma_don_hang', 'ma_don_hang');
    }

    public function dishes(): BelongsToMany
    {
        return $this->belongsToMany(
            Dish::class,
            'CHI_TIET_DON_HANG',
            'ma_don_hang',
            'ma_mon_an',
            'ma_don_hang',
            'ma_mon_an'
        )->using(OrderItem::class)->withPivot(['so_luong', 'don_gia', 'ghi_chu', 'trang_thai_mon']);
    }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'ma_don_hang', 'ma_don_hang');
    }
}

