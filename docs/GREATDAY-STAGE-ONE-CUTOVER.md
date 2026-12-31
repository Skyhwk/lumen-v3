# Greatday tahap 1

Runtime akun, sesi, menu, permission, registrasi, reset, OTP, FCM, dan log login memakai produksi. `GD_USE_PRODUKSI_AUTH` dibaca command sinkronisasi saja. Flag HR dan notifikasi tetap mengikuti alurnya sendiri.

## Persiapan

1. Backup kedua DB. Siapkan migration tabel `gd_temporary_register`, `gd_temporary_forgot`, `gd_one_time_password`, dan `gd_request_log`. Migration menggunakan `hasTable()` dan tidak dijalankan otomatis oleh kode ini.
2. Pastikan Lumen dan Portal mengarah ke DB produksi yang sama. Periksa juga penulis OTP eksternal agar memakai `gd_one_time_password`.
3. Dalam jendela deployment sebelum menerima traffic dengan kode baru, jalankan dry run `php artisan greatday:migrate-stage-one-from-apps`.
4. Tinjau hasil, lalu jalankan `php artisan greatday:migrate-stage-one-from-apps --apply`.
5. Jalankan `php artisan greatday:verify-stage-one` dan uji login, logout, menu, permission, registrasi, reset, serta OTP.

## Sinkronisasi satu kali

Jika flag lama `GD_USE_PRODUKSI_AUTH=false`, command menyinkronkan data dari apps. Jika `true`, command melewati proses. Flag boleh tetap `false` setelah sinkronisasi. Penanda selesai disimpan di `gd_migration_map` dengan `old_connection=greatday_stage_one`, `old_table=sync`, dan `old_id=1`.

Penanda ditulis bersama perubahan data dalam satu transaksi produksi. Lock mencegah dua proses `--apply` berjalan bersamaan. Eksekusi berikutnya berhenti ketika penanda ditemukan. Data akun, menu, dan permission yang berbeda disamakan dari apps. PIN produksi dipertahankan. Sesi yang berbeda dicabut agar pengguna login ulang. Command tidak menghapus data tambahan di produksi dan berhenti jika menemukan akun aktif, menu, atau permission tanpa pasangan sumber.

Setelah runtime memakai produksi, jangan menjalankan command lama lain yang menyalin data apps ke produksi. Verifikasi kesetaraan terhadap apps hanya berlaku saat cutover. Data produksi dapat berubah setelahnya. Jangan menghapus penanda untuk sinkronisasi ulang tanpa rekonsiliasi dan backup.
