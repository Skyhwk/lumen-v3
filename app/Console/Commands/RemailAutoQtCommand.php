<?php

namespace App\Console\Commands;

use App\Services\QuotationGenerate\QuotationAutoQtRemailService;
use Illuminate\Console\Command;

class RemailAutoQtCommand extends Command
{
    protected $signature = 'remailAutoQt
        {--promo= : ID Auto_November_2026 (dev 72, produksi 74)}
        {--customer= : Batasi ke satu id_pelanggan}
        {--limit= : Batas jumlah QT yang siap dikirim}
        {--detail : Tampilkan nomor QT, hasil pemeriksaan dan masa berlaku baru}
        {--dry-run : Hanya periksa data (default)}
        {--test : Kirim hanya ke alamat tes tanpa mengubah QT atau link (default 2 QT)}
        {--email= : Satu alamat penerima, wajib untuk --test}
        {--execute : Kirim ulang email dan perpanjang masa berlaku 30 hari}';

    protected $description = 'Kirim ulang Auto QT November 2026 yang belum di-follow-up menggunakan PDF dan link yang sudah ada.';

    private const LABELS = [
        'followed' => 'Status follow-up sudah terisi',
        'pending' => 'Belum di-follow-up (NULL)',
        'ordered' => 'Sudah order',
        'already_sent' => 'Sudah dikirim ulang',
        'blocked' => 'Status atau identitas QT tidak memenuhi syarat',
        'missing_documents' => 'PDF atau link belum tersedia / tidak cocok',
        'never_sent' => 'Dokumen lengkap tetapi belum pernah dikirim',
        'invalid_contact' => 'Sales atau email PIC tidak valid',
        'ready' => 'Siap dikirim ulang',
        'selected' => 'Jumlah email yang direncanakan',
        'changed' => 'Dilewati saat cek ulang',
        'sent' => 'Berhasil dikirim ulang dan diperpanjang',
        'failed' => 'Gagal diproses',
    ];

    public function handle(QuotationAutoQtRemailService $service): int
    {
        $execute = (bool) $this->option('execute');
        $test = (bool) $this->option('test');
        $dryRun = (bool) $this->option('dry-run') || (!$execute && !$test);
        $email = trim((string) $this->option('email'));
        if ($execute && ($test || $dryRun)) {
            $this->error('--execute tidak dapat digabung dengan --test atau --dry-run.');
            return self::FAILURE;
        }
        if (!$test && $this->input->hasParameterOption('--email')) {
            $this->error('--email hanya boleh digunakan bersama --test.');
            return self::FAILURE;
        }
        if ($test && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error('Mode --test memerlukan satu alamat --email yang valid.');
            return self::FAILURE;
        }

        $promo = $this->option('promo');
        $limit = $this->option('limit');
        $customer = $this->option('customer');
        if (!preg_match('/^[1-9][0-9]*$/D', (string) $promo)) {
            $this->error('Gunakan --promo=72 di dev atau --promo=74 di produksi.');
            return self::FAILURE;
        }
        if ($this->input->hasParameterOption('--limit') && !preg_match('/^[1-9][0-9]*$/D', (string) $limit)) {
            $this->error('--limit harus berupa bilangan bulat positif.');
            return self::FAILURE;
        }
        if ($this->input->hasParameterOption('--customer') && trim((string) $customer) === '') {
            $this->error('--customer tidak boleh kosong.');
            return self::FAILURE;
        }

        $labels = self::LABELS;
        if ($test) {
            $limit = $limit ?? QuotationAutoQtRemailService::DEFAULT_TEST_LIMIT;
            $labels['sent'] = 'Email tes berhasil dikirim';
        }

        $this->info(QuotationAutoQtRemailService::PROMO_CODE . ' | promo_id ' . $promo);
        if ($dryRun) {
            $this->line('DRY RUN | Tanpa perubahan data, pembuatan dokumen atau pengiriman email.');
        } elseif ($test) {
            $this->info('TEST | Hanya ke ' . $email . ' tanpa CC/BCC. Maksimal ' . $limit . ' QT.');
            $this->line('Masa berlaku, status dan penanda pengiriman QT tetap sama.');
        } else {
            $this->line('EKSEKUSI | Email ke PIC dan BCC sesuai konfigurasi Auto QT.');
        }
        if (!$test) {
            $this->line('Masa berlaku diperpanjang 30 hari dari tanggal paling akhir antara hari ini, kedaluwarsa QT, dan kedaluwarsa link.');
        }
        $this->line('Setiap QT yang dilewati dihitung satu kali berdasarkan alasan pertama yang ditemukan.');

        try {
            $stats = $service->run(
                (int) $promo, $execute, $customer === null ? null : trim($customer),
                $limit === null ? null : (int) $limit,
                function ($number, $result, $expiry) use ($labels, $test) {
                    if ($this->option('detail') || $result === 'failed') {
                        $this->line($number . ' | ' . $labels[$result] . (!$test && $expiry ? ' | ' . $expiry : ''));
                    }
                },
                $test && !$dryRun ? $email : null
            );
        } catch (\InvalidArgumentException $e) {
            $this->error($e->getMessage());
            return self::FAILURE;
        }

        $this->info('QT aktif diperiksa: ' . ($stats['followed'] + $stats['pending']));
        foreach ($stats as $key => $count) {
            if ($dryRun && in_array($key, ['changed', 'sent', 'failed'], true)) {
                continue;
            }
            $this->line($labels[$key] . ': ' . $count);
        }
        if ($test && !$dryRun && $stats['selected'] === 0) {
            $this->warn('Tidak ada QT yang siap untuk tes. Tidak ada email dikirim. Cek alasan dengan --detail.');
        }

        return $stats['failed'] > 0 ? self::FAILURE : self::SUCCESS;
    }
}
