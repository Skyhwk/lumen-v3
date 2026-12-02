<?php

namespace App\Console\Commands;

use App\Http\Controllers\api\GenerateHasilPengujianController;
use App\Models\LinkLhp;
use App\Models\OrderHeader;
use App\Models\ppi\Users as PortalUser;
use Illuminate\Console\Command;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PDOException;
use RuntimeException;
use Throwable;

class GenerateMissingLhpLinks extends Command
{
    protected $signature = 'lhp:generate-missing-links
        {--periode=2025-12 : Periode pertama kontrak dalam format YYYY-MM}
        {--no-order= : Proses hanya nomor order yang disebutkan}
        {--dry-run : Tampilkan target dan jumlah CFR tanpa membuat Link LHP}
        {--apply : Simpan Link LHP dan token, serta buat PDF untuk LHP yang sudah rilis}
        {--operator= : Nama operator yang dicatat pada created_by}';

    protected $description = 'Lengkapi Link LHP order Kontrak berkode 25 berdasarkan periode awal';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        if ($apply && $this->option('dry-run')) {
            $this->error('Gunakan salah satu opsi: --dry-run atau --apply.');
            return self::FAILURE;
        }

        $firstPeriod = trim((string) $this->option('periode'));
        if (!preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])\z/', $firstPeriod)) {
            $this->error('Isi --periode dengan format YYYY-MM, contoh 2025-12.');
            return self::FAILURE;
        }

        $orderNumber = trim((string) $this->option('no-order'));
        if ($orderNumber === '' && $this->input->hasParameterOption('--no-order')) {
            $this->error('Isi nomor order pada --no-order.');
            return self::FAILURE;
        }

        $operator = trim((string) $this->option('operator'));
        if ($apply && $operator === '') {
            $this->error('Isi --operator dengan nama operator untuk pencatatan created_by.');
            return self::FAILURE;
        }

        try {
            $targets = $this->findTargets($orderNumber, $firstPeriod);
        } catch (PDOException $error) {
            $this->error('Gagal membaca order, Link LHP, atau akun Portal Pelanggan. Periksa koneksi database.');
            return self::FAILURE;
        }

        if ($targets === []) {
            $this->info("Tidak ada periode tanpa Link LHP pada kontrak dengan periode awal {$firstPeriod}.");
            return self::SUCCESS;
        }

        if (!$apply) {
            $this->info('Dry-run. Menampilkan target tanpa memanggil save.');
        }

        $counts = ['READY' => 0, 'SAVED' => 0, 'SKIPPED' => 0, 'FAILED' => 0];
        foreach ($targets as [$orderNumber, $period]) {
            try {
                $process = fn () => $this->processTarget($orderNumber, $period, $apply, $operator);
                [$status, $message] = $apply ? DB::transaction($process) : $process();
            } catch (Throwable $error) {
                $status = 'FAILED';
                $message = $error instanceof PDOException ? 'Kesalahan database.' : $error->getMessage();
            }

            $counts[$status]++;
            $this->line("$status $orderNumber $period $message");
        }

        $this->line(sprintf(
            'READY=%d SAVED=%d SKIPPED=%d FAILED=%d',
            $counts['READY'], $counts['SAVED'], $counts['SKIPPED'], $counts['FAILED']
        ));

        return $counts['FAILED'] > 0 ? self::FAILURE : self::SUCCESS;
    }

    private function findTargets(string $orderNumber, string $firstPeriod): array
    {
        $orders = DB::table('order_header as oh')
            ->join('order_detail as od', 'od.id_order_header', '=', 'oh.id')
            ->when($orderNumber !== '', fn ($query) => $query->where('oh.no_order', $orderNumber))
            ->where('oh.is_active', true)
            ->where('od.is_active', true)
            ->where('oh.no_document', 'like', 'ISL/QTC/%')
            ->whereRaw('SUBSTRING(oh.no_order, CHAR_LENGTH(oh.id_pelanggan) + 1, 2) = ?', ['25'])
            ->whereRaw("NULLIF(TRIM(od.periode), '') IS NOT NULL")
            ->whereExists(function ($query) use ($firstPeriod) {
                $query->selectRaw('1')
                    ->from('order_detail as start_od')
                    ->whereColumn('start_od.id_order_header', 'oh.id')
                    ->where('start_od.is_active', true)
                    ->whereRaw("NULLIF(TRIM(start_od.periode), '') IS NOT NULL")
                    ->groupBy('start_od.id_order_header')
                    ->havingRaw('MIN(LEFT(TRIM(start_od.periode), 7)) = ?', [$firstPeriod]);
            })
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('link_lhp as existing_link')
                    ->whereColumn('existing_link.no_order', 'oh.no_order');
            })
            ->whereNotExists(function ($query) {
                $query->selectRaw('1')
                    ->from('link_lhp as ll')
                    ->whereColumn('ll.no_order', 'oh.no_order')
                    ->whereColumn('ll.periode', 'od.periode');
            })
            ->distinct()
            ->orderBy('oh.no_order')
            ->orderBy('od.periode')
            ->get(['oh.no_order', 'oh.id_pelanggan', 'od.periode']);

        if ($orders->isEmpty()) {
            return [];
        }

        $portalIds = [];
        $users = PortalUser::where('is_active', true)
            ->whereNotNull('id_pelanggan')
            ->select('id_pelanggan')
            ->cursor();

        foreach ($users as $user) {
            $customerIds = json_decode($user->id_pelanggan, true);
            if (!is_array($customerIds)) {
                continue;
            }

            foreach ($customerIds as $customerId) {
                if (is_string($customerId)) {
                    $portalIds[$customerId] = true;
                }
            }
        }

        return $orders
            ->filter(fn ($order) => isset($portalIds[$order->id_pelanggan]))
            ->map(fn ($order) => [$order->no_order, $order->periode])
            ->values()
            ->all();
    }

    private function processTarget(string $orderNumber, string $period, bool $apply, string $operator): array
    {
        if (!preg_match('/\A\d{4}-(?:0[1-9]|1[0-2])(?:-\d{2})?\z/', $period)) {
            throw new RuntimeException('Format periode order tidak valid.');
        }

        $orders = OrderHeader::query()
            ->where('no_order', $orderNumber)
            ->where('is_active', true);
        if ($apply) {
            // Serialize batch runs for the same order until save commits.
            $orders->lockForUpdate();
        }

        $order = $orders->sole();
        $yearCode = substr($order->no_order, strlen((string) $order->id_pelanggan), 2);
        if (strpos($order->no_document, 'ISL/QTC/') !== 0 || $yearCode !== '25') {
            throw new RuntimeException('Target bukan order Kontrak berkode tahun 25.');
        }

        $existingLink = LinkLhp::where('no_order', $orderNumber)
            ->where('periode', $period)
            ->exists();
        if ($existingLink) {
            return ['SKIPPED', 'Link LHP untuk periode ini sudah ada.'];
        }

        $cfrCount = $order->orderDetail()
            ->where('periode', $period)
            ->whereNotNull('cfr')
            ->whereRaw("TRIM(cfr) <> ''")
            ->distinct()
            ->count('cfr');
        if ($cfrCount === 0) {
            throw new RuntimeException('Tidak ada CFR aktif untuk periode ini.');
        }

        $headerUsedBySave = OrderHeader::where('no_document', $order->no_document)
            ->where('is_active', true)
            ->sole(['id']);
        if ((string) $headerUsedBySave->id !== (string) $order->id) {
            throw new RuntimeException('Order aktif yang dibaca oleh save tidak cocok.');
        }

        if (!$apply) {
            return ['READY', "{$cfrCount} CFR"];
        }

        $request = Request::create('/', 'POST', [
            'no_order' => $orderNumber,
            'periode' => $period,
            'no_quotation' => $order->no_document,
            'nama_perusahaan' => $order->nama_perusahaan,
            'jumlah_lhp' => $cfrCount,
        ]);
        $request->headers->set('token', $operator);
        $response = (new GenerateHasilPengujianController($request))->save($request);
        if ($response->getStatusCode() !== 200) {
            throw new RuntimeException('Pembuatan Link LHP gagal dengan HTTP ' . $response->getStatusCode() . '.');
        }

        $link = LinkLhp::where('no_order', $orderNumber)->where('periode', $period)->sole();
        if (!$link->id_token || !$link->link) {
            throw new RuntimeException('Link LHP atau token belum tersimpan lengkap.');
        }

        return ['SAVED', "Link LHP ID {$link->id}, {$cfrCount} CFR"];
    }
}
