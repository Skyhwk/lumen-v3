# Pembacaan snapshot WS Final Udara di TQC dan Draft LHP

**Tipe** Feature · **Prioritas** Normal · **Pembagian** 2 paket TQC dan 2 paket Draft

Gunakan nilai yang disetujui di WS Final untuk hasil Direct pada TQC dan pengisian awal Draft. Perubahan hasil di tabel sumber setelah approval tidak boleh mengubah hasil yang dibaca. Pertahankan rumus, MDL, satuan, pembulatan, regulasi, hak akses, tahapan approval, reject, dan format respons.

ULH utama, ULK utama, Subkontrak dan Emisi di luar cakupan. Draft ULK Sinar UV dan Draft ULK Medan Magnet tetap masuk Paket 4. Tidak ada migrasi atau perubahan proses simpan WS Final.

## Pemakaian bersama

Gunakan `app/Services/WsFinalSnapshotReader.php`. Keempat paket dapat dikerjakan paralel. Paket 1 dan 2 menggunakan `$this->tqcSnapshots($request, $noLhp)` dari `TqcDirectApprovalActions`. Helper membungkus `TqcDirectSnapshotService` dan `WsFinalSnapshotReader`, termasuk pemilihan parameter, koreksi, pasangan historis dan validasi. `rows($order)` mengembalikan objek per ID parameter. Metadata reader tersedia di `$ws->approval`. Seluruh perubahan service bersama ditangani terpusat. Programmer TQC cukup mengedit controller masing-masing.

Petunjuk pemanggilan reader secara langsung di bawah ini ditujukan untuk Draft Paket 3 dan 4. Pengujian akhir dilakukan berpasangan antara Paket 1 dan 3 serta Paket 2 dan 4.

1. Pertahankan filter kelayakan menu. Kelompokkan order per CFR. Muat satu indeks per CFR dalam request, di luar loop sampel dan parameter. Muat ulang pada request approve agar tidak memakai indeks preview yang sudah kedaluwarsa.
2. Gunakan model `OrderDetail` dengan `id`, `no_order`, `no_sampel`, `cfr`. Ambil ID dan nama lab dari parameter yang sedang diproses, misalnya entri `268;Kebisingan`. Gunakan nama lab yang dipakai WS Final, bukan label regulasi. Tentukan kode menu di backend sesuai tabel paket.
3. Reader mengambil header `is_approved = 1` dan detail `is_active = 1`. Reader mencocokkan LHP, order, sampel, nama lab, ID order detail, ID parameter dan kode menu. Format lama yang sudah punya snapshot bertipe `legacy` tetap dibaca sebagai snapshot.
4. Tangani status sebelum mapping. Contoh berikut menggunakan Pencahayaan. Variabel `$order`, `$idParameter` dan `$namaLab` berasal dari data menu. `$bacaHistoris` adalah callback milik pemanggil untuk jalur lama yang sudah diverifikasi.

```php
use App\Services\WsFinalSnapshotReader;

$index = app(WsFinalSnapshotReader::class)->forLhp($order->cfr);

// Dalam loop parameter pada LHP yang sama
$row = $index->read($order, (int) $idParameter, $namaLab, ['PENCAHAYAAN']);
if ($row['status'] === 'legacy') {
    return $bacaHistoris($order, $idParameter, $namaLab);
}
if ($row['status'] !== 'snapshot') {
    throw new \DomainException("WS Final {$order->no_sampel} / {$namaLab} — {$row['status']}");
}
return $row['hasil'];
```

| Status | Tindakan |
|---|---|
| `snapshot` | Gunakan nilai beku. Jangan timpa dengan hasil terbaru dari WS, header lama atau `hasil_direct_udara`. |
| `legacy` | Hanya jika snapshot SQL NULL dan detail yang cocok memiliki hasil. Validasi kembali pasangan historis dan menu lewat jalur lama karena detail ini tidak menyimpan ID parameter dan kode menu snapshot. Jika pasangan meragukan, laporkan. `hasil_detail` dibatasi 50 karakter dan tidak aman untuk membangun JSON. |
| `missing` | Tidak ditemukan pasangan aktif yang disetujui. Periksa status approval dan identitas. |
| `invalid` | Data rusak, identitas berbeda, sumber tidak sesuai atau hasil kosong. |
| `ambiguous` | Lebih dari satu kandidat. Jangan memilih berdasarkan ID terbaru. |

