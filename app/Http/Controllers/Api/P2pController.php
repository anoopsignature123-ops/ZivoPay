<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\P2pTransferRequest;
use App\Http\Requests\Api\VerifyP2pQrRequest;
use App\Http\Resources\Api\P2pTransferResource;
use App\Services\Api\P2pApiService;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\ValidationException;

class P2pController extends Controller
{
    use ApiResponse;

    /**
     * Validate a scanned P2P QR code and return recipient details.
     */
    public function verifyQr(VerifyP2pQrRequest $request, P2pApiService $p2pService): JsonResponse
    {
        try {
            $result = $p2pService->verifyQr(
                $request->user(),
                (string) $request->validated('qr_data')
            );

            return $this->successResponse($result, 'QR code verified successfully.');
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e->errors(), 'QR verification failed.');
        }
    }

    /**
     * Execute a Fund Wallet P2P transfer strictly using a verified QR code.
     */
    public function transfer(P2pTransferRequest $request, P2pApiService $p2pService): JsonResponse
    {
        try {
            $validated = $request->validated();
            $result = $p2pService->transfer(
                $request->user(),
                $validated['qr_data'] ?? null,
                $validated['verification_token'] ?? null,
                (float) $validated['amount'],
                $validated['remarks'] ?? null
            );

            return $this->successResponse([
                'transfer' => P2pTransferResource::make($result['transfer'])->resolve($request),
                'wallets' => [
                    'fund_wallet' => (float) $result['sender']->deposit_wallet,
                    'earning_wallet' => (float) $result['sender']->earning_wallet,
                    'shopping_wallet' => (float) $result['sender']->shopping_wallet,
                    'currency' => 'INR',
                ],
            ], 'P2P fund transfer completed successfully.', 201);
        } catch (ValidationException $e) {
            return $this->validationErrorResponse($e->errors(), 'P2P transfer failed.');
        }
    }

    /**
     * Get authenticated user's P2P transfer history and summary statistics.
     */
    public function history(Request $request, P2pApiService $p2pService): JsonResponse
    {
        $filters = $request->validate([
            'type' => ['nullable', 'in:sent,received'],
            'search' => ['nullable', 'string', 'max:100'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        $data = $p2pService->history(
            $request->user(),
            $filters['type'] ?? null,
            $filters['search'] ?? null,
            (int) ($filters['per_page'] ?? 15)
        );

        /** @var LengthAwarePaginator $transfers */
        $transfers = $data['transfers'];

        return $this->successResponse([
            'items' => P2pTransferResource::collection($transfers->getCollection())->resolve($request),
            'stats' => $data['stats'],
            'pagination' => [
                'current_page' => $transfers->currentPage(),
                'last_page' => $transfers->lastPage(),
                'per_page' => $transfers->perPage(),
                'total' => $transfers->total(),
            ],
        ], 'P2P transfer history retrieved successfully.');
    }
}
