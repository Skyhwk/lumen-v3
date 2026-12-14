# Panduan dry run Auto QT nonkontrak

Gunakan panduan ini untuk menghitung QT baru promo Desember 2026 dan memeriksa QT promo November 2026 yang bisa dikirim ulang. Kedua perintah berdiri sendiri dan bisa dijalankan dalam urutan apa pun.

**Selalu sertakan `--dry-run`.** Dalam mode ini aplikasi hanya membaca data dan memeriksa berkas. Aplikasi tidak membuat promo, QT, PDF, atau link, tidak mengubah tanggal kedaluwarsa, dan tidak mengirim email.

## 1. Pilih lingkungan dan buka terminal

Jalankan dari folder backend `lumen-v3` yang berisi file `artisan`. Di PowerShell dev, gunakan perintah berikut.

```powershell
Set-Location -LiteralPath 'C:\Project\Backend\lumen-v3'
```

Di produksi, buka terminal pada server aplikasi dan masuk ke folder rilis backend yang aktif. Pastikan versi tersebut sudah memuat kedua command. Untuk re-email, proses PHP perlu bisa membaca PDF di `public/quotation/` pada lingkungan yang diperiksa.

**Koneksi database mengikuti konfigurasi aplikasi di terminal tersebut.** Opsi `--promo` hanya memilih ID promo di database yang sedang terhubung. Mengganti `72` menjadi `74` di terminal dev tidak memindahkan koneksi ke produksi. Jangan menyalin kredensial produksi ke dev.

Cek ketersediaan command dan opsinya.

```sh
php artisan generateAutoQt --help
php artisan remailAutoQt --help
```

## 2. Jalankan dua simulasi

Pilih satu blok sesuai lingkungan. Jalankan setiap baris secara terpisah dan tunggu ringkasannya. Pastikan tulisan `DRY RUN` muncul di awal keluaran.

### Development

```sh
php artisan generateAutoQt --month=12-2026 --all --dry-run
php artisan remailAutoQt --promo=72 --dry-run --detail
```

### Produksi

```sh
php artisan generateAutoQt --month=12-2026 --all --dry-run
php artisan remailAutoQt --promo=74 --dry-run --detail
```

| Perintah | Yang disimulasikan | Angka utama di terminal |
|---|---|---|
| `generateAutoQt` | Membentuk QT baru, membuat PDF, dan mengirim email pertama | `QT baru akan dibentuk`, `Skip karena QT atau order`, `Email ke PIC akan dikirim` |
| `remailAutoQt` | Mengirim ulang link portal QT November tanpa lampiran PDF | `Belum di-follow-up (NULL)`, `Siap dikirim ulang`, `Jumlah email yang direncanakan` |

`--all` hanya mencakup alur pembentukan QT, render PDF, dan pengiriman pertama untuk promo target. Jalankan `remailAutoQt` secara terpisah untuk memeriksa pengiriman ulang November. Kedua simulasi berjalan lewat PHP langsung, tanpa menjalankan pekerjaan Python.

> **Penting untuk simulasi.** Menghapus `--dry-run` pada `generateAutoQt` dapat membuat data sungguhan. Jika disertai `--all`, prosesnya juga bisa mengirim email. Pada `remailAutoQt`, simulasi adalah mode bawaan selama tidak ada `--test` atau `--execute`. Opsi `--test` mengirim email tes jika dijalankan tanpa `--dry-run`. Opsi `--execute` mengaktifkan pengiriman ke pelanggan dan perubahan masa berlaku.

## 3. Baca hasil pembentukan QT Desember

`--month=12-2026` menentukan promo `Auto_Desember_2026`. Rentang pemeriksaan aktivitas tetap **1 Agustus 2026 sampai tanggal command dijalankan**, termasuk kedua tanggal, mengikuti waktu Jakarta. Sistem memakai `tanggal_penawaran` dan `tanggal_order`, lalu memakai `created_at` jika tanggal dokumen kosong, NULL, atau `0000-00-00`.

1. Sistem menghitung satu kali setiap `id_pelanggan` aktif yang tidak kosong.
2. Jika ada QT nonkontrak aktif **atau** order aktif dalam periode tersebut, PT dilewati. QT promo dan QT konsultan juga termasuk aktivitas. QT kontrak tidak diperiksa.
3. Untuk PT lainnya, sistem mencari QT nonkontrak aktif terakhir sebelum 1 Agustus 2026. Pencarian sumber mengabaikan QT konsultan dan promo otomatis yang dikecualikan. Jika tanggal sama, ID QT terbesar dipilih.
4. Jika QT sumber terpilih masih mengandung promo, teridentifikasi sebagai hasil otomatis, atau data pendukung sampling tidak valid, PT dilewati. Data sampling yang kosong tidak membuat sistem beralih ke QT yang lebih lama.

