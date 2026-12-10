<?php

namespace App\Jobs;

use SimpleSoftwareIO\QrCode\Facades\QrCode;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;
use App\Models\Invoice;
use App\Models\Jadwal;
use App\Models\JobTask;
use App\Models\OrderHeader;
use App\Models\QuotationKontrakH;
use App\Models\QuotationNonKontrak;

class CreateInvoiceJob extends Job
{
    protected $orderHeaderId;
    protected $quotationType;
    protected $quotationId;
    protected $payload;

    public function __construct($orderHeaderId, $quotationType, $quotationId, array $payload)
    {
        $this->orderHeaderId = $orderHeaderId;
        $this->quotationType = $quotationType;
        $this->quotationId = $quotationId;
        $this->payload = $payload;
    }

    public function handle()
    {
        $orderHeader = OrderHeader::where('id', $this->orderHeaderId)->first();

        if (!$orderHeader) {
            Log::error('CreateInvoiceJob: order header tidak ditemukan.', [
                'order_header_id' => $this->orderHeaderId,
            ]);
            return;
        }

        $quotation = $this->resolveQuotation($orderHeader);

        if (!$quotation) {
            Log::error('CreateInvoiceJob: quotation tidak ditemukan atau tidak cocok dengan order.', [
                'order_header_id' => $this->orderHeaderId,
                'quotation_type' => $this->quotationType,
                'quotation_id' => $this->quotationId,
                'no_order' => $orderHeader->no_order,
                'no_document' => $orderHeader->no_document,
            ]);
            return;
        }

        $lockName = 'invoice-create-' . Carbon::now()->format('Y');
        $this->acquireLock($lockName);
        $createdInvoices = [];
        $transactionStarted = false;
        $mode = (string) ($this->payload['mode'] ?? 'initial');

        try {
            if ($mode !== 'additional'
                && Invoice::where('no_order', $orderHeader->no_order)->where('is_active', 1)->exists()
            ) {
                Log::info('CreateInvoiceJob: invoice order sudah ada, proses dilewati.', [
                    'no_order' => $orderHeader->no_order,
                ]);
                return;
            }

            DB::beginTransaction();
            $transactionStarted = true;

            if ($mode === 'additional') {
                $createdInvoices = $this->createAdditionalInvoices($orderHeader, $quotation);
            } elseif ($this->quotationType === 'kontrak' && ($this->payload['jenis_tagihan'] ?? null) === 'periode') {
                $createdInvoices = $this->createKontrakPeriodeInvoices($orderHeader, $quotation);
            } else {
                $createdInvoices = $this->createDefaultInvoices($orderHeader, $quotation);
            }

            DB::commit();
        } catch (\Throwable $th) {
            if ($transactionStarted) {
                DB::rollBack();
            }

            Log::error('CreateInvoiceJob: gagal membuat invoice. ' . $th->getMessage(), [
                'no_order' => $orderHeader->no_order,
                'no_document' => $quotation->no_document,
                'mode' => $mode,
                'line' => $th->getLine(),
            ]);

            throw $th;
        } finally {
            $this->releaseLock($lockName);
        }

        if (count($createdInvoices) > 0) {
            $this->renderInvoice($createdInvoices, $quotation->no_document);
        }
    }

    /**
     * Invoice tambahan dari reorder (nomor baru). Update invoice lama tetap sync di controller.
     *
     * @return list<string>
     */
    private function createAdditionalInvoices($orderHeader, $quotation)
    {
        $variant = (string) ($this->payload['variant'] ?? 'default');
        $first = (bool) ($this->payload['first'] ?? true);
        $firstPeriode = (bool) ($this->payload['first_periode'] ?? false);
        $periode = $this->payload['periode'] ?? null;

        if ($variant === 'kontrak_periode') {
            if ($periode === null || $periode === '') {
                Log::warning('CreateInvoiceJob additional kontrak_periode tanpa periode.', [
                    'no_order' => $orderHeader->no_order,
                ]);
                return [];
            }

            $no = $this->insertAdditionalKontrakPeriodeInvoice(
                $orderHeader,
                $quotation,
                (string) $periode,
                $first,
                $firstPeriode
            );

            return $no ? [$no] : [];
        }

        $no = $this->insertAdditionalDefaultInvoice($orderHeader, $quotation, $first);

        return $no ? [$no] : [];
    }