Untuk tiga status terakhir, tampilkan masalah melalui mekanisme validasi menu. Jangan mengisi nol, memanggil jalur lama, atau meloloskan parameter bermasalah. Tangani `DomainException` contoh di atas sesuai respons validasi yang sudah ada. Argumen tidak lengkap atau CFR berbeda menghasilkan `InvalidArgumentException`.

**Pilihan nilai**

- `hasil` merupakan ringkasan sesuai prioritas writer. Gunakan untuk satu nilai final. Untuk banyak komponen, gunakan `hasil_efektif` yang menerapkan koreksi per indeks bila tersedia. Jangan menyalin ringkasan ke semua komponen. Format yang hanya menyimpan koreksi pada ringkasan tetap memakai `hasil` untuk nilai tunggalnya.
- `hasil_analisa` dan `hasil_analisa_koreksi` tetap utuh. Periksa kelengkapan komponen wajib sesuai aturan menu. Pertahankan angka nol, tanda kurang dari, desimal dan susunan objek. Decode hanya string JSON yang memang berisi objek atau array.
- `nab`, `tindakan`, `satuan`, `evaluasi_tc`, `input_fdl` tersedia sesuai isi snapshot. Untuk informasi lain lihat `snapshot`. Gunakan `id_header`, `id_detail`, `id_hasil`, `approved_by` dan `approved_at` untuk penelusuran. Jangan gunakan ID hasil sebagai ID WS lama.
- Contoh tiap paket Draft memakai `$index` di atas. Lanjutkan mapping hanya untuk status `snapshot`. Terapkan penanganan status yang sama pada seluruh contoh.

## Paket 1 — Tampilkan hasil WS Final di TQC Kebisingan, Kebisingan Personal, Iklim Kerja dan Pencahayaan

**Urutan kerja** Paralel · **Urutan** 1

### Deskripsi

Sesuaikan tampilan hasil sampel berjalan di detail, detail lapangan dan grafik TQC. Gunakan helper bersama yang sudah tersedia. Pertahankan histori LHP, informasi lapangan, evaluasi baku mutu dan format respons.

| File di app/Http/Controllers/api | Periksa |
|---|---|
| TqcKebisinganController.php | Kebisingan dan Sound Meter, min, maks, LEQ, LS, LM, LSM |
| TqcKebisinganPersonalController.php | P8J, satuan dan NAB |
| TqcIklimKerjaController.php | Iklim Panas dan Dingin, aktivitas dan NAB per parameter |
| TqcPencahayaanController.php | Hasil angka atau objek, Umum dan Lokal |

### Alur teknis

1. Kerjakan hanya empat controller di atas. Telusuri `getTrend()`, `detail()` dan `detailLapangan()` yang tersedia. Ganti sumber nilai sampel berjalan dari WS dan header lama. Pertahankan data pendukung lapangan dan riwayat pembanding.
2. Ambil model OrderDetail lengkap sesuai menu, nomor LHP, sampel dan status yang berjalan. Pastikan `id`, `cfr`, `no_sampel`, `no_order` dan `parameter` tersedia. Untuk satu LHP gunakan satu indeks sebelum loop.
3. Gunakan contoh berikut untuk Kebisingan. Sisipkan field hasil ke struktur respons lama. Jika baris sudah ada per sampel atau parameter, isi baris yang sesuai agar tidak menambah duplikat.

```php
$source = $this->tqcSnapshots($request, $noLhp);
try {
    foreach ($orderDetails as $order) {
        foreach ($source->rows($order) as $idParameter => $ws) {
            $nilai = [
                'hasil' => $ws->hasil1 ?? null,
                'leq_ls' => $ws->leq_ls ?? null,
                'leq_lm' => $ws->leq_lm ?? null,
            ];
            // Gabungkan $nilai dengan field grafik dan histori yang sudah ada.
        }
    }
} catch (\DomainException $e) {
    return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
}
```

4. Gunakan `$ws->hasil1` untuk nilai tunggal dan properti komponen terkait untuk data terstruktur. Untuk Iklim Kerja periksa `$ws->parameter` dan `$ws->kode_menu ?? null` sesuai jenis hasil. Pertahankan nilai nol, MDL, pembulatan dan tipe data respons.
5. Uji integrasi melalui detail hasil, preview, approve satu sampel dan approve satu LHP. Tidak perlu mengedit service, trait, validasi atau proses simpan approval.

