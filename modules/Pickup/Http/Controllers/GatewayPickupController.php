<?php

declare(strict_types=1);

namespace Modules\Pickup\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Modules\Pickup\Http\Requests\GatewayCreatePickupRequest;
use Modules\Pickup\Http\Resources\GatewayPickupResource;
use Modules\Pickup\Services\GatewayPickupService;
use Throwable;

final class GatewayPickupController extends Controller
{
    public function __construct(
        private readonly GatewayPickupService $pickupService,
    ) {
    }

    /**
     * Create pickup request/container.
     *
     * IMPORTANT:
     *
     * If an active pickup already exists for this merchant +
     * pickup location, the existing pickup is returned.
     *
     * A second active pickup is never created.
     */
    public function store(
        GatewayCreatePickupRequest $request
    ): JsonResponse {
        $merchantId =
            (int) $request
                ->attributes
                ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        try {
            $pickup =
                $this->pickupService->create(
                    merchantId: $merchantId,
                    data: $request->validated(),
                );

            return ApiResponse::success(
                new GatewayPickupResource($pickup),
                'Pickup request submitted successfully.',
                201
            );
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' =>
                    'Pickup request validation failed.',
                'errors' =>
                    $e->errors(),
            ], 422);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'success' => false,
                'message' =>
                    'Unable to request pickup.',
                'errors' => [
                    'exception' =>
                        $e->getMessage(),
                ],
            ], 422);
        }
    }

    /**
     * Get pickup request.
     */
    public function show(
        Request $request,
        string $requestNumber
    ): JsonResponse {
        $merchantId =
            (int) $request
                ->attributes
                ->get('merchant_id');

        abort_unless(
            $merchantId > 0,
            401,
            'Invalid merchant authentication.'
        );

        $pickup =
            $this->pickupService
                ->findForMerchant(
                    merchantId: $merchantId,
                    requestNumber: $requestNumber,
                );

        return ApiResponse::success(
            new GatewayPickupResource($pickup),
            'Pickup request retrieved successfully.'
        );
    }

    /**
     * Cancel a pickup request before collection.
     */
    public function cancel(
        Request $request,
        string $requestNumber,
        \Modules\Pickup\Services\PickupRequestService $pickupRequestService
    ): JsonResponse {
        $merchantId = (int) $request->attributes->get('merchant_id');

        abort_unless($merchantId > 0, 401, 'Invalid merchant authentication.');

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:500'],
            'cancel_shipments' => ['nullable', 'boolean'],
        ]);

        $pickup = $this->pickupService->findForMerchant(
            merchantId: $merchantId,
            requestNumber: $requestNumber,
        );

        $updated = $pickupRequestService->cancelByStore(
            pickup: $pickup,
            reason: trim((string) ($validated['reason'] ?? '')) ?: 'Cancelled by store.',
            cancelShipments: (bool) ($validated['cancel_shipments'] ?? false),
        );

        return ApiResponse::success(
            new GatewayPickupResource($updated),
            'Pickup request cancelled successfully.'
        );
    }
}