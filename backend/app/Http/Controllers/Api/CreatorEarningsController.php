<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\CreatorEarningsFilterRequest;
use App\Services\CreatorEarningsService;
use Illuminate\Http\JsonResponse;

class CreatorEarningsController extends Controller
{
    public function __construct(
        protected CreatorEarningsService $earningsService
    ) {}

    /**
     * Display Creator financial earnings overview.
     */
    public function summary(CreatorEarningsFilterRequest $request): JsonResponse
    {
        $creator = $request->user();
        $summary = $this->earningsService->getSummary(
            $creator,
            $request->input('start_date'),
            $request->input('end_date')
        );

        return response()->json([
            'status' => 'success',
            'data' => $summary,
        ]);
    }

    /**
     * Display paginated Creator transactions history ledger.
     */
    public function transactions(CreatorEarningsFilterRequest $request): JsonResponse
    {
        $creator = $request->user();
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $paginator = $this->earningsService->getTransactions($creator, $request->validated(), $perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Display paginated Creator debt history ledger.
     */
    public function debts(CreatorEarningsFilterRequest $request): JsonResponse
    {
        $creator = $request->user();
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $paginator = $this->earningsService->getDebts($creator, $request->validated(), $perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /**
     * Display paginated Creator VIP sales history.
     */
    public function sales(CreatorEarningsFilterRequest $request): JsonResponse
    {
        $creator = $request->user();
        $perPage = min(max((int) $request->input('per_page', 15), 1), 100);
        $paginator = $this->earningsService->getSales($creator, $request->validated(), $perPage);

        return response()->json([
            'status' => 'success',
            'data' => $paginator->items(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }
}
