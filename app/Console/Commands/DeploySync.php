<?php

namespace App\Console\Commands;

use App\Exceptions\SyncInProgressException;
use App\Models\Setting;
use App\Services\DeploymentSyncService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Throwable;

class DeploySync extends Command
{
    protected $signature = 'deploy:sync {--full : Paksa cek status Closed pada sync ini}';

    protected $description = 'Sinkronisasi otomatis jadwal deploy dari Redmine (dijalankan scheduler tiap menit)';

    /** Detik. Pengecekan status Closed lebih berat, jadi cukup dilakukan berkala, bukan tiap menit. */
    private const CLOSE_CHECK_INTERVAL = 600;

    public function handle(DeploymentSyncService $syncService): int
    {
        // Belum dikonfigurasi: bukan error, jangan membanjiri log tiap menit.
        if (! Setting::has('redmine_api_key')) {
            return self::SUCCESS;
        }

        // Cache::add hanya berhasil sekali per interval, jadi Closed-check berjalan ~tiap 10 menit.
        $checkClosed = $this->option('full') || Cache::add('deployments:close-check', true, self::CLOSE_CHECK_INTERVAL);

        try {
            $result = $syncService->sync(quiet: true, checkClosed: $checkClosed);
        } catch (SyncInProgressException) {
            return self::SUCCESS; // sync lain (tombol Sync / pengingat) sedang berjalan
        } catch (Throwable $e) {
            // Sudah dicatat ke activity log oleh service; coba lagi di menit berikutnya.
            $this->error("Sync gagal: {$e->getMessage()}");

            return self::FAILURE;
        }

        $this->info("Sync selesai: {$result['fetched']} ditarik, {$result['changed']} berubah, {$result['deleted']} dihapus.");

        return self::SUCCESS;
    }
}
