# Pengaturan Hari Kerja Absensi per Jabatan dan Periode

## Tujuan

HRD bisa mengatur pola kerja melalui menu baru **HRD → Pengaturan Hari Kerja Absensi**. Sampler dan Analyst di divisi Teknis bisa memiliki pola berbeda. HRD juga bisa mengatur TC, Security, dan jabatan lain di GA tanpa meminta perubahan kode.

Divisi hanya menjadi filter pencarian. Sistem menentukan pola dari jabatan dan bulan generate. Master Jabatan tetap seperti sekarang. Pengaturan khusus per karyawan di luar lingkup pekerjaan.

## P1 - Simpan pengaturan dan riwayat per jabatan

**Backend · Dikerjakan pertama**

**Kerjakan**

1. Buat tabel tersendiri dan API untuk daftar, tambah, edit, ganti pola, riwayat, dan pembatalan. Validasi hak akses HRD di backend.
2. Simpan jabatan, pola, bulan mulai, bulan akhir opsional, keterangan, pembuat, pengubah, dan waktu perubahan. Bulan awal dan akhir termasuk dalam masa berlaku.
3. Sediakan tiga pola yaitu Senin–Jumat, Senin–Sabtu, dan Berdasarkan Shift. Simpan satu aturan per jabatan meskipun HRD memilih banyak jabatan sekaligus.
4. Tolak periode terbalik dan periode tumpang tindih. Jika satu jabatan bermasalah, batalkan seluruh penyimpanan dan tampilkan jabatan yang bentrok.
5. Saat Change Rule, tutup aturan sebelumnya satu bulan sebelum aturan baru dimulai. Simpan keduanya dalam satu transaksi. Pertahankan riwayat yang sudah berlaku.

**Selesai jika**

- [ ] Dua jabatan dalam satu divisi bisa memiliki pola berbeda pada bulan yang sama.
- [ ] Dua permintaan bersamaan tidak menghasilkan dua aturan untuk jabatan dan bulan yang sama.
- [ ] Mengganti pola mulai Januari 2027 menutup aturan lama pada Desember 2026.
- [ ] Pengguna tanpa hak akses tidak bisa mengubah data melalui API.

## P2 - Buat menu HRD untuk mengatur hari kerja

**Frontend · Mulai setelah format API P1 disepakati**

**Kerjakan**

1. Tambahkan menu baru dengan tabel berisi divisi, jabatan, pola, periode mulai dan akhir, status, Created By, Updated By, serta aksi. Sediakan filter divisi, jabatan, dan periode.
2. Buat form Add dan Edit dengan filter divisi, pilihan beberapa jabatan, pola kerja, bulan mulai, bulan akhir, dan keterangan. Jabatan, pola, dan bulan mulai wajib diisi.
3. Tampilkan “Seterusnya” jika bulan akhir kosong. Tentukan status Mendatang, Berlaku, atau Berakhir dari periode.
4. Sediakan Change Rule untuk mengganti pola, History untuk melihat urutan perubahan, dan Delete untuk membatalkan aturan yang belum berlaku. Tampilkan dampak perubahan sebelum konfirmasi.
5. Tampilkan pesan saat data kosong, penyimpanan gagal, atau periode bentrok. Batasi tombol sesuai hak akses.

**Selesai jika**

- [ ] HRD bisa menambahkan beberapa jabatan sekaligus lalu mengganti satu jabatan tanpa mengubah yang lain.
- [ ] Riwayat menampilkan pola, periode, dan pelaku perubahan. Aturan yang sudah berlaku tidak bisa dihapus.
- [ ] Tidak ada tambahan kolom atau form di Master Jabatan.

## P3 - Terapkan aturan pada Generate Absensi

**Backend · Setelah P1**

**Kerjakan**

1. Gunakan satu cara untuk mencari aturan berdasarkan `id_jabatan` dan bulan generate di `PayrollWorkingDaysService`. Jika tidak ada aturan yang berlaku, gunakan Senin–Jumat.
2. Terapkan aturan yang sama pada preview, generate manual, generate otomatis, dan perhitungan ulang rekap. Periksa `UpdateAbsensiController`, `MonthlyAbsensiGenerateOrchestrator`, dan `GenerateMonthlyAbsensiCommand`.
3. Gunakan kalender kerja untuk Senin–Jumat. Untuk Senin–Sabtu, sertakan Sabtu dan keluarkan tanggal OFF atau Libur. Untuk Shift, hitung tanggal unik dengan jadwal kerja terisi selain OFF dan Libur. Pertahankan ketentuan absen masuk dan keluar.
4. Gunakan bulan generate untuk memilih satu aturan sepanjang periode. STAFF mengikuti bulan kalender. SUPERVISOR mengikuti tanggal 16 sampai 15 bulan berikutnya.
5. Pastikan ID divisi lama, daftar ID jabatan di konfigurasi, dan kode shift khusus tidak menimpa pola HRD. Pertahankan proses pembacaan jam shift malam.