### Checklist tes

- [ ] Bandingkan WS Final, detail, grafik dan preview untuk empat menu, termasuk Sound Meter, P8J, kedua jenis iklim serta Pencahayaan angka dan objek.
- [ ] LS, LM dan LSM sesuai hasil yang disetujui. Nilai nol dan koreksi tampil benar. Histori LHP tidak berubah.
- [ ] Uji beberapa sampel, parameter berbeda, data historis dan hasil yang berubah di tabel sumber.
- [ ] Uji approval satu sampel, satu LHP, WS Final ditolak dan disetujui ulang. Pastikan data bermasalah tidak lolos.
- [ ] Lampirkan perbandingan dengan Draft Paket 3 ketika integrasi siap.

## Paket 2 — Tampilkan hasil WS Final di TQC Getaran, Getaran Personal, Sinar UV, Medan Magnet dan Gelombang Mikro

**Urutan kerja** Paralel · **Urutan** 2

### Deskripsi

Gunakan helper bersama untuk mengisi hasil sampel berjalan pada detail, detail lapangan dan grafik lima menu TQC. Pertahankan pemisahan parameter, hasil per komponen, histori LHP dan format respons.

| File di app/Http/Controllers/api | Periksa |
|---|---|
| TqcGetaranController.php | Titik, sumbu, kecepatan, percepatan |
| TqcGetaranPersonalController.php | Pengukuran personal dan satuan |
| TqcSinarUvController.php | Mata, Siku dan Betis |
| TqcMedanMagnetController.php | Medan Magnet dan Gelombang Mikro, frekuensi, satuan dan NAB |

### Alur teknis

1. Kerjakan hanya empat controller di atas. Periksa `detail()`, `detailLapangan()` dan `getTrend()`. Pertahankan filter order dan parameter sesuai menu. Ambil model OrderDetail dengan `id`, `no_order`, `no_sampel`, `cfr` dan `parameter`.
2. Panggil helper sekali per LHP sebelum loop. Gunakan hasil berdasarkan ID parameter, terutama saat satu sampel memiliki beberapa parameter. Contoh berikut untuk format tiga komponen Sinar UV.

```php
$source = $this->tqcSnapshots($request, $noLhp);
try {
    foreach ($orderDetails as $order) {
        foreach ($source->rows($order) as $idParameter => $ws) {
            $mata = $ws->hasil1 ?? null;
            $siku = $ws->hasil2 ?? null;
            $betis = $ws->hasil3 ?? null;
            // Masukkan nilai ke struktur respons Sinar UV yang sudah ada.
        }
    }
} catch (\DomainException $e) {
    return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
}
```

3. Untuk UV yang berbentuk objek, baca Mata, Siku dan Betis dari objek sesuai format lama. Decode hanya string JSON. Pertahankan perilaku validasi TQC untuk hasil terstruktur.
4. Pada Getaran, pertahankan urutan titik, sumbu dan jenis pengukuran. Pada Medan Magnet dan Gelombang Mikro, teruskan request asli agar `tqcDirectMenu()` tetap membedakan `jenis` atau `menu_scope`. Gunakan `$ws->hasil24`, `hasil25`, `hasil26`, frekuensi dan NAB khusus sesuai parameter dan satuan bila tersedia.
5. Pertahankan histori lama dan metadata lapangan. Jangan membaca ulang nilai terbaru. Tidak perlu mengubah resolver bersama, service, trait ataupun approval.

### Checklist tes

- [ ] Bandingkan WS Final, detail, grafik dan preview pada lima menu.
- [ ] Uji Getaran multitik dan personal. Pastikan sumbu, satuan dan komponen tidak tertukar.
- [ ] Uji Sinar UV tiga komponen dan objek. Koreksi Siku menjadi nol tidak mengubah Mata atau Betis.
- [ ] Uji pemisahan parameter MEDAN_LM, frekuensi, NAB dan hasil tambahan. Pastikan ULK utama tetap sama.
- [ ] Uji data historis, approval satu sampel, satu LHP, WS Final ditolak dan disetujui ulang.
- [ ] Lampirkan perbandingan dengan Draft Paket 4 ketika integrasi siap.

## Paket 3 — Draft Kebisingan, Kebisingan Personal, Iklim Kerja dan Pencahayaan

**Tujuan** Isi nilai awal Draft dari snapshot setelah sampel memenuhi syarat TQC.

