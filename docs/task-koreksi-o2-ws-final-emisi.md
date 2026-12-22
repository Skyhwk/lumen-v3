# P1 - Isi otomatis dan kunci Koreksi O₂ dari Master Regulasi di WS Final Emisi Sumber Tidak Bergerak

## Masalah

Saat membuka Koreksi O₂ di WS Final Emisi Sumber Tidak Bergerak, petugas masih harus mengetik persentase meskipun Baku Mutu sudah mencantumkannya. Nilai yang diketik bisa berbeda dari regulasi yang sedang dievaluasi.

## Solusi

Isi otomatis kolom **Koreksi Hasil O₂ (%)** dari Baku Mutu aktif untuk regulasi dan parameter yang diklik. Kunci hanya kolom tersebut jika nilainya tersedia, termasuk 0%. Jika nilainya kosong, petugas tetap bisa mengisi manual.

## Kebutuhan pengguna

1. Sebagai petugas evaluasi, saya ingin melihat nilai dari regulasi ketika membuka modal agar tidak perlu mengetik ulang.
2. Sebagai petugas evaluasi, saya ingin nilai dari regulasi terkunci agar tidak berubah tanpa sengaja.
3. Sebagai petugas evaluasi, saya ingin tetap bisa memasukkan nilai manual saat master kosong agar evaluasi dapat dilanjutkan.
4. Sebagai petugas evaluasi, saya ingin 0% tampil sebagai nilai yang sudah diisi agar tidak dianggap kosong.
5. Sebagai petugas evaluasi, saya ingin parameter yang sama pada dua regulasi mengikuti tabel yang saya buka agar nilainya tidak tertukar.
6. Sebagai petugas evaluasi, saya ingin pilihan Jenis Koreksi tetap bisa digunakan sesuai hak akses agar saya dapat melengkapi keterangan.
7. Sebagai petugas evaluasi, saya ingin nilai dan status penguncian diperbarui setiap kali modal dibuka agar data sebelumnya tidak terbawa.
8. Sebagai pemeriksa, saya ingin faktor yang digunakan saat menyimpan sesuai dengan sumber yang berlaku agar hasilnya dapat diperiksa kembali.

## Keputusan implementasi

1. Sertakan nilai Koreksi O₂ dari Baku Mutu aktif pada data evaluasi Emisi Sumber Tidak Bergerak. Gunakan pasangan regulasi dan parameter yang sama dengan Baku Mutu di baris tersebut.
2. Teruskan identitas regulasi dari tabel yang diklik beserta sampel dan parameter saat membuka modal dan mengirim koreksi. Hindari mengambil regulasi pertama secara otomatis.
3. Gunakan modal Koreksi O₂ bersama. Jika nilai master tersedia, tampilkan apa adanya dalam mode read-only. Jika kosong atau null, gunakan alur manual yang sudah ada. Kegagalan memuat data perlu menampilkan pesan dan opsi mencoba kembali.
4. Saat menyimpan, verifikasi kembali regulasi dan parameter pada backend. Gunakan faktor master jika tersedia. Jika nilai master berubah sejak modal dibuka, minta petugas memuat ulang sebelum menyimpan. Jika tidak tersedia, gunakan input manual sesuai validasi yang berlaku.
5. Pertahankan rumus dan perlakuan perhitungan faktor nol yang sudah berjalan. Pastikan nilai nol tetap terlihat dan terkunci di form. Jangan menyimpan atau menghitung ulang hanya karena modal dibuka.

## Keputusan pengujian dan kriteria selesai

Uji dari tabel evaluasi WS Final Emisi Sumber Tidak Bergerak sampai submit dan buka ulang. Periksa hasil yang terlihat dan data yang digunakan saat submit. Gunakan pola pengujian integrasi yang sudah tersedia di proyek untuk verifikasi backend. Belum ditemukan tes khusus Koreksi O₂ untuk menu ini.

- [ ] Baku Mutu berisi 7%. Modal menampilkan 7 dan tidak dapat diedit. Submit menggunakan faktor 7.
- [ ] Baku Mutu berisi 0%. Modal menampilkan 0 dan terkunci. Alur perhitungan nol tetap seperti sebelumnya.
- [ ] Baku Mutu kosong. Isi manual 12%, simpan dan verifikasi faktor yang digunakan adalah 12.
- [ ] Buka parameter dengan nilai master lalu parameter kosong. Kolom kedua bisa diedit dan tidak membawa nilai sebelumnya.
- [ ] Pada sampel dan parameter yang sama, regulasi A berisi 7% dan B berisi 11%. Buka A, B, lalu A. Nilai tampil berurutan 7, 11, 7. Submit dari B menggunakan 11.
- [ ] Jika request mengirim 15 saat master berisi 7, sistem tidak menggunakan 15.
- [ ] Jenis Koreksi tetap dapat dipilih sesuai hak akses. Membuka lalu membatalkan modal tidak mengubah hasil.
- [ ] Saat data gagal dimuat, sistem tidak membuka jalur manual seolah nilai master kosong.

## Di luar cakupan

Perubahan form Master Regulasi, rumus koreksi, batas input manual, hak akses, approval, perhitungan ulang massal, dan perubahan struktur penyimpanan hasil per regulasi.

## Catatan

Kedua menu menggunakan modal yang sama. Koordinasikan perubahan modal satu kali dan uji setiap menu secara terpisah. Jika satu hasil WS dipakai oleh beberapa regulasi, periksa dampak submit terhadap tampilan regulasi lain. Ruang lingkup ini menentukan sumber faktor saat koreksi, tanpa menjanjikan riwayat hasil terpisah per regulasi.

