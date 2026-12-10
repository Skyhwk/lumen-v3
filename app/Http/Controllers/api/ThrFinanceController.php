<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\ThrHeader;
use App\Support\ThrMenuPermissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Yajra\DataTables\Facades\DataTables;

abstract class ThrFinanceController extends Controller
{
    protected const MENU = '';
    protected const TRANSFERRED = false;

    protected function canAccess(Request $request, array $actions): bool
    {
        return ThrMenuPermissions::allows($request, static::MENU, $actions);
    }

    protected function headers()
    {
        $query = ThrHeader::where('is_active', true)->has('details');

        return static::TRANSFERRED
            ? $query->whereNotNull('transfer_at')
            : $query->whereNull('transfer_at')->whereNull('returned_at');
    }

    public function index(Request $request)
    {
        if (!$this->canAccess($request, ['view'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses menu ini.'], 403);
        }

        $rows = $this->headers()
            ->where('tahun', (int) ($request->search ?: date('Y')))
            ->withCount('details')
            ->withSum('details as total_thr', 'jumlah_thr')
            ->orderByDesc('id')
            ->get()
            ->map->only([
                'id', 'no_document', 'tahun', 'jenis_thr', 'pilihan', 'keterangan',
                'details_count', 'total_thr', 'tgl_transfer', 'exported_at', 'approved_at', 'approved_by', 'transfer_at', 'transfer_by',
            ]);

        return DataTables::of($rows)->escapeColumns([])->make(true);
    }

    public function showDataThr(Request $request)
    {
        if (!$this->canAccess($request, ['view'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses menu ini.'], 403);
        }

        $header = $this->headers()->find((int) $request->id_header);
        if (!$header) {
            return response()->json(['message' => 'Dokumen THR tidak ditemukan di menu ini.'], 404);
        }

        $details = $header->details()
            ->with(['karyawan:id,id_department,is_active,effective_date', 'karyawan.divisi:id,nama_divisi'])
            ->orderBy('nik_karyawan')
            ->get([
                'id', 'id_karyawan', 'nik_karyawan', 'nama_karyawan', 'status_kerja', 'masa_kerja', 'gaji_pokok',
                'thr_sebelum_potongan', 'potongan', 'jumlah_thr', 'nama_bank', 'no_rekening', 'is_paid',
            ]);

        return DataTables::of($details)->escapeColumns([])->make(true);
    }

    protected function changeHeader(Request $request, array $actions, callable $change)
    {
        if (!$this->canAccess($request, $actions)) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

        return DB::transaction(function () use ($request, $change) {
            $header = $this->headers()->lockForUpdate()->find((int) $request->id);
            if (!$header || !$header->details()->exists()) {
                return response()->json(['message' => 'Dokumen THR tidak ditemukan di menu ini.'], 404);
            }

            return $change($header);
        });
    }
}
