<?php

namespace App\Modules\Order\Http\Controllers\DineIn;

use App\Modules\Core\Http\Controllers\BaseController;
use App\Modules\Order\Http\Requests\Customer\AddDineInItemsRequest;
use App\Modules\Order\Http\Resources\DineIn\DineInTrackingResource;
use App\Modules\Order\Models\Order;
use App\Modules\Order\Services\Customer\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DineInOrderController extends BaseController
{
    protected OrderService $orderService;

    public function __construct(OrderService $orderService)
    {
        $this->orderService = $orderService;
    }

    /**
     * Customer orders dishes via table QR access token (ORD-DINE-02).
     *
     * @param string $token
     * @param AddDineInItemsRequest $request
     * @return JsonResponse
     */
    public function addItems(string $token, AddDineInItemsRequest $request): JsonResponse
    {
        $items = $request->input('items');
        $order = $this->orderService->addDineInItems($token, $items);

        return $this->successResponse(
            new DineInTrackingResource($order),
            'Gửi món vào bếp thành công.',
            200
        );
    }

    /**
     * Customer tracks order and dish preparation status in real-time (ORD-DINE-03).
     *
     * @param string $token
     * @return JsonResponse
     */
    public function tracking(string $token): JsonResponse
    {
        $order = $this->orderService->getDineInTracking($token);

        return $this->successResponse(
            new DineInTrackingResource($order),
            'Lấy thông tin tiến độ món ăn thành công.',
            200
        );
    }

    /**
     * Frontend fallback / direct route: Tracking by orderId with ?token=...
     *
     * @param Request $request
     * @param int $orderId
     * @return JsonResponse
     */
    public function trackingByOrder(Request $request, int $orderId): JsonResponse
    {
        $token = $request->query('token') ?? $request->input('token');
        $order = Order::with(['dishes', 'diningTable'])
            ->where('ma_don_hang', $orderId)
            ->first();

        if (!$order) {
            return $this->errorResponse('Không tìm thấy đơn hàng.', 404);
        }

        if ($token && $order->ma_truy_cap_ban && $order->ma_truy_cap_ban !== $token) {
            return $this->errorResponse('Mã token truy cập bàn không hợp lệ.', 403);
        }

        return $this->successResponse(
            new DineInTrackingResource($order),
            'Lấy thông tin tiến độ món ăn thành công.',
            200
        );
    }

    /**
     * Frontend fallback / direct route: Add items by orderId with { token, items }
     *
     * @param Request $request
     * @param int $orderId
     * @return JsonResponse
     */
    public function addItemsByOrder(Request $request, int $orderId): JsonResponse
    {
        $token = $request->input('token') ?? $request->query('token');
        $items = $request->input('items', []);

        if (empty($items) || !is_array($items)) {
            return $this->errorResponse('Danh sách món gọi (items) không được để trống.', 422);
        }

        $order = Order::where('ma_don_hang', $orderId)->first();
        if (!$order) {
            return $this->errorResponse('Không tìm thấy đơn hàng.', 404);
        }

        if ($token && $order->ma_truy_cap_ban && $order->ma_truy_cap_ban !== $token) {
            return $this->errorResponse('Mã token truy cập bàn không hợp lệ.', 403);
        }

        $qrToken = $order->ma_truy_cap_ban;
        $updatedOrder = $this->orderService->addDineInItems($qrToken, $items);

        return $this->successResponse(
            new DineInTrackingResource($updatedOrder),
            'Gửi món vào bếp thành công.',
            200
        );
    }
}