    /**
     * Mirror ReadyOrderController::createInvoice (jatuh tempo +90 hari).
     */
    private function insertAdditionalDefaultInvoice($orderHeader, $quotation, $first)
    {
        $rekening = ($quotation->total_ppn != null || $quotation->total_ppn != 0) ? 'ppn' : 'non-ppn';
        $jadwal = Jadwal::where('no_quotation', $quotation->no_document)->orderBy('tanggal', 'asc')->first();
        $jadwalTanggal = $jadwal ? $jadwal->tanggal : Carbon::now()->format('Y-m-d');
        $tanggalJatuhTempo = Carbon::parse($jadwalTanggal)->addDays(90)->format('Y-m-d');
        $cekRekening = $rekening == 'ppn' ? '4976688988' : '4978881988';
        $invoiceDate = Carbon::now();
        $noInvoice = $this->generateNoInvoice($cekRekening, $rekening, $invoiceDate);
        $expired = date('Y-m-d', strtotime($tanggalJatuhTempo . ' + 2 years'));

        $noDoc = explode('/', $orderHeader->no_document);
        $periode = (isset($noDoc[1]) && $noDoc[1] == 'QTC') ? 'all' : null;

        $tagihanAwal = str_replace(',', '', (string) ($this->payload['tagihan_awal'] ?? 0));
        $nilaiTagihan = $first
            ? (float) $tagihanAwal
            : ((float) $quotation->biaya_akhir - (float) $tagihanAwal);

        if ($nilaiTagihan <= 10) {
            return null;
        }

        $namaPerusahaan = $quotation->konsultan != null
            ? $quotation->konsultan . ' (' . $quotation->nama_perusahaan . ')'
            : $quotation->nama_perusahaan;

        $keterangan = $first
            ? ($this->payload['keterangan_tagihan'] ?? 'Total Tagihan')
            : 'Total Tagihan';

        $insert = array_merge([
            'no_quotation' => $orderHeader->no_document,
            'periode' => $periode,
            'no_order' => $orderHeader->no_order,
            'nama_perusahaan' => $namaPerusahaan,
            'pelanggan_id' => $quotation->pelanggan_ID,
            'no_invoice' => $noInvoice,
            'faktur_pajak' => null,
            'no_faktur' => null,
            'no_spk' => null,
            'no_po' => null,
            'tgl_jatuh_tempo' => $tanggalJatuhTempo,
            'keterangan_tambahan' => null,
            'tgl_faktur' => date('Y-m-d H:i:s'),
            'tgl_invoice' => $invoiceDate->format('Y-m-d H:i:s'),
            'nilai_tagihan' => $nilaiTagihan,
            'total_tagihan' => $nilaiTagihan,
            'rekening' => $cekRekening,
            'nama_pj' => 'Yulia Agustina',
            'jabatan_pj' => 'Account Receivable Adm. Supervisor',
            'keterangan' => $keterangan,
            'alamat_penagihan' => $orderHeader->alamat_kantor,
            'nama_pic' => $orderHeader->nama_pic_order,
            'no_pic' => $orderHeader->no_pic_order,
            'email_pic' => $orderHeader->email_pic_order,
            'jabatan_pic' => $orderHeader->jabatan_pic_order,
            'ppnbm' => $quotation->total_diskon,
            'ppn' => $quotation->total_ppn,
            'piutang' => $nilaiTagihan,
            'created_by' => 'System',
            'created_at' => date('Y-m-d H:i:s'),
            'is_emailed' => 0,
            'is_generate' => 0,
            'expired' => $expired,
        ], $this->proformaFieldsFromNoInvoice($noInvoice));

        Invoice::insert($insert);
        $this->generateQrInvoice($noInvoice, $insert);

        return $noInvoice;
    }