---

# P2 - Isi otomatis dan kunci Koreksi O₂ dari Master Regulasi di WS Final Emisi Isokinetik

## Masalah

Saat membuka Koreksi O₂ di WS Final Emisi Isokinetik, petugas masih harus mengetik persentase meskipun Baku Mutu sudah mencantumkannya. Nilai yang diketik bisa berbeda dari regulasi yang sedang dievaluasi.

## Solusi

Isi otomatis kolom **Koreksi Hasil O₂ (%)** dari Baku Mutu aktif untuk regulasi dan parameter yang diklik. Kunci hanya kolom tersebut jika nilainya tersedia, termasuk 0%. Jika nilainya kosong, petugas tetap bisa mengisi manual.

## Kebutuhan pengguna

1. Sebagai petugas evaluasi, saya ingin melihat nilai dari regulasi ketika membuka modal agar tidak perlu mengetik ulang.
2. Sebagai petugas evaluasi, saya ingin nilai dari regulasi terkunci agar tidak berubah tanpa sengaja.
3. Sebagai petugas evaluasi, saya ingin tetap bisa memasukkan nilai manual saat master kosong agar evaluasi dapat dilanjutkan.
4. Sebagai petugas evaluasi, saya ingin 0% tampil sebagai nilai yang sudah diisi agar tidak dianggap kosong.
5. Sebagai petugas evaluasi, saya ingin parameter yang sama pada dua regulasi mengikuti tabel yang saya buka agar nilainya tidak tertukar.
6. Sebagai petugas evaluasi, saya ingin pilihan Jenis Koreksi tetap bisa digunakan sesuai hak akses agar saya dapat melengkapi keterangan.
7. Sebagai petugas evaluasi, saya ingin nilai dan status penguncian diperbarui setiap kali modal dibuka agar data sebelumnya tidak terbawa.
8. Sebagai pemeriksa, saya ingin faktor yang digunakan saat menyimpan sesuai dengan sumber yang berlaku agar hasilnya dapat diperiksa kembali.

## Keputusan implementasi

1. Sertakan nilai Koreksi O₂ dari Baku Mutu aktif pada data evaluasi Emisi Isokinetik. Gunakan pasangan regulasi dan parameter yang sama dengan Baku Mutu di baris tersebut.
2. Teruskan identitas regulasi dari tabel yang diklik beserta sampel dan parameter saat membuka modal dan mengirim koreksi. Hindari mengambil regulasi pertama secara otomatis.
3. Gunakan modal Koreksi O₂ bersama. Jika nilai master tersedia, tampilkan apa adanya dalam mode read-only. Jika kosong atau null, gunakan alur manual yang sudah ada. Kegagalan memuat data perlu menampilkan pesan dan opsi mencoba kembali.
4. Saat menyimpan, verifikasi kembali regulasi dan parameter pada backend. Gunakan faktor master jika tersedia. Jika nilai master berubah sejak modal dibuka, minta petugas memuat ulang sebelum menyimpan. Jika tidak tersedia, gunakan input manual sesuai validasi yang berlaku.
5. Pertahankan rumus dan perlakuan perhitungan faktor nol yang sudah berjalan. Pastikan nilai nol tetap terlihat dan terkunci di form. Jangan menyimpan atau menghitung ulang hanya karena modal dibuka.

## Keputusan pengujian dan kriteria selesai

Uji dari tabel evaluasi WS Final Emisi Isokinetik sampai submit dan buka ulang. Periksa hasil yang terlihat dan data yang digunakan saat submit. Gunakan pola pengujian integrasi yang sudah tersedia di proyek untuk verifikasi backend. Belum ditemukan tes khusus Koreksi O₂ untuk menu ini.

- [ ] Baku Mutu berisi 7%. Modal menampilkan 7 dan tidak dapat diedit. Submit menggunakan faktor 7.
- [ ] Baku Mutu berisi 0%. Modal menampilkan 0 dan terkunci. Alur perhitungan nol tetap seperti sebelumnya.
- [ ] Baku Mutu kosong. Isi manual 12%, simpan dan verifikasi faktor yang digunakan adalah 12.
- [ ] Buka parameter dengan nilai master lalu parameter kosong. Kolom kedua bisa diedit dan tidak membawa nilai sebelumnya.
- [ ] Pada sampel dan parameter yang sama, regulasi A berisi 7% dan B berisi 11%. Buka A, B, lalu A. Nilai tampil berurutan 7, 11, 7. Submit dari B menggunakan 11.
- [ ] Jika request mengirim 15 saat master berisi 7, sistem tidak menggunakan 15.
- [ ] Jenis Koreksi tetap dapat dipilih sesuai hak akses. Membuka lalu membatalkan modal tidak mengubah hasil.
- [ ] Saat data gagal dimuat, sistem tidak membuka jalur manual seolah nilai master kosong.

## Di luar cakupan

Perubahan form Master Regulasi, rumus koreksi, batas input manual, hak akses, approval, perhitungan ulang massal, dan perubahan struktur penyimpanan hasil per regulasi.

## Catatan

Kedua menu menggunakan modal yang sama. Koordinasikan perubahan modal satu kali dan uji setiap menu secara terpisah. Jika satu hasil WS dipakai oleh beberapa regulasi, periksa dampak submit terhadap tampilan regulasi lain. Ruang lingkup ini menentukan sumber faktor saat koreksi, tanpa menjanjikan riwayat hasil terpisah per regulasi.