| Keluaran | Cara membaca |
|---|---|
| `Skip karena QT atau order` | Jumlah dari `Hanya QT nonkontrak`, `Hanya order`, dan `QT dan order`. PT yang punya keduanya dihitung sekali. |
| `Tanpa QT sumber` | Tidak ditemukan QT lama yang sesuai untuk disalin. PT ini mungkin pernah memiliki jenis penawaran lain. |
| `QT promo/otomatis` dan `Data sampling tidak valid` | Ada sumber, tetapi tidak lolos validasi lanjutan. |
| `QT baru akan dibentuk` | Jumlah kandidat setelah batas `--limit`, jika digunakan. |
| `PDF akan dibuat` | QT baru ditambah QT dari promo target yang masih menunggu render. |
| `PIC kosong/tidak valid` | QT baru tetap bisa dibentuk, tetapi email PIC tidak lolos pemeriksaan format. |
| `Email dari QT promo lama` | QT yang sudah ada **pada promo target yang sama** dan masih menunggu pengiriman pertama. Angka ini tidak mencakup re-email November. |
| `Email ke PIC akan dikirim` | Estimasi email dari QT baru ditambah email tertunda dari promo target, dengan asumsi pembentukan dan render berhasil. |

Untuk mengecek total tanpa `--limit`, jumlahkan PT yang dilewati karena aktivitas, tanpa sumber, promo/otomatis, sampling tidak valid, dan QT baru. Hasilnya harus sama dengan `PT aktif diperiksa`.

## 4. Baca hasil re-email November

Command memvalidasi kode `Auto_November_2026` pada ID promo dan QT. Gunakan **72 di dev** dan **74 di produksi**. Promo 71 dengan kode `Auto_November-2026` tidak termasuk.

Email pelanggan dan email tes hanya menyertakan link portal. Sistem tetap memeriksa PDF di server agar dokumen bisa dibuka melalui link tersebut.

- **Belum di-follow-up (NULL)** menghitung QT nonkontrak aktif dengan `status_quotation IS NULL`. Nilai string kosong tidak termasuk. Ketersediaan PDF atau link belum memengaruhi angka ini.
- **Siap dikirim ulang** menghitung QT yang lolos seluruh pemeriksaan sebelum batas jumlah.
- **Jumlah email yang direncanakan** menghitung QT siap kirim setelah `--limit` diterapkan. Gunakan angka ini untuk memperkirakan jumlah email.
- **`--detail`** menampilkan nomor QT yang diperiksa beserta alasan dilewati atau estimasi masa berlaku baru untuk QT terpilih. Hilangkan opsi ini jika hanya perlu ringkasan.

Setiap QT yang belum di-follow-up hanya dicatat pada alasan pertama yang cocok, sesuai urutan berikut.

| Urutan | Alasan dilewati |
|---|---|
| 1 | QT berstatus `ordered`, nomor QT sudah terkait order aktif, atau pelanggan punya order aktif sejak 1 Agustus 2026 sampai hari pemeriksaan. |
| 2 | QT sudah ditandai pernah dikirim ulang oleh proses November ini. |
| 3 | QT belum disetujui, ditolak, void, atau nomor dokumen maupun ID pelanggan kosong. |
| 4 | PDF tidak bisa dibaca, link nonkontrak terbaru tidak sesuai dengan `id_token`, token kosong, atau nama PDF di link berbeda dari QT. |
| 5 | Dokumen lengkap tetapi QT belum pernah dikirim (`is_emailed` belum bernilai 1). |
| 6 | ID sales kosong atau format email PIC order tidak valid. |

### Cara menghitung masa berlaku

Ambil tanggal paling akhir dari hari pemeriksaan, tanggal kedaluwarsa QT, dan tanggal kedaluwarsa link portal. Tambahkan **30 hari kalender**. Dry run hanya menampilkan proyeksi. Saat pengiriman sesungguhnya, sistem menghitung ulang berdasarkan hari kirim.

| Hari pemeriksaan | Kedaluwarsa QT | Kedaluwarsa link | Proyeksi baru |
|---|---|---|---|
| 14 Desember 2026 | 10 Desember 2026 | 10 Desember 2026 | 13 Januari 2027 |
| 14 Desember 2026 | 30 Desember 2026 | 30 Desember 2026 | 29 Januari 2027 |

