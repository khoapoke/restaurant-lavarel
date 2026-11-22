<?php

namespace App\Modules\Auth\Http\Resources\Admin;

use App\Modules\Core\Enums\AccountStatus;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AdminAccountResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $statusName = $this->status instanceof AccountStatus
            ? $this->status->name
            : (AccountStatus::tryFrom($this->status)?->name ?? ($this->status === 'Bị khóa' ? 'LOCKED' : 'ACTIVE'));

        $rawRole = trim((string) ($this->role?->ten_vai_tro ?? ''));
        $upperRole = strtoupper($rawRole);
        $roleCode = match (true) {
            $upperRole === 'ADMIN' || $rawRole === 'Quản trị viên' || (int) $this->ma_vai_tro === 1 => 'ADMIN',
            $upperRole === 'STAFF' || str_contains(mb_strtolower($rawRole), 'nhân viên') || (int) $this->ma_vai_tro === 2 => 'STAFF',
            default => 'CUSTOMER',
        };

        $roleNameLabel = match ($roleCode) {
            'ADMIN' => 'Quản trị viên',
            'STAFF' => 'Nhân viên',
            default => 'Khách hàng',
        };

        return [
            'accountId' => $this->accountId,
            'username' => $this->username,
            'email' => $this->email,
            'status' => $statusName,
            'role' => $roleCode,
            'roleCode' => $roleCode,
            'roleName' => $roleNameLabel,
            'fullName' => $this->userProfile?->fullName,
            'phoneNumber' => $this->userProfile?->phoneNumber,
        ];
    }
}

