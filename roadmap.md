# Roadmap tahap 1 — Penyimpanan ganda saat submit Input Analyst Udara

**Batas selesai** — Analis menekan Submit, aplikasi menjalankan proses lama, transaksi selesai dan form menerima respons seperti sebelumnya. Dalam mode `dual`, hasil yang disimpan oleh proses lama juga tercatat di `hasil_analisa_udara`. Pekerjaan tahap ini berhenti di sana.

**Status** — Implementasi lokal tersedia di [InputParameterController](app/Http/Controllers/api/InputParameterController.php) dan [InputAnalystUdaraWriter](app/Services/InputAnalystUdaraWriter.php). Mode bawaan tetap `legacy`. Belum ada aktivasi di produksi. Checklist berikut juga mencakup verifikasi QA yang masih perlu dilakukan.

## 1. Batas perubahan

| Boleh dikerjakan | Harus tetap seperti semula |
|---|---|
| Pengaturan untuk mengaktifkan atau menonaktifkan salinan hasil Input Analyst Udara | Form, nomor sampel, payload, hak akses, validasi, pilihan parameter dan urutan proses |
| Pemetaan input dan hasil yang sudah tersedia ke struktur tabel baru | Pemilihan formula, sumber data, urutan shift, nilai antara, satuan, presisi, pembulatan dan MDL |
| Penulisan salinan di dalam transaksi lama sebelum commit | Header dan tabel lama yang digunakan, target insert atau update, nilai yang ditulis dan pengecekan duplikat |
| Pemeriksaan kesamaan data dan pemulihan jika penyimpanan gagal | Aturan sample, duplo, spike, retest, approval otomatis, status awal, pesan, kode respons dan pemuatan ulang daftar |

**Tidak ada perubahan setelah submit.** Worksheet, WS Final, TQC, Draft, LHP, sinkronisasi perubahan status berikutnya dan pengalihan pembaca ditunda. Approval FDL, impor instrumen, menu kode analisa, migrasi histori serta penambahan kolom evaluasi tidak termasuk. Tabel lama tetap menjadi sumber operasional. Salinan baru merekam kondisi saat submit dan belum menjadi acuan status terkini.

[Charter lengkap](docs/charter-input-analyst-udara.md) dan [daftar 80 task](docs/task-input-analyst-udara.csv) merupakan referensi lintas tahap. Untuk tahap ini gunakan hanya bagian T01–T42 yang berkaitan dengan submit dan sesuai batas di atas. T03 dibatasi sampai respons submit. T40–T42 hanya untuk uji regresi. T43–T80 tidak menjadi syarat selesai tahap ini.

## 2. Pengaturan penyimpanan

[Konfigurasi Input Analyst Udara](config/input_analyst_udara.php) mengikuti pemuatan otomatis di [bootstrap/app.php](bootstrap/app.php). Backend membaca mode melalui `config('input_analyst_udara.mode')` tanpa mengambil pilihan mode dari request pengguna.

| Mode | Penulisan lama | Salinan ke tabel baru |
|---|---|---|
| `legacy` | Tetap berjalan | Mati. Bawaan jika konfigurasi belum diisi |
| `dual` | Tetap berjalan | Aktif untuk metode yang dipilih |

Contoh aktivasi di QA untuk satu metode.

```dotenv
INPUT_ANALYST_UDARA_WRITE_MODE=dual
INPUT_ANALYST_UDARA_METHODS=spektro_uv_vis
```

- [x] Pilih metode berdasarkan cabang yang sudah diputuskan kode lama. Daftar lengkap untuk pengujian adalah `INPUT_ANALYST_UDARA_METHODS=spektro_uv_vis,icp,gravimetri,debu_personal,dust_fall,mikrobiologi,other`.
- [ ] Periksa mode dan daftar metode sebelum aktivasi. Tolak konfigurasi rilis yang tidak dikenal atau daftar kosong pada mode `dual`. Metode di luar daftar tetap memakai jalur lama.
- [ ] Untuk mematikan penulisan tambahan, set `INPUT_ANALYST_UDARA_WRITE_MODE=legacy`. Muat ulang konfigurasi sesuai mekanisme deployment dan verifikasi pada setiap instance. Jangan menghapus salinan yang sudah ada.
- [x] Jangan menyediakan mode `new_only` pada tahap ini. Penghentian penulisan lama memerlukan pekerjaan terpisah.

### Hasil verifikasi lokal dan batas pengujian

- [Tes penyimpanan](tests/Unit/InputAnalystUdaraWriterTest.php) memakai SQLite di memori. Jalankan dari root backend dengan PHP yang memiliki ekstensi PDO SQLite.

```powershell
php -d extension=pdo_sqlite vendor/bin/phpunit --no-configuration --do-not-cache-result --bootstrap vendor/autoload.php tests/Unit/InputAnalystUdaraWriterTest.php
```