**Contoh hasil dev pada 14 Desember 2026.** Dari 20 QT aktif promo 72, ada 7 berstatus terisi dan 13 berstatus NULL. Seluruh 13 QT tersebut masuk alasan PDF atau link belum tersedia sehingga rencana kirim ulang 0. Jalankan simulasi promo 74 di produksi untuk mengetahui jumlah di sana.

## 5. Simulasi terbatas dan pemeriksaan masalah

Untuk membatasi pembentukan QT baru dan rencana re-email menjadi maksimal lima kandidat masing-masing di dev, jalankan dua baris berikut.

```sh
php artisan generateAutoQt --month=12-2026 --all --dry-run --limit=5
php artisan remailAutoQt --promo=72 --dry-run --detail --limit=5
```

Pada `generateAutoQt`, `--limit` hanya membatasi QT baru. Total email bisa lebih dari lima karena ada QT promo target yang belum dikirim. Pada `remailAutoQt`, jumlah siap kirim dan alasan dilewati tetap dihitung untuk seluruh kandidat. Batas berlaku pada jumlah email yang direncanakan.

Untuk memeriksa satu pelanggan, ganti `ID_PELANGGAN` dengan nilai `master_pelanggan.id_pelanggan`. Untuk produksi, sesuaikan promo re-email ke `74`.

```sh
php artisan generateAutoQt --month=12-2026 --all --dry-run --customer=ID_PELANGGAN
php artisan remailAutoQt --promo=72 --dry-run --detail --customer=ID_PELANGGAN
```

| Gejala | Yang perlu dicek |
|---|---|
| `Could not open input file: artisan` | Pastikan terminal berada di folder backend yang berisi `artisan`. |
| `Command ... is not defined` | Cek rilis backend dan pendaftaran command di `app/Console/Kernel.php`. |
| `ID promo tidak sesuai` | Periksa lingkungan, ID, dan kode di `promo_pengujian`. Perhatikan perbedaan `_` dan `-` sebelum tahun. |
| Banyak QT berstatus NULL tetapi 0 siap dikirim | Jalankan re-email dengan `--detail`. Periksa alasan tiap nomor QT dan akses berkas PDF pada server yang menjalankan command. |
| Muncul `Email tes` saat menghitung QT baru | Periksa opsi `--test`, `--email`, dan konfigurasi `QUOTATION_GENERATE_EMAIL_TEST_MODE`. Mode tes menggunakan penerima tes sehingga hasilnya tidak mewakili validitas email PIC. |

Untuk estimasi gabungan, jumlahkan `Email ke PIC akan dikirim` dari simulasi Desember dan `Jumlah email yang direncanakan` dari simulasi November **di lingkungan yang sama**. Hasilnya menghitung pesan. Satu pelanggan atau alamat email bisa menerima lebih dari satu pesan. Dry run tidak menguji pengiriman SMTP.

## 6. Tes re-email ke satu alamat sendiri

Untuk melihat kandidat tes tanpa mengirim email, ganti `tester@example.com` dengan alamat tes dan jalankan perintah berikut di dev.

```sh
php artisan remailAutoQt --promo=72 --test --email=tester@example.com --limit=2 --detail --dry-run
```

Periksa **Jumlah email yang direncanakan**. Jika hasilnya 0, lihat alasan per nomor QT. Tes memakai syarat yang sama dengan pengiriman ke pelanggan. Command tidak membuat PDF atau link yang belum tersedia dan tidak mengambil QT dari promo lain.

Jika sudah siap menerima email tes sungguhan, hapus hanya `--dry-run` dari perintah tersebut. Untuk pengujian promo produksi, gunakan terminal produksi dan `--promo=74`. Gunakan alamat yang berhak mengakses dokumen pelanggan karena tes menyertakan link portal asli.

- `--test` memerlukan satu alamat `--email` yang valid. Hanya alamat itu yang menerima email, tanpa CC maupun BCC.
- Tanpa `--limit`, tes dibatasi dua QT. Gunakan `--customer=ID_PELANGGAN` untuk memeriksa pelanggan tertentu.
- Subjek dan isi email mengikuti template standar. Riwayat pengiriman tes dicatat di `email_history`. Membuka link asli bisa tercatat sebagai aktivitas di portal.
- Tes tidak memperpanjang masa berlaku atau mengubah `emailed_at`, `emailed_by`, dan status QT. Kandidat tetap bisa diproses lagi.
- Command menolak `--execute` bersama `--test` dan menolak `--email` tanpa `--test`.
