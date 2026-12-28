# Charter Project — Koreksi Otomatis SO2 saat Approve WS Udara Spektro dan Monitoring di TA → Auto Calculate

**Tipe** Feature  
**Prioritas** Normal

## Ringkasan bisnis

Saat Analis, SPV, atau Manager melakukan Approve di WS Udara → Spektro UV-VIS, sistem mengevaluasi SO2 berdasarkan konsentrasi sampel, hasil uji, dan jarak hari dari sampling sampai scan analis. Sampel yang memenuhi aturan langsung mendapat koreksi tanpa input ulang. TA dapat membandingkan hasil asli dan koreksi melalui menu Auto Calculate.

## Acceptance criteria

- [ ] Approval oleh ketiga peran mengikuti hak akses yang berlaku. Hanya SO2 pada WS Udara Spektro yang dihitung otomatis.
- [ ] Sistem menerapkan lima kondisi dan enam kelompok hari sesuai SO2.xlsx, Sheet1, A1:J6. H+0 dan sampel di luar kriteria tidak mendapat koreksi baru.
- [ ] Satu nilai koreksi yang sama tersimpan di seluruh 23 kolom koreksi milik baris yang disetujui. Konsentrasi dan hasil asli tetap utuh.
- [ ] TA → Auto Calculate menampilkan seluruh parameter Udara Spektro yang memiliki koreksi manual atau otomatis. Pengguna hanya dapat melihat daftar dan detail.
- [ ] Tim memeriksa dampak koreksi pada WS Final dan Draft LHP per satuan, termasuk hasil dari kondisi 5.
- [ ] Tidak ada tabel, kolom, atau migration baru.

## P1 — Tambahkan koreksi otomatis SO2 saat Approve WS Udara Spektro

**Kerjakan**

Tambahkan evaluasi SO2 ke proses approval yang sudah ada. Simpan aturan dalam konfigurasi PHP agar mudah disesuaikan.

**Alur teknis**

1. Pada `SpektroUvVisUdaraController::approveData()`, validasi header aktif, status approval, template 13, dan identitas parameter SO2. Gunakan relasi `id_lingkungan_header` untuk menentukan baris aktif di `ws_value_udara`.
2. Cocokkan `no_sampel` dengan `t_ftc.no_sample`. Hitung selisih tanggal kalender dari `order_detail.tanggal_sampling` sampai `t_ftc.ftc_laboratory`. Gunakan waktu yang tersimpan di FTC saat approve.
3. Baca `k_sample` sebagai konsentrasi K dan `hasil2` sebagai C1. Gunakan MDL sesuai parameter dan satuan C1. Bedakan hasil bertanda kurang dari MDL, angka nol, dan data kosong.
4. Pilih satu kondisi dari matriks di bawah. Untuk angka tetap gunakan K + angka. Untuk persentase gunakan K + (K × persentase). Untuk kondisi 5 gunakan K + 0,7800 + satu angka acak empat desimal dalam rentang yang dipilih.
5. Hitung satu kali per baris. Salin nilai yang sama ke `f_koreksi_1` sampai `f_koreksi_23`. Pertahankan `k_sample`, `data_shift`, dan seluruh `hasilN`.
6. Simpan koreksi dan approval dalam satu transaksi. Cegah proses ganda pada klik ulang atau permintaan bersamaan. Pertahankan proses `ApproveAnalystService` yang berjalan saat ini.

| Kondisi | Kriteria | H+1 | H+2 | H+3 | H+4 | H+5 | > H+5 |
|---|---|---|---|---|---|---|---|
| 1 | K 0,0001–0,3900 dan C1 < MDL | 0,7800 | 1,0764 | 1,0920 | 1,1076 | 1,1232 | 1,1466 |
| 2 | K 0,3901–0,7799 dan C1 < MDL | 0,4134 | 0,5382 | 0,5460 | 0,5538 | 0,5616 | 0,5733 |
| 3 | K 0,7800–1,2000 | 45% | 48% | 50% | 52% | 54% | 56% |
| 4 | K > 1,2000 | 35% | 38% | 40% | 42% | 44% | 47% |
| 5 | K = 0,0000 | 0,0001–0,0010 | 0,0011–0,0100 | 0,0101–0,1000 | 0,1001–0,1010 | 0,1011–0,1100 | 0,1101–0,1200 |

