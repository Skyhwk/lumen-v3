# Migrasi riwayat hasil Direct Udara dari WS lama

## Charter project

Tipe Feature · Prioritas Normal · Aplikasi Backend Lumen V3

### Ringkasan bisnis

Salin hasil historis dari 14 menu Data Lapangan Udara di `ws_value_udara` dan `ws_value_lingkungan` ke `hasil_direct_udara`. Pertahankan nilai yang pernah terbit, koreksi, pilihan WS Final, status dan riwayat petugas. Tabel lama tetap tersedia untuk operasional dan pembandingan.

### Acceptance criteria

- [ ] Laporan mencakup 14 menu, kedua sumber WS, hasil aktif dan riwayat nonaktif. Setiap baris sumber dapat ditelusuri ke target atau alasan pengecualiannya.
- [ ] Satu pengujian yang terwakili di dua WS hanya menghasilkan satu record. Hasil Input Analyst, Other dan Subkontrak tidak ikut tersalin.
- [ ] Nilai, indeks hasil, satuan, MDL, NAB, koreksi, status, LHPS dan audit sesuai sumber. Tidak ada kalkulasi atau approval ulang.
- [ ] Data ambigu dilaporkan beserta identitas sumber dan alasan. Data lama dan hasil yang sudah ada di target tidak ditimpa.
- [ ] Dry run tidak menulis database. Pengulangan migrasi dengan sumber yang sama menghasilkan nol insert tambahan, termasuk riwayat nonaktif.
- [ ] Laporan rekonsiliasi menyatakan berapa hasil yang berhasil, sudah sesuai, tertahan dan gagal. Seluruh selisih dapat dijelaskan sebelum pengalihan pembacaan.

## P1 - Buat dan uji migrasi historis 14 menu Direct Udara

### Identitas dan penugasan

Satu paket untuk satu programmer backend. Urutan 1. PIC, jadwal dan estimasi diisi koordinator.

### Deskripsi

Buat command migrasi yang dapat dijalankan per menu atau seluruh menu. Gunakan mode SELECT saja sebagai default, dengan opsi tulis eksplisit setelah laporan diperiksa. Siapkan laporan CSV, tes dan panduan eksekusi. Cakupan hanya penyalinan data ke tabel yang sudah tersedia. Tidak mengubah controller approval, formula, struktur tabel, konfigurasi aplikasi, Worksheet, WS Final, TQC, Draft atau LHP.

### Alur teknis

