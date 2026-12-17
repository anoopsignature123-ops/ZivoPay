<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\P2pQrService;
use Illuminate\Console\Command;

class GenerateUserP2pQrCodes extends Command
{
    /**
     * The name and signature of the console command.
     */
    protected $signature = 'p2p:generate-user-qrs {--force : Regenerate QR images for all users even if already present}';

    /**
     * The console command description.
     */
    protected $description = 'Generate P2P QR code images for all users who have a referral_code';

    public function handle(P2pQrService $qrService): int
    {
        $force = (bool) $this->option('force');
        $generated = 0;
        $skipped = 0;

        User::query()
            ->whereNotNull('referral_code')
            ->where('referral_code', '!=', '')
            ->orderBy('id')
            ->chunkById(100, function ($users) use ($qrService, $force, &$generated, &$skipped): void {
                foreach ($users as $user) {
                    $path = $qrService->ensureUserQr($user, $force);
                    if ($path !== null) {
                        $generated++;
                    } else {
                        $skipped++;
                    }
                }
            });

        $this->info("P2P QR sync completed. Processed: {$generated}, Skipped: {$skipped}.");

        return self::SUCCESS;
    }
}