    /**
     * Mirror ReadyOrderController::createInvoiceKontrakPeriode (jatuh tempo +90 hari).
     */
    private function insertAdditionalKontrakPeriodeInvoice($orderHeader, $quotation, $periode, $first, $firstPeriode)
    {
        $detail = $quotation->detail()->where('periode_kontrak', $periode)->first();
        if (!$detail) {
            Log::warning('CreateInvoiceJob additional: detail periode tidak ditemukan.', [
                'no_document' => $quotation->no_document,
                'periode' => $periode,
            ]);
            return null;
        }

        $rekening = ($detail->total_ppn != null || $detail->total_ppn != 0) ? 'ppn' : 'non-ppn';
        $invoiceDate = $this->getInvoiceDate($periode);
        $jadwal = Jadwal::where('no_quotation', $quotation->no_document)
            ->where('periode', $periode)
            ->orderBy('tanggal', 'asc')
            ->first();
        $jadwalTanggal = $jadwal ? $jadwal->tanggal : Carbon::now()->format('Y-m-d');
        $tanggalJatuhTempo = Carbon::parse($jadwalTanggal)->addDays(90)->format('Y-m-d');
        $cekRekening = $rekening == 'ppn' ? '4976688988' : '4978881988';
        $noInvoice = $this->generateNoInvoice($cekRekening, $rekening, $invoiceDate);
        $expired = date('Y-m-d', strtotime($tanggalJatuhTempo . ' + 2 years'));

        // Reorder selisih: pakai custom_amount langsung (hindari race overwrite invoice lama).
        if (array_key_exists('custom_amount', $this->payload) && $this->payload['custom_amount'] !== null && $this->payload['custom_amount'] !== '') {
            $nilaiTagihan = (float) str_replace(',', '', (string) $this->payload['custom_amount']);
        } else {
            // Additional invoice: selalu hormati tagihan_awal dari payload bila ada.
            $hasTagihanAwal = array_key_exists('tagihan_awal', $this->payload)
                && $this->payload['tagihan_awal'] !== null
                && $this->payload['tagihan_awal'] !== '';
            $tagihanAwal = $hasTagihanAwal
                ? (float) str_replace(',', '', (string) $this->payload['tagihan_awal'])
                : ($firstPeriode ? 0.0 : (float) $detail->biaya_akhir);
            $nilaiTagihan = $first
                ? ($hasTagihanAwal || $firstPeriode ? $tagihanAwal : (float) $detail->biaya_akhir)
                : ((float) $detail->biaya_akhir - $tagihanAwal);
        }

        if ((float) $nilaiTagihan <= 10) {
            return null;
        }

        $namaPerusahaan = $quotation->konsultan != null
            ? $quotation->konsultan . ' (' . $quotation->nama_perusahaan . ')'
            : $quotation->nama_perusahaan;

        $keterangan = ($first && $firstPeriode)
            ? ($this->payload['keterangan_tagihan'] ?? 'Total Tagihan')
            : 'Total Tagihan';

        $insert = array_merge([
            'no_quotation' => $orderHeader->no_document,
            'periode' => $periode,
            'no_order' => $orderHeader->no_order,
            'nama_perusahaan' => $namaPerusahaan,
            'pelanggan_id' => $quotation->pelanggan_ID,
            'no_invoice' => $noInvoice,
            'faktur_pajak' => null,
            'no_faktur' => null,
            'no_spk' => null,
            'no_po' => null,
            'tgl_jatuh_tempo' => $tanggalJatuhTempo,
            'keterangan_tambahan' => null,
            'tgl_faktur' => date('Y-m-d H:i:s'),
            'tgl_invoice' => $invoiceDate->format('Y-m-d H:i:s'),
            'nilai_tagihan' => $nilaiTagihan,
            'total_tagihan' => $nilaiTagihan,
            'rekening' => $cekRekening,
            'nama_pj' => 'Yulia Agustina',
            'jabatan_pj' => 'Account Receivable Adm. Supervisor',
            'keterangan' => $keterangan,
            'alamat_penagihan' => $orderHeader->alamat_kantor,
            'nama_pic' => $orderHeader->nama_pic_order,
            'no_pic' => $orderHeader->no_pic_order,
            'email_pic' => $orderHeader->email_pic_order,
            'jabatan_pic' => $orderHeader->jabatan_pic_order,
            'ppnbm' => $detail->total_diskon,
            'ppn' => $detail->total_ppn,
            'piutang' => $nilaiTagihan,
            'created_by' => 'System',
            'created_at' => date('Y-m-d H:i:s'),
            'is_emailed' => 0,
            'is_generate' => 0,
            'expired' => $expired,
        ], $this->proformaFieldsFromNoInvoice($noInvoice));

        Invoice::insert($insert);
        $this->generateQrInvoice($noInvoice, $insert);

        return $noInvoice;
    }

