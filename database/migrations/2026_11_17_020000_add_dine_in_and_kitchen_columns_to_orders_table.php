<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Mở rộng bảng DON_HANG hỗ trợ Ăn tại bàn (DINE_IN) & liên kết Bàn ăn
        Schema::table('DON_HANG', function (Blueprint $table) {
            $table->unsignedInteger('ma_ban')->nullable()->after('ma_don_hang');
            $table->string('loai_don_hang', 50)->default('Giao tận nơi')->after('tong_tien');
            $table->string('ma_truy_cap_ban', 100)->nullable()->unique()->after('dia_chi_giao_hang');

            $table->foreign('ma_ban')->references('ma_ban')->on('BAN_AN')->onDelete('set null');
        });

        // 2. Mở rộng bảng CHI_TIET_DON_HANG lưu ghi chú món & trạng thái chế biến của Bếp
        Schema::table('CHI_TIET_DON_HANG', function (Blueprint $table) {
            $table->string('ghi_chu', 255)->nullable()->after('don_gia');
            $table->string('trang_thai_mon', 50)->default('Chờ chế biến')->after('ghi_chu');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('CHI_TIET_DON_HANG', function (Blueprint $table) {
            $table->dropColumn(['ghi_chu', 'trang_thai_mon']);
        });

        Schema::table('DON_HANG', function (Blueprint $table) {
            $table->dropForeign(['ma_ban']);
            $table->dropColumn(['ma_ban', 'loai_don_hang', 'ma_truy_cap_ban']);
        });
    }
};

