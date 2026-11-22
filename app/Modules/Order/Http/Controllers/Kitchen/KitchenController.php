<?php

namespace App\Modules\Order\Http\Controllers\Kitchen;

use App\Modules\Core\Http\Controllers\BaseController;
use App\Modules\Order\Http\Requests\Kitchen\UpdateOrderItemStatusRequest;
use App\Modules\Order\Http\Resources\Kitchen\KitchenOrderResource;
use App\Modules\Order\Services\Kitchen\KitchenService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KitchenController extends BaseController
{
    protected KitchenService $kitchenService;

    public function __construct(KitchenService $kitchenService)
    {
        $this->kitchenService = $kitchenService;
    }

    /**
     * Kitchen chef views active orders waiting for preparation (KTC-01).
     *
     * @return JsonResponse
     */
    public function index(): JsonResponse
    {
        $orders = $this->kitchenService->getActiveOrders();

        return $this->successResponse(
            KitchenOrderResource::collection($orders),
            'Lấy danh sách đơn chế biến thành công.',
            200
        );
    }

    /**
     * Kitchen chef updates preparation status for a specific dish (KTC-02).
     *
     * @param int $orderId
     * @param int $dishId
     * @param UpdateOrderItemStatusRequest $request
     * @return JsonResponse
     */
    public function updateItemStatus(int $orderId, int $dishId, UpdateOrderItemStatusRequest $request): JsonResponse
    {
        $status = $request->input('status');
        $result = $this->kitchenService->updateItemStatus($orderId, $dishId, $status);

        return $this->successResponse(
            $result,
            'Cập nhật trạng thái món ăn thành công.',
            200
        );
    }

    /**
     * Waiter marks dish as served to guest table (KTC-03).
     *
     * @param int $orderId
     * @param int $dishId
     * @return JsonResponse
     */
    public function serveItem(int $orderId, int $dishId): JsonResponse
    {
        $result = $this->kitchenService->markItemServed($orderId, $dishId);

        return $this->successResponse(
            $result,
            'Đã dọn món ăn lên bàn thành công.',
            200
        );
    }

    /**
     * Kitchen chef updates overall order status (KTC-03).
     *
     * @param int $orderId
     * @param Request $request
     * @param \App\Modules\Order\Services\Admin\OrderService $adminOrderService
     * @return JsonResponse
     */
    public function updateOrderStatus(int $orderId, Request $request, \App\Modules\Order\Services\Admin\OrderService $adminOrderService): JsonResponse
    {
        $targetStatus = $request->input('targetStatus');
        $result = $adminOrderService->updateStatus($orderId, $targetStatus);

        return $this->successResponse(
            $result,
            'Cập nhật trạng thái đơn hàng thành công.',
            200
        );
    }
}