    /**
     * Quotation harus di-resolve dari no_document order, bukan id saja (id bisa bentrok antar tabel).
     */
    private function resolveQuotation(OrderHeader $orderHeader)
    {
        $isKontrak = $this->quotationType === 'kontrak'
            || $this->isKontrakDocument($orderHeader->no_document);

        if ($isKontrak) {
            $quotation = QuotationKontrakH::with('detail')
                ->where('no_document', $orderHeader->no_document)
                ->where('is_active', true)
                ->first();

            if (!$quotation && $this->quotationId) {
                $byId = QuotationKontrakH::with('detail')->where('id', $this->quotationId)->first();
                if ($byId && $byId->no_document === $orderHeader->no_document) {
                    $quotation = $byId;
                }
            }
        } else {
            $quotation = QuotationNonKontrak::where('no_document', $orderHeader->no_document)
                ->where('is_active', true)
                ->first();

            if (!$quotation && $this->quotationId) {
                $byId = QuotationNonKontrak::where('id', $this->quotationId)->first();
                if ($byId && $byId->no_document === $orderHeader->no_document) {
                    $quotation = $byId;
                }
            }
        }

        if (!$quotation) {
            return null;
        }

        if (!$this->quotationMatchesOrder($orderHeader, $quotation)) {
            Log::error('CreateInvoiceJob: quotation tidak match dengan order header.', [
                'no_order' => $orderHeader->no_order,
                'order_no_document' => $orderHeader->no_document,
                'order_pelanggan' => $orderHeader->id_pelanggan,
                'quotation_no_document' => $quotation->no_document,
                'quotation_pelanggan' => $quotation->pelanggan_ID,
                'quotation_id' => $quotation->id,
                'quotation_type' => $this->quotationType,
            ]);
            return null;
        }

        return $quotation;
    }

    private function isKontrakDocument(?string $noDocument): bool
    {
        if ($noDocument === null || $noDocument === '') {
            return false;
        }

        $parts = explode('/', $noDocument);

        return isset($parts[1]) && $parts[1] === 'QTC';
    }

    private function quotationMatchesOrder(OrderHeader $orderHeader, $quotation): bool
    {
        if ($quotation->no_document !== $orderHeader->no_document) {
            return false;
        }

        if ((string) $quotation->pelanggan_ID !== (string) $orderHeader->id_pelanggan) {
            return false;
        }

        return true;
    }

