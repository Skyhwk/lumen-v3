<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\AksesMenu;
use App\Models\Invoice;
use App\Models\MasterKaryawan;
use App\Services\InvoiceMetaHistoryService;
use App\Services\RenderInvoice;
use App\Services\SummaryInvoiceSync;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class ReleaseFakturPajakController extends Controller
{
    private const MENU_NAME = 'Release Faktur Pajak';
    private const PAID_STATUSES = ['Lunas', 'Kelebihan Pembayaran'];

    /**
     * Satu sumber data untuk tab Belum Release / Sudah Release.
     * Group per no_invoice (sama seperti Upload Faktur Pajak).
     * Syarat: invoice final aktif, bukan proforma, Lunas/Kelebihan (aturan Finance).
     */
    public function index(Request $request)
    {
        try {
            $tab = $request->input('tab', 'pending'); // pending | released
            $data = $this->eligibleInvoiceQuery($tab);

            return Datatables::of($data)
                ->filterColumn('nama_customer', function ($query, $keyword) {
                    $query->whereRaw('LOWER(invoice.nama_perusahaan) LIKE ?', ['%' . strtolower($keyword) . '%']);
                })
                ->filterColumn('faktur_pajak', function ($query, $keyword) {
                    $query->whereRaw('LOWER(invoice.faktur_pajak) LIKE ?', ['%' . strtolower($keyword) . '%']);
                })
                ->filterColumn('file_faktur', function ($query, $keyword) {
                    $query->whereRaw('LOWER(invoice.file_faktur) LIKE ?', ['%' . strtolower($keyword) . '%']);
                })
                ->filterColumn('status_lunas', function ($query, $keyword) {
                    // status dihitung di SELECT/HAVING — filter diabaikan (tab sudah membatasi paid)
                })
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    /** Count badge untuk StatusTabBar. */
    public function tabCounts(Request $request)
    {
        try {
            return response()->json([
                'message' => 'ok',
                'data' => [
                    'pending' => $this->countEligibleTab('pending'),
                    'released' => $this->countEligibleTab('released'),
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'data' => ['pending' => 0, 'released' => 0],
            ], 500);
        }
    }

    private function statusLunasSql(): string
    {
        return "
            CASE
                WHEN COALESCE(MAX(invoice.nilai_pelunasan), 0) <= 0 THEN 'Belum Ada Pembayaran'
                WHEN SUM(invoice.nilai_tagihan) - COALESCE(MAX(invoice.nilai_pelunasan), 0) < 0 THEN 'Kelebihan Pembayaran'
                WHEN SUM(invoice.nilai_tagihan) - COALESCE(MAX(invoice.nilai_pelunasan), 0) > 0 THEN 'Belum Lunas'
                ELSE 'Lunas'
            END
        ";
    }

    private function eligibleInvoiceQuery(?string $tab = null)
    {
        $statusLunasSql = $this->statusLunasSql();

        $data = Invoice::select(
            'invoice.no_invoice',
            DB::raw('MAX(invoice.created_by) AS created_by'),
            DB::raw('MAX(invoice.faktur_pajak) AS faktur_pajak'),
            DB::raw('MAX(invoice.no_faktur) AS no_faktur'),
            DB::raw('MAX(invoice.tgl_invoice) AS tgl_invoice'),
            DB::raw('MAX(invoice.tgl_jatuh_tempo) AS tgl_jatuh_tempo'),
            DB::raw('MAX(invoice.filename) AS filename'),
            DB::raw('MAX(invoice.file_faktur) AS file_faktur'),
            DB::raw('MAX(invoice.upload_file) AS upload_file'),
            DB::raw('MAX(invoice.created_at) AS created_at'),
            DB::raw('MAX(invoice.tgl_pelunasan) AS tgl_pelunasan'),
            DB::raw('MAX(invoice.nilai_pelunasan) AS nilai_pelunasan'),
            DB::raw('MAX(invoice.pelanggan_id) AS pelanggan_id'),
            DB::raw('MAX(invoice.nama_perusahaan) AS nama_customer'),
            DB::raw('MAX(invoice.faktur_released_at) AS faktur_released_at'),
            DB::raw('MAX(invoice.faktur_released_by) AS faktur_released_by'),
            DB::raw('MAX(invoice.is_proforma_invoice) AS is_proforma_invoice'),
            DB::raw('SUM(invoice.nilai_tagihan) AS nilai_tagihan'),
            DB::raw('SUM(invoice.total_tagihan) AS total_tagihan'),
            DB::raw('GROUP_CONCAT(DISTINCT invoice.no_order) AS no_orders'),
            DB::raw('GROUP_CONCAT(DISTINCT invoice.no_quotation) AS no_quots'),
            DB::raw("{$statusLunasSql} AS status_lunas")
        )
            ->join('order_header', 'invoice.no_order', '=', 'order_header.no_order')
            ->where('invoice.is_active', true)
            ->where('order_header.is_active', true)
            ->where('invoice.no_invoice', 'LIKE', '%INV/%')
            ->where('invoice.no_invoice', 'NOT LIKE', '%PRO-%')
            ->where(function ($q) {
                $q->whereNull('invoice.is_proforma_invoice')
                    ->orWhere('invoice.is_proforma_invoice', 0);
            })
            ->groupBy('invoice.no_invoice')
            ->havingRaw("{$statusLunasSql} IN ('Lunas', 'Kelebihan Pembayaran')")
            ->orderBy('invoice.no_invoice', 'DESC');

        if ($tab === 'released') {
            $data->havingRaw('MAX(invoice.faktur_released_at) IS NOT NULL');
        } elseif ($tab === 'pending') {
            $data->havingRaw('MAX(invoice.faktur_released_at) IS NULL');
        }

        return $data;
    }

    private function countEligibleTab(string $tab): int
    {
        $statusLunasSql = $this->statusLunasSql();

        $query = DB::table('invoice')
            ->join('order_header', 'invoice.no_order', '=', 'order_header.no_order')
            ->where('invoice.is_active', true)
            ->where('order_header.is_active', true)
            ->where('invoice.no_invoice', 'LIKE', '%INV/%')
            ->where('invoice.no_invoice', 'NOT LIKE', '%PRO-%')
            ->where(function ($q) {
                $q->whereNull('invoice.is_proforma_invoice')
                    ->orWhere('invoice.is_proforma_invoice', 0);
            })
            ->groupBy('invoice.no_invoice')
            ->havingRaw("{$statusLunasSql} IN ('Lunas', 'Kelebihan Pembayaran')")
            ->select('invoice.no_invoice');

        if ($tab === 'released') {
            $query->havingRaw('MAX(invoice.faktur_released_at) IS NOT NULL');
        } else {
            $query->havingRaw('MAX(invoice.faktur_released_at) IS NULL');
        }

        return (int) DB::query()->fromSub($query, 'eligible')->count();
    }

    /**
     * Release faktur: cek akses, status bayar terkini, nomor + PDF, idempotent.
     */
    public function release(Request $request)
    {
        $noInvoice = trim((string) $request->input('no_invoice', ''));
        if ($noInvoice === '') {
            return response()->json(['message' => 'No. Invoice wajib diisi'], 422);
        }

        if (!$this->userHasMenuAccess($request, ['approve', 'update', 'create'])) {
            return response()->json(['message' => 'Anda tidak berwenang me-release faktur pajak'], 403);
        }

        DB::beginTransaction();
        try {
            $rows = Invoice::where('no_invoice', $noInvoice)
                ->where('is_active', true)
                ->lockForUpdate()
                ->get();

            if ($rows->isEmpty()) {
                DB::rollBack();
                return response()->json(['message' => 'Invoice aktif tidak ditemukan'], 404);
            }

            $first = $rows->first();

            // Sudah dirilis → idempotent (satu pencatatan)
            if (!empty($first->faktur_released_at)) {
                DB::commit();
                return response()->json([
                    'message' => 'Faktur pajak sudah dirilis sebelumnya',
                    'data' => [
                        'no_invoice' => $noInvoice,
                        'faktur_pajak' => $first->faktur_pajak,
                        'file_faktur' => $first->file_faktur,
                        'faktur_released_at' => $first->faktur_released_at,
                        'faktur_released_by' => $first->faktur_released_by,
                        'already_released' => true,
                    ],
                ], 200);
            }

            if ((int) ($first->is_proforma_invoice ?? 0) === 1) {
                DB::rollBack();
                return response()->json(['message' => 'Invoice masih proforma — belum bisa di-release'], 422);
            }

            $tagihan = (float) $rows->sum(fn ($r) => (float) ($r->nilai_tagihan ?? 0));
            $pelunasan = (float) $rows->max(fn ($r) => (float) ($r->nilai_pelunasan ?? 0));
            $status = $this->statusLunasFinance($tagihan, $pelunasan);

            if (!in_array($status, self::PAID_STATUSES, true)) {
                DB::rollBack();
                return response()->json([
                    'message' => "Status pembayaran saat ini \"{$status}\". Release hanya untuk Lunas atau Kelebihan Pembayaran.",
                ], 422);
            }

            $noFaktur = trim((string) ($first->faktur_pajak ?? $first->no_faktur ?? ''));
            if ($noFaktur === '') {
                DB::rollBack();
                return response()->json(['message' => 'Nomor faktur pajak belum diisi'], 422);
            }

            $fileFaktur = trim((string) ($first->file_faktur ?? ''));
            if ($fileFaktur === '') {
                DB::rollBack();
                return response()->json(['message' => 'PDF faktur pajak belum diunggah'], 422);
            }

            $pdfPath = public_path('invoice-faktur/' . $fileFaktur);
            if (!is_file($pdfPath)) {
                DB::rollBack();
                return response()->json(['message' => 'File PDF faktur tidak ditemukan di server'], 422);
            }

            $releasedAt = Carbon::now()->format('Y-m-d H:i:s');
            $releasedBy = $this->karyawan ?: 'system';

            Invoice::where('no_invoice', $noInvoice)
                ->where('is_active', true)
                ->whereNull('faktur_released_at')
                ->update([
                    'faktur_released_at' => $releasedAt,
                    'faktur_released_by' => $releasedBy,
                ]);
            InvoiceMetaHistoryService::append($noInvoice, InvoiceMetaHistoryService::ACTION_RELEASE_FAKTUR, $this->karyawan);

            // Race: baris lain sempat release → baca ulang
            $after = Invoice::where('no_invoice', $noInvoice)
                ->where('is_active', true)
                ->first(['faktur_released_at', 'faktur_released_by', 'faktur_pajak', 'file_faktur']);

            DB::commit();

            try {
                SummaryInvoiceSync::upsertByNoInvoice($noInvoice);
            } catch (\Throwable $syncErr) {
                // release sudah sukses — sync gagal tidak rollback
            }

            return response()->json([
                'message' => 'Faktur pajak berhasil di-release',
                'data' => [
                    'no_invoice' => $noInvoice,
                    'faktur_pajak' => $after->faktur_pajak ?? $noFaktur,
                    'file_faktur' => $after->file_faktur ?? $fileFaktur,
                    'faktur_released_at' => $after->faktur_released_at,
                    'faktur_released_by' => $after->faktur_released_by,
                    'already_released' => false,
                ],
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => $th->getMessage() ?: 'Gagal me-release faktur pajak',
            ], 500);
        }
    }

    /**
     * Upload / koreksi PDF — dipakai dari halaman Release.
     * Faktur yang sudah dirilis hanya bisa diganti dengan mode koreksi (approve).
     */
    public function upload(Request $request)
    {
        $file = $request->file('file_input');
        if (!$file || strtolower($file->getClientOriginalExtension()) !== 'pdf') {
            return response()->json(['message' => 'File tidak valid. Harus .pdf'], 400);
        }

        $noInvoice = trim((string) $request->input('no_invoice', ''));
        if ($noInvoice === '') {
            return response()->json(['message' => 'No. Invoice wajib diisi'], 422);
        }

        $inv = Invoice::where('no_invoice', $noInvoice)->where('is_active', true)->first();
        if (!$inv) {
            return response()->json(['message' => 'Invoice tidak ditemukan'], 404);
        }

        $isReleased = !empty($inv->faktur_released_at);
        $isCorrection = filter_var($request->input('is_correction', false), FILTER_VALIDATE_BOOLEAN);

        if ($isReleased) {
            if (!$isCorrection) {
                return response()->json([
                    'message' => 'Faktur sudah dirilis. Gunakan mode koreksi (hak approve) untuk mengganti PDF.',
                ], 422);
            }
            if (!$this->userHasMenuAccess($request, ['approve'])) {
                return response()->json([
                    'message' => 'Koreksi faktur yang sudah dirilis membutuhkan hak approve',
                ], 403);
            }
        } elseif (!$this->userHasMenuAccess($request, ['update', 'create', 'approve'])) {
            return response()->json(['message' => 'Anda tidak berwenang mengunggah faktur pajak'], 403);
        }

        DB::beginTransaction();
        try {
            $folder = public_path('invoice-faktur');
            if (!file_exists($folder)) {
                mkdir($folder, 0777, true);
            }

            $fileName = 'FAKTUR_' . preg_replace('/\//', '_', $inv->no_invoice) . '.pdf';
            $file->move($folder, $fileName);

            $update = [
                'file_faktur' => $fileName,
                'faktur_pajak' => $request->input('no_faktur'),
            ];

            Invoice::where('no_invoice', $inv->no_invoice)->update($update);
            InvoiceMetaHistoryService::append(
                $inv->no_invoice,
                $isCorrection ? InvoiceMetaHistoryService::ACTION_KOREKSI_FAKTUR : InvoiceMetaHistoryService::ACTION_UPLOAD_FAKTUR,
                $this->karyawan
            );

            (new RenderInvoice())->renderInvoice($inv->no_invoice);

            DB::commit();

            try {
                SummaryInvoiceSync::upsertByNoInvoice($inv->no_invoice);
            } catch (\Throwable $syncErr) {
                // upload sudah sukses
            }

            return response()->json([
                'success' => $isCorrection
                    ? 'Sukses koreksi file faktur (riwayat release tetap)'
                    : 'Sukses menyimpan file faktur',
                'message' => $isCorrection
                    ? 'Sukses koreksi file faktur (riwayat release tetap)'
                    : 'Sukses menyimpan file faktur',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'message' => $e->getMessage() ?: 'Terjadi kesalahan server',
            ], 500);
        }
    }

    private function statusLunasFinance(float $tagihan, float $pelunasan): string
    {
        if ($pelunasan <= 0) {
            return 'Belum Ada Pembayaran';
        }
        $sisa = $tagihan - $pelunasan;
        if ($sisa < 0) {
            return 'Kelebihan Pembayaran';
        }
        if ($sisa > 0) {
            return 'Belum Lunas';
        }
        return 'Lunas';
    }

    private function userHasMenuAccess(Request $request, array $requiredAccess): bool
    {
        $authUser = $request->attributes->get('user');
        if (!$authUser) {
            return false;
        }

        // Super users (sama pola menu)
        $userPk = (int) ($authUser->id ?? 0);
        if (in_array($userPk, [1, 127, 152], true)) {
            return true;
        }

        $aksesRow = AksesMenu::where('user_id', $userPk)->where('is_active', true)->first();
        if (!$aksesRow && $this->user_id) {
            $userIdFromKaryawan = MasterKaryawan::where('id', $this->user_id)->value('user_id');
            if ($userIdFromKaryawan) {
                $aksesRow = AksesMenu::where('user_id', $userIdFromKaryawan)->where('is_active', true)->first();
            }
        }

        if (!$aksesRow) {
            return false;
        }

        $items = is_array($aksesRow->akses) ? $aksesRow->akses : (json_decode($aksesRow->akses, true) ?: []);
        foreach ($items as $item) {
            if (($item['name'] ?? '') !== self::MENU_NAME) {
                continue;
            }
            $access = $item['access'] ?? [];
            foreach ($requiredAccess as $need) {
                if (in_array($need, $access, true)) {
                    return true;
                }
            }
        }

        return false;
    }
}
