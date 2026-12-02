<?php

namespace App\Services;

use App\Exceptions\SyncInProgressException;
use App\Models\ActivityLog;
use App\Models\Deployment;
use App\Models\Setting;
use App\Models\TelegramMapping;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Sinkronisasi data deployment dari Redmine ke tabel lokal.
 * Dipakai oleh tombol Sync di web, command pengingat deploy, dan sync otomatis (deploy:sync).
 */
class DeploymentSyncService
{
    /** Detik. Lock mencegah dua sync berjalan bersamaan; kedaluwarsa otomatis bila proses mati. */
    private const LOCK_SECONDS = 300;

    /** Detik. Dalam mode senyap, error/peringatan yang sama dicatat paling sering sekali per rentang ini. */
    private const QUIET_LOG_THROTTLE = 1800;

    public function __construct(private RedmineService $redmine) {}

    /**
     * @param  bool  $quiet  Mode sync otomatis: sukses dicatat ke log hanya bila ada perubahan,
     *                       dan error dibatasi agar tidak membanjiri log tiap menit.
     * @param  bool  $checkClosed  Cek status Closed di Redmine (lebih berat: 1+ request tambahan).
     * @return array{fetched: int, changed: int, deleted: int, unmapped: int, close_check_error: ?string}
     *
     * @throws SyncInProgressException bila sync lain sedang berjalan
     * @throws RuntimeException|ConnectionException bila penarikan data dari Redmine gagal
     */
    public function sync(bool $quiet = false, bool $checkClosed = true): array
    {
        $lock = Cache::lock('deployments:sync', self::LOCK_SECONDS);

        if (! $lock->get()) {
            throw new SyncInProgressException;
        }

        try {
            return $this->run($quiet, $checkClosed);
        } finally {
            $lock->release();
        }
    }

    private function run(bool $quiet, bool $checkClosed): array
    {
        try {
            $issues = $this->redmine->fetchDeployments();
        } catch (RuntimeException|ConnectionException $e) {
            $this->logOnce($quiet, 'sync-error', 'error', 'Redmine', 'Sinkronisasi gagal: '.$e->getMessage());

            throw $e;
        }

        // Nama PIC diprioritaskan dari telegram_mappings (cocok lewat redmine_user_id).
        $names = TelegramMapping::pluck('name', 'redmine_user_id');

        $changed = 0;
        DB::transaction(function () use ($issues, $names, &$changed) {
            foreach ($issues as $row) {
                $row['pic_name'] = $names[(string) $row['redmine_user_id']] ?? $row['pic_name'];

                // Eloquent tidak menulis ke DB bila tidak ada kolom yang berubah.
                $model = Deployment::updateOrCreate(['issue_id' => $row['issue_id']], $row);

                if ($model->wasRecentlyCreated || $model->wasChanged()) {
                    $changed++;
                }
            }
        });

        // Hapus data lokal yang di Redmine sudah Closed. Hanya record lokal yang TIDAK ikut
        // ditarik di atas yang dicek (yang ditarik pasti Test Passed / Deployed), sehingga
        // data di luar rentang tanggal / batas limit tidak terhapus hanya karena tak terambil.
        $deleted = 0;
        $closeCheckError = null;

        if ($checkClosed) {
            $fetchedIds = collect($issues)->pluck('issue_id');
            $localIds = Deployment::whereNotIn('issue_id', $fetchedIds)->pluck('issue_id')->all();

            try {
                $closedIds = $localIds ? $this->redmine->fetchClosedIssueIds($localIds) : [];
                $deleted = $closedIds ? Deployment::whereIn('issue_id', $closedIds)->delete() : 0;
            } catch (RuntimeException|ConnectionException $e) {
                // Data sudah tersimpan; hanya pembersihan yang gagal.
                $closeCheckError = $e->getMessage();
            }
        }

        Setting::set('last_sync_at', now()->toDateTimeString());

        $unmapped = collect($issues)->pluck('redmine_user_id')->filter()->unique()
            ->reject(fn ($id) => isset($names[(string) $id]))->count();

        $summary = count($issues)." data ditarik, {$changed} berubah, {$deleted} data closed dihapus";
        if ($unmapped > 0) {
            $summary .= ", {$unmapped} PIC belum ter-mapping";
        }

        if ($closeCheckError !== null) {
            $this->logOnce($quiet, 'close-check-error', 'warning', 'Redmine',
                "Sinkronisasi selesai ({$summary}), tetapi pengecekan status Closed gagal: {$closeCheckError}");
        } elseif (! $quiet || $changed > 0 || $deleted > 0) {
            ActivityLog::success('Redmine', ($quiet ? 'Sinkronisasi otomatis' : 'Sinkronisasi')." selesai ({$summary}).");
        }

        // Berhasil lagi: error berikutnya harus langsung tercatat.
        Cache::forget('deployments:sync:throttle:sync-error');

        return [
            'fetched'           => count($issues),
            'changed'           => $changed,
            'deleted'           => $deleted,
            'unmapped'          => $unmapped,
            'close_check_error' => $closeCheckError,
        ];
    }

    /** Catat log; dalam mode senyap, jenis log yang sama dibatasi sekali per QUIET_LOG_THROTTLE detik. */
    private function logOnce(bool $quiet, string $key, string $level, string $source, string $message): void
    {
        if ($quiet && ! Cache::add("deployments:sync:throttle:{$key}", true, self::QUIET_LOG_THROTTLE)) {
            return;
        }

        ActivityLog::record($level, $source, $message);
    }
}