    private function createDefaultInvoices($orderHeader, $quotation)
    {
        $createdInvoices = [];
        $createdInvoices[] = $this->insertInvoice($orderHeader, $quotation, null, true);

        if ((int) str_replace(',', '', $quotation->biaya_akhir) > $this->tagihanAwal()) {
            $createdInvoices[] = $this->insertInvoice($orderHeader, $quotation, null, false);
        }

        return array_filter($createdInvoices);
    }

    private function createKontrakPeriodeInvoices($orderHeader, $quotation)
    {
        $createdInvoices = [];
        $periode = $quotation->detail->pluck('periode_kontrak')->toArray();

        foreach ($periode as $key => $value) {
            $createdInvoices[] = $this->insertInvoice($orderHeader, $quotation, $value, true, $key == 0);

            if ($key == 0 && isset($quotation->detail[0]) && (int) $quotation->detail[0]->biaya_akhir > $this->tagihanAwal()) {
                $createdInvoices[] = $this->insertInvoice($orderHeader, $quotation, $value, false, true);
            }
        }
        return array_filter($createdInvoices);
    }

    private function insertInvoice($orderHeader, $quotation, $periode = null, $first = true, $firstPeriode = false)
    {
        $detail = null;
        if ($periode !== null) {
            $detail = $quotation->detail()->where('periode_kontrak', $periode)->first();
            if (!$detail) {
                Log::warning('CreateInvoiceJob: detail periode kontrak tidak ditemukan.', [
                    'no_document' => $quotation->no_document,
                    'periode' => $periode,
                ]);
                return null;
            }
        }

        $ppnSource = $detail ?: $quotation;
        $rekening = ($ppnSource->total_ppn != null || $ppnSource->total_ppn != 0) ? 'ppn' : 'non-ppn';
        $cekRekening = $rekening == 'ppn' ? '4976688988' : '4978881988';
        $invoiceDate = $this->getInvoiceDate($periode);
        $noInvoice = $this->generateNoInvoice($cekRekening, $rekening, $invoiceDate);
        $insert = $this->buildInvoiceData($orderHeader, $quotation, $detail, $periode, $noInvoice, $cekRekening, $invoiceDate, $first, $firstPeriode);

        if ((float) ($insert['nilai_tagihan'] ?? 0) <= 10) {
            Log::info('CreateInvoiceJob: nilai tagihan nol atau terlalu kecil, invoice dilewati.', [
                'no_order' => $orderHeader->no_order,
                'no_document' => $quotation->no_document,
                'periode' => $periode,
                'nilai_tagihan' => $insert['nilai_tagihan'] ?? 0,
            ]);
            return null;
        }

        Invoice::insert($insert);
        $this->generateQrInvoice($noInvoice, $insert);

        return $noInvoice;
    }

    private function generateNoInvoice($cekRekening, $rekening, Carbon $invoiceDate)
    {
        $invoiceYear = $invoiceDate->format('Y');
        $shortYear = substr($invoiceYear, -2);

        $prefix = $rekening == 'ppn' ? 'INV' : 'IV';

        // Urutan hanya dari no_invoice final (INV/IV), bukan PRO-*, agar prefix tidak bentrok.
        $lastInvoice = Invoice::where('rekening', $cekRekening)
            ->whereYear('tgl_invoice', $invoiceYear)
            ->where('no_invoice', 'like', "ISL/{$prefix}/{$shortYear}%")
            ->orderBy('no_invoice', 'desc')
            ->value('no_invoice');

        $defaultNo = $invoiceYear == '2024'
            ? ($rekening == 'ppn' ? '06767' : '00531')
            : '00001';

        $no = $lastInvoice ? str_pad(intval(substr($lastInvoice, -5)) + 1, 5, '0', STR_PAD_LEFT) : $defaultNo;

        return "ISL/{$prefix}/{$shortYear}{$no}";
    }