**Selesai jika**

- [ ] Preview, generate manual, dan otomatis menghasilkan tanggal masuk, hari kerja, dan jumlah tidak hadir yang sama untuk data yang sama.
- [ ] Sampler yang dijadwalkan OFF pada Sabtu tidak dianggap alpa. Analyst dengan jadwal Minggu dihitung sesuai jadwal.
- [ ] Jabatan tanpa aturan memakai Senin–Jumat meskipun sebelumnya masuk daftar khusus.
- [ ] Periode SUPERVISOR Desember 2026 menggunakan pola Desember untuk 16 Desember 2026 sampai 15 Januari 2027.

## P4 - Jaga konsistensi rekap dan payroll saat aturan berubah

**Backend · Setelah P3**

**Kerjakan**

1. Pastikan perubahan aturan tidak otomatis mengubah rekap tersimpan atau payroll yang sudah disubmit.
2. Periksa sumber jabatan saat generate ulang setelah mutasi. Gunakan riwayat jabatan yang valid pada periode tersebut bila tersedia. Jika tidak tersedia, laporkan keterbatasannya kepada HRD sebelum menghitung ulang periode terdahulu.
3. Periksa perhitungan tanggal kerja untuk izin pelatihan dan pengisian ulang hari kerja lama di `PayrollTrainingSpecialLeaveService` dan `BackfillRekapHariKerjaCommand`. Hindari memperbarui jumlah hari kerja saja jika tanggal masuk juga perlu dihitung ulang.
4. Bandingkan rekap dan preview payroll pada data uji sebelum dan sesudah perubahan. Jangan menjalankan pembaruan massal data lama sebagai bagian dari rilis.

**Selesai jika**

- [ ] Generate ulang Desember tetap memakai aturan Desember setelah pola Januari dibuat.
- [ ] Kasus pindah jabatan diuji dan sumber jabatan historis dicatat. Tidak ada penggantian diam-diam dengan jabatan terkini.
- [ ] Perubahan aturan saja tidak mengubah rekap lama atau nominal payroll yang sudah disubmit.

## P5 - Uji bersama HRD dan siapkan peralihan

**QA dan HRD · Setelah P2 dan P4**

**Kerjakan**

1. Cocokkan seluruh jabatan yang sebelumnya memakai aturan khusus dengan daftar aktual HRD. Konfirmasi pola dan periode awal untuk setiap jabatan sebelum mengaktifkan perhitungan baru.
2. Gunakan contoh berikut sebagai data uji. HRD menentukan pola operasional TC, Security, dan setiap jabatan GA.

| Data uji | Hasil yang diharapkan |
|---|---|
| Sampler, Senin–Sabtu | Sabtu kerja dihitung, Sabtu OFF tidak dihitung |
| Analyst, Shift | Minggu terjadwal dihitung, tanggal Libur tidak dihitung |
| TC tanpa pengaturan | Hanya Senin–Jumat sesuai kalender |
| Security, Shift malam | Masuk malam dan keluar esok pagi dihitung satu kali |
| Dua jabatan GA dengan pola berbeda | Masing-masing mengikuti aturan jabatannya |
| Analyst berganti pola Januari 2027 | Desember tetap memakai pola lama, Januari memakai pola baru |

3. Bandingkan hasil manual, otomatis, dan preview payroll. Catat selisih tanggal serta jumlah hari untuk diperiksa HRD.

**Selesai jika**

- [ ] HRD sudah memeriksa pola khusus dan bulan berlakunya sebelum peralihan, termasuk periode lama yang masih perlu digenerate ulang.
- [ ] Semua skenario memiliki bukti hasil yang sesuai atau catatan masalah yang sudah diselesaikan.

## Usulan yang perlu dikonfirmasi HRD sebelum implementasi

- Jika jadwal shift kosong satu periode, hentikan generate untuk karyawan tersebut dan beri pesan. Jadwal yang seluruhnya berisi OFF atau Libur tetap dianggap sudah diisi.
- Batasi Edit pola dan periode untuk aturan mendatang. Gunakan Change Rule untuk aturan yang sudah berlaku. Jika perubahan mendatang dibatalkan, pulihkan periode aturan sebelumnya yang dipotong oleh perubahan tersebut.
