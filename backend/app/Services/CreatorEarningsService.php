<?php

namespace App\Services;

use App\Models\CoinTransaction;
use App\Models\ComicPurchase;
use App\Models\ComicRefund;
use App\Models\ComicRevenueDistribution;
use App\Models\CreatorDebtLedger;
use App\Models\User;
use App\Models\Wallet;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class CreatorEarningsService
{
    /**
     * Retrieve aggregated financial overview for the authenticated Creator.
     */
    public function getSummary(User $creator, ?string $startDate = null, ?string $endDate = null): array
    {
        $creatorId = (int) $creator->id;

        // 1. Read-only wallet inquiry
        $wallet = Wallet::where('user_id', $creatorId)->first();
        $walletBalance = (int) ($wallet?->balance ?? 0);
        $currentDebt = (int) ($wallet?->debt_balance ?? 0);

        // 2. Gross creator revenue from ComicRevenueDistribution
        $distQuery = ComicRevenueDistribution::where('creator_id', $creatorId);
        if ($startDate) {
            $distQuery->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }
        if ($endDate) {
            $distQuery->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }
        $grossCreatorRevenue = (int) $distQuery->sum('creator_amount');

        // 3. Reversed/Clawback amounts from ComicRefund
        $refundQuery = ComicRefund::where('creator_id', $creatorId);
        if ($startDate) {
            $refundQuery->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }
        if ($endDate) {
            $refundQuery->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }
        $refundedCreatorRevenue = (int) $refundQuery->sum('creator_reversal_amount');
        $creatorClawbackAmount = (int) $refundQuery->sum('creator_clawback_amount');
        $creatorDebtCreated = (int) $refundQuery->sum('creator_debt_created');

        // 4. Net Creator Revenue (Strict arithmetic formula: Gross - Refunded)
        $netCreatorRevenue = $grossCreatorRevenue - $refundedCreatorRevenue;
        $hasDataInconsistency = false;

        // If net creator revenue is negative, log inconsistency for financial audit
        if ($netCreatorRevenue < 0) {
            $hasDataInconsistency = true;
            Log::warning('Financial data inconsistency or negative net revenue detected', [
                'creator_id' => $creatorId,
                'gross_creator_revenue' => $grossCreatorRevenue,
                'refunded_creator_revenue' => $refundedCreatorRevenue,
                'net_creator_revenue' => $netCreatorRevenue,
                'start_date' => $startDate,
                'end_date' => $endDate,
            ]);
        }

        // 5. Debt Ledger queries (debt_incurred & debt_recovered)
        $debtIncurredQuery = CreatorDebtLedger::where('creator_id', $creatorId)->where('type', 'debt_incurred');
        $debtRecoveredQuery = CreatorDebtLedger::where('creator_id', $creatorId)->where('type', 'debt_recovered');
        if ($startDate) {
            $debtIncurredQuery->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
            $debtRecoveredQuery->where('created_at', '>=', Carbon::parse($startDate)->startOfDay());
        }
        if ($endDate) {
            $debtIncurredQuery->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
            $debtRecoveredQuery->where('created_at', '<=', Carbon::parse($endDate)->endOfDay());
        }
        $totalDebtIncurred = (int) $debtIncurredQuery->sum('amount');
        $totalDebtRecovered = (int) $debtRecoveredQuery->sum('amount');

        return [
            'gross_creator_revenue' => $grossCreatorRevenue,
            'refunded_creator_revenue' => $refundedCreatorRevenue,
            'creator_clawback_amount' => $creatorClawbackAmount,
            'creator_debt_created' => $creatorDebtCreated,
            'net_creator_revenue' => $netCreatorRevenue,
            'has_data_inconsistency' => $hasDataInconsistency,
            'current_debt' => $currentDebt,
            'total_debt_incurred' => $totalDebtIncurred,
            'total_debt_recovered' => $totalDebtRecovered,
            'wallet_balance' => $walletBalance,
            'currency' => 'COIN',
        ];
    }

    /**
     * Retrieve paginated earning-related transactions for the Creator.
     */
    public function getTransactions(User $creator, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $creatorId = (int) $creator->id;

        $query = CoinTransaction::query()
            ->where('user_id', $creatorId)
            ->whereIn('type', ['creator_revenue', 'creator_clawback']);

        if (! empty($filters['type']) && in_array($filters['type'], ['creator_revenue', 'creator_clawback'], true)) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }
        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['end_date'])->endOfDay());
        }

        $query->orderBy('id', 'desc');

        $paginator = $query->paginate($perPage);

        // Eager load referenced comics for transactions that reference ComicPurchase
        $purchaseIds = collect($paginator->items())
            ->where('reference_type', ComicPurchase::class)
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();

        $purchases = $purchaseIds->isNotEmpty()
            ? ComicPurchase::with('comic:id,title,slug,cover_path')->whereIn('id', $purchaseIds)->get()->keyBy('id')
            : collect();

        $paginator->getCollection()->transform(function (CoinTransaction $tx) use ($purchases) {
            $comic = null;
            if ($tx->reference_type === ComicPurchase::class && isset($purchases[$tx->reference_id])) {
                $c = $purchases[$tx->reference_id]->comic;
                if ($c) {
                    $comic = [
                        'id' => $c->id,
                        'title' => $c->title,
                        'slug' => $c->slug,
                        'cover_path' => $c->cover_path,
                        'cover_url' => $this->resolveComicCoverUrl($c->cover_path),
                    ];
                }
            }

            return [
                'id' => $tx->id,
                'type' => $tx->type,
                'amount' => (int) $tx->amount,
                'balance_before' => (int) $tx->balance_before,
                'balance_after' => (int) $tx->balance_after,
                'description' => $tx->description,
                'reference_type' => $tx->reference_type,
                'reference_id' => $tx->reference_id,
                'comic' => $comic,
                'created_at' => $tx->created_at?->toISOString(),
            ];
        });

        return $paginator;
    }

    /**
     * Retrieve paginated debt ledger history for the Creator.
     */
    public function getDebts(User $creator, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $creatorId = (int) $creator->id;

        $query = CreatorDebtLedger::query()
            ->where('creator_id', $creatorId)
            ->with('refund.comic:id,title,slug,cover_path');

        if (! empty($filters['type']) && in_array($filters['type'], ['debt_incurred', 'debt_recovered'], true)) {
            $query->where('type', $filters['type']);
        }

        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }
        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['end_date'])->endOfDay());
        }

        $query->orderBy('id', 'desc');

        $paginator = $query->paginate($perPage);

        // Also resolve referenced comics for debt_recovered which references ComicPurchase
        $purchaseIds = collect($paginator->items())
            ->where('reference_type', ComicPurchase::class)
            ->pluck('reference_id')
            ->filter()
            ->unique()
            ->values();

        $purchases = $purchaseIds->isNotEmpty()
            ? ComicPurchase::with('comic:id,title,slug,cover_path')->whereIn('id', $purchaseIds)->get()->keyBy('id')
            : collect();

        $paginator->getCollection()->transform(function (CreatorDebtLedger $debt) use ($purchases) {
            $comic = null;
            if ($debt->refund?->comic) {
                $c = $debt->refund->comic;
                $comic = [
                    'id' => $c->id,
                    'title' => $c->title,
                    'slug' => $c->slug,
                    'cover_path' => $c->cover_path,
                    'cover_url' => $this->resolveComicCoverUrl($c->cover_path),
                ];
            } elseif ($debt->reference_type === ComicPurchase::class && isset($purchases[$debt->reference_id])) {
                $c = $purchases[$debt->reference_id]->comic;
                if ($c) {
                    $comic = [
                        'id' => $c->id,
                        'title' => $c->title,
                        'slug' => $c->slug,
                        'cover_path' => $c->cover_path,
                        'cover_url' => $this->resolveComicCoverUrl($c->cover_path),
                    ];
                }
            }

            return [
                'id' => $debt->id,
                'type' => $debt->type,
                'amount' => (int) $debt->amount,
                'debt_before' => (int) $debt->debt_before,
                'debt_after' => (int) $debt->debt_after,
                'description' => $debt->description,
                'reference_type' => $debt->reference_type,
                'reference_id' => $debt->reference_id,
                'comic' => $comic,
                'created_at' => $debt->created_at?->toISOString(),
            ];
        });

        return $paginator;
    }

    /**
     * Retrieve paginated VIP sales history for the Creator.
     */
    public function getSales(User $creator, array $filters = [], int $perPage = 15): LengthAwarePaginator
    {
        $creatorId = (int) $creator->id;

        $query = ComicRevenueDistribution::query()
            ->where('creator_id', $creatorId)
            ->with([
                'comic:id,title,slug,cover_path',
                'reader:id,name',
            ]);

        if (! empty($filters['status']) && in_array($filters['status'], ['settled', 'refunded'], true)) {
            $query->where('status', $filters['status']);
        }

        if (! empty($filters['comic_id'])) {
            $query->where('comic_id', (int) $filters['comic_id']);
        }

        if (! empty($filters['start_date'])) {
            $query->where('created_at', '>=', Carbon::parse($filters['start_date'])->startOfDay());
        }
        if (! empty($filters['end_date'])) {
            $query->where('created_at', '<=', Carbon::parse($filters['end_date'])->endOfDay());
        }

        $query->orderBy('id', 'desc');

        $paginator = $query->paginate($perPage);

        $paginator->getCollection()->transform(function (ComicRevenueDistribution $dist) {
            return [
                'id' => $dist->id,
                'purchase_id' => $dist->purchase_id,
                'comic' => $dist->comic ? [
                    'id' => $dist->comic->id,
                    'title' => $dist->comic->title,
                    'slug' => $dist->comic->slug,
                    'cover_path' => $dist->comic->cover_path,
                    'cover_url' => $this->resolveComicCoverUrl($dist->comic->cover_path),
                ] : null,
                'reader' => $dist->reader ? [
                    'id' => $dist->reader->id,
                    'name' => $dist->reader->name,
                ] : null,
                'gross_amount' => (int) $dist->gross_amount,
                'creator_share_rate' => (int) $dist->creator_share_rate,
                'creator_amount' => (int) $dist->creator_amount,
                'status' => $dist->status,
                'purchased_at' => $dist->created_at?->toISOString(),
            ];
        });

        return $paginator;
    }

    /**
     * Resolve a comic cover storage path to a public URL.
     */
    protected function resolveComicCoverUrl(?string $coverPath): ?string
    {
        if (! $coverPath) {
            return null;
        }

        if (str_starts_with($coverPath, 'http://') || str_starts_with($coverPath, 'https://') || str_starts_with($coverPath, '/')) {
            return $coverPath;
        }

        return Storage::disk('public')->url($coverPath);
    }
}
