<?php

namespace App\Http\Controllers\api;

use App\Models\QuotationNonKontrak;
use App\Models\QuotationKontrakH;
use App\Models\QuotationKontrakD;
use SimpleSoftwareIO\QrCode\Facades\QrCode;
use App\Models\OrderHeader;
use App\Models\MasterKaryawan;
use App\Models\MasterPelanggan;
use App\Models\PicPelanggan;
use App\Models\GenerateLink;
use App\Models\Invoice;
use App\Services\DateColumnFilterService;
use App\Services\GenerateToken;
use App\Services\InvoiceMetaHistoryService;
use App\Services\InvoiceSettlementService;
use App\Http\Controllers\Controller;
use App\Services\RenderInvoice;
use App\Services\SendEmail;
use App\Services\GetAtasan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yajra\Datatables\Datatables;
use Carbon\Carbon;


class GenerateInvoiceController extends Controller
{
    private function generateInvoiceStatusLunasSql(): string
    {
        return "
            CASE
                WHEN (COALESCE(MAX(invoice.nilai_pelunasan), 0)) <= 0 THEN 'Belum Ada Pembayaran'
                WHEN (SUM(invoice.nilai_tagihan) - (COALESCE(MAX(invoice.nilai_pelunasan), 0))) < 0 THEN 'Kelebihan Pembayaran'
                WHEN (SUM(invoice.nilai_tagihan) - (COALESCE(MAX(invoice.nilai_pelunasan), 0))) > 0 THEN 'Belum Lunas'
                ELSE 'Lunas'
            END
        ";
    }

    /**
     * Versi SQL dari InvoiceSettlementService::isSettled() untuk tombol switch di tabel.
     * Butuh join subquery pay (record pembayaran) dan wd (withdraw).
     */
    private function generateInvoiceIsLunasSql(): string
    {
        $paid = "(
            CASE
                WHEN COALESCE(MAX(pay.jumlah_record), 0) = 0 THEN COALESCE(MAX(invoice.nilai_pelunasan), 0)
                ELSE COALESCE(MAX(pay.total_kas), 0)
            END
            + CASE
                WHEN COALESCE(MAX(wd.total_withdraw), 0) > 0 THEN MAX(wd.total_withdraw)
                ELSE COALESCE(MAX(pay.total_pengurangan), 0)
            END
        )";
        $tolerance = (int) InvoiceSettlementService::LUNAS_TOLERANCE;

