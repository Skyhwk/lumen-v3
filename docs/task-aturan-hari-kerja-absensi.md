# Task Penambahan Menu Aturan Hari Kerja

[Paket project](paket-project-aturan-hari-kerja-absensi.md) · [Roadmap](roadmap-aturan-hari-kerja-absensi.md)

## Urutan dan pembagian kerja

| Task | Peran usulan | Mulai setelah |
| --- | --- | --- |
| P1. Cek aturan yang berjalan | HRD dan backend | Awal |
| P2. Siapkan penyimpanan aturan | Backend pengaturan | P1 |
| P3. Buat menu Aturan Hari Kerja | Frontend | Format data menu dari P2 tersedia |
| P4. Hubungkan aturan ke Generate Absensi | Backend rekap | Aturan dari P2 sudah bisa dibaca |
| P5. Cek dampak ke Payroll | Backend rekap dan Payroll | Cara hitung dari P4 sudah bisa diuji |
| P6. Uji hasil dan siapkan rilis | QA, HRD dan Payroll | P2–P5 siap diuji |

P3 dan P4 bisa jalan paralel setelah bagian P2 yang dibutuhkan siap. Kalau P5 perlu mengubah fungsi hitung yang sama, pemilik P4 menggabungkan perubahan tersebut.

## P1. Cek aturan yang berjalan

**Kerjakan:** Cocokkan jabatan Sampler, Analyst, OB, dan OG dengan aturan yang aktif. Ambil contoh rekap dari tiap jabatan itu dan satu jabatan lain. Catat periode, tanggal kerja, tanggal masuk, dan jumlah tidak hadir. Sepakati bulan mulai, penanganan pindah jabatan, dan jadwal kosong bersama HRD dan Payroll.

**Selesai jika:** HRD sudah menyetujui daftar jabatan dan hasil rekap pembanding. Kalau satu ID jabatan dipakai untuk dua aturan berbeda, cara menanganinya sudah ditentukan.

## P2. Siapkan penyimpanan aturan

**Kerjakan:** Simpan jabatan, aturan, bulan mulai berlaku, dan riwayat siapa yang mengubah. Siapkan setelan awal dari hasil P1. Sediakan API supaya menu bisa membaca, menyimpan, dan melihat riwayat, serta Generate Absensi bisa mengambil aturan sesuai jabatan dan periode.

**Selesai jika:** Data yang salah dan permintaan tanpa izin ditolak. Dua penyimpanan bersamaan untuk jabatan dan bulan yang sama hanya menghasilkan satu aturan. Pengisian setelan awal yang dijalankan ulang tidak menggandakan atau menimpa aturan yang sudah diubah HRD.

## P3. Buat menu Aturan Hari Kerja

**Kerjakan:** Tampilkan daftar aturan dengan filter divisi, jabatan, dan periode. Buat form Tambah dan Ubah dengan pilihan dari master divisi dan jabatan. Sediakan riwayat serta pesan yang jelas jika penyimpanan gagal.

**Selesai jika:** HRD bisa melihat aturan Sampler dan Analyst saat memilih Teknis, serta OB dan OG saat memilih GA. Setelah simpan, aturan dan bulan berlakunya langsung terlihat di daftar.

## P4. Hubungkan aturan ke Generate Absensi

**Kerjakan:** Pakai aturan yang sama untuk generate manual, simulasi, dan proses bulanan. Ambil aturan berdasarkan jabatan dan periode rekap. Ikuti kalender dan jadwal shift, termasuk keputusan P1 untuk jadwal kosong dan kasus pindah jabatan. Proses bulanan tetap melewati rekap aktif seperti saat ini.

**Selesai jika:** Ketiga cara generate memberi jumlah hari kerja dan tanggal masuk yang sama untuk contoh yang sama. Uji Sabtu kerja, hari libur, scan belum lengkap, jadwal kosong, jadwal yang seluruhnya OFF, serta batas periode STAFF dan SUPERVISOR. Saat periode lama dihitung ulang, aturan periode tersebut yang dipakai.

## P5. Cek dampak ke Payroll

**Kerjakan:** Cek Preview Payroll saat rekap sudah ada dan saat belum tersedia. Cek juga hitungan hari kerja untuk cuti khusus Training dan proses pengisian ulang rekap. Pakai aturan periode yang sama pada bagian yang menghitung ulang hari kerja.

**Selesai jika:** Hasil preview dan cuti sesuai contoh uji, angka payroll yang sudah disubmit tetap sama, dan hasil uji pengisian ulang di QA mencatat karyawan yang diproses, dilewati, serta selisih jika ada. Pengisian ulang rekap produksi menunggu keputusan tersendiri.

## P6. Uji hasil dan siapkan rilis

**Kerjakan:** Bandingkan hasil di QA dengan rekap awal dari P1. Gunakan data dan kondisi rekap yang sama saat membandingkan generate manual dengan proses bulanan. Siapkan urutan pengisian aturan awal, aktivasi, dan cara mengembalikan cara baca aturan sebelumnya sambil menjaga riwayat perubahan.

**Selesai jika:** HRD dan Payroll menyetujui hasil uji untuk semua kriteria project. Aturan awal sudah dicek dan cara pemulihan sudah dicoba di QA.