- Pengujian lokal mencakup helper dan rumus asli Spektro H2S, Debu Personal, Dust Fall sample dan Mikrobiologi. Kasus lainnya mencakup pemetaan hasil, pergantian mode, pasangan koreksi dan rollback. Pengujian ini belum mencakup seluruh endpoint, konkurensi MySQL, atau seluruh variasi formula per parameter.
- Sumber salinan adalah `ANALIS`. Identitas memakai tipe dan ID header mengikuti pola histori. Insert Other menggunakan ID WS karena satu header subkontrak bisa dipakai kembali. Update Other pada histori memerlukan tepat satu pasangan order, parameter, header dan WS. Periksa kelengkapan pasangan di QA sebelum mengaktifkan `other`.
- Retest Dust Fall masih perlu diuji terpisah. Pemanggil lama mengirim ID order sebagai argumen pertama sementara [FunctionValue::valDustfall](app/Services/FunctionValue.php) mengharapkan request. Integrasi hanya berjalan bila penulisan lama berhasil. Tidak ada perubahan pada pemanggilan atau rumus tersebut.

## 3. Urutan pengerjaan

### A. Rekam perilaku sebelum perubahan

1. Telusuri [InputParameterController.addValueParamApi](app/Http/Controllers/api/InputParameterController.php) dan cabang pada tabel di bagian 4. Tandai operasi simpan, update, commit dan jalur keluar tanpa hasil.
2. Jalankan versi lama di QA dengan data tersamarkan. Simpan input, keluaran formula, isi header dan WS, status, pesan serta kode respons per cabang. Catat juga kasus yang saat ini ditolak atau belum menghasilkan nilai.
3. Siapkan data awal yang dapat dipulihkan untuk membandingkan versi lama, mode `legacy` dan mode `dual` pada kondisi identik. Catat perilaku lama yang janggal secara terpisah tanpa memperbaikinya dalam pekerjaan ini.

### B. Siapkan penulis salinan

1. Periksa [skema awal](database/migrations/2026_12_09_000000_create_hasil_analisa_udara_table.php) dan [perubahan kunci unik](database/migrations/2026_12_28_140000_remove_percobaan_columns_from_hasil_analisa_udara.php). Pastikan kombinasi `id_order_detail`, `id_parameter`, `sumber_analisa`, `referensi_analisa` sesuai skema target.
2. Periksa [model](app/Models/HasilAnalisaUdara.php) dan [service yang tersedia](app/Services/HasilAnalisaUdaraService.php). Service yang diperiksa masih mengacu pada `percobaan_ke` dan `tipe_percobaan` serta memiliki nilai bawaan FDL. Gunakan jalur penulisan khusus Input Analyst yang kompatibel dengan skema baru tanpa mengubah perilaku FDL. Gunakan kembali bagian yang sesuai.
3. Cocokkan sumber dan format referensi dengan contoh histori secara read-only. Gunakan identitas kejadian yang stabil. Jangan membuat referensi acak saat retry, mengubah referensi histori `#pN`, mewajibkan kode analisa atau menambah aturan retest.
4. Salin identitas order, parameter, STP, jenis pengujian, catatan, pelaku, waktu dan status awal dari data yang benar-benar digunakan. Simpan ID lama yang tersedia pada `legacy_header_type`, `legacy_header_id`, `legacy_ws_value_udara_id` dan `legacy_ws_value_lingkungan_id`. Jangan menggunakan ID Microbio sebagai ID WS lain.
5. Simpan hanya nilai form asli yang dikirim analis di `input_analis`, tanpa pembungkus `input_form`, pengukuran FDL, hasil antara atau salinan `data_shift`. Pertahankan tipe nilai dan urutan array. Simpan hasil per indeks, satuan dan `data_pershift` jika tersedia di `hasil_analisa`. Bila ada koreksi saat submit, pisahkan `input_koreksi` dan `hasil_analisa_koreksi`. Jangan menghitung ulang angka sebelum MDL dari teks hasil. Saat menambahkan field form baru, perbarui daftar `FORM_FIELDS` pada writer dan tes metode terkait.

Perekaman perilaku lama dan pengecekan skema dapat dimulai bersamaan. Setelah contoh JSON tersedia, tiap pengembang metode dapat menguji pemetaan secara mandiri.

### C. Sisipkan penulisan sebelum commit

1. Biarkan seluruh validasi, pemilihan metode, pengambilan data lapangan, pemanggilan rumus, perhitungan dan penyimpanan lama berjalan sesuai urutan sebelumnya. Jangan memanggil rumus kedua kali atau memodifikasi input yang sedang dipakai kode lama.
2. Bila proses lama menolak request atau tidak menghasilkan nilai, pertahankan respons semula dan jangan membuat salinan. Pada mode `legacy`, lewati seluruh akses ke tabel baru.
3. Pada mode `dual`, setelah seluruh penulisan lama untuk kejadian tersebut berhasil, gunakan data yang sudah tersedia dan ID aktual untuk menulis salinan pada koneksi dan transaksi yang sama. Sisipkan sebelum commit di tiap jalur, termasuk retest yang menulis langsung di controller.
4. Satu kejadian yang menulis dua WS menghasilkan satu salinan. Untuk update, perbarui hanya pasangan yang terverifikasi. Jika pasangan historis belum dapat dipastikan, selesaikan pemetaannya di QA sebelum mengaktifkan cabang tersebut. Jangan mengubah target lama atau membuat pasangan tebakan.
5. Commit satu kali setelah kedua sisi berhasil. Jangan menambahkan commit mandiri ke penulis salinan. Bila penulisan baru gagal, rollback seluruh perubahan submit melalui mekanisme error yang berlaku. Jangan diam-diam melanjutkan dengan penyimpanan lama saja.

