<?php

namespace App\Console\Commands;

use App\Services\WalletWithdrawableBackfillService;
use Illuminate\Console\Command;

class BackfillWalletWithdrawableCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'wallet:backfill-withdrawable
                            {--dry-run : Simulate backfill and output reconciliation report without modifying database}
                            {--chunk=100 : Number of wallets to process per batch}
                            {--wallet-id= : Process only a specific wallet ID}
                            {--user-id= : Process only a specific user ID}
                            {--json : Output full report in JSON format}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Backfill and reconcile wallets.withdrawable_balance from immutable financial ledgers';

    /**
     * Execute the console command.
     */
    public function handle(WalletWithdrawableBackfillService $backfillService): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $rawChunk = $this->option('chunk');

        if (! is_numeric($rawChunk) || (int) $rawChunk <= 0) {
            $this->error('Option --chunk must be a positive integer.');
            return self::FAILURE;
        }

        $rawWalletId = $this->option('wallet-id');
        if ($rawWalletId !== null && (! is_numeric($rawWalletId) || (int) $rawWalletId <= 0)) {
            $this->error('Option --wallet-id must be a positive integer.');
            return self::FAILURE;
        }

        $rawUserId = $this->option('user-id');
        if ($rawUserId !== null && (! is_numeric($rawUserId) || (int) $rawUserId <= 0)) {
            $this->error('Option --user-id must be a positive integer.');
            return self::FAILURE;
        }

        $chunk = (int) $rawChunk;
        $walletId = $rawWalletId !== null ? (int) $rawWalletId : null;
        $userId = $rawUserId !== null ? (int) $rawUserId : null;

        $report = $backfillService->run($dryRun, $chunk, $walletId, $userId);

        if ((bool) $this->option('json')) {
            $this->line(json_encode($report, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
            return $report['invariant_violations'] > 0 ? self::FAILURE : self::SUCCESS;
        }

        $modeLabel = $dryRun ? 'DRY-RUN (Read-only)' : 'LIVE EXECUTION';
        $this->info("=== BlueToon Wallet Withdrawable Backfill [{$modeLabel}] ===");

        $this->table(
            ['Metric', 'Value'],
            [
                ['Total Wallets Scanned', (string) $report['total_scanned']],
                ['Clean Wallets Reconciled', (string) $report['clean_wallets_count']],
                ['Flagged for Manual Reconciliation', (string) $report['flagged_wallets_count']],
                ['Skipped (Already Backfilled)', (string) $report['skipped_already_backfilled']],
                ['Total Wallet Balance (Coin)', number_format($report['total_wallet_balance'])],
                ['Total Withdrawable Balance (Coin)', number_format($report['total_predicted_withdrawable'])],
                ['Invariant Violations', (string) $report['invariant_violations']],
            ]
        );

        if (! empty($report['flagged_wallets'])) {
            $this->warn('Wallets requiring manual reconciliation (withdrawable_balance locked to 0):');
            $this->table(
                ['Wallet ID', 'User ID', 'Balance', 'Debt', 'Reason Code', 'Detail'],
                array_map(fn (array $item) => [
                    (string) $item['wallet_id'],
                    (string) $item['user_id'],
                    (string) $item['balance'],
                    (string) $item['debt_balance'],
                    (string) $item['reason_code'],
                    (string) $item['reason_detail'],
                ], $report['flagged_wallets'])
            );
        } else {
            $this->info('All scanned wallets passed cross-table reconciliation cleanly.');
        }

        return $report['invariant_violations'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
