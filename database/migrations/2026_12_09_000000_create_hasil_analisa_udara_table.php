<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateHasilAnalisaUdaraTable extends Migration
{
    public function up(): void
    {
        Schema::create('hasil_analisa_udara', function (Blueprint $table) {
            // Identitas sampel dan parameter
            $table->id(); // ID unik satu hasil untuk satu percobaan pengujian.
            $table->unsignedBigInteger('id_data_kode_analisa')->nullable(); // Referensi ke data_kode_analisa.id jika tersedia.
            $table->string('kode_analisa', 10)->nullable(); // Kode pada label analisa, tanpa nomor urut label.
            $table->string('no_sampel', 100); // Nomor sampel yang digunakan untuk mencari hasil di Worksheet.
            $table->unsignedBigInteger('id_parameter'); // Referensi ke parameter.id untuk mengenali parameter yang diuji.
            $table->string('nama_parameter'); // Nama parameter saat pengujian agar riwayat tetap terbaca jika master berubah.

            // Metode dan percobaan
            $table->unsignedBigInteger('id_stp')->nullable(); // Referensi ke template_stp.id untuk form dan metode analisa.
            $table->string('jenis_analisa', 100); // Metode atau kelompok analisa, misalnya Spektro UV-VIS, ICP atau Gravimetri.
            $table->boolean('is_personal')->nullable(); // Membedakan pengukuran personal dan area jika metode mendukung keduanya.
            $table->string('jenis_pengujian', 100)->nullable(); // Jenis pengujian yang dipilih saat input, misalnya sample atau retest.
            $table->unsignedInteger('percobaan_ke')->default(1); // Urutan percobaan untuk sumber dan parameter yang sama, mulai dari 1.
            $table->string('tipe_percobaan', 30)->nullable(); // Klasifikasi percobaan, misalnya pengujian awal atau pengulangan.

            // Nilai asli dan koreksi disimpan terpisah agar hasil awal bisa ditelusuri.
            $table->json('input_analis'); // Data untuk perhitungan, misalnya absorbansi, blanko, durasi dan pengukuran per shift.
            $table->json('hasil_analisa'); // Hasil asli per satuan atau titik ukur, misalnya hasil1, hasil2 dan satuan.
            $table->json('hasil_analisa_koreksi')->nullable(); // Nilai setelah koreksi per indeks hasil, misalnya f_koreksi_2 untuk hasil2.

            // Status dan riwayat perubahan
            $table->boolean('is_active')->default(true); // Menentukan apakah baris masih aktif dalam proses pengujian.
            $table->string('created_by')->nullable(); // Pengguna atau proses yang pertama kali mencatat hasil.
            $table->dateTime('created_at')->nullable(); // Waktu hasil pertama kali dicatat.
            $table->string('updated_by')->nullable(); // Pengguna atau proses yang terakhir mengubah baris hasil.
            $table->dateTime('updated_at')->nullable(); // Waktu perubahan terakhir pada baris hasil.

            // Persetujuan hasil analisa
            $table->string('approved_atasan_by')->nullable(); // Nama atasan atau proses otomatis yang menyetujui hasil analisa.
            $table->dateTime('approved_atasan_at')->nullable(); // Waktu persetujuan hasil di tahap analisa.
            $table->string('approved_tc_by')->nullable(); // Nama petugas Technical Control yang menyetujui hasil di WS Final.
            $table->dateTime('approved_tc_at')->nullable(); // Waktu persetujuan oleh Technical Control.

            // Referensi data lama untuk mencocokkan hasil sebelum dan sesudah migrasi
            $table->unsignedBigInteger('legacy_ws_value_udara_id')->nullable(); // ID baris nilai asal di ws_value_udara.
            $table->string('legacy_header_type', 100)->nullable(); // Tabel header asal, misalnya lingkungan_header atau dustfall_header.
            $table->unsignedBigInteger('legacy_header_id')->nullable(); // ID pada tabel asal yang ditunjuk oleh legacy_header_type.

            // Identitas order dan sumber hasil
            $table->unsignedBigInteger('id_order_detail'); // ID order_detail agar hasil dengan nomor sampel yang berulang tidak tertukar.
            $table->text('no_sampel_lama')->nullable(); // Nomor sampel sebelumnya untuk penelusuran setelah perubahan nomor.
            $table->date('tanggal_terima')->nullable(); // Tanggal penerimaan sampel untuk pengurutan dan penelusuran di Worksheet.
            $table->string('sumber_analisa', 30); // Asal hasil, misalnya Input Analyst, FDL Direct atau impor instrumen.
            $table->string('referensi_analisa', 100); // Identitas sumber spesifik, misalnya ID kode analisa atau kelompok pengukuran FDL.

            // Persetujuan, catatan dan koreksi
            $table->boolean('is_approved')->default(false); // Menandai hasil yang sudah disetujui pada tahap analisa, termasuk secara otomatis.
            $table->boolean('lhps')->default(false); // Menandai hasil yang dipilih di WS Final untuk pelaporan.
            $table->text('note')->nullable(); // Keterangan pengujian dari analis atau sumber data.
            $table->json('note_migrasi')->nullable(); // Catatan migrasi, misalnya perbedaan nilai antara kedua tabel WS lama.
            $table->json('input_koreksi')->nullable(); // Faktor atau masukan untuk menghitung hasil_analisa_koreksi.

            // Penolakan, pengujian ulang dan penghapusan
            $table->text('notes_reject')->nullable(); // Alasan penolakan hasil analisa.
            $table->string('rejected_by')->nullable(); // Nama petugas yang menolak hasil.
            $table->dateTime('rejected_at')->nullable(); // Waktu penolakan hasil.
            $table->boolean('is_retest')->default(false); // Menandai hasil yang memerlukan pengujian ulang.
            $table->text('notes_reject_retest')->nullable(); // Alasan hasil dikembalikan untuk pengujian ulang.
            $table->string('deleted_by')->nullable(); // Nama petugas yang menonaktifkan hasil melalui penghapusan logis.
            $table->dateTime('deleted_at')->nullable(); // Waktu penghapusan logis untuk penelusuran riwayat.

            $table->unsignedBigInteger('legacy_ws_value_lingkungan_id')->nullable(); // ID baris asal di ws_value_lingkungan jika tersedia.

            // Satu percobaan per order detail, parameter dan referensi sumber.
            $table->unique(
                ['id_order_detail', 'id_parameter', 'sumber_analisa', 'referensi_analisa', 'percobaan_ke'],
                'hasil_udara_sumber_percobaan_unique'
            );

            // Mempercepat pencarian hasil aktif per sampel dan parameter, termasuk jika ada beberapa percobaan.
            $table->index(
                ['no_sampel', 'id_parameter', 'is_active'],
                'hasil_analisa_udara_sampel_parameter_aktif_idx'
            );
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hasil_analisa_udara');
    }
}
