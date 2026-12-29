# Penyimpanan hasil Input Analyst Udara saat submit

## Charter project

Tipe Feature · Prioritas Normal · Aplikasi Backend Lumen V3

### Ringkasan bisnis

Saat Analyst menyimpan pengujian Udara, simpan juga input asli, komponen perhitungan dan hasil WS ke `hasil_analisa_udara` untuk metode yang diaktifkan. Pertahankan penyimpanan lama agar Worksheet sampai LHP tetap berjalan seperti sekarang.

### Acceptance criteria

- [ ] Delapan metode Web menghasilkan salinan yang sesuai dengan sumber lama pada mode dual. Mode legacy dan metode nonaktif hanya menulis ke tabel lama.
- [ ] Input Analyst, data perhitungan, hasil dan koreksi tersimpan terpisah tanpa perubahan angka, indeks hasil, MDL, satuan atau pembulatan.
- [ ] Validasi sample dan retest, pengukuran bertahap, approval otomatis dan kedua jalur Other tetap mengikuti perilaku lama.
- [ ] Jika salah satu penyimpanan gagal, seluruh perubahan pada transaksi submit dibatalkan.
- [ ] Form, kontrak API dan pembacaan Worksheet hingga LHP tetap sama.

## P1 - Lengkapi proses simpan delapan metode Input Analyst Udara

### Identitas dan penugasan

Satu paket untuk satu programmer backend. Urutan 1. PIC, jam rencana dan jadwal diisi oleh koordinator.

### Deskripsi

Kerjakan integrasi pada `app/Http/Controllers/api/InputParameterController.php` dan tes integrasinya. Migration, model, konfigurasi dan `App\Services\InputAnalystUdaraWriter` sudah disiapkan. Pertahankan pemanggilan writer yang sudah ada dengan melengkapi argumennya. Swab Test memerlukan pemanggilan baru.

### Alur teknis

1. Rekam hasil submit pembanding pada database QA untuk tiap metode. Gunakan kondisi awal yang sama saat menguji legacy dan dual.
2. Di masing-masing helper, ambil hanya komponen yang sudah dihitung untuk metode tersebut. Jangan mengirim seluruh request sebagai data perhitungan. Teruskan request asli ke writer tanpa memodifikasi nilai form.
3. Panggil writer tepat sekali sesudah header dan seluruh WS lama sukses disimpan, sebelum commit, di koneksi dan transaksi yang sama. Biarkan exception mencapai rollback controller. Writer memeriksa mode dan daftar metode.
4. Lengkapi `HelperLingkungan` untuk `spektro_uv_vis`, `icp` dan `gravimetri`. Teruskan suhu, tekanan, durasi, aliran, Qs, data per shift dan nilai antara yang tersedia. Pertahankan approval absorbansi dan indeks hasil WS.
5. Di `HelperDebuPersonal` dan `HelperDustFall`, pertahankan kedua model WS. Teruskan komponen kalkulasi tambahan pada argumen ketujuh bila belum tersedia di header atau WS. Pertahankan syarat pengukuran lengkap dan hasil6 Dust Fall.
6. Di `HelperMikrobiologi`, teruskan data perhitungan lapangan termasuk volume per pengukuran dan flow_rate. Pertahankan hasil9 atau indeks lainnya sesuai hasil WS. Writer sudah membaca data_shift, volume_shift dan data_pershift dari header.
7. Di `HelperSwabTest`, tampung model hasil create yang sudah ada dan panggil writer sebelum commit seperti contoh. Jangan membuat WS kedua. Pertahankan hasil10, hasil11, hasil13, hasil14, hasil19 dan satuan.
8. Di `HelperOthers`, pertahankan kedua pemanggilan alternatif `copyOther`. Untuk tanggal terima sebelum 2025-11-01 dengan header Lingkungan aktif, koreksi hanya pasangan WS yang dipilih proses lama. Untuk WS baru, pertahankan hasil awal kosong dan f_koreksi_N. Jangan mengganti hasil awal saat koreksi.
9. Pastikan response sukses dan validasi lama tetap sama. Jangan mengubah formula, konfigurasi, struktur tabel, data historis, FDL, LIMS, frontend, Worksheet, WS Final, TQC atau LHP.

### Contoh HelperLingkungan

Ganti pemanggilan copy yang lama. Contoh ini mengambil sebagian field yang tersedia. Lengkapi sesuai cabang helper dan gunakan nilai yang benar-benar dihitung sistem.

```php
$perhitungan = [
    'suhu' => $data_parsing->suhu,
    'tekanan' => $data_parsing->tekanan,
    'durasi' => $data_parsing->durasi,
    'nilQs' => $data_parsing->nilQs,
];
app(InputAnalystUdaraWriter::class)->copy(
    $method, $request, $check, $data, $wsUdara, null, $perhitungan
);
```

Argumen keenam untuk model WsValueLingkungan bila ada. Argumen ketujuh opsional untuk komponen perhitungan tambahan. Periksa daftar CALCULATION_FIELDS pada writer. Nilai eksplisit diprioritaskan, lalu header dan WS. Tipe koreksi dibaca dari header.

### Contoh HelperSwabTest

Ganti satu baris create yang ada dengan blok berikut sebelum commit.

```php
$wsUdara = WsValueUdara::create($data_swab);
app(InputAnalystUdaraWriter::class)->copy(
    'swab_test', $request, $order_detail, $header, $wsUdara,
    null, ['luas' => $header->luas]
);
```

### Checklist tes

- [ ] Bandingkan delapan metode di QA. Lampirkan ID header, ID WS, ID hasil baru dan perbandingan nilai per indeks untuk masing-masing metode.
- [ ] Buktikan mode legacy dan metode nonaktif tidak menambah salinan. Mode dual menambah tepat satu salinan per WS baru yang didukung.
- [ ] Uji nol, NULL, desimal, tanda <, satuan, indeks berlubang, input array, data shift, pengukuran belum lengkap dan approval otomatis.
- [ ] Uji sample dan retest saat hasil lama aktif serta setelah dinonaktifkan. Hasil validasi harus sama dengan baseline.
- [ ] Uji Swab Test dan kedua jalur Other, termasuk koreksi nol dan pasangan WS yang tidak ditemukan. Pastikan record lain tidak berubah.
- [ ] Simulasikan kegagalan simpan di QA. Pastikan header, WS dan salinan kembali ke kondisi sebelum submit.
- [ ] Jalankan tes writer dan tes integrasi helper. Pastikan response serta pembacaan lama tetap berfungsi.

### Catatan rilis untuk koordinator

Konfigurasi lokal tidak ikut Git. Pastikan kode writer yang mendukung swab_test sudah tersedia sebelum memasukkan metode tersebut ke daftar dual di lingkungan tujuan. Jangan menjalankan migration ulang di database yang sudah mencatat batch 407.