    private function buildInvoiceData($orderHeader, $quotation, $detail, $periode, $noInvoice, $cekRekening, Carbon $invoiceDate, $first, $firstPeriode)
    {
        $source = $detail ?: $quotation;
        $jadwal = $this->getJadwal($quotation->no_document, $periode);
        $tanggalJatuhTempo = Carbon::parse($jadwal)->addDays(30)->format('Y-m-d');
        $expired = date('Y-m-d', strtotime($tanggalJatuhTempo . ' + 2 years'));
        // $tagihanAwal = $periode !== null && !$firstPeriode ? $source->biaya_akhir : $this->tagihanAwal();
        $tagihanAwal = $this->tagihanAwal();
        $nilaiTagihan = 0;
        $totalTagihan = 0;
        if($firstPeriode) {
            $nilaiTagihan = $first ? $tagihanAwal : $source->biaya_akhir - $tagihanAwal;
            $totalTagihan = $first ? $tagihanAwal : $source->biaya_akhir - $tagihanAwal;
        } else {
            $nilaiTagihan = $source->biaya_akhir;
            $totalTagihan = $source->biaya_akhir;
        }
        $periodeInvoice = $periode;

        if ($periodeInvoice === null) {
            $noDoc = explode('/', $orderHeader->no_document);
            $periodeInvoice = isset($noDoc[1]) && $noDoc[1] == 'QTC' ? 'all' : null;
        }

        $keterangan = '';

        if ($periode){
            $keterangan = ($first && $firstPeriode) ? $this->payload['keterangan_tagihan'] : 'Total Tagihan';
        } else {
            $keterangan = $first ? $this->payload['keterangan_tagihan'] : 'Total Tagihan';
        }

        $namaPerusahaan = $quotation->konsultan != null
            ? $quotation->konsultan . ' (' . $quotation->nama_perusahaan . ')'
            : $quotation->nama_perusahaan;

        return array_merge([
            'no_quotation' => $orderHeader->no_document,
            'periode' => $periodeInvoice,
            'no_order' => $orderHeader->no_order,
            'nama_perusahaan' => $namaPerusahaan,
            'pelanggan_id' => $orderHeader->id_pelanggan,
            'no_invoice' => $noInvoice,
            'faktur_pajak' => null,
            'no_faktur' => null,
            'no_spk' => null,
            'no_po' => null,
            'tgl_jatuh_tempo' => $tanggalJatuhTempo,
            'keterangan_tambahan' => null,
            'tgl_faktur' => date('Y-m-d H:i:s'),
            'tgl_invoice' => $invoiceDate->format('Y-m-d H:i:s'),
            'nilai_tagihan' => $nilaiTagihan,
            'total_tagihan' => $totalTagihan,
            'rekening' => $cekRekening,
            'nama_pj' => 'Yulia Agustina',
            'jabatan_pj' => 'Account Receivable Adm. Supervisor',
            'keterangan' => $keterangan,
            'alamat_penagihan' => $orderHeader->alamat_kantor,
            'nama_pic' => $orderHeader->nama_pic_order,
            'no_pic' => $orderHeader->no_pic_order,
            'email_pic' => $orderHeader->email_pic_order,
            'jabatan_pic' => $orderHeader->jabatan_pic_order,
            'ppnbm' => $source->total_diskon,
            'ppn' => $source->total_ppn,
            'piutang' => $first ? $source->biaya_akhir : $source->biaya_akhir - $tagihanAwal,
            'created_by' => 'System',
            'created_at' => date('Y-m-d H:i:s'),
            'is_emailed' => 0,
            'is_generate' => 0,
            'expired' => $expired,
        ], $this->proformaFieldsFromNoInvoice($noInvoice));
    }

    /**
     * Bentuk pasangan PRO dari no_invoice final yang sudah diterbitkan.
     * ISL/INV/YY##### → ISL/PRO-INV/YY#####
     * ISL/IV/YY#####  → ISL/PRO-IV/YY#####
     * Format lain (invoice lama) → no_proforma null, flag 0.
     *
     * @return array{no_proforma_invoice: ?string, is_proforma_invoice: int}
     */
    private function proformaFieldsFromNoInvoice(string $noInvoice): array
    {
        $proforma = $this->deriveProformaInvoiceNumber($noInvoice);

        return [
            'no_proforma_invoice' => $proforma,
            'is_proforma_invoice' => $proforma !== null ? 1 : 0,
        ];
    }