**Dampak teknis mode dual** — Kegagalan tabel baru dapat menggagalkan submit yang sebelumnya cukup dengan tabel lama. Ini menjaga konsistensi kedua sisi. Perilaku bisnis untuk input, perhitungan dan hasil yang valid harus tetap sama.

## 4. Titik integrasi per metode

| Task | Jalur lama | Pemetaan dan pemeriksaan utama |
|---|---|---|
| T15–T18, T21 | Spektro UV-VIS · HelperLingkungan | LingkunganHeader dan ws_value_udara. C → hasil1, C1 → hasil2 hingga batas konfigurasi. Pertahankan pasangan O3, shift dan approval use_absorbansi. |
| T19, T22 | ICP · HelperLingkungan | Gunakan pemetaan umum, urutan shift ICP, faktor dan volume. Beberapa satuan tetap satu hasil. |
| T20, T23 | Gravimetri · HelperLingkungan | Pertahankan bobot, blanko dan volume. Kecualikan dua cabang khusus berikut. |
| T24–T26 | HelperDebuPersonal | DebuPersonalHeader dan dua WS. C15 → hasil16, C16 → hasil17. Simpan satuan sebelum dilepas dari keluaran lama. |
| T27–T31 | HelperDustFall dan retest Direct Reading dari Input Analyst | Periksa pasangan pemasangan dan pengambilan. C5 → hasil6 pada jalur biasa. Retest dapat menulis hanya ws_value_lingkungan. |
| T32–T36 | HelperMikrobiologi dan retest langsung | Dengan FDL gunakan hasil9. Jalur alternatif yang sah memakai hasil10, hasil11, hasil13, hasil14, hasil19. Verifikasi pemetaan retest ws_value_microbio secara terpisah. |
| T37–T39 | HelperOthers kategori Udara | Sebelum 1 November 2025 dengan header aktif, periksa update koreksi historis. Uji juga tepat pada batas, sesudahnya dan tanpa header. Pertahankan hasil dasar serta koreksi per indeks. |
| T40–T42 | Form dan daftar parameter | Uji submit, timeout, klik ganda, buka ulang, daftar parameter tersisa dan histori. Pertahankan tampilan berbasis nomor sampel. |

Pemetaan di atas mengikuti keluaran lama. Jika hasil penelusuran berbeda, catat perbedaannya dan sesuaikan pemetaan salinan dengan kode aktif. Jangan mengubah formula atau menambah jalur simpan lama agar sesuai dokumen.

## 5. Kriteria selesai tahap 1

- [ ] Bandingkan respons dan semua perubahan data lama pada versi awal, `legacy` dan `dual` untuk setiap metode. Normalisasi hanya ID otomatis dan waktu yang berbeda antarrun. Relasi, pelaku, nilai dan status harus sama.
- [ ] Mode `legacy` tetap dapat submit tanpa akses ke tabel baru. Pada `dual`, setiap kejadian yang berhasil memiliki satu pasangan yang tepat dan dapat ditelusuri.
- [ ] Uji input valid, nilai nol, nilai beroperator, indeks kosong, beberapa satuan, shift lengkap dan tidak lengkap, data lapangan kurang serta formula tidak tersedia. Hasil dan respons mengikuti pembanding lama.
- [ ] Uji klik ganda, retry, submit bersamaan, retest, duplo, spike dan koreksi subkontrak sesuai dukungan cabang. Hasil yang diizinkan maupun ditolak harus sama dengan proses lama. Jangan memperkenalkan pembatasan bisnis tambahan.
- [ ] Paksa kegagalan penulisan baru pada kasus insert dan update di QA. Pastikan header, WS, salinan dan status kembali ke keadaan sebelum submit.
- [ ] Uji kembali `dual` ke `legacy`. Submit berikutnya hanya menulis ke jalur lama. Pastikan salinan sebelumnya tetap utuh dan kategori lain tidak terdampak.
- [ ] Periksa diff sebelum rilis. Tidak ada perubahan formula, aturan bisnis, alur frontend, pembaca, atau aksi setelah submit. Lampirkan bukti per metode berupa input tersamarkan, respons, ID pasangan dan perbandingan data sebelum serta sesudah.

**Titik berhenti** — Tahap ini selesai saat submit Input Analyst Udara terbukti menyimpan kedua sisi secara konsisten dan pengaturan penulisan tambahan dapat dimatikan. Jangan melanjutkan perubahan modul berikutnya dalam tahap ini.
