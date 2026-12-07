<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\ThrDetail;
use App\Models\ThrHeader;
use App\Services\PayrollRecordSyncService;
use App\Services\ThrCalculationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class KalkulasiThrController extends Controller
{
    /** @var ThrCalculationService */
    private $thrService;

    public function __construct(Request $request)
    {
        parent::__construct($request);
        $this->thrService = new ThrCalculationService();
    }

    public function index(Request $request)
    {
        $tahun = (int) ($request->search ?: date('Y'));

        $data = ThrHeader::with('details')
            ->where('tahun', $tahun)
            ->where('is_active', true)
            ->orderByDesc('id')
            ->get();

        return Datatables::of($data)->make(true);
    }

    public function generateData(Request $request)
    {
        $this->validate($request, [
            'tahun' => 'required|integer|min:2000|max:2100',
            'jenis_thr' => 'required|string',
        ]);

        $tahun = (int) $request->tahun;
        $jenisThr = trim((string) $request->jenis_thr);
        $pilihan = trim((string) ($request->pilihan ?? ''));

        $errors = $this->thrService->validateHeaderInput($jenisThr, $pilihan);
        if ($errors) {
            return response()->json([
                'success' => false,
                'message' => reset($errors),
                'errors' => $errors,
            ], 422);
        }

        $duplicate = ThrHeader::where('is_active', true)
            ->where('tahun', $tahun)
            ->where('jenis_thr', $jenisThr)
            ->where('pilihan', $pilihan)
            ->exists();

        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => 'Header THR untuk tahun, jenis, dan pilihan tersebut sudah ada.',
            ], 422);
        }

        $header = new ThrHeader();
        $header->no_document = $this->generateNoDocument();
        $header->tahun = $tahun;
        $header->jenis_thr = $jenisThr;
        $header->pilihan = $pilihan;
        $header->status = 'DRAFT';
        $header->keterangan = $request->keterangan;
        $header->is_active = true;
        $header->is_finalize = false;
        $header->created_by = $this->karyawan;
        $header->created_at = date('Y-m-d H:i:s');
        $header->save();

        return response()->json([
            'success' => true,
            'message' => 'Header THR berhasil dibuat (Draft).',
            'data' => $header,
        ], 201);
    }

    public function showData(Request $request)
    {
        $this->validate($request, [
            'id_header' => 'required|integer|min:1',
        ]);

        $header = ThrHeader::where('id', $request->id_header)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->is_finalize || $header->status === 'FINAL') {
            return $this->showStoredDetails($header);
        }

        // Draft: kandidat live; baris tersubmit pakai snapshot (mode SUBMIT per baris)
        $rows = $this->buildCandidateRows($header, true, true);

        return Datatables::of(collect($rows))->make(true);
    }

    public function showDataThr(Request $request)
    {
        $this->validate($request, [
            'id_header' => 'required|integer|min:1',
        ]);

        $header = ThrHeader::where('id', $request->id_header)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        return $this->showStoredDetails($header);
    }

    public function writeData(Request $request)
    {
        $this->validate($request, [
            'id_header' => 'required|integer|min:1',
            'id_karyawan' => 'required|integer|min:1',
            'potongan' => 'required',
        ]);

        $header = ThrHeader::where('id', $request->id_header)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->is_finalize || $header->status === 'FINAL') {
            return response()->json([
                'success' => false,
                'message' => 'Header sudah difinalisasi. Data tidak dapat diubah.',
            ], 422);
        }

        $candidates = collect($this->buildCandidateRows($header, false, false))->keyBy('id_karyawan');
        $idKaryawan = (int) $request->id_karyawan;
        if (!$candidates->has($idKaryawan)) {
            return response()->json([
                'success' => false,
                'message' => 'Karyawan tidak termasuk kandidat header ini.',
            ], 422);
        }

        $candidate = $candidates->get($idKaryawan);
        $calc = $this->thrService->calculateJumlahThr(
            (float) $candidate['thr_sebelum_potongan'],
            $request->potongan
        );

        if (!$calc['ok']) {
            return response()->json([
                'success' => false,
                'message' => $calc['error'],
                'row_error' => [
                    'id_karyawan' => $idKaryawan,
                    'nik_karyawan' => $candidate['nik_karyawan'],
                    'nama_karyawan' => $candidate['nama_karyawan'],
                    'message' => $calc['error'],
                ],
            ], 422);
        }

        $now = date('Y-m-d H:i:s');
        $detail = ThrDetail::where('thr_header_id', $header->id)
            ->where('id_karyawan', $idKaryawan)
            ->first();

        if (!$detail) {
            $detail = new ThrDetail();
            $detail->thr_header_id = $header->id;
            $detail->id_karyawan = $idKaryawan;
            $detail->created_by = $this->karyawan;
            $detail->created_at = $now;
        }

        $detail->nik_karyawan = $candidate['nik_karyawan'];
        $detail->nama_karyawan = $candidate['nama_karyawan'];
        $detail->status_kerja = $candidate['status_kerja'];
        $detail->masa_kerja = $candidate['masa_kerja'];
        $detail->masa_kerja_bulan = $candidate['masa_kerja_bulan'];
        $detail->gaji_pokok = $candidate['gaji_pokok'];
        $detail->thr_sebelum_potongan = $candidate['thr_sebelum_potongan'];
        $detail->potongan = $calc['potongan'];
        $detail->jumlah_thr = $calc['jumlah_thr'];
        $detail->nama_bank = $candidate['nama_bank'];
        $detail->no_rekening = $candidate['no_rekening'];
        $detail->is_active = true;
        $detail->updated_by = $this->karyawan;
        $detail->updated_at = $now;
        $detail->save();

        $header->updated_by = $this->karyawan;
        $header->updated_at = $now;
        $header->save();

        return response()->json([
            'success' => true,
            'message' => 'Data THR berhasil disubmit.',
        ]);
    }

    public function cancelDetail(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer|min:1',
        ]);

        $detail = ThrDetail::where('id', $request->id)
            ->where('is_active', true)
            ->first();

        if (!$detail) {
            return response()->json(['success' => false, 'message' => 'Detail THR tidak ditemukan.'], 404);
        }

        $header = ThrHeader::where('id', $detail->thr_header_id)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->is_finalize || $header->status === 'FINAL') {
            return response()->json([
                'success' => false,
                'message' => 'Header sudah difinalisasi. Data tidak dapat diubah.',
            ], 422);
        }

        $now = date('Y-m-d H:i:s');
        $detail->is_active = false;
        $detail->updated_by = $this->karyawan;
        $detail->updated_at = $now;
        $detail->save();

        $header->updated_by = $this->karyawan;
        $header->updated_at = $now;
        $header->save();

        return response()->json([
            'success' => true,
            'message' => 'Data THR berhasil dicancel.',
        ]);
    }

    public function saveData(Request $request)
    {
        $this->validate($request, [
            'id_header' => 'required|integer|min:1',
            'rows' => 'required|array',
        ]);

        $header = ThrHeader::where('id', $request->id_header)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->is_finalize || $header->status === 'FINAL') {
            return response()->json([
                'success' => false,
                'message' => 'Header sudah difinalisasi. Data tidak dapat diubah.',
            ], 422);
        }

        $candidates = collect($this->buildCandidateRows($header, false, false))->keyBy('id_karyawan');
        $rowErrors = [];
        $now = date('Y-m-d H:i:s');

        DB::beginTransaction();
        try {
            foreach ($request->rows as $index => $row) {
                $idKaryawan = (int) ($row['id_karyawan'] ?? 0);
                if ($idKaryawan < 1 || !$candidates->has($idKaryawan)) {
                    $rowErrors[] = [
                        'index' => $index,
                        'id_karyawan' => $idKaryawan,
                        'nik_karyawan' => $row['nik_karyawan'] ?? null,
                        'message' => 'Karyawan tidak termasuk kandidat header ini.',
                    ];
                    continue;
                }

                $candidate = $candidates->get($idKaryawan);
                $calc = $this->thrService->calculateJumlahThr(
                    (float) $candidate['thr_sebelum_potongan'],
                    $row['potongan'] ?? 0
                );

                if (!$calc['ok']) {
                    $rowErrors[] = [
                        'index' => $index,
                        'id_karyawan' => $idKaryawan,
                        'nik_karyawan' => $candidate['nik_karyawan'],
                        'nama_karyawan' => $candidate['nama_karyawan'],
                        'message' => $calc['error'],
                    ];
                    continue;
                }

                $detail = ThrDetail::where('thr_header_id', $header->id)
                    ->where('id_karyawan', $idKaryawan)
                    ->first();

                if (!$detail) {
                    $detail = new ThrDetail();
                    $detail->thr_header_id = $header->id;
                    $detail->id_karyawan = $idKaryawan;
                    $detail->created_by = $this->karyawan;
                    $detail->created_at = $now;
                }

                $detail->nik_karyawan = $candidate['nik_karyawan'];
                $detail->nama_karyawan = $candidate['nama_karyawan'];
                $detail->status_kerja = $candidate['status_kerja'];
                $detail->masa_kerja = $candidate['masa_kerja'];
                $detail->masa_kerja_bulan = $candidate['masa_kerja_bulan'];
                $detail->gaji_pokok = $candidate['gaji_pokok'];
                $detail->thr_sebelum_potongan = $candidate['thr_sebelum_potongan'];
                $detail->potongan = $calc['potongan'];
                $detail->jumlah_thr = $calc['jumlah_thr'];
                $detail->nama_bank = $candidate['nama_bank'];
                $detail->no_rekening = $candidate['no_rekening'];
                $detail->is_active = true;
                $detail->updated_by = $this->karyawan;
                $detail->updated_at = $now;
                $detail->save();
            }

            if ($rowErrors) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Terdapat potongan yang tidak valid. Perbaiki baris yang bermasalah.',
                    'row_errors' => $rowErrors,
                ], 422);
            }

            // Nonaktifkan detail karyawan yang tidak lagi masuk kandidat
            ThrDetail::where('thr_header_id', $header->id)
                ->where('is_active', true)
                ->whereNotIn('id_karyawan', $candidates->keys()->all())
                ->update([
                    'is_active' => false,
                    'updated_by' => $this->karyawan,
                    'updated_at' => $now,
                ]);

            $header->updated_by = $this->karyawan;
            $header->updated_at = $now;
            $header->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal menyimpan detail THR: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Detail THR berhasil disimpan.',
        ]);
    }

    public function recalculate(Request $request)
    {
        $this->validate($request, [
            'id_header' => 'required|integer|min:1',
        ]);

        $header = ThrHeader::where('id', $request->id_header)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->is_finalize || $header->status === 'FINAL') {
            return response()->json([
                'success' => false,
                'message' => 'Header sudah final. Hitung ulang tidak diizinkan.',
            ], 422);
        }

        $rows = $this->buildCandidateRows($header, true, false);
        $now = date('Y-m-d H:i:s');
        $rowErrors = [];
        $keptIds = [];

        DB::beginTransaction();
        try {
            foreach ($rows as $row) {
                $calc = $this->thrService->calculateJumlahThr(
                    (float) $row['thr_sebelum_potongan'],
                    $row['potongan']
                );

                if (!$calc['ok']) {
                    // Clamp potongan ke thr_sebelum jika master gaji turun
                    $safePotongan = min((float) $row['potongan'], (float) $row['thr_sebelum_potongan']);
                    $safePotongan = max(0, $safePotongan);
                    $calc = $this->thrService->calculateJumlahThr(
                        (float) $row['thr_sebelum_potongan'],
                        $safePotongan
                    );
                    if (!$calc['ok']) {
                        $rowErrors[] = [
                            'id_karyawan' => $row['id_karyawan'],
                            'nik_karyawan' => $row['nik_karyawan'],
                            'message' => $calc['error'],
                        ];
                        continue;
                    }
                }

                $detail = ThrDetail::where('thr_header_id', $header->id)
                    ->where('id_karyawan', $row['id_karyawan'])
                    ->first();

                if (!$detail) {
                    $detail = new ThrDetail();
                    $detail->thr_header_id = $header->id;
                    $detail->id_karyawan = $row['id_karyawan'];
                    $detail->created_by = $this->karyawan;
                    $detail->created_at = $now;
                }

                $detail->fill([
                    'nik_karyawan' => $row['nik_karyawan'],
                    'nama_karyawan' => $row['nama_karyawan'],
                    'status_kerja' => $row['status_kerja'],
                    'masa_kerja' => $row['masa_kerja'],
                    'masa_kerja_bulan' => $row['masa_kerja_bulan'],
                    'gaji_pokok' => $row['gaji_pokok'],
                    'thr_sebelum_potongan' => $row['thr_sebelum_potongan'],
                    'potongan' => $calc['potongan'],
                    'jumlah_thr' => $calc['jumlah_thr'],
                    'nama_bank' => $row['nama_bank'],
                    'no_rekening' => $row['no_rekening'],
                    'is_active' => true,
                    'updated_by' => $this->karyawan,
                    'updated_at' => $now,
                ]);
                $detail->save();
                $keptIds[] = $detail->id;
            }

            ThrDetail::where('thr_header_id', $header->id)
                ->where('is_active', true)
                ->when(count($keptIds), fn ($q) => $q->whereNotIn('id', $keptIds))
                ->update([
                    'is_active' => false,
                    'updated_by' => $this->karyawan,
                    'updated_at' => $now,
                ]);

            $header->updated_by = $this->karyawan;
            $header->updated_at = $now;
            $header->save();

            DB::commit();
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Gagal hitung ulang: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Hitung ulang berhasil. Potongan manual karyawan yang masih masuk daftar tetap terbawa.',
            'row_errors' => $rowErrors,
        ]);
    }

    public function finalizeHeader(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer|min:1',
        ]);

        $header = ThrHeader::where('id', $request->id)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->is_finalize || $header->status === 'FINAL') {
            return response()->json(['success' => false, 'message' => 'Header sudah difinalisasi.'], 422);
        }

        $count = ThrDetail::where('thr_header_id', $header->id)->where('is_active', true)->count();
        if ($count < 1) {
            return response()->json([
                'success' => false,
                'message' => 'Belum ada data tersubmit. Submit karyawan terlebih dahulu.',
            ], 422);
        }

        $header->status = 'FINAL';
        $header->is_finalize = true;
        $header->finalized_by = $this->karyawan;
        $header->finalized_at = date('Y-m-d H:i:s');
        $header->updated_by = $this->karyawan;
        $header->updated_at = date('Y-m-d H:i:s');
        $header->save();

        return response()->json([
            'success' => true,
            'message' => 'Header THR berhasil difinalisasi.',
        ]);
    }

    public function deleteHeader(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer|min:1',
        ]);

        $header = ThrHeader::where('id', $request->id)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->is_finalize || $header->status === 'FINAL') {
            return response()->json([
                'success' => false,
                'message' => 'Header final tidak dapat dihapus.',
            ], 422);
        }

        $now = date('Y-m-d H:i:s');
        ThrDetail::where('thr_header_id', $header->id)
            ->where('is_active', true)
            ->update([
                'is_active' => false,
                'updated_by' => $this->karyawan,
                'updated_at' => $now,
            ]);

        $header->is_active = false;
        $header->deleted_by = $this->karyawan;
        $header->deleted_at = $now;
        $header->updated_by = $this->karyawan;
        $header->updated_at = $now;
        $header->save();

        return response()->json([
            'success' => true,
            'message' => 'Header THR berhasil dihapus.',
        ]);
    }

    private function showStoredDetails(ThrHeader $header)
    {
            $data = ThrDetail::where('thr_header_id', $header->id)
            ->where('is_active', true)
            ->orderBy('nik_karyawan')
            ->get()
            ->map(function ($row) {
                return [
                    'thr_detail_id' => $row->id,
                    'thr_header_id' => $row->thr_header_id,
                    'id_karyawan' => $row->id_karyawan,
                    'nik_karyawan' => $row->nik_karyawan,
                    'nama_karyawan' => $row->nama_karyawan,
                    'status_kerja' => $row->status_kerja,
                    'masa_kerja' => $row->masa_kerja,
                    'masa_kerja_bulan' => $row->masa_kerja_bulan,
                    'gaji_pokok' => (float) $row->gaji_pokok,
                    'thr_sebelum_potongan' => (float) $row->thr_sebelum_potongan,
                    'potongan' => (float) $row->potongan,
                    'jumlah_thr' => (float) $row->jumlah_thr,
                    'nama_bank' => $row->nama_bank,
                    'no_rekening' => (string) $row->no_rekening,
                    'error' => null,
                ];
            });

        return Datatables::of($data)->make(true);
    }

    /**
     * @param bool $keepExistingPotongan bawa potongan dari detail aktif
     * @param bool $preferSnapshot true = tampilan draft pakai snapshot baris tersubmit
     */
    private function buildCandidateRows(ThrHeader $header, bool $keepExistingPotongan = true, bool $preferSnapshot = true): array
    {
        $referenceDate = $this->thrService->resolveReferenceDate(
            (int) $header->tahun,
            $header->jenis_thr,
            $header->pilihan
        );

        $existing = ThrDetail::where('thr_header_id', $header->id)
            ->where('is_active', true)
            ->get()
            ->keyBy('id_karyawan');

        $query = DB::table('master_karyawan')
            ->leftJoin('master_sallary', function ($join) {
                PayrollRecordSyncService::applyJoinMasterSalary($join);
            })
            ->leftJoin('rekening_karyawan', function ($join) {
                $join->on('master_karyawan.id', '=', 'rekening_karyawan.id_karyawan')
                    ->whereRaw(PayrollRecordSyncService::sqlJoinLatestRow('rekening_karyawan'));
            })
            ->where('master_karyawan.is_active', true)
            // Training & Magang/Intern tidak masuk THR
            ->where(function ($q) {
                $q->whereNotIn('master_karyawan.status_karyawan', ThrCalculationService::EXCLUDED_STATUS)
                    ->orWhereNull('master_karyawan.status_karyawan');
            })
            ->whereNotNull('master_sallary.id')
            ->whereRaw('TRIM(master_sallary.jadwal_pembayaran_thr) = ?', [trim($header->pilihan)])
            ->select([
                'master_karyawan.id as id_karyawan',
                'master_karyawan.nik_karyawan',
                'master_karyawan.nama_lengkap as nama_karyawan',
                'master_karyawan.status_karyawan as status_kerja',
                'master_karyawan.tgl_mulai_kerja',
                DB::raw('ROUND(IFNULL(master_sallary.gaji_pokok, 0), 0) as gaji_pokok'),
                'master_sallary.jadwal_pembayaran_thr',
                'rekening_karyawan.nama_bank',
                'rekening_karyawan.no_rekening',
            ])
            ->orderBy('master_karyawan.nik_karyawan');

        $rows = [];
        foreach ($query->get() as $item) {
            $detail = $existing->get($item->id_karyawan);

            if ($preferSnapshot && $detail) {
                $rows[] = [
                    'thr_detail_id' => (int) $detail->id,
                    'thr_header_id' => (int) $header->id,
                    'id_karyawan' => (int) $item->id_karyawan,
                    'nik_karyawan' => $detail->nik_karyawan,
                    'nama_karyawan' => $detail->nama_karyawan,
                    'status_kerja' => $detail->status_kerja,
                    'masa_kerja' => $detail->masa_kerja,
                    'masa_kerja_bulan' => (int) $detail->masa_kerja_bulan,
                    'gaji_pokok' => (float) $detail->gaji_pokok,
                    'thr_sebelum_potongan' => (float) $detail->thr_sebelum_potongan,
                    'potongan' => (float) $detail->potongan,
                    'jumlah_thr' => (float) $detail->jumlah_thr,
                    'nama_bank' => $detail->nama_bank,
                    'no_rekening' => $detail->no_rekening !== null ? (string) $detail->no_rekening : '',
                    'error' => null,
                ];
                continue;
            }

            $masa = $this->thrService->calculateMasaKerja($item->tgl_mulai_kerja, $referenceDate);
            $thrSebelum = $this->thrService->calculateThrSebelumPotongan(
                (float) $item->gaji_pokok,
                (int) $masa['bulan']
            );

            $potongan = 0;
            if ($keepExistingPotongan && $detail) {
                $potongan = (float) $detail->potongan;
            }

            $calc = $this->thrService->calculateJumlahThr($thrSebelum, $potongan);
            if (!$calc['ok']) {
                $safe = max(0, min($potongan, $thrSebelum));
                $calc = $this->thrService->calculateJumlahThr($thrSebelum, $safe);
            }

            $rows[] = [
                'thr_detail_id' => $detail ? (int) $detail->id : null,
                'thr_header_id' => (int) $header->id,
                'id_karyawan' => (int) $item->id_karyawan,
                'nik_karyawan' => $item->nik_karyawan,
                'nama_karyawan' => $item->nama_karyawan,
                'status_kerja' => $item->status_kerja,
                'masa_kerja' => $masa['label'],
                'masa_kerja_bulan' => $masa['bulan'],
                'gaji_pokok' => (float) $item->gaji_pokok,
                'thr_sebelum_potongan' => $thrSebelum,
                'potongan' => $calc['ok'] ? $calc['potongan'] : 0,
                'jumlah_thr' => $calc['ok'] ? $calc['jumlah_thr'] : 0,
                'nama_bank' => $item->nama_bank,
                'no_rekening' => $item->no_rekening !== null ? (string) $item->no_rekening : '',
                'error' => $calc['ok'] ? null : $calc['error'],
            ];
        }

        return $rows;
    }

    private function generateNoDocument(): string
    {
        $currentYear = date('y');
        $currentMonth = date('m');
        $romanMonth = [
            '01' => 'I', '02' => 'II', '03' => 'III', '04' => 'IV',
            '05' => 'V', '06' => 'VI', '07' => 'VII', '08' => 'VIII',
            '09' => 'IX', '10' => 'X', '11' => 'XI', '12' => 'XII',
        ];

        $latest = ThrHeader::orderBy('id', 'desc')->first();
        $newNumber = 1;
        if ($latest && preg_match('#ISL/THR/(\d{2})-[IVX]+/(\d+)#', (string) $latest->no_document, $m)) {
            if ($m[1] === $currentYear) {
                $newNumber = ((int) $m[2]) + 1;
            }
        }

        return sprintf(
            'ISL/THR/%s-%s/%03d',
            $currentYear,
            $romanMonth[$currentMonth],
            $newNumber
        );
    }
}