**Kerjakan**

1. Sesuaikan cabang pembuatan baru di `handleDatadetail()` pada `DraftUdaraKebisinganController`, `DraftUdaraKebisinganPersonalController`, `DraftUdaraIklimKerjaController` dan `DraftUdaraPencahayaanController`. Gunakan KEBISINGAN atau KEBISINGAN_SOUND_METER, KEBISINGAN_PERSONAL, IKLIM_PANAS atau IKLIM_DINGIN, dan PENCAHAYAAN sesuai menu.
2. Cek Draft tersimpan terlebih dahulu. Jika sudah ada, pertahankan header, detail, custom dan hasil edit. Untuk Draft baru, muat indeks sekali per CFR.
3. Petakan hasil kebisingan per jenis dan waktu, P8J, aktivitas dan NAB iklim serta nilai Pencahayaan ke field lama. Pertahankan format tabel, urutan titik, keterangan dan halaman custom.

```php
$row = $index->read($order, $idParameter, $namaLab, ['IKLIM_PANAS', 'IKLIM_DINGIN']);
if ($row['status'] === 'snapshot') {
    $jenis = $row['kode_menu'];
    $hasilIklim = $row['hasil_efektif'];
    $nab = $row['nab'];
}
```

**Selesai jika**

- [ ] Bandingkan Draft baru keempat menu dengan WS Final dan TQC, termasuk kedua jenis iklim dan Sound Meter.
- [ ] Simpan, edit, buka ulang dan cek preview serta PDF. Nilai edit dan custom tetap dipakai meski hasil sumber berubah.

## Paket 4 — Draft Getaran, Getaran Personal, ULK Sinar UV, ULK Medan Magnet dan Gelombang Mikro

**Tujuan** Isi Draft baru dengan hasil per titik dan per komponen tanpa kehilangan struktur data.

**Kerjakan**

1. Gunakan GETARAN, GETARAN_PERSONAL, SINAR_UV atau MEDAN_LM sesuai menu dan parameter seperti Paket 2 pada cabang Draft baru setelah lolos TQC. Pertahankan jalur Draft tersimpan seperti Paket 3.
2. Sesuaikan `DraftUdaraGetaranController` dan `DraftUdaraGetaranPersonalController`. Cocokkan titik, sumbu, jenis pengukuran, hasil dan satuan.
3. Sesuaikan `DraftUlkSinarUvController`. Baca bentuk objek maupun tiga nilai terpisah. Pertahankan nilai nol.
4. Pisahkan mapping `DraftUlkMedanMagnetController` dan `DraftGelombangMikroController` sesuai parameter. Pertahankan frekuensi, NAB, satuan dan struktur hasil termasuk komponen tambahan jika ada. Jangan mengubah `DraftUlkController` utama.

```php
$row = $index->read($order, $idParameter, $namaLab, ['SINAR_UV']);
if ($row['status'] === 'snapshot') {
    $v = $row['hasil_efektif'];
    $first = $v['hasil1'] ?? null;
    $obj = is_string($first) ? json_decode($first, true) : $first;
    $mata = is_array($obj) ? ($obj['Mata'] ?? null) : $first;
    $siku = is_array($obj) ? ($obj['Siku'] ?? null) : ($v['hasil2'] ?? null);
    $betis = is_array($obj) ? ($obj['Betis'] ?? null) : ($v['hasil3'] ?? null);
}
```

**Selesai jika**

- [ ] Kelima Draft baru sesuai WS Final dan TQC. Uji kedua format UV, Getaran multitik dan kedua menu MEDAN_LM.
- [ ] Buka ulang hasil edit dan revisi. Pastikan detail, halaman custom, preview dan PDF tetap sesuai Draft tersimpan.

## Pengujian wajib untuk setiap paket

- [ ] Ubah nilai sumber di fixture setelah approve. Hasil yang diambil tetap sesuai snapshot. Reject lalu approve ulang dan pastikan pembacaan baru memakai approval yang berlaku.
- [ ] Uji satu LHP dengan banyak sampel dan parameter, nomor sampel sama pada order lain, data historis, JSON rusak, detail nonaktif dan pasangan ganda.
- [ ] Lampirkan perbandingan WS Final dengan hasil menu yang dikerjakan pada PR. Pastikan ULH dan ULK utama serta Subkontrak tidak berubah.