**Selesai jika**

- [ ] Seluruh 30 kombinasi kondisi dan waktu lulus uji. K 0,2000 dengan C1 < MDL pada H+2 menghasilkan 1,2764. K 0,7800 pada H+3 menghasilkan 1,1700.
- [ ] Batas 0,3900, 0,3901, 0,7799, 0,7800, 1,2000, dan 1,2001 masuk kondisi yang tepat. C1 sama dengan MDL tidak memenuhi kondisi 1 dan 2.
- [ ] K nol pada H+1 menghasilkan satu nilai antara 0,7801 dan 0,7810 yang identik di 23 kolom. K kosong tidak dianggap nol.
- [ ] H+0, parameter lain, dan baris lain dengan nomor sampel sama tidak berubah. Approval ganda tidak memicu perhitungan kedua. Jika penyimpanan gagal, perubahan status dan koreksi dibatalkan bersama.

## P2 — Tambahkan daftar dan View Detail di TA → Auto Calculate

**Kerjakan**

Buat menu monitoring mengikuti tampilan WS Final Udara Spektro. Pekerjaan ini dapat berjalan bersamaan dengan P1 menggunakan data koreksi existing.

**Alur teknis**

1. Gunakan pola tabel, pencarian, filter, dan detail WS Final Udara. Terapkan hak akses TA pada menu dan API.
2. Ambil seluruh parameter Spektro yang memiliki minimal satu `f_koreksi_1` sampai `f_koreksi_23` terisi. Abaikan null dan teks kosong. Angka nol tetap valid.
3. Tampilkan nomor sampel, parameter, tanggal sampling, waktu scan, dan aksi View. Pada detail, sandingkan setiap hasil asli dengan koreksi sesuai indeks dan satuannya.
4. Batasi fitur pada pembacaan data. Jangan menyimpulkan sumber koreksi manual atau otomatis hanya dari kesamaan nilai.

**Selesai jika**

- [ ] SO2 dan parameter lain dengan koreksi manual atau otomatis tampil, termasuk baris yang hanya memiliki `f_koreksi_23` atau nilai nol.
- [ ] Baris tanpa koreksi tidak muncul. Pencarian, filter, dan detail menampilkan sampel yang sesuai.
- [ ] Hanya View tersedia. Pengguna tanpa akses tidak dapat membuka daftar atau detail melalui API.

## P3 — Uji alur Approve sampai TA, WS Final, dan Draft LHP

**Kerjakan**

Setelah P1 dan P2 selesai, uji alur lengkap menggunakan data uji dan catat hasil per satuan.

**Alur teknis**

1. Ambil kondisi awal sampel dan lakukan approval dengan masing-masing peran pada sampel berbeda.
2. Bandingkan hasil perhitungan acuan, 23 kolom koreksi, detail TA, WS Final, dan Draft LHP yang baru dibuat.
3. Uji kondisi 5 dengan membuka ulang detail dan Draft. Pastikan pembacaan ulang menggunakan nilai tersimpan. Catat keterbatasan penelusuran angka acak tanpa riwayat khusus.
4. Uji reject lalu approve ulang, koreksi manual yang sudah ada, dan tanggal scan tidak valid mengikuti keputusan pada bagian terakhir.

**Selesai jika**

- [ ] Ada bukti sebelum dan sesudah untuk ketiga peran, lima kondisi, H+0, dan satu parameter selain SO2.
- [ ] Membuka TA, WS Final, atau Draft tidak menghitung ulang angka acak. Data asli tetap sama.
- [ ] Hasil yang dibaca tiap satuan terdokumentasi. Laporkan perbedaan satuan atau nilai ke penanggung jawab teknis sebelum penggunaan pada LHP resmi.

## Keputusan yang masih perlu dikonfirmasi

- Jika FTC kosong atau scan mendahului sampling, usulan awal adalah melewati koreksi dan tetap menjalankan approval.
- Jika sudah ada koreksi manual atau sampel di-approve ulang setelah reject, tentukan apakah nilai lama dipertahankan atau diganti. Tanpa riwayat khusus, sumber koreksi belum tentu dapat dibedakan.
- Pemicu yang disepakati adalah aksi Approve. Jalur yang langsung berstatus approved saat input absorbansi perlu dikonfirmasi terpisah.