    private function deriveProformaInvoiceNumber(string $noInvoice): ?string
    {
        $parts = explode('/', $noInvoice);
        if (count($parts) < 3) {
            return null;
        }

        if ($parts[1] === 'INV') {
            $parts[1] = 'PRO-INV';
        } elseif ($parts[1] === 'IV') {
            $parts[1] = 'PRO-IV';
        } else {
            return null;
        }

        return implode('/', $parts);
    }

    private function getInvoiceDate($periode)
    {
        $today = Carbon::now();

        if ($periode === null) {
            return $today;
        }

        $invoiceDate = Carbon::createFromFormat('!Y-m-d', $periode . '-01');
        $invoiceDate->day(min($today->day, $invoiceDate->daysInMonth));

        return $invoiceDate->setTimeFrom($today);
    }

    private function getJadwal($noDocument, $periode = null)
    {
        $query = Jadwal::where('no_quotation', $noDocument);

        if ($periode !== null) {
            $query->where('periode', $periode);
        }

        $jadwal = $query->orderBy('tanggal', 'asc')->first();

        return $jadwal ? $jadwal->tanggal : Carbon::now()->format('Y-m-d');
    }

    private function generateQrInvoice($noInvoice, $insert)
    {
        // Unit test (sqlite / tanpa QrCode facade) tidak perlu generate file QR.
        if (($GLOBALS['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV') ?: null) === 'testing') {
            return;
        }

        $filename = str_replace('/', '_', $noInvoice);
        $path = public_path() . '/qr_documents/' . $filename . '.svg';

        if (!file_exists($path)) {
            $link = 'https://www.intilab.com/validation/';
            $unique = 'isldc' . (int) floor(microtime(true) * 1000);

            QrCode::size(200)->generate($link . $unique, $path);

            DB::table('qr_documents')->insert([
                'type_document' => 'invoice',
                'kode_qr' => $unique,
                'file' => $filename,
                'data' => json_encode([
                    'no_document' => $noInvoice,
                    'nama_customer' => $insert['nama_perusahaan'],
                    'type_document' => 'invoice',
                    'Tanggal_Pengesahan' => Carbon::parse($insert['tgl_invoice'])->locale('id')->isoFormat('DD MMMM YYYY'),
                    'Disahkan_Oleh' => $insert['nama_pj'],
                    'Jabatan' => $insert['jabatan_pj'],
                ]),
                'created_at' => Carbon::now(),
                'created_by' => 'System',
            ]);
        }
    }

    private function renderInvoice(array $invoiceNumbers, $noDocument)
    {
        JobTask::insert([
            'job' => 'RenderInvoice',
            'status' => 'processing',
            'no_document' => $noDocument,
            'timestamp' => Carbon::now()->format('Y-m-d H:i:s'),
        ]);

        app(Dispatcher::class)->dispatch(new RenderInvoiceJob($invoiceNumbers));
    }

    private function acquireLock($lockName)
    {
        $lockResult = DB::select('SELECT GET_LOCK(?, 30) AS acquired', [$lockName]);
        $lockAcquired = isset($lockResult[0]) && (int) $lockResult[0]->acquired === 1;

        if (!$lockAcquired) {
            throw new \Exception('Gagal mendapatkan lock create invoice: ' . $lockName);
        }
    }

    private function releaseLock($lockName)
    {
        DB::select('SELECT RELEASE_LOCK(?)', [$lockName]);
    }

    private function tagihanAwal()
    {
        return (int) str_replace(',', '', $this->payload['tagihan_awal'] ?? 0);
    }
}
