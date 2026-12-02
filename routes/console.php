<?php

use App\Models\Setting;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Sync otomatis jadwal deploy dari Redmine tiap menit.
// - runInBackground: berjalan di proses PHP terpisah, tidak menahan task scheduler lain.
// - withoutOverlapping: bila sync sebelumnya belum selesai, menit ini dilewati (mutex kedaluwarsa 10 menit
//   agar tidak macet selamanya bila proses mati).
// Aplikasi web tidak ikut terbebani karena semua berjalan di CLI, bukan di request browser.
Schedule::command('deploy:sync')
    ->everyMinute()
    ->withoutOverlapping(10)
    ->runInBackground();

// Pengingat deploy ke PIC via Telegram. Jam kirim dibaca dari Settings
// (`cron_schedule_time`, format H:i), jadi scheduler dicek tiap menit dan hanya
// menjalankan command saat jam sekarang sama dengan jam di Settings.
// Untuk testing lokal (`php artisan schedule:work`), hapus ->when(...) agar jalan tiap menit.
Schedule::command('deploy:notify-pic')
    ->everyMinute()
    ->when(function () {
        try {
            return now()->format('H:i') === Setting::get('cron_schedule_time');
        } catch (Throwable) {
            return false; // DB belum siap; coba lagi menit berikutnya
        }
    })
    ->withoutOverlapping();