1. Tetapkan batas pembacaan per sumber dan urutan ID yang stabil. Hitung total setiap tabel secara terpisah. Baca header dan FDL termasuk yang nonaktif, lalu cocokkan dari kedua arah untuk menemukan WS tanpa header dan header tanpa WS. Jangan menggunakan relasi model yang diam-diam menyaring riwayat.
2. Identifikasi sumber melalui tipe dan ID header, nomor sampel, order, parameter, STP, kategori dan anggota FDL. Periksa `id_po` terhadap order bila tersedia. Jika kosong, gunakan relasi lain yang membuktikan satu order. Jangan menebak berdasarkan nomor sampel, ID terbesar, nama parameter atau nilai yang sama.
3. Ikuti tabel pemetaan di bawah. Khusus Lingkungan, periksa STP 30 dan bukti Direct dari FDL. Singkirkan hasil Analyst yang berbagi header. Tentukan varian menu dari FDL, penanda personal dan metode yang cocok. Bila bukti tidak cukup, tahan.
4. Cocokkan WS Udara saja, WS Lingkungan saja, dan pasangan keduanya. Satukan dua sumber hanya bila terbukti mewakili satu hasil. Simpan kedua ID. Bila nilai pada indeks yang sama berbeda atau relasi bercabang, laporkan seluruh kandidat. Jangan membuat hasil baru dari FDL yang belum menghasilkan WS.
5. Susun data target sesuai kontrak di bawah. Jangan panggil jalur approval `HasilDirectUdaraWriter::write()` karena mengatur approval dan waktu. Gunakan proses insert khusus untuk mempertahankan status asli tanpa event bisnis.
6. Periksa konflik di seluruh kandidat sebelum membagi batch, termasuk antar-menu dalam kelompok yang sama dan terhadap data target hasil dual write. Tahan seluruh kelompok yang berebut satu kunci aktif. Jangan memilih baris yang kebetulan dibaca dahulu.
7. Buat laporan dry run dengan SELECT saja. Pisahkan hitungan baris fisik WS dari jumlah hasil setelah pemasangan. Laporkan juga irisan dengan 28 FDL historis di `hasil_analisa_udara` berdasarkan audit sebelumnya. Verifikasi ulang jumlahnya, jangan memindahkan atau menghapus baris tersebut.
8. Uji mode tulis pada database QA. Baca maksimal 1.000 hasil per batch, periksa ulang sumber dan target dalam transaksi, kunci order dengan urutan konsisten bersama penulis aktif. Bila sumber berubah sejak dry run, tahan dan laporkan. Insert hanya kandidat yang lolos. Jika gagal, rollback batch dan catat posisi terakhir yang sudah commit. Beri jeda 5 detik antarbatch. Simpan checkpoint di luar tabel bisnis.
9. Jalankan ulang terhadap sumber yang sama. Cocokkan identitas lama dan isi target untuk hasil aktif serta nonaktif. Lewati baris identik, laporkan perbedaan tanpa UPDATE. Hindari dua proses migrasi bersamaan. Jangan gunakan INSERT IGNORE, REPLACE atau upsert yang menimpa hasil.
10. Rekonsiliasi per menu dan kelompok. Lampirkan contoh verifikasi nilai yang dibaca WS Final sampai LHP yang sudah tersimpan untuk tiap menu yang memiliki contoh. Pertahankan perbedaan sah akibat koreksi atau MDL saat pembacaan. Serahkan command, cara melanjutkan batch gagal, hasil uji dan daftar konflik sebelum penulisan produksi.

### Pemetaan 14 menu

Kolom penghubung berikut adalah kandidat untuk diperiksa pada data historis. Validasi juga nomor sampel dan asal FDL. Kolom berawalan id_ pada tabel ini merujuk ke WS Udara, sedangkan lingkungan_header_id merujuk ke WS Lingkungan.

| Kode menu | Header dan penghubung | Data khusus |
|---|---|---|
| LINGKUNGAN_HIDUP | lingkungan_header, id_lingkungan_header atau lingkungan_header_id | hasil12/C11, hasil5/C4, hasil8/C7 |
| LINGKUNGAN_KERJA | lingkungan_header, dua relasi yang sama | Termasuk hasil18/C17 serta angin. Pertahankan tekanan kosong |
| DIRECT_LAIN | directlain_header, id_direct_lain_header | Shift, hasil1–5, 15–17, 23 |
| PARTIKULAT_METER | partikulat_header, id_partikulat_header | Pengukuran dan hasil1, 2, 16, 17 |
| KEBISINGAN | kebisingan_header, id_kebisingan_header | Durasi, min, max, LS, LM, LEQ dan hasil1/2 |
| KEBISINGAN_PERSONAL | kebisingan_header, id_kebisingan_header | Personal, pekerja, durasi, hasil1 dan NAB |
| KEBISINGAN_SOUND_METER | kebisingan_header, id_kebisingan_header | Pembacaan per shift, min, max, LS, LM, LEQ |
| PENCAHAYAAN | pencahayaan_header, id_pencahayaan_header | hasil1 numerik atau JSON, jenis, NAB, LHPS asli |
| GETARAN | getaran_header, id_getaran_header | Titik, sumbu, hasil terstruktur dan koreksi |
| GETARAN_PERSONAL | getaran_header, id_getaran_header | Personal, sumbu, satuan dan NAB |
| IKLIM_PANAS | isbb_header, id_iklim_header | hasil1/2, aktivitas, NAB dan ekuivalen |
| IKLIM_DINGIN | isbb_header, id_iklim_header | hasil1, hasil_asli, suhu, angin dan interpretasi |
| SINAR_UV | sinaruv_header, id_sinaruv_header bila tersedia | hasil1/2/3 mata, siku, betis, waktu dan NAB |
| MEDAN_LM | medanlm_header, id_medan_lm_header | hasil1, hasil_asli, hasil24–26, frekuensi dan NAB khusus bila tersedia |