        return "
            CASE
                WHEN SUM(invoice.nilai_tagihan) > 0
                    AND {$paid} > 0
                    AND {$paid} + {$tolerance} >= SUM(invoice.nilai_tagihan) THEN 1
                ELSE 0
            END
        ";
    }

    private function datatablesColumnSearch(Request $request, string $name): string
    {
        foreach ((array) $request->input('columns', []) as $column) {
            if (($column['name'] ?? '') === $name) {
                return trim((string) ($column['search']['value'] ?? ''));
            }
        }

        return '';
    }

    private function applyGenerateInvoiceDateColumnFilter($query, Request $request, string $columnName, string $sqlColumn): void
    {
        $value = $this->datatablesColumnSearch($request, $columnName);
        DateColumnFilterService::apply($query, $sqlColumn, $value, [
            'likeFallback' => false,
        ]);
    }

    private function applyGenerateInvoiceIndexFilters($query, Request $request): void
    {
        $status = $this->datatablesColumnSearch($request, 'status_lunas');
        if ($status !== '') {
            $query->havingRaw('(' . $this->generateInvoiceStatusLunasSql() . ') = ?', [$status]);
        }

        $kodePromo = $this->datatablesColumnSearch($request, 'kode_promo_non_kontrak');
        if ($kodePromo !== '') {
            $like = '%' . strtolower($kodePromo) . '%';
            $query->where(function ($inner) use ($like) {
                $inner->whereRaw('LOWER(rq_non.kode_promo) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(rq_kon.kode_promo) LIKE ?', [$like]);
            });
        }

        $this->applyGenerateInvoiceDateColumnFilter($query, $request, 'tgl_invoice', 'invoice.tgl_invoice');
        $this->applyGenerateInvoiceDateColumnFilter($query, $request, 'emailed_at', 'invoice.emailed_at');
        $this->applyGenerateInvoiceDateColumnFilter($query, $request, 'tgl_jatuh_tempo', 'invoice.tgl_jatuh_tempo');
        $this->applyGenerateInvoiceDateColumnFilter($query, $request, 'created_at', 'invoice.created_at');
    }

    private static function generatePDF($noInvoice)
    {
        (new RenderInvoice())->renderInvoicePair($noInvoice);
        return true;
    }

    public function updateAlamatPenagihan(Request $request)
    {
        // dd($request->all());
        $nomorInvoice = Invoice::where('no_invoice', $request->no_invoice)->first();

        if (!$nomorInvoice) {
            return response()->json([
                'message' => 'No Invoice Tidak Ditemukan'
            ], 400);
        }

        if (str_contains($nomorInvoice->no_quotation, '/QTC')) {
            $quot = QuotationKontrakH::where('no_document', $nomorInvoice->no_quotation)->first();

            if (!$quot) {
                return response()->json([
                    'message' => 'No Quotation Tidak Ditemukan'
                ], 400);
            }

            $detailQuot = QuotationKontrakD::where('id_request_quotation_kontrak_h', $quot->id)
                ->where('periode_kontrak', $nomorInvoice->periode)
                ->first();

            if (!$detailQuot) {
                return response()->json([
                    'message' => 'No Quotation Tidak Ditemukan'
                ], 400);
            }

            $totalDiscounts = $detailQuot->total_discount_air
                + $detailQuot->total_discount_non_air
                + $detailQuot->total_discount_udara
                + $detailQuot->total_discount_gabungan
                + $detailQuot->total_discount_emisi
                + $detailQuot->total_cash_discount_persen
                + $detailQuot->total_discount_group
                + $detailQuot->total_discount_consultant
                + $detailQuot->total_custom_discount
                + $detailQuot->total_discount_transport
                + $detailQuot->total_discount_pardiem
                + $detailQuot->total_discount_pardiem24jam;

            $detailQuot->update(['total_discount' => $totalDiscounts]);

            $this->generatePDF($nomorInvoice->no_invoice);

            return response()->json(['message' => 'berhasil']);
        }

        return response()->json([
            'message' => 'No Invoice Tidak Kontrak'
        ], 400);
    }

    public function getSomeInvoice(Request $request)
    {
        // dd($request->all());
        $nomorInvoice = Invoice::where('no_invoice', $request->no_invoice)->first();

        if (!$nomorInvoice) {
            return response()->json([
                'message' => 'No Invoice Tidak Ditemukan'
            ], 400);
        }

        if (str_contains($nomorInvoice->no_quotation, '/QTC')) {
            $quot = QuotationKontrakH::where('no_document', $nomorInvoice->no_quotation)->first();

            if (!$quot) {
                return response()->json([
                    'message' => 'No Quotation Tidak Ditemukan'
                ], 400);
            }

            $detailQuot = QuotationKontrakD::where('id_request_quotation_kontrak_h', $quot->id)
                ->where('periode_kontrak', $nomorInvoice->periode)
                ->first();

            if (!$detailQuot) {
                return response()->json([
                    'message' => 'No Quotation Tidak Ditemukan'
                ], 400);
            }

            $totalDiscounts = $detailQuot->total_discount_air
                + $detailQuot->total_discount_non_air
                + $detailQuot->total_discount_udara
                + $detailQuot->total_discount_gabungan
                + $detailQuot->total_discount_emisi
                + $detailQuot->total_cash_discount_persen
                + $detailQuot->total_discount_group
                + $detailQuot->total_discount_consultant
                + $detailQuot->total_custom_discount
                + $detailQuot->total_discount_transport
                + $detailQuot->total_discount_pardiem
                + $detailQuot->total_discount_pardiem24jam;

            $detailQuot->update(['total_discount' => $totalDiscounts]);

            $this->generatePDF($nomorInvoice->no_invoice);

            return response()->json(['message' => 'berhasil']);
        }

        return response()->json([
            'message' => 'No Invoice Tidak Kontrak'
        ], 400);
    }

    //2025-08-02
    public function index(Request $request)
    {
        try {
            // dd($request->input('columns.2.search.value'));

            $data = Invoice::select(
                'invoice.no_invoice',
                DB::raw('MAX(invoice.created_by) AS created_by'),
                DB::raw('MAX(invoice.emailed_by) AS emailed_by'),
                DB::raw('MAX(invoice.emailed_at) AS emailed_at'),
                DB::raw('MAX(invoice.faktur_pajak) AS faktur_pajak'),
                DB::raw('SUM(invoice.total_tagihan) AS total_tagihan'),
                DB::raw('MAX(invoice.rekening) AS rekening'),
                DB::raw('MAX(invoice.periode) AS periode_kontrak'),
                DB::raw('MAX(invoice.keterangan) AS keterangan'),
                DB::raw('MAX(invoice.nama_pj) AS nama_pj'),
                DB::raw('MAX(invoice.jabatan_pj) AS jabatan_pj'),
                DB::raw('MAX(invoice.tgl_invoice) AS tgl_invoice'),
                DB::raw('MAX(invoice.no_faktur) AS no_faktur'),
                DB::raw('MAX(invoice.alamat_penagihan) AS alamat_penagihan'),
                DB::raw('MAX(invoice.nama_pic) AS nama_pic'),
                DB::raw('MAX(invoice.no_pic) AS no_pic'),
                DB::raw('MAX(invoice.email_pic) AS email_pic'),
                DB::raw('MAX(invoice.is_custom) AS is_custom'),
                DB::raw('MAX(invoice.keterangan_tambahan) AS keterangan_tambahan'),
                DB::raw('MAX(invoice.jabatan_pic) AS jabatan_pic'),
                DB::raw('MAX(invoice.no_po) AS no_po'),
                DB::raw('MAX(invoice.no_quotation) AS document'),
                DB::raw('MAX(invoice.no_spk) AS no_spk'),
                DB::raw('MAX(invoice.tgl_jatuh_tempo) AS tgl_jatuh_tempo'),
                DB::raw('MAX(invoice.filename) AS filename'),
                DB::raw('MAX(invoice.filename_proforma) AS filename_proforma'),
                DB::raw('MAX(invoice.no_proforma_invoice) AS no_proforma_invoice'),
                DB::raw('MAX(invoice.is_proforma_invoice) AS is_proforma_invoice'),
                DB::raw('MAX(invoice.file_pph) AS file_pph'),
                DB::raw('MAX(invoice.upload_file) AS upload_file'),
                DB::raw('MAX(invoice.nama_perusahaan) AS nama_perusahaan'),
                DB::raw('MAX(invoice.created_at) AS created_at'),
                DB::raw('MAX(invoice.tgl_pelunasan) AS tgl_pelunasan'),
                DB::raw('MAX(invoice.nilai_pelunasan) AS nilai_pelunasan'),
                DB::raw('MAX(invoice.is_generate) AS is_generate'),
                DB::raw('MAX(invoice.generated_by) AS generated_by'),
                DB::raw('MAX(invoice.generated_at) AS generated_at'),
                DB::raw('MAX(invoice.expired) AS expired'),
                DB::raw('MAX(invoice.pelanggan_id) AS pelanggan_id'),
                DB::raw('MAX(invoice.detail_pendukung) AS detail_pendukung'),
                DB::raw('MAX(invoice.nama_perusahaan) AS nama_customer'),
                DB::raw('MAX(order_header.konsultan) AS consultant'),

                // 🔥 INI PENTING
                DB::raw("
                        CASE
                            WHEN (
                                COALESCE(MAX(invoice.nilai_pelunasan), 0) 
                            ) <= 0 THEN 'Belum Ada Pembayaran'

                            WHEN (
                                SUM(invoice.nilai_tagihan) -
                                (
                                    COALESCE(MAX(invoice.nilai_pelunasan), 0) 
                                )
                            ) < 0 THEN 'Kelebihan Pembayaran'

                            WHEN (
                                SUM(invoice.nilai_tagihan) -
                                (
                                    COALESCE(MAX(invoice.nilai_pelunasan), 0) 
                                )
                            ) > 0 THEN 'Belum Lunas'

                            ELSE 'Lunas'
                        END AS status_lunas
                    "),
                DB::raw($this->generateInvoiceIsLunasSql() . ' AS is_lunas'),

                DB::raw('SUM(invoice.nilai_tagihan) AS nilai_tagihan'),
                DB::raw('MAX(order_header.is_revisi) AS is_revisi'),
                DB::raw('GROUP_CONCAT(invoice.no_order) AS no_orders'),
                DB::raw('GROUP_CONCAT(CONCAT(order_header.no_document, "_", invoice.no_order)) AS document_order'),
                DB::raw('MAX(rq_non.kode_promo) AS kode_promo_non_kontrak'),
                DB::raw('MAX(rq_kon.kode_promo) AS kode_promo_kontrak')
            )
                ->leftJoin('order_header', 'invoice.no_order', '=', 'order_header.no_order')
                ->leftJoin('summary_invoice', 'invoice.no_invoice', '=', 'summary_invoice.no_invoice')
                ->leftJoin('request_quotation as rq_non', 'invoice.no_quotation', '=', 'rq_non.no_document')
                ->leftJoin('request_quotation_kontrak_H as rq_kon', 'invoice.no_quotation', '=', 'rq_kon.no_document')
                ->leftJoinSub(
                    DB::table('record_pembayaran_invoice')
                        ->select('no_invoice')
                        ->selectRaw('COUNT(*) AS jumlah_record')
                        ->selectRaw('SUM(CASE WHEN is_active = 1 THEN COALESCE(nilai_pembayaran, 0) ELSE 0 END) AS total_kas')
                        ->selectRaw('SUM(CASE WHEN is_active = 1 THEN COALESCE(nilai_pengurangan, 0) ELSE 0 END) AS total_pengurangan')
                        ->groupBy('no_invoice'),
                    'pay',
                    'invoice.no_invoice',
                    '=',
                    'pay.no_invoice'
                )
                ->leftJoinSub(
                    DB::table('withdraw')
                        ->select('no_invoice')
                        ->selectRaw('SUM(nilai_pembayaran) AS total_withdraw')
                        ->groupBy('no_invoice'),
                    'wd',
                    'invoice.no_invoice',
                    '=',
                    'wd.no_invoice'
                )
                ->groupBy('invoice.no_invoice');

            $data->where('invoice.is_emailed', false)
                ->where('invoice.is_active', true)
                ->where('order_header.is_active', true)
                ->orderBy('invoice.no_invoice', 'DESC');

            $this->applyGenerateInvoiceIndexFilters($data, $request);

            return Datatables::of($data)
                ->filterColumn('status_lunas', function () {
                    // Diterapkan di applyGenerateInvoiceIndexFilters() (kolom agregat / HAVING).
                })
                ->filterColumn('kode_promo_non_kontrak', function () {
                    // Diterapkan di applyGenerateInvoiceIndexFilters().
                })
                ->filterColumn('tgl_invoice', function () {})
                ->filterColumn('emailed_at', function () {})
                ->filterColumn('tgl_jatuh_tempo', function () {})
                ->filterColumn('created_at', function () {})
                ->orderColumn('kode_promo_non_kontrak', function ($query, $direction) {
                    $direction = strtolower($direction) === 'asc' ? 'asc' : 'desc';
                    $query->orderByRaw('MAX(COALESCE(rq_non.kode_promo, rq_kon.kode_promo)) ' . $direction);
                })
                ->filterColumn('nama_customer', function ($query, $keyword) {
                    $query->whereRaw('LOWER(invoice.nama_perusahaan) LIKE ?', ['%' . strtolower($keyword) . '%']);
                })
                ->filterColumn('no_invoice', function ($query, $keyword) {
                    // Cari nomor yang sedang tampil: PRO hanya jika is_proforma_invoice = 1.
                    $like = '%' . strtolower($keyword) . '%';
                    $query->where(function ($inner) use ($like) {
                        $inner->where(function ($final) use ($like) {
                            $final->where(function ($flag) {
                                $flag->whereNull('invoice.is_proforma_invoice')
                                    ->orWhere('invoice.is_proforma_invoice', '!=', 1);
                            })->whereRaw('LOWER(invoice.no_invoice) LIKE ?', [$like]);
                        })->orWhere(function ($proforma) use ($like) {
                            $proforma->where('invoice.is_proforma_invoice', 1)
                                ->whereRaw('LOWER(invoice.no_proforma_invoice) LIKE ?', [$like]);
                        });
                    });
                })
                ->filterColumn('consultant', function ($query, $keyword) {
                    $query->whereRaw('LOWER(order_header.konsultan) LIKE ?', ['%' . strtolower($keyword) . '%']);
                })
                ->filterColumn('document', function ($query, $keyword) {
                    $query->whereExists(function ($q) use ($keyword) {
                        $q->select(DB::raw(1))
                            ->from('order_header as oh2')
                            ->whereColumn('oh2.no_order', 'invoice.no_order')
                            ->whereRaw('LOWER(oh2.no_document) LIKE ?', ['%' . strtolower($keyword) . '%']);
                    });
                })
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    public function getUser(Request $request)
    {
        $users = MasterKaryawan::with(['department', 'jabatan'])->where('id', $request->id ?: $this->user_id)->first();

        return response()->json($users);
    }

    public function getEmailBCC(Request $request)
    {
        $emails = ['billing@intilab.com'];
        $cek = explode('/', $request->document)[1];
        if ($cek === 'QTC') {
            $salesIds = QuotationKontrakH::where('no_document', $request->document)->pluck('sales_id');
        } else {
            $salesIds = QuotationNonKontrak::where('no_document', $request->document)->pluck('sales_id');
        }
        if ($salesIds->isNotEmpty()) {
            $emailsSales = MasterKaryawan::where('id', $salesIds)->pluck('email')->toArray();
            $atasan = GetAtasan::where('id', $salesIds)->get();
            $emailsAtasan = $atasan->where('grade', 'SUPERVISOR')->pluck('email')->toArray();
            $emails = array_merge($emails, $emailsSales, $emailsAtasan);
        }

        return response()->json($emails);
    }

    public function getEmailCC(Request $request)
    {
        $emails = [];
        $cek = explode('/', (string) $request->document)[1] ?? '';
        $quotation = $cek === 'QTC'
            ? QuotationKontrakH::where('no_document', $request->document)->first(['pelanggan_ID'])
            : QuotationNonKontrak::where('no_document', $request->document)->first(['pelanggan_ID']);

        $pelangganId = trim((string) ($quotation->pelanggan_ID ?? ''));
        if ($pelangganId !== '') {
            $masterPelanggan = MasterPelanggan::where('id_pelanggan', $pelangganId)->first(['id']);
            if ($masterPelanggan) {
                $emails = PicPelanggan::where('pelanggan_id', $masterPelanggan->id)
                    ->where('type_pic', 'billing')
                    ->where('is_active', true)
                    ->pluck('email_pic')
                    ->map(function ($email) {
                        return trim((string) $email);
                    })
                    ->filter()
                    ->unique()
                    ->values()
                    ->all();
            }
        }

        return response()->json($emails);
    }

    public function getLink(Request $request)
    {
        $link = GenerateLink::where(['id_quotation' => $request->id, 'quotation_status' => $request->mode, 'type' => 'quotation'])->latest()->first();
        return $this->portalLinkResponse($link);
    }

    private function portalLinkResponse(?GenerateLink $link, array $data = [])
    {
        if (!$link || empty($link->token)) {
            return response()->json(['message' => 'Token link portal belum tersedia.'], 404);
        }

        $base = trim((string) config('quotation_auto.link_tracking.portal_auth_base'));
        if ($base === '') {
            $base = trim((string) env('PORTAL_API'));
        }

        if (!filter_var($base, FILTER_VALIDATE_URL) || !in_array(parse_url($base, PHP_URL_SCHEME), ['http', 'https'], true)) {
            return response()->json([
                'message' => 'URL portal belum dikonfigurasi. Periksa PORTALV3_LINK atau PORTAL_API di backend.',
            ], 503);
        }

        return response()->json(['link' => rtrim($base, '/') . '/' . ltrim($link->token, '/')] + $data);
    }

    public function getDataEmail(Request $request)
    {
        $invoice = Invoice::with('orderHeaderQuot')->where('no_invoice', $request->no_invoice)->where('is_active', true)->first();
        // if (explode('/', $invoice->no_invoice)[1] == 'INV') {
        //     if ($invoice->created_at > '2026-04-27 00:00:00' && !$invoice->file_faktur) {
        //         return response()->json([
        //             'message' => 'File Faktur belum di upload, silahkan koordinasi dengan tim Tax!',
        //         ], 400);
        //     }
        // }
        if ($invoice->orderHeaderQuot == null) {
            $quotation = $invoice->Quotation();
            $status = '';
            if ($quotation) {
                if ($quotation->flag_status == "sp") {
                    $status = 'Quotation masih di tahap Sampling Plan. Silahkan konfirmasi ke divisi Sales.';
                } else if ($quotation->flag_status == "draft") {
                    $status = 'Quotation masih di tahap Draft. Silahkan konfirmasi ke divisi Sales.';
                } else if ($quotation->flag_status == "emailed") {
                    $status = 'Quotation masih di tahap Email. Silahkan konfirmasi ke divisi Sales.';
                } else {
                    $status = 'Quotation telah di Void';
                }
            } else {
                $status = 'Quotation telah di Void';
            }
            return response()->json([
                'message' => $status,
            ], 400);
        }
        try {
            $invoiceDatas = Invoice::select(
                'invoice.no_invoice',
                DB::raw('MIN(order_detail.tanggal_sampling) as tanggal_min'),
                DB::raw('MAX(order_detail.tanggal_sampling) as tanggal_max'),
                DB::raw('MAX(invoice.id_token) as id_token')
            )
                ->join('order_detail', 'order_detail.no_order', '=', 'invoice.no_order')
                ->where('invoice.no_invoice', $request->no_invoice)
                ->where('invoice.is_active', true)
                ->groupBy('invoice.no_invoice')
                ->get();

            $displayNo = ((int) ($invoice->is_proforma_invoice ?? 0) === 1 && !empty($invoice->no_proforma_invoice))
                ? $invoice->no_proforma_invoice
                : $request->no_invoice;

            //Email
            $emails = ['sales@intilab.com'];
            if ($request->email_cc) {
                $emailCC = json_encode($request->email_cc);
                foreach (json_decode($emailCC) as $item)
                    $emails[] = $item;
            }
            $users = GetAtasan::where('id', $request->sales_id ?: $this->user_id)->get()->pluck('email');
            foreach ($users as $item)
                $emails[] = $item == 'novva@intilab.com' ? 'sales02@intilab.com' : $item;

            // user
            $user = MasterKaryawan::with(['divisi', 'jabatan'])->where('id', $request->id ?: $this->user_id)->first();

            //Link
            // dd($invoiceDatas);
            if ($invoiceDatas->isEmpty()) {
                $invoiceDatas = Invoice::where('no_invoice', $request->no_invoice)
                    ->where('is_active', true)
                    ->first();

                $link = GenerateLink::where(['id' => $invoiceDatas->id_token, 'quotation_status' => 'invoice', 'type' => 'invoice'])->latest()->first();
                $invoiceDatas->tanggal_max = '';
                $invoiceDatas->tanggal_min = '';
                $invoiceDatas->no_invoice = $displayNo;
                return $this->portalLinkResponse($link, [
                    'emails' => $emails,
                    'no_invoice' => $displayNo,
                    'data' => $invoiceDatas,
                    'user' => $user,
                ]);
            }
            // dd($invoiceDatas);
            $link = GenerateLink::where(['id' => $invoiceDatas[0]->id_token, 'quotation_status' => 'invoice', 'type' => 'invoice'])->latest()->first();
            $emailData = $invoiceDatas[0];
            $emailData->no_invoice = $displayNo;
            // response
            // dd($invoiceDatas);
            return $this->portalLinkResponse($link, [
                'emails' => $emails,
                'no_invoice' => $displayNo,
                'data' => $emailData,
                'user' => $user,
            ]);
        } catch (\Exception $th) {
            dd($th);
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }

    public function updateData(Request $request)
    {
        // dd($request->all());
        DB::beginTransaction();
        try {
            $expired = date('Y-m-d', strtotime($request['tgl_tempo'] . ' + 2 years'));

            $invoice = Invoice::select('piutang')
                ->where('no_invoice', $request->no_invoice)
                ->where('is_active', true)
                ->get();

            $orders = explode(",", $request->no_orders);

            $simpanHarga = 0;
            foreach ($orders as $key => $value) {
                $getDetail = OrderHeader::select(
                        'order_header.biaya_akhir',
                        'invoice.periode',
                        'invoice.custom_invoice',
                        'invoice.is_custom',
                        'invoice.no_quotation'
                    )
                    ->where('order_header.no_order', $value)
                    ->leftJoin('invoice', function ($join) use ($request) {
                        $join->on('invoice.no_order', '=', 'order_header.no_order')
                            ->where('invoice.no_invoice', $request->no_invoice)
                            ->where('invoice.is_active', true);
                    })
                    ->where('order_header.is_active', true)
                    ->first();

                $bagiHarga = preg_replace('/[Rp., ]/', '', $request->nilai_tagihan) / count($invoice);
                $cekHarga = $getDetail->biaya_akhir - $bagiHarga;

                if ($cekHarga < 0) {
                    $simpanHarga += abs($cekHarga);
                    $nilaiTagihan = $getDetail->biaya_akhir;
                } else {
                    $nilaiTagihan = $bagiHarga + $simpanHarga;
                }

                $encodedCustomInvoice = $getDetail->custom_invoice;
                if ($getDetail->is_custom) {
                    $customInvoice = json_decode($getDetail->custom_invoice, true);

                    if (!is_array($customInvoice) || empty($customInvoice['data']) || !isset($customInvoice['harga'])) {
                        throw new \RuntimeException('Data custom invoice tidak valid. Silakan custom ulang invoice sebelum diperbarui.');
                    }

                    // Sync data utama custom (kecuali invoiceDetails). harga selain nilai_tagihan tidak diubah.
                    $jabatanPicRequest = trim((string) $request->jabatan_pic);
                    if ($jabatanPicRequest === '') {
                        $jabatanPicCustom = '';
                    } elseif (preg_match('/^\(.*\)$/', $jabatanPicRequest)) {
                        $jabatanPicCustom = ' ' . $jabatanPicRequest;
                    } else {
                        $jabatanPicCustom = ' (' . $jabatanPicRequest . ')';
                    }

                    foreach ($customInvoice['data'] as $idx => $item) {
                        if (!is_array($item)) {
                            continue;
                        }

                        if (array_key_exists('nama_perusahaan', $item)) {
                            $customInvoice['data'][$idx]['nama_perusahaan'] = $request->nama_perusahaan;
                        }
                        if (array_key_exists('jabatan_pic', $item)) {
                            $customInvoice['data'][$idx]['jabatan_pic'] = $jabatanPicCustom;
                        }
                        if (array_key_exists('konsultan', $item) && $request->filled('konsultan')) {
                            $customInvoice['data'][$idx]['konsultan'] = $request->konsultan;
                        }

                        // no_document di custom = no_quotation di invoice (match per no_order)
                        $sameOrder = !isset($item['no_order']) || (string) $item['no_order'] === (string) $value;
                        if ($sameOrder && array_key_exists('no_document', $item) && !empty($getDetail->no_quotation)) {
                            $customInvoice['data'][$idx]['no_document'] = $getDetail->no_quotation;
                        }
                        // invoiceDetails, no_order, id_cabang tidak disentuh
                    }

                    $nilaiTagihanCustom = preg_replace('/[Rp., ]/', '', (string) $request->nilai_tagihan);
                    $customInvoice['harga']['nilai_tagihan'] = $nilaiTagihanCustom;
                    $customInvoice['harga']['sisa_tagihan'] = (
                        (float) ($customInvoice['harga']['total_custom'] ?? 0)
                        + (float) ($customInvoice['harga']['total_ppn'] ?? 0)
                        - (float) ($customInvoice['harga']['total_diskon'] ?? 0)
                        - (float) $nilaiTagihanCustom
                    );
                    $encodedCustomInvoice = json_encode($customInvoice);
                }

                $update = [
                    'periode' => $request->periode_kontrak,
                    'faktur_pajak' => $request->faktur_pajak,
                    'nama_perusahaan' => $request->nama_perusahaan,
                    'no_faktur' => $request->no_faktur,
                    'no_spk' => $request->no_spk,
                    'no_po' => $request->no_po,
                    'tgl_jatuh_tempo' => $request->tgl_jatuh_tempo,
                    'keterangan_tambahan' => $request->keterangan_tambahan ? json_encode($request->keterangan_tambahan) : null,
                    'tgl_faktur' => Carbon::now(),
                    'tgl_invoice' => $request->tgl_invoice,
                    'nilai_tagihan' => $nilaiTagihan,
                    'total_tagihan' => preg_replace('/[Rp., ]/', '', $request->total_tagihan) / count($invoice),
                    'nama_pj' => $request->nama_pj,
                    'jabatan_pj' => $request->jabatan_pj,
                    'keterangan' => $request->keterangan,
                    'alamat_penagihan' => $request->alamat_penagihan,
                    'nama_pic' => $request->nama_pic,
                    'no_pic' => $request->no_pic,
                    'email_pic' => $request->email_pic,
                    'jabatan_pic' => $request->jabatan_pic,
                    'updated_by' => $this->karyawan,
                    'updated_at' => Carbon::now(),
                    'is_active' => true,
                    'expired' => $expired,
                    'custom_invoice' => $encodedCustomInvoice,
                ];

                Invoice::where('no_invoice', $request->no_invoice)
                    ->where('is_active', true)
                    ->where('no_order', $value)
                    ->update($update);
            }

            $invoice = Invoice::where('no_invoice', $request->no_invoice)->where('is_active', true)->first();
            $getDetail = Invoice::select('order_header.nama_perusahaan')
                ->leftJoin('order_header', 'invoice.no_order', '=', 'order_header.no_order')
                ->where('invoice.no_invoice', $request->no_invoice)
                ->where('invoice.is_active', true)
                ->first();

            \App\Services\GenerateQrInvoiceDocument::ensureForInvoice(
                $request->no_invoice,
                $invoice->no_proforma_invoice ?? null,
                [
                    'nama_customer' => $getDetail->nama_perusahaan ?? null,
                    'tgl_invoice' => $invoice->tgl_invoice ?? null,
                    'nama_pj' => $invoice->nama_pj ?? null,
                    'jabatan_pj' => $invoice->jabatan_pj ?? null,
                    'created_by' => $this->karyawan,
                ]
            );

            self::generatePDF($request->no_invoice);
            InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_EDIT, $this->karyawan);

            DB::commit();
            return response()->json([
                'message' => 'Data Hasbeen Update',
            ], 201);
        } catch (\Throwable $th) {
            DB::rollback();
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }

    public function delete(Request $request)
    {
        $updatedCount = Invoice::where('no_invoice', $request->no_invoice)
            ->update(
                [
                    'is_active' => false,
                    'keterangan_delete' => $request->reason,
                    'deleted_by' => $this->karyawan,
                    'deleted_at' => Carbon::now(),
                ]
            );

        InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_DELETE, $this->karyawan);

        return response()->json([
            'message' => "$updatedCount data in invoice deleted."
        ]);
    }

    public function rollbackCustom(Request $request)
    {
        $updatedCount = Invoice::where('no_invoice', $request->no_invoice)
            ->update(
                [
                    'is_custom' => false,
                    'custom_invoice' => null,
                ]
            );

        InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_ROLLBACK_CUSTOM, $this->karyawan);
        self::generatePDF($request->no_invoice);

        return response()->json([
            'message' => "Custom payroll has been rollback."
        ]);
    }

    public function sendEmail(Request $request)
    {
        try {
            $attachments = $request->attachments;
            if (!is_array($attachments)) {
                $attachments = empty($attachments) ? [] : [$attachments];
            }

            // Mode Proforma: selalu lampirkan PDF Proforma dari server (bukan upload final).
            $invoice = Invoice::where('no_invoice', $request->no_invoice)
                ->where('is_active', true)
                ->first();
            if (
                $invoice
                && (int) ($invoice->is_proforma_invoice ?? 0) === 1
                && !empty($invoice->filename_proforma)
            ) {
                $proformaRel = 'invoice-proforma/' . $invoice->filename_proforma;
                if (is_file(public_path($proformaRel))) {
                    $alreadyAttached = false;
                    foreach ($attachments as $att) {
                        if (is_array($att) && (($att['path'] ?? '') === $proformaRel || ($att['name'] ?? '') === $invoice->filename_proforma)) {
                            $alreadyAttached = true;
                            break;
                        }
                    }
                    if (!$alreadyAttached) {
                        array_unshift($attachments, [
                            'path' => $proformaRel,
                            'name' => $invoice->filename_proforma,
                        ]);
                    }
                }
            }

            // $email = SendEmail::where('to', 'aliffadhil@intilab.com')
            $email = SendEmail::where('to', $request->to)
                ->where('subject', $request->subject)
                ->where('body', $request->content)
                ->where('cc', $request->cc)
                ->where('bcc', $request->bcc)
                ->where('attachments', $attachments)
                ->where('karyawan', $this->karyawan)
                ->noReply()
                ->send();

            if ($email) {
                Invoice::where('no_invoice', $request->no_invoice)
                    ->update([
                        'is_emailed' => true,
                        'emailed_at' => Carbon::now()->format('Y-m-d H:i:s'),
                        'emailed_by' => $this->karyawan,
                    ]);
                InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_EMAIL, $this->karyawan);

                return response()->json([
                    'message' => 'Email berhasil dikirim'
                ], 200);
            } else {
                return response()->json([
                    'message' => 'Email gagal dikirim'
                ], 400);
            }
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage()
            ], 500);
        }
    }

    // public function generate(Request $request)
    // {
    //     if ($request->no_invoice != '') {
    //         DB::beginTransaction();
    //         try {
    //             if ($request->tgl_order == null) {
    //                 return response()->json(['data' => [], 'message' => 'Tanggal Transaksi Tidak Ada.!'], 201);
    //             }

    //             $invoice = Invoice::where('no_invoice', $request->no_invoice)
    //                 ->where('is_active', true)
    //                 ->first();

    //             if ($invoice->is_generate == 1) {
    //                 return response()->json(['message' => "Invoice sudah tergenarte tanggal $invoice->generated_at"], 201);
    //             } else {
    //                 $filename = \str_replace("/", "_", $request->no_invoice);
    //                 $path = public_path() . "/qr_documents/" . $filename . '.svg';
    //                 $link = 'https://www.intilab.com/validation/';
    //                 $unique = 'isldc' . (int) floor(microtime(true) * 1000);

    //                 $getDetail = Invoice::select('order_header.nama_perusahaan')
    //                     ->leftJoin('order_header', 'invoice.no_order', '=', 'order_header.no_order')
    //                     ->where('invoice.no_invoice', $request->no_invoice)
    //                     ->where('invoice.is_active', true)
    //                     ->first();

    //                 QrCode::size(200)->generate($link . $unique, $path);
    //                 // dd($getDetail);
    //                 $dataQr = [
    //                     'type_document' => 'invoice',
    //                     'kode_qr' => $unique,
    //                     'file' => $filename,
    //                     'data' => json_encode([
    //                         'no_document' => $request->no_invoice,
    //                         'nama_customer' => $getDetail->nama_perusahaan,
    //                         'type_document' => 'invoice'
    //                     ]),
    //                     'created_at' => DATE('Y-m-d H:i:s'),
    //                     'created_by' => $this->karyawan,
    //                 ];

    //                 DB::table('qr_documents')->insert($dataQr);


    //                 $token = GenerateToken::save('INVOICE', $invoice, $this->karyawan, 'invoice');

    //                 Invoice::where('no_invoice', $request->no_invoice)->update([
    //                     'id_token' => $token->id,
    //                     'is_generate' => 1,
    //                     'generated_at' => Carbon::now(),
    //                     'generated_by' => $this->karyawan
    //                 ]);
    //             }

    //             self::generatePDF($request->no_invoice);

    //             $message = "Invoice number $invoice->no_invoice success Generated";
    //             DB::commit();
    //             return response()->json(['message' => $message, 'status' => 200], 200);
    //         } catch (\Throwable $th) {
    //             DB::rollback();
    //             dd($th);
    //             return response()->json(['message' => $th->getMessage()], 401);
    //         }
    //     } else {
    //         DB::rollback();
    //         return response()->json(['message' => 'Data not Found.!'], 401);
    //     }
    // }

    public function generate(Request $request)
    {
        if ($request->no_invoice != '') {
            $invoice = Invoice::with('orderHeaderQuot')->where('no_invoice', $request->no_invoice)->where('is_active', true)->first();
            // dd($invoice);
            if ($invoice->orderHeaderQuot == null) {
                $quotation = $invoice->Quotation();
                $status = '';
                if ($quotation) {
                    if ($quotation->flag_status == "sp") {
                        $status = 'masih di tahap Sampling Plan';
                    } else if ($quotation->flag_status == "draft") {
                        $status = 'masih di tahap Draft';
                    } else if ($quotation->flag_status == "emailed") {
                        $status = 'masih di tahap Emailed';
                    } else {
                        $status = 'telah di Void';
                    }
                } else {
                    $status = 'telah di Void';
                }
                return response()->json([
                    'message' => 'Quotation ' . $status . '. Silahkan konfirmasi ke divisi Sales.',
                ], 400);
            }
            DB::beginTransaction();
            try {
                if ($request->tgl_order == null) {
                    return response()->json(['data' => [], 'message' => 'Tanggal Transaksi Tidak Ada.!'], 201);
                }

                $invoice = Invoice::where('no_invoice', $request->no_invoice)
                    ->where('is_active', true)
                    ->first();
                if ($invoice->is_generate == 1) {
                    return response()->json(['message' => "Invoice sudah tergenarte tanggal $invoice->generated_at"], 201);
                } else {
                    $getDetail = Invoice::select('order_header.nama_perusahaan')
                        ->leftJoin('order_header', 'invoice.no_order', '=', 'order_header.no_order')
                        ->where('invoice.no_invoice', $request->no_invoice)
                        ->where('invoice.is_active', true)
                        ->first();

                    \App\Services\GenerateQrInvoiceDocument::ensureForInvoice(
                        $request->no_invoice,
                        $invoice->no_proforma_invoice ?? null,
                        [
                            'nama_customer' => $getDetail->nama_perusahaan ?? null,
                            'tgl_invoice' => $invoice->tgl_invoice,
                            'nama_pj' => $invoice->nama_pj,
                            'jabatan_pj' => $invoice->jabatan_pj,
                            'created_by' => $this->karyawan,
                        ]
                    );
                    self::generatePDF($request->no_invoice);

                    $tokenService = new GenerateToken();
                    $isProforma = (int) ($invoice->is_proforma_invoice ?? 0) === 1;
                    if ($isProforma) {
                        // Link portal harus mengarah ke PDF Proforma.
                        if (empty($invoice->filename_proforma)) {
                            return response()->json([
                                'message' => 'PDF Proforma belum tersedia. Generate gagal.',
                            ], 400);
                        }
                        $invoice->filename = $invoice->filename_proforma;
                    } elseif ($invoice->upload_file != null) {
                        $invoice->filename = $invoice->upload_file;
                    }
                    $token = $tokenService->save('INVOICE', $invoice, $this->karyawan, 'invoice');
                    // dd('masuk');

                    Invoice::where('no_invoice', $request->no_invoice)->update([
                        'id_token' => $token->id,
                        'is_generate' => 1,
                        'generated_at' => Carbon::now(),
                        'generated_by' => $this->karyawan
                    ]);
                    InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_GENERATE, $this->karyawan);
                }


                $message = "Invoice number $invoice->no_invoice success Generated";
                DB::commit();
                return response()->json(['message' => $message, 'status' => 200], 200);
            } catch (\Throwable $th) {
                DB::rollback();
                dd($th);
                return response()->json(['message' => $th->getMessage()], 401);
            }
        } else {
            DB::rollback();
            return response()->json(['message' => 'Data not Found.!'], 401);
        }
    }

    private function parseBiayaLainItems($raw): array
    {
        if ($raw === null || $raw === '' || $raw === 'null' || $raw === '[]') {
            return [];
        }

        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
        } elseif (is_array($raw)) {
            $decoded = $raw;
        } elseif (is_object($raw)) {
            $decoded = json_decode(json_encode($raw), true);
        } else {
            return [];
        }

        if (!is_array($decoded)) {
            return [];
        }

        $items = [];
        foreach ($decoded as $item) {
            if (is_object($item)) {
                $item = json_decode(json_encode($item), true);
            }
            if (!is_array($item)) {
                continue;
            }

            $deskripsi = trim((string) ($item['deskripsi'] ?? ''));
            if ($deskripsi === '') {
                continue;
            }

            $harga = $item['harga'] ?? ($item['total_biaya'] ?? 0);
            $items[] = [
                'deskripsi' => $deskripsi,
                'harga' => (int) preg_replace('/[^0-9]/', '', (string) $harga),
            ];
        }

        return $items;
    }

    private function sumBiayaLainByDeskripsi(array $items): array
    {
        $merged = [];
        foreach ($items as $item) {
            $key = $item['deskripsi'];
            if (!isset($merged[$key])) {
                $merged[$key] = [
                    'deskripsi' => $item['deskripsi'],
                    'harga' => 0,
                    'total_biaya' => 0,
                ];
            }
            $merged[$key]['harga'] += (int) $item['harga'];
            $merged[$key]['total_biaya'] = $merged[$key]['harga'];
        }

        return array_values($merged);
    }

    private function attachKontrakBiayaLain($dataDetail, $noQuotation, $periode)
    {
        if (!$dataDetail) {
            return $dataDetail;
        }

        $header = QuotationKontrakH::where('no_document', $noQuotation)
            ->where('is_active', true)
            ->first(['id', 'total_biaya_lain']);

        if (!$header) {
            $dataDetail->keterangan_biaya = null;
            return $dataDetail;
        }

        $detailQuery = QuotationKontrakD::where('id_request_quotation_kontrak_h', $header->id);
        if ($periode !== 'all' && $periode !== null && $periode !== '' && $periode !== 'null') {
            $detailQuery->where('periode_kontrak', $periode);
        }

        $items = [];
        $detailTotal = 0;
        foreach ($detailQuery->get(['biaya_lain', 'total_biaya_lain']) as $row) {
            $rowItems = $this->parseBiayaLainItems($row->biaya_lain);
            $items = array_merge($items, $rowItems);
            $rowTotal = is_numeric($row->total_biaya_lain) ? (int) $row->total_biaya_lain : 0;
            if ($rowTotal <= 0 && $rowItems) {
                foreach ($rowItems as $rowItem) {
                    $rowTotal += (int) $rowItem['harga'];
                }
            }
            $detailTotal += $rowTotal;
        }

        $merged = $this->sumBiayaLainByDeskripsi($items);
        $dataDetail->keterangan_biaya = $merged ? json_encode($merged) : null;

        $currentTotal = $dataDetail->biaya_lain ?? null;
        if (!is_numeric($currentTotal) || (float) $currentTotal <= 0) {
            $headerTotal = is_numeric($header->total_biaya_lain) ? (int) $header->total_biaya_lain : 0;
            $dataDetail->biaya_lain = $periode === 'all' && $headerTotal > 0 ? $headerTotal : $detailTotal;
        }

        return $dataDetail;
    }

    private function biayaLainItems($values): array
    {
        if (isset($values->keterangan_biaya)) {
            $decoded = json_decode($values->keterangan_biaya);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        if (isset($values->biaya_lain) && !is_numeric($values->biaya_lain)) {
            $decoded = json_decode($values->biaya_lain);
            if (is_array($decoded)) {
                return $decoded;
            }
        }

        return [];
    }

    public function getCustom(Request $request)
    {
        $dataHead = Invoice::with('orderHeaderQuot')->where('is_active', true)
            ->where('no_invoice', $request->no_invoice)
            ->first();
        if ($dataHead->orderHeaderQuot == null) {
            $quotation = $dataHead->Quotation();
            $status = '';
            if ($quotation) {
                if ($quotation->flag_status == "sp") {
                    $status = 'masih di tahap Sampling Plan';
                } else if ($quotation->flag_status == "draft") {
                    $status = 'masih di tahap Draft';
                } else if ($quotation->flag_status == "emailed") {
                    $status = 'masih di tahap Emailed';
                } else {
                    $status = 'telah di Void';
                }
            } else {
                $status = 'telah di Void';
            }
            return response()->json([
                'message' => 'Quotation ' . $status . '. Silahkan konfirmasi ke divisi Sales.',
            ], 400);
        }
        if ($dataHead->is_custom === 1) {
            $dataDecoded = json_decode($dataHead->custom_invoice);

            $dataReturn = $dataDecoded->data;
            $hargaReturn = $dataDecoded->harga;
            // dd($hargaReturn);
            return response()->json([
                'data' => $dataReturn,
                'harga' => $hargaReturn,
                'dataHead' => $dataHead,
            ], 200);
        } else {

            $getDetailQt = Invoice::select('no_quotation', 'periode')
                ->where('is_active', true)
                ->where('no_invoice', $request->no_invoice)
                ->get();

            $dataDetails = [];
            $hargaDetails = [];


            foreach ($getDetailQt as $key => $value) {

                $noDoc = explode("/", $value->no_quotation);

                if ($noDoc[1] == 'QTC') {
                    if ($value->periode != "all") {
                        $dataDetail = Invoice::select('invoice.*', 'order_header.*', 'quot_h.no_document', 'quot_h.wilayah', 'quot_d.data_pendukung_sampling', 'quot_d.transportasi', 'quot_d.harga_transportasi_total', 'quot_d.harga_transportasi', 'quot_d.jumlah_orang_24jam AS jam_jumlah_orang_24', 'quot_d.harga_24jam_personil_total', 'quot_d.perdiem_jumlah_orang', 'quot_d.harga_perdiem_personil_total', 'quot_d.biaya_lain', 'quot_d.grand_total', 'quot_d.discount_air', 'quot_d.total_discount_air', 'quot_d.discount_non_air', 'quot_d.total_discount_non_air', 'quot_d.discount_udara', 'quot_d.total_discount_udara', 'quot_d.discount_emisi', 'quot_d.total_discount_emisi', 'quot_d.discount_transport', 'quot_d.total_discount_transport', 'quot_d.discount_perdiem', 'quot_d.total_discount_perdiem', 'quot_d.discount_perdiem_24jam', 'quot_d.total_discount_perdiem_24jam', 'quot_d.discount_gabungan', 'quot_d.total_discount_gabungan', 'quot_d.discount_consultant', 'quot_d.total_discount_consultant', 'quot_d.discount_group', 'quot_d.total_discount_group', 'quot_d.cash_discount_persen', 'quot_d.total_cash_discount_persen', 'quot_d.cash_discount', 'quot_d.custom_discount', 'quot_h.syarat_ketentuan', 'quot_h.keterangan_tambahan', 'quot_d.total_dpp', 'quot_d.total_ppn', 'quot_d.total_pph', 'quot_d.pph', 'quot_d.total_biaya_di_luar_pajak', 'quot_d.piutang', 'quot_d.biaya_akhir', 'quot_h.is_active', 'quot_h.id_cabang', 'quot_d.biaya_preparasi', 'quot_d.total_biaya_preparasi')
                            ->leftJoin('order_header', 'invoice.no_order', '=', 'order_header.no_order')
                            ->leftJoin('request_quotation_kontrak_H AS quot_h', 'invoice.no_quotation', '=', 'quot_h.no_document')
                            ->leftJoin('request_quotation_kontrak_D AS quot_d', 'quot_h.id', '=', 'quot_d.id_request_quotation_kontrak_h')
                            ->where('no_invoice', $request->no_invoice)
                            ->where('quot_h.is_active', true)
                            ->where('invoice.is_active', true)
                            ->where('invoice.no_quotation', $value->no_quotation)
                            ->where('quot_d.periode_kontrak', $value->periode)
                            ->orderBy('invoice.no_order')
                            ->first();

                        $hargaDetail = Invoice::select(DB::raw('SUM(quot_d.total_discount) AS diskon, SUM(quot_d.total_ppn) AS ppn, SUM(quot_d.grand_total) AS sub_total, SUM(quot_d.total_pph) AS pph, SUM(quot_d.biaya_akhir) AS total_harga, SUM(nilai_tagihan) AS nilai_tagihan, SUM(invoice.piutang) AS sisa_tagihan, invoice.keterangan, SUM(invoice.total_tagihan) AS total_tagihan, quot_d.total_discount_transport, quot_d.biaya_di_luar_pajak, quot_d.total_discount_perdiem'))
                            ->leftJoin('request_quotation_kontrak_H AS quot_h', 'invoice.no_quotation', '=', 'quot_h.no_document')
                            ->leftJoin('request_quotation_kontrak_D AS quot_d', 'quot_h.id', '=', 'quot_d.id_request_quotation_kontrak_h')
                            ->where('no_invoice', $request->no_invoice)
                            ->where('quot_d.periode_kontrak', $value->periode)
                            ->where('quot_h.is_active', true)
                            ->where('invoice.is_active', true)
                            ->where('quot_h.no_document', $value->no_quotation)
                            ->groupBy('keterangan', 'biaya_di_luar_pajak', 'total_discount_perdiem', 'total_discount_transport')
                            ->first();
                    } else {
                        $dataDetail = Invoice::select('invoice.*', 'order_header.*', 'quot.*')
                            ->leftJoin('order_header', 'invoice.no_order', '=', 'order_header.no_order')
                            ->leftJoin(DB::raw('(SELECT no_document, wilayah, data_pendukung_sampling, transportasi, harga_transportasi_total, harga_transportasi, jumlah_orang_24jam AS jam_jumlah_orang_24, harga_24jam_personil_total, perdiem_jumlah_orang, harga_perdiem_personil_total, total_biaya_lain AS biaya_lain, total_biaya_preparasi AS biaya_preparasi_padatan, grand_total, discount_air, total_discount_air, discount_non_air, total_discount_non_air, discount_udara, total_discount_udara, discount_emisi, total_discount_emisi, discount_transport, total_discount_transport, discount_perdiem, total_discount_perdiem, discount_perdiem_24jam, total_discount_perdiem_24jam, discount_gabungan, total_discount_gabungan, discount_consultant, total_discount_consultant, discount_group, total_discount_group, cash_discount_persen, total_cash_discount_persen, cash_discount, custom_discount, syarat_ketentuan, keterangan_tambahan, total_dpp, total_ppn, total_pph, pph, total_biaya_di_luar_pajak, piutang, biaya_akhir, is_active, total_biaya_preparasi AS biaya_preparasi FROM request_quotation_kontrak_H) AS quot'), 'invoice.no_quotation', '=', 'quot.no_document')
                            ->where('no_invoice', $request->no_invoice)
                            ->where('quot.is_active', true)
                            ->where('invoice.is_active', true)
                            ->where('invoice.no_quotation', $value->no_quotation)
                            ->orderBy('invoice.no_order')
                            ->first();

                        $hargaDetail = Invoice::select(DB::raw('quot_h.total_discount AS diskon, quot_h.total_ppn AS ppn, quot_h.grand_total AS sub_total, quot_h.total_pph AS pph, quot_h.biaya_akhir AS total_harga, SUM(nilai_tagihan) AS nilai_tagihan, invoice.piutang AS sisa_tagihan, invoice.keterangan, SUM(invoice.total_tagihan) AS total_tagihan, quot_h.total_discount_transport, quot_h.biaya_diluar_pajak AS biaya_di_luar_pajak, quot_h.total_discount_perdiem'))
                            ->leftJoin('request_quotation_kontrak_H AS quot_h', 'invoice.no_quotation', '=', 'quot_h.no_document')
                            ->where('no_invoice', $request->no_invoice)
                            ->where('quot_h.is_active', true)
                            ->where('invoice.is_active', true)
                            ->where('quot_h.no_document', $value->no_quotation)
                            ->groupBy('keterangan', 'nilai_tagihan', 'quot_h.total_discount', 'quot_h.total_ppn', 'quot_h.grand_total', 'quot_h.total_pph', 'quot_h.biaya_akhir', 'invoice.piutang', 'invoice.total_tagihan', 'biaya_diluar_pajak', 'total_discount_perdiem', 'total_discount_transport')
                            ->first();
                    }

                    $dataDetail = $this->attachKontrakBiayaLain($dataDetail, $value->no_quotation, $value->periode);
                    array_push($dataDetails, $dataDetail);
                    array_push($hargaDetails, $hargaDetail);
                } else {
                    $dataDetail = Invoice::select('invoice.*', 'order_header.*', 'quot.*')
                        ->leftJoin('order_header', 'invoice.no_order', '=', 'order_header.no_order')
                        ->leftJoin(DB::raw('(SELECT no_document, wilayah, data_pendukung_sampling, transportasi, harga_transportasi_total, harga_transportasi, jumlah_orang_24jam AS jam_jumlah_orang_24, harga_24jam_personil_total, perdiem_jumlah_orang, harga_perdiem_personil_total, total_biaya_lain AS biaya_lain, biaya_lain AS keterangan_biaya, biaya_preparasi_padatan, grand_total, discount_air, total_discount_air, discount_non_air, total_discount_non_air, discount_udara, total_discount_udara, discount_emisi, total_discount_emisi, discount_transport, total_discount_transport, discount_perdiem, total_discount_perdiem, discount_perdiem_24jam, total_discount_perdiem_24jam, discount_gabungan, total_discount_gabungan, discount_consultant, total_discount_consultant, discount_group, total_discount_group, cash_discount_persen, total_cash_discount_persen, cash_discount, custom_discount, syarat_ketentuan, keterangan_tambahan, total_dpp, total_ppn, total_pph, pph, biaya_di_luar_pajak, total_biaya_di_luar_pajak, piutang, biaya_akhir, is_active, id_cabang, biaya_preparasi_padatan AS biaya_preparasi FROM request_quotation) AS quot'), 'invoice.no_quotation', '=', 'quot.no_document')
                        ->where('no_invoice', $request->no_invoice)
                        ->where('invoice.no_quotation', $value->no_quotation)
                        ->where('quot.is_active', true)
                        ->where('invoice.is_active', true)
                        ->orderBy('invoice.no_order')
                        ->first();

                    $hargaDetail = Invoice::select(DB::raw('SUM(total_discount) AS diskon, SUM(total_ppn) AS ppn, SUM(grand_total) AS sub_total, SUM(total_pph) AS pph, SUM(biaya_akhir) AS total_harga, SUM(nilai_tagihan) AS nilai_tagihan, SUM(piutang) AS sisa_tagihan, keterangan, SUM(invoice.total_tagihan) AS total_tagihan, total_discount_transport, biaya_di_luar_pajak, total_discount_perdiem'))
                        ->where('no_invoice', $request->no_invoice)
                        ->where('quot.no_document', $value->no_quotation)
                        ->where('invoice.is_active', true)
                        ->leftJoin(DB::raw('(SELECT no_document, grand_total, total_discount, total_dpp, biaya_akhir, total_ppn, total_pph, total_discount_gabungan, total_discount_consultant, total_discount_group, cash_discount, is_active, total_discount_transport, biaya_di_luar_pajak, total_discount_perdiem FROM request_quotation) AS quot'), 'invoice.no_quotation', '=', 'quot.no_document')
                        ->where('quot.is_active', true)
                        ->groupBy('keterangan', 'biaya_di_luar_pajak', 'total_discount_perdiem', 'total_discount_transport')
                        ->first();

                    array_push($dataDetails, $dataDetail);
                    array_push($hargaDetails, $hargaDetail);
                }
            }
            // dd($dataDetails);
            foreach ($dataDetails as $k => $valSampling) {
                $valSampling->invoiceDetails = [];
                $collectionDetail = [];
                $values = json_decode(json_encode($valSampling));
                $cekArray = json_decode($values->data_pendukung_sampling);
                $periode = null;
                if ($values->periode != null && $values->periode != '' && $values->periode != 'null') {
                    if ($values->periode === 'all') {
                        $periode = 'Semua Periode';
                    } else {
                        $periode = self::tanggal_indonesia($values->periode, 'period');
                    }
                }
                // dd($cekArray);
                $allPeriode = false;
                if ($periode === "Semua Periode") {
                    $allPeriode = true;
                }
                if ($cekArray == []) {
                    $tambah = 0;

                    if ($values->transportasi > 0 && $values->harga_transportasi_total != null) {
                        $tambah = $tambah + 1;
                        if (isset($values->keterangan_transportasi)) {
                            $ket_transportasi = $values->keterangan_transportasi;
                        } else {
                            $ket_transportasi = "Transportasi - Wilayah Sampling : " . explode("-", $values->wilayah)[1];
                        }
                        $invoiceDetails = (object) [
                            'keterangan' => $ket_transportasi,
                            'titk' => $values->transportasi,
                            'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $values->harga_transportasi)),
                            'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->harga_transportasi_total)),
                        ];
                        array_push($collectionDetail, $invoiceDetails);
                    }

                    $perdiem_24 = '';
                    $total_perdiem = 0;
                    if ($values->jam_jumlah_orang_24 > 0 && $values->jam_jumlah_orang_24 != null && $values->harga_24jam_personil_total > 0) {
                        $perdiem_24 = 'Termasuk Perdiem (24 Jam)';
                        $total_perdiem = $total_perdiem + $values->harga_24jam_personil_total;
                    }

                    if ($values->harga_perdiem_personil_total != null) {
                        if ($values->harga_perdiem_personil_total > 0) {
                            $tambah = $tambah + 1;
                        }
                        if ($values->perdiem_jumlah_orang > 0) {
                            if (isset($values->keterangan_perdiem)) {
                                $ket_perdiem = $values->keterangan_perdiem;
                                $haga_perdiem_non = $values->harga_perdiem_personil_total;
                            } else {
                                $ket_perdiem = "Perdiem " . $perdiem_24;
                                $haga_perdiem_non = $values->harga_perdiem_personil_total + $total_perdiem;
                            }
                            $invoiceDetails = (object) [
                                'keterangan' => $ket_perdiem,
                                'titk' => 0,
                                'harga_satuan' => 0,
                                'total_harga' => intval(preg_replace('/[^0-9]/', '', $haga_perdiem_non)),
                            ];
                            array_push($collectionDetail, $invoiceDetails);
                        }
                    }

                    if (isset($values->keterangan_lainnya)) {
                        $tambah = $tambah + count(json_decode($values->keterangan_lainnya));
                        foreach (json_decode($values->keterangan_lainnya) as $k => $ket) {
                            $invoiceDetails = (object) [
                                'keterangan' => $ket->deskripsi,
                                'titk' => $ket->titik,
                                'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $ket->harga_satuan)),
                                'total_harga' => intval(preg_replace('/[^0-9]/', '', $ket->harga_total)),
                            ];
                            array_push($collectionDetail, $invoiceDetails);
                        }
                    }

                    if ($values->biaya_lain != null && is_numeric($values->biaya_lain) && $values->biaya_lain > 0) {
                        if (isset($values->keterangan_biaya_lain)) {
                            if (is_array($values->keterangan_biaya_lain)) {
                                $tambah = $tambah + count($values->keterangan_biaya_lain);
                                foreach ($values->keterangan_biaya_lain as $biayaLain) {
                                    $invoiceDetails = (object) [
                                        'keterangan' => $biayaLain->deskripsi,
                                        'titk' => null,
                                        'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $biayaLain->harga)),
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $biayaLain->total_biaya)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                }
                            } else {
                                if (is_array(json_decode($values->keterangan_biaya_lain))) {
                                    $tambah = $tambah + count(json_decode($values->keterangan_biaya_lain));
                                } else {
                                    $tambah = $tambah + 1;
                                }
                                $invoiceDetails = (object) [
                                    'keterangan' => $values->keterangan_biaya_lain,
                                    'titk' => 0,
                                    'harga_satuan' => 0,
                                    'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->biaya_lain)),
                                ];
                                array_push($collectionDetail, $invoiceDetails);
                            }
                        } else {
                            $keteranganBiaya = isset($values->keterangan_biaya) ? $values->keterangan_biaya : null;
                            $biayaLainArray = json_decode($keteranganBiaya, true);
                            if (is_array($biayaLainArray)) {
                                $tambah = $tambah + count($biayaLainArray);
                                foreach ($biayaLainArray as $biayaLain) {
                                    $totalBiayaLain = is_array($biayaLain) ? ($biayaLain['harga'] ?? ($biayaLain['total_biaya'] ?? 0)) : $biayaLain;
                                    $invoiceDetails = (object) [
                                        'keterangan' => is_array($biayaLain) ? ($biayaLain['deskripsi'] ?? 'Biaya Lain-Lain') : 'Biaya Lain-Lain',
                                        'titk' => 0,
                                        'harga_satuan' => 0,
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $totalBiayaLain)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                }
                            } else {
                                $tambah = $tambah + 1;
                                $invoiceDetails = (object) [
                                    'keterangan' => 'Biaya Lain-Lain',
                                    'titk' => 0,
                                    'harga_satuan' => 0,
                                    'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->biaya_lain)),
                                ];
                                array_push($collectionDetail, $invoiceDetails);
                            }
                        }
                    }
                    $rowspan = $tambah + 1;
                    $valSampling['rowspan'] = $rowspan;
                } else if (is_array($cekArray)) {
                    $tambah = 0;
                    if ($values->transportasi > 0 && $values->harga_transportasi_total != null) {
                        $tambah = $tambah + 1;
                    }

                    if ($values->harga_perdiem_personil_total > 0 && $values->harga_perdiem_personil_total != null) {
                        $tambah = $tambah + 1;
                    }

                    if ($values->biaya_lain != null && is_numeric($values->biaya_lain) && $values->biaya_lain > 0) {
                        $keteranganBiaya = isset($values->keterangan_biaya) ? json_decode($values->keterangan_biaya) : null;
                        if (is_array($keteranganBiaya)) {
                            $tambah = $tambah + count($keteranganBiaya);
                        } else {
                            $tambah = $tambah + 1;
                        }
                    }

                    if (isset($values->keterangan_lainnya)) {
                        $tambah = $tambah + count(json_decode($values->keterangan_lainnya));
                    }
                    $resetData = reset($cekArray);
                    $usingData = (isset($resetData->data_sampling) && is_array($resetData->data_sampling))
                        ? $resetData->data_sampling
                        : $cekArray;
                    for ($i = 0; $i < count(array_chunk($usingData, 30)); $i++) {
                        foreach (array_chunk($usingData, 30)[$i] as $keys => $dataSampling) {
                            if ($keys == 0) {
                                if ($i == count(array_chunk($usingData, 30)) - 1) {
                                    $rowspan = count(array_chunk($usingData, 30)[$i]) + 1 + $tambah;
                                } else {
                                    $rowspan = count(array_chunk($usingData, 30)[$i]) + 1;
                                }
                            }
                            $kategori2 = explode("-", $dataSampling->kategori_2);
                            $split = explode("/", $values->no_document);

                            if ($split[1] == 'QTC') {
                                if (isset($dataSampling->keterangan_pengujian)) {
                                    $total_harga_qtc = self::rupiah($dataSampling->harga_total);
                                    $ket_qtc = $dataSampling->keterangan_pengujian . ' Parameter';
                                } else {
                                    $total_harga_qtc = self::rupiah($allPeriode ? $dataSampling->harga_satuan * ($dataSampling->jumlah_titik) * (count($dataSampling->periode)) : $dataSampling->harga_satuan * ($dataSampling->jumlah_titik));
                                    $ket_qtc = strtoupper($kategori2[1]) . ' - ' . $dataSampling->total_parameter . " Parameter";
                                    foreach ($dataSampling->regulasi as $rg => $v) {
                                        $reg = '';
                                        if ($v != '') {
                                            $regulasi = explode("-", $v);
                                            $reg = $regulasi[1];
                                            $ket_qtc = $ket_qtc . $reg;
                                        }
                                    }
                                }
                                $invoiceDetails = (object) [
                                    'keterangan' => $ket_qtc,
                                    'titk' => $allPeriode ? $dataSampling->jumlah_titik * count($dataSampling->periode) : $dataSampling->jumlah_titik,
                                    'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $dataSampling->harga_satuan)),
                                    'total_harga' => intval(preg_replace('/[^0-9]/', '', $total_harga_qtc)),
                                ];
                            } else {
                                if (isset($dataSampling->keterangan_pengujian)) {
                                    $ket_qt = $dataSampling->keterangan_pengujian;
                                } else {
                                    $ket_qt = strtoupper($kategori2[1]) . ' - ' . $dataSampling->total_parameter;
                                    if (is_array($dataSampling->regulasi)) {
                                        foreach ($dataSampling->regulasi as $rg => $v) {
                                            $reg = '';

                                            if ($v != '') {
                                                $regulasi = explode("-", $v);
                                                $reg = $regulasi[1];
                                            }
                                            $ket_qt = $ket_qt . $reg;
                                        }
                                    }
                                }
                                $invoiceDetails = (object) [
                                    'keterangan' => $ket_qt,
                                    'titk' => $dataSampling->jumlah_titik,
                                    'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $dataSampling->harga_satuan)),
                                    'total_harga' => intval(preg_replace('/[^0-9]/', '', $dataSampling->harga_total)),
                                ];
                            }
                            // dd('masuk');

                            array_push($collectionDetail, $invoiceDetails);
                        }
                        $isLastElement = $i == count(array_chunk($usingData, 30)) - 1;
                        if ($isLastElement) {
                            if ($values->transportasi > 0 && $values->harga_transportasi_total != null) {
                                if (isset($values->keterangan_transportasi)) {
                                    $ket_transportasi = $values->keterangan_transportasi;
                                } else {
                                    $ket_transportasi = "Transportasi - Wilayah Sampling : " . explode("-", $values->wilayah)[1];
                                }
                                $invoiceDetails = (object) [
                                    'keterangan' => $ket_transportasi,
                                    'titk' => $values->transportasi,
                                    'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $values->harga_transportasi)),
                                    'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->harga_transportasi_total)),
                                ];
                                array_push($collectionDetail, $invoiceDetails);
                            }
                            $perdiem_24 = '';
                            $total_perdiem = 0;
                            if ($values->jam_jumlah_orang_24 > 0 && $values->jam_jumlah_orang_24 != null && $values->harga_24jam_personil_total > 0) {
                                $perdiem_24 = 'Termasuk Perdiem (24 Jam)';
                                $total_perdiem = $total_perdiem + $values->harga_24jam_personil_total;
                            }
                            if ($values->perdiem_jumlah_orang > 0 && $values->harga_perdiem_personil_total != null) {

                                if (isset($values->keterangan_perdiem)) {
                                    $ket_perdiem = $values->keterangan_perdiem;
                                    $haga_perdiem_non = self::rupiah($values->harga_perdiem_personil_total);
                                    $jml_perdiem = $values->perdiem_jumlah_orang;
                                    if (isset($values->satuan_perdiem)) {
                                        $satuan_perdiem = self::rupiah($values->satuan_perdiem);
                                    } else {
                                        $sdiem = $harga_perdiem / $jml_perdiem;
                                        $satuan_perdiem = self::rupiah($sdiem);
                                    }
                                } else {
                                    $ket_perdiem = "Perdiem " . $perdiem_24;
                                    $haga_perdiem_non = $values->harga_perdiem_personil_total + $total_perdiem;
                                    $jml_perdiem = '';
                                    $satuan_perdiem = '';
                                }

                                $invoiceDetails = (object) [
                                    'keterangan' => $ket_perdiem,
                                    'titk' => $jml_perdiem,
                                    'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $satuan_perdiem)),
                                    'total_harga' => intval(preg_replace('/[^0-9]/', '', $haga_perdiem_non)),
                                ];
                                array_push($collectionDetail, $invoiceDetails);
                            }
                            if (isset($values->keterangan_lainnya)) {
                                foreach (json_decode($values->keterangan_lainnya) as $k => $ket) {
                                    $invoiceDetails = (object) [
                                        'keterangan' => $ket->deskripsi,
                                        'titk' => $ket->titik,
                                        'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $ket->harga_satuan)),
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $ket->harga_total)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                }
                            }
                            if ($values->biaya_lain != null && is_numeric($values->biaya_lain) && $values->biaya_lain > 0) {
                                if (isset($values->keterangan_biaya_lain)) {
                                    $invoiceDetails = (object) [
                                        'keterangan' => $values->keterangan_biaya_lain,
                                        'titk' => null,
                                        'harga_satuan' => null,
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->biaya_lain)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                } else {
                                    $keteranganBiaya = isset($values->keterangan_biaya) ? $values->keterangan_biaya : null;
                                    $biayaLainArray = json_decode($keteranganBiaya, true);
                                    if (is_array($biayaLainArray)) {
                                        foreach ($biayaLainArray as $biayaLain) {
                                            $invoiceDetails = (object) [
                                                'keterangan' => $biayaLain['deskripsi'] ?? 'Biaya Lain-Lain',
                                                'titk' => null,
                                                'harga_satuan' => null,
                                                'total_harga' => intval(preg_replace('/[^0-9]/', '', $biayaLain['harga'] ?? ($biayaLain['total_biaya'] ?? 0))),
                                            ];
                                            array_push($collectionDetail, $invoiceDetails);
                                        }
                                    } else {
                                        $invoiceDetails = (object) [
                                            'keterangan' => 'Biaya Lain-Lain',
                                            'titk' => null,
                                            'harga_satuan' => null,
                                            'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->biaya_lain)),
                                        ];
                                        array_push($collectionDetail, $invoiceDetails);
                                    }
                                }
                            }
                        }
                    }
                    $valSampling['rowspan'] = $rowspan;
                } else {
                    foreach (json_decode($values->data_pendukung_sampling) as $keys => $dataSampling) {
                        $tambah = 0;

                        if ($values->transportasi > 0 && $values->harga_transportasi_total != null) {
                            $tambah = $tambah + 1;
                        }

                        if ($values->harga_perdiem_personil_total > 0 && $values->harga_perdiem_personil_total != null) {
                            $tambah = $tambah + 1;
                        }

                        $biayaLainItems = $this->biayaLainItems($values);
                        if ($biayaLainItems) {
                            $tambah = $tambah + count($biayaLainItems);
                        } elseif ($values->biaya_lain != null && is_numeric($values->biaya_lain) && $values->biaya_lain > 0) {
                            $tambah = $tambah + 1;
                        }

                        if (isset($values->biaya_preparasi) && $values->biaya_preparasi != "[]") {
                            $tambah = $tambah + 1;
                        }

                        if (isset($values->keterangan_lainnya)) {
                            $tambah = $tambah + count(json_decode($values->keterangan_lainnya));
                        }
                        for ($i = 0; $i < count(array_chunk($dataSampling->data_sampling, 20)); $i++) {
                            foreach (array_chunk($dataSampling->data_sampling, 20)[$i] as $key => $datasp) {
                                if ($values->periode != null) {
                                    $pr = $values->periode . ' Period';
                                } else {
                                    $pr = "";
                                }
                                if ($key == 0) {
                                    if ($i == count(array_chunk($dataSampling->data_sampling, 20)) - 1) {
                                        $rowspan = count(array_chunk($dataSampling->data_sampling, 20)[$i]) + 1 + $tambah;
                                    } else {
                                        $rowspan = count(array_chunk($dataSampling->data_sampling, 20)[$i]) + 1;
                                    }
                                }
                                $kategori2 = explode("-", $datasp->kategori_2);
                                if (isset($datasp->keterangan_pengujian)) {
                                    $keterangan_pengujian = $datasp->keterangan_pengujian;
                                    $harga_total = self::rupiah($datasp->harga_total);
                                } else {
                                    $keterangan_pengujian = strtoupper($kategori2[1]) . ' - ' . $datasp->total_parameter . ' Parameter';
                                    $harga_total = $datasp->harga_satuan * $datasp->jumlah_titik;

                                    foreach ($datasp->regulasi as $rg => $v) {
                                        $reg = '';
                                        if ($v != '') {
                                            $regulasi = explode("-", $v);
                                            $reg = $regulasi[1];
                                        }
                                        $keterangan_pengujian = $keterangan_pengujian . $reg;
                                    }
                                }
                                $invoiceDetails = (object) [
                                    'keterangan' => $keterangan_pengujian,
                                    'titk' => $datasp->jumlah_titik,
                                    'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $datasp->harga_satuan)),
                                    'total_harga' => intval(preg_replace('/[^0-9]/', '', $harga_total)),
                                ];
                                array_push($collectionDetail, $invoiceDetails);
                            }

                            $isLastElement = $i == count(array_chunk($dataSampling->data_sampling, 20)) - 1;

                            if ($isLastElement) {
                                if ($values->transportasi > 0 && $values->harga_transportasi_total != null) {

                                    if (isset($values->keterangan_transportasi)) {
                                        $keterangan_transportasi = $values->keterangan_transportasi;
                                    } else {

                                        $keterangan_transportasi = "Transportasi - Wilayah Sampling : " . explode("-", $values->wilayah)[1];
                                    }

                                    $invoiceDetails = (object) [
                                        'keterangan' => $keterangan_transportasi,
                                        'titk' => $values->transportasi,
                                        'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $values->harga_transportasi_total / $values->transportasi)),
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->harga_transportasi_total)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                }
                                $perdiem_24 = '';
                                $total_perdiem = 0;
                                if ($values->jam_jumlah_orang_24 > 0 && $values->jam_jumlah_orang_24 != null && $values->harga_24jam_personil_total > 0) {
                                    $perdiem_24 = 'Termasuk Perdiem (24 Jam)';
                                    $total_perdiem = $total_perdiem + $values->harga_24jam_personil_total;
                                }
                                if ($values->perdiem_jumlah_orang > 0 && $values->harga_perdiem_personil_total != null) {
                                    if (isset($values->keterangan_perdiem)) {
                                        $keterangan_perdiem = $values->keterangan_perdiem;
                                        $harga_perdiem = self::rupiah($values->harga_perdiem_personil_total);
                                        $jml_perdiem = $values->perdiem_jumlah_orang;
                                        if (isset($values->satuan_perdiem)) {
                                            $satuan_perdiem = self::rupiah($values->satuan_perdiem);
                                        } else {
                                            if ($values->harga_perdiem_personil_total == 0) {
                                                $jml_perdiem = '';
                                                $satuan_perdiem = '';
                                                continue;
                                            } else {
                                                $sdiem = $harga_perdiem / $jml_perdiem;
                                                $satuan_perdiem = self::rupiah($sdiem);
                                            }
                                        }
                                    } else {
                                        $keterangan_perdiem = "Perdiem " . $perdiem_24;
                                        $harga_perdiem = self::rupiah($values->harga_perdiem_personil_total + $total_perdiem);
                                        $jml_perdiem = '';
                                        $satuan_perdiem = '';
                                    }

                                    $invoiceDetails = (object) [
                                        'keterangan' => $keterangan_perdiem,
                                        'titk' => $jml_perdiem,
                                        'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $satuan_perdiem)),
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $harga_perdiem)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                }

                                if (isset($values->keterangan_lainnya)) {
                                    foreach (json_decode($values->keterangan_lainnya) as $k => $ket) {
                                        $invoiceDetails = (object) [
                                            'keterangan' => $ket->deskripsi,
                                            'titk' => $ket->titik,
                                            'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $ket->harga_satuan)),
                                            'total_harga' => intval(preg_replace('/[^0-9]/', '', $ket->harga_total)),
                                        ];
                                        array_push($collectionDetail, $invoiceDetails);
                                    }
                                }

                                if ($biayaLainItems) {
                                    foreach ($biayaLainItems as $biayaL) {
                                        $qtyB = isset($biayaL->qty) ? $biayaL->qty : '';
                                        $hargaSatuanB = isset($biayaL->harga_satuan) ? self::rupiah($biayaL->harga_satuan) : '';
                                        $invoiceDetails = (object) [
                                            'keterangan' => $biayaL->deskripsi,
                                            'titk' => $qtyB,
                                            'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $hargaSatuanB)),
                                            'total_harga' => intval(preg_replace('/[^0-9]/', '', $biayaL->harga)),
                                        ];
                                        array_push($collectionDetail, $invoiceDetails);
                                    }
                                } elseif ($values->biaya_lain != null && is_numeric($values->biaya_lain) && $values->biaya_lain > 0) {
                                    $invoiceDetails = (object) [
                                        'keterangan' => 'Biaya Lain-Lain',
                                        'titk' => null,
                                        'harga_satuan' => null,
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->biaya_lain)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                }

                                if (isset($values->biaya_preparasi) && $values->biaya_preparasi != "[]") {
                                    $a = json_decode($values->biaya_preparasi);
                                    $collection = collect($a);

                                    $invoiceDetails = (object) [
                                        'keterangan' => $collection->first()->Deskripsi,
                                        'titk' => null,
                                        'harga_satuan' => intval(preg_replace('/[^0-9]/', '', $collection->first()->Harga)),
                                        'total_harga' => intval(preg_replace('/[^0-9]/', '', $values->total_biaya_preparasi)),
                                    ];
                                    array_push($collectionDetail, $invoiceDetails);
                                }
                            }
                        }
                        $valSampling['rowspan'] = $rowspan;
                    }
                }
                $valSampling->invoiceDetails = $collectionDetail;
                // Hapus data duplikat dari $collectionDetail
                // $uniqueCollection = [];
                // $uniqueKeys = [];

                // foreach ($collectionDetail as $detail) {
                //     $key = $detail->keterangan . '|' . $detail->titk . '|' . $detail->harga_satuan . '|' . $detail->total_harga;
                //     if (!in_array($key, $uniqueKeys)) {
                //         $uniqueKeys[] = $key;
                //         $uniqueCollection[] = $detail;
                //     }
                // }

                // $valSampling->invoiceDetails = $uniqueCollection;
            }
            $dataReturn = array_map(function ($item) {
                // dd($item['invoiceDetails']);
                return [
                    'konsultan' => $item['konsultan'],
                    'no_order' => $item['no_order'],
                    'no_document' => $item['no_document'],
                    'id_cabang' => $item['id_cabang'],
                    'jabatan_pic' => $item['jabatan_pic'],
                    'no_tlp_perusahaan' => $item['no_tlp_perusahaan'],
                    'nama_perusahaan' => $item['nama_perusahaan'],
                    'invoiceDetails' => $item['invoiceDetails'],
                ];
            }, $dataDetails);

            $hargaReturn = array_reduce(json_decode(json_encode($hargaDetails)), function ($carry, $item) {
                foreach ($item as $key => $value) {
                    if (is_numeric($value)) {
                        $carry[$key] = ($carry[$key] ?? 0) + $value;
                    }
                }
                return $carry;
            }, []);

            // dd($summary);
            return response()->json([
                'data' => $dataReturn,
                'harga' => $hargaReturn,
                'dataHead' => $dataHead,
            ], 200);
        }
    }

    function rupiah($angka)
    {
        return "Rp " . number_format($angka, 0, '.', ',');
    }

    public function customInvoice(Request $request)
    {
        DB::beginTransaction();
        try {
            $updatedRows = Invoice::where('is_active', true)
                ->where('no_invoice', $request->no_invoice)
                ->update([
                    'is_custom' => true,
                    'custom_invoice' => json_encode([
                        'data' => $request->data,
                        'harga' => $request->harga
                    ]),
                ]);
            // $filename = \str_replace("/", "_", $request->no_invoice);
            //     $path = public_path() . "/qr_documents/" . $filename . '.svg';
            //     $link = 'https://www.intilab.com/validation/';
            //     $unique = 'isldc' . (int)floor(microtime(true) * 1000);
            // $dataQr = [
            //     'type_document' => 'invoice',
            //     'kode_qr' => $unique,
            //     'file' => $filename,
            //     'data' => json_encode([
            //         'no_document' => $request->no_invoice,
            //         'nama_customer' => $request->data[0]['nama_perusahaan'],
            //         'type_document' => 'invoice'
            //     ]),
            //     'created_at' => DATE('Y-m-d H:i:s'),
            //     'created_by' => $this->karyawan,
            // ];

            // DB::table('qr_documents')->insert($dataQr);

            InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_CUSTOM, $this->karyawan);
            self::generatePDF($request->no_invoice);
            DB::commit();
            return response()->json(['message' => 'Successfully Custom Invoice', 'status' => 200], 200);
        } catch (\Throwable $th) {
            DB::rollback();
            return response()->json([
                'message' => $th->getMessage(),
            ], 401);
        }
    }

    // public function uploadFile(Request $request)
    // {
    //     Invoice::where('no_invoice', $request->no_invoice)->update([
    //         'is_emailed' => true
    //     ]);

    //     return response()->json([
    //         'message' => 'Successfully Approve Invoice',
    //         'status' => 200
    //     ], 200);
    // }

    public function uploadFile(Request $request)
    {
        DB::beginTransaction();
        try {
            $file = $request->file('file_input');

            // Validasi file
            if (!$file || $file->getClientOriginalExtension() !== 'pdf') {
                return response()->json(['error' => 'File tidak valid. Harus .pdf'], 400);
            }

            $inv = Invoice::where('no_invoice', $request->no_invoice)->first();
            // Pastikan folder invoice ada
            $folder = public_path('invoice-upload');
            if (!file_exists($folder)) {
                mkdir($folder, 0777, true);
            }

            // Generate nama file unik
            $fileName = 'INVOICE' . '_' . preg_replace('/\\//', '_', $inv->no_invoice) . '.pdf';

            // Simpan file
            $file->move($folder, $fileName);
            $inv->upload_file = $fileName;
            // $inv->filename = $fileName;
            $inv->save();
            InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_UPLOAD_FILE, $this->karyawan);
            DB::commit();

            self::generatePDF($request->no_invoice);

            return response()->json([
                'success'  => 'Sukses menyimpan file upload',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Terjadi kesalahan server',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    public function uploadFilePph(Request $request)
    {
        DB::beginTransaction();
        try {
            $file = $request->file('file_input');

            // Validasi file
            if (!$file || $file->getClientOriginalExtension() !== 'pdf') {
                return response()->json(['error' => 'File tidak valid. Harus .pdf'], 400);
            }

            $inv = Invoice::where('no_invoice', $request->no_invoice)->first();
            // Pastikan folder invoice ada
            $folder = public_path('invoice-pph');
            if (!file_exists($folder)) {
                mkdir($folder, 0777, true);
            }

            // Generate nama file unik
            $fileName = 'PPH' . '_' . preg_replace('/\\//', '_', $inv->no_invoice) . '.pdf';

            // Simpan file
            $file->move($folder, $fileName);
            $inv->file_pph = $fileName;
            $inv->save();
            InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_UPLOAD_PPH, $this->karyawan);

            DB::commit();
            return response()->json([
                'success'  => 'Sukses menyimpan file upload',
            ]);
        } catch (\Exception $e) {
            DB::rollBack();
            return response()->json([
                'error' => 'Terjadi kesalahan server',
                'message' => $e->getMessage()
            ], 500);
        }
    }

    protected static function tanggal_indonesia($tanggal, $mode = null)
    {
        $bulan = [
            1 => "Januari",
            "Februari",
            "Maret",
            "April",
            "Mei",
            "Juni",
            "Juli",
            "Agustus",
            "September",
            "Oktober",
            "November",
            "Desember",
        ];

        $var = explode("-", $tanggal);
        if ($mode == "period") {
            return $bulan[(int) $var[1]] . " " . $var[0];
        } else {
            return $var[2] . " " . $bulan[(int) $var[1]] . " " . $var[0];
        }
    }

    public function clearFaktur(Request $request)
    {
        $inv = Invoice::where('no_invoice', $request->no_invoice)->first();
        if (!$inv) {
            return response()->json(['message' => 'Invoice tidak ditemukan'], 404);
        }

        if (!empty($inv->faktur_released_at)) {
            return response()->json([
                'message' => 'Faktur pajak sudah dirilis — tidak boleh dihapus. Gunakan koreksi di Release Faktur Pajak bila perlu.',
            ], 422);
        }

        $inv->file_faktur = null;
        $inv->faktur_pajak = null;
        $inv->save();
        InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_CLEAR_FAKTUR, $this->karyawan);

        $this->generatePDF($request->no_invoice);

        return response()->json([
            'success'  => 'Sukses menghapus faktur',
        ]);
    }

    public function clearFileUpload(Request $request)
    {
        $inv = Invoice::where('no_invoice', $request->no_invoice)->first();

        $inv->upload_file = null;
        $inv->save();
        InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_DELETE_FILE, $this->karyawan);

        $this->generatePDF($request->no_invoice);

        return response()->json([
            'success'  => 'Sukses menghapus faktur',
        ]);
    }

    public function metaHistory(Request $request)
    {
        $noInvoice = trim((string) $request->input('no_invoice', ''));
        if ($noInvoice === '') {
            return response()->json(['message' => 'No. Invoice wajib diisi', 'data' => []], 422);
        }

        return response()->json([
            'data' => InvoiceMetaHistoryService::get($noInvoice),
        ], 200);
    }

    public function approveByManager(Request $request)
    {
        $inv = Invoice::where('no_invoice', $request->no_invoice)
            ->where('is_active', true)
            ->first();

        if (!$inv) {
            return response()->json([
                'status' => 404,
                'message' => 'Invoice tidak ditemukan',
            ], 404);
        }

        $inv->is_emailed = true;
        $inv->is_generate = true;
        $inv->save();
        InvoiceMetaHistoryService::append($request->no_invoice, InvoiceMetaHistoryService::ACTION_APPROVE, $this->karyawan);

        return response()->json([
            'status' => 200,
            'message' => 'Invoice berhasil di-approve oleh manager',
            'data' => $inv,
        ]);
    }
}