### Kontrak penyimpanan

- Identitas berasal dari order, header dan parameter terverifikasi. Isi kode_menu dan id_stp sesuai sumber. Jangan memakai ID 0 sebagai pengganti ID asli.
- input_fdl memuat input yang bisa dibuktikan, tabel dan ID seluruh anggota, urutan shift, durasi dan pengukuran terkait. Jika input wajib tidak dapat ditelusuri, laporkan. Jangan mengarang data dari formula terkini.
- hasil_analisa mempertahankan hasilN pada indeks aslinya, satuan, nilai khusus menu dan JSON bertingkat. Pertahankan nol, NULL, tanda < dan presisi. Gunakan mapping C ke hasilN sesuai menu tanpa menghitung ulang.
- Pisahkan tipe_koreksi, input_koreksi, hasil_analisa_koreksi dan evaluasi_tc. Pertahankan nilai awal ketika koreksi tersedia.
- Salin is_active, is_approved atau is_approve, lhps, catatan, informasi pembuat, perubahan, approval atasan, TC dan reject sesuai bukti asal. Jangan mengganti pembuat atau tanggal yang hilang dengan operator migrasi atau waktu sekarang.
- Isi legacy_header_type, legacy_header_id dan kedua legacy_ws_value_*_id sesuai sumber yang benar-benar tersedia. Bandingkan identitas ini saat mengulang migrasi, termasuk riwayat nonaktif.
- Biarkan database menghitung kelompok_hasil dan parameter_kunci. Indeks aktif memakai id_order_detail + kelompok_hasil + parameter_kunci. Pencahayaan, kedua Getaran dan Sinar UV memakai 0 per order dalam kelompoknya. Kelompok lain memakai id_parameter. Riwayat nonaktif menghasilkan NULL. Untuk Iklim, tahan konflik Panas dengan hasil Iklim lain dalam order yang sama walaupun parameter berbeda.

### Checklist tes

- [ ] Uji WS Udara saja, WS Lingkungan saja, kedua WS cocok, kedua WS berbeda dan header tanpa WS.
- [ ] Uji nama sampel berbeda, beberapa order aktif, parameter kosong, id_po kosong, menu ambigu, header ganda dan data Analyst dengan sampel yang sama.
- [ ] Uji benturan antarmenu dan antarbatch, snapshot dual write, riwayat nonaktif dengan LHPS, koreksi nol serta input bertahap.
- [ ] Verifikasi seluruh 14 kode menu masuk laporan meskipun jumlah kandidat nol. Cantumkan tipe dan ID header, kedua ID WS, order, parameter, ID target, status, alasan dan field berbeda.
- [ ] Buktikan dry run tidak mengubah database, kegagalan batch tidak meninggalkan hasil parsial, resume berhasil dan eksekusi kedua menambah nol baris.
- [ ] Cocokkan jumlah hasil unik dengan jumlah siap atau tersalin, sudah sesuai, konflik, tidak lengkap dan gagal. Laporkan sumber di luar cakupan secara terpisah.

### Referensi

- [Desain dan catatan audit 14 menu](desain-dua-sumber-udara.md)
- [Skema dan indeks](../database/migrations/2026_12_29_090000_create_hasil_direct_udara_table.php)
- [Aturan writer approval](../app/Services/HasilDirectUdaraWriter.php)
