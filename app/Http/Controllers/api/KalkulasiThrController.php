<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\ThrDetail;
use App\Models\ThrHeader;
use App\Services\PayrollRecordSyncService;
use App\Services\ThrCalculationService;
use App\Support\ThrMenuPermissions;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\DataTables\Facades\DataTables;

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
        if (!ThrMenuPermissions::allows($request, 'Kalkulasi THR', ['view', 'create', 'update', 'delete'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

        $tahun = (int) ($request->search ?: date('Y'));

        $data = ThrHeader::withCount('details')
            ->where('tahun', $tahun)
            ->where('is_active', true)
            ->orderByDesc('id')
            ->get();

        return DataTables::of($data)->make(true);
    }

    public function generateData(Request $request)
    {
        if (!ThrMenuPermissions::allows($request, 'Kalkulasi THR', ['create'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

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
        $header->keterangan = $request->keterangan;
        $header->is_active = true;
        $header->created_by = $this->karyawan;
        $header->created_at = date('Y-m-d H:i:s');
        $header->save();

        return response()->json([
            'success' => true,
            'message' => 'Header THR berhasil dibuat.',
            'data' => $header,
        ], 201);
    }

    public function showData(Request $request)
    {
        if (!ThrMenuPermissions::allows($request, 'Kalkulasi THR', ['create', 'update'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

        $this->validate($request, [
            'id_header' => 'required|integer|min:1',
        ]);

        $header = ThrHeader::where('id', $request->id_header)
            ->where('is_active', true)
            ->first();

        if (!$header) {
            return response()->json(['success' => false, 'message' => 'Header THR tidak ditemukan.'], 404);
        }

        if ($header->tgl_transfer) {
            return response()->json(['message' => 'Pembayaran THR sedang diproses atau sudah dicatat. Gunakan View Data.'], 409);
        }

        $rows = $this->buildCandidateRows($header);

        return DataTables::of(collect($rows))->escapeColumns([])->make(true);
    }

    public function showDataThr(Request $request)
    {
        if (!ThrMenuPermissions::allows($request, 'Kalkulasi THR', ['view'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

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
        if (!ThrMenuPermissions::allows($request, 'Kalkulasi THR', ['create', 'update'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

        $this->validate($request, [
            'id_header' => 'required|integer|min:1',
            'id_karyawan' => 'required|integer|min:1',
            'potongan' => 'required',
        ]);

        return $this->editHeader((int) $request->id_header, function (ThrHeader $header) use ($request) {
            $idKaryawan = (int) $request->id_karyawan;
            $now = date('Y-m-d H:i:s');
            $detail = ThrDetail::where('thr_header_id', $header->id)
                ->where('id_karyawan', $idKaryawan)
                ->first();

            if ($detail && $detail->is_active) {
                return response()->json(['success' => true, 'message' => 'Data THR sudah tersubmit.']);
            }

            $candidate = $this->buildCandidateRows($header, $idKaryawan)[0] ?? null;
            if (!$candidate) {
                return response()->json([
                    'success' => false,
                    'message' => 'Karyawan tidak termasuk kandidat header ini.',
                ], 422);
            }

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

            $header->returned_at = null;
            $header->updated_by = $this->karyawan;
            $header->updated_at = $now;
            $header->save();

            return response()->json([
                'success' => true,
                'message' => 'Data THR berhasil disubmit.',
            ]);
        });
    }

    public function cancelDetail(Request $request)
    {
        if (!ThrMenuPermissions::allows($request, 'Kalkulasi THR', ['create', 'update'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

        $this->validate($request, [
            'id' => 'required|integer|min:1',
        ]);

        $detail = ThrDetail::where('id', $request->id)
            ->where('is_active', true)
            ->first();

        if (!$detail) {
            return response()->json(['success' => false, 'message' => 'Detail THR tidak ditemukan.'], 404);
        }

        return $this->editHeader((int) $detail->thr_header_id, function (ThrHeader $header) use ($detail) {
            $detail->refresh();
            if (!$detail->is_active) {
                return response()->json(['success' => true, 'message' => 'Data THR sudah dicancel.']);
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
        });
    }

    public function deleteHeader(Request $request)
    {
        if (!ThrMenuPermissions::allows($request, 'Kalkulasi THR', ['delete'])) {
            return response()->json(['message' => 'Anda tidak memiliki akses untuk tindakan ini.'], 403);
        }

        $this->validate($request, [
            'id' => 'required|integer|min:1',
        ]);

        return $this->editHeader((int) $request->id, function (ThrHeader $header) {
            $now = date('Y-m-d H:i:s');
            if ($header->details()->exists()) {
                return response()->json(['message' => 'Cancel semua data karyawan sebelum menghapus header.'], 422);
            }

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
        });
    }

    private function editHeader(int $id, callable $edit)
    {
        return DB::transaction(function () use ($id, $edit) {
            $header = ThrHeader::where('is_active', true)->lockForUpdate()->find($id);
            if (!$header) {
                return response()->json(['message' => 'Header THR tidak ditemukan.'], 404);
            }

            if ($header->tgl_transfer) {
                return response()->json(['message' => 'Pembayaran THR sedang diproses atau sudah dicatat.'], 422);
            }

            return $edit($header);
        });
    }

    private function showStoredDetails(ThrHeader $header)
    {
            $data = ThrDetail::where('thr_header_id', $header->id)
            ->where('is_active', true)
            ->with(['karyawan:id,id_department,is_active,effective_date', 'karyawan.divisi:id,nama_divisi'])
            ->orderBy('nik_karyawan')
            ->get()
            ->map(function (ThrDetail $row) {
                return $this->detailRow($row);
            });

        return DataTables::of($data)->escapeColumns([])->make(true);
    }

    private function detailRow(ThrDetail $row): array
    {
        return [
            'thr_detail_id' => $row->id,
            'thr_header_id' => $row->thr_header_id,
            'id_karyawan' => $row->id_karyawan,
            'nik_karyawan' => $row->nik_karyawan,
            'nama_karyawan' => $row->nama_karyawan,
            'nama_divisi' => $row->karyawan->divisi->nama_divisi ?? null,
            'karyawan_is_active' => $row->karyawan->is_active ?? null,
            'karyawan_effective_date' => $row->karyawan->effective_date ?? null,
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
    }

    private function buildCandidateRows(ThrHeader $header, ?int $employeeId = null): array
    {
        $referenceDate = $this->thrService->resolveReferenceDate(
            (int) $header->tahun,
            $header->jenis_thr,
            $header->pilihan
        );

        $existing = ThrDetail::where('thr_header_id', $header->id)
            ->where('is_active', true)
            ->with(['karyawan:id,id_department,is_active,effective_date', 'karyawan.divisi:id,nama_divisi'])
            ->when($employeeId !== null, function ($query) use ($employeeId) {
                $query->where('id_karyawan', $employeeId);
            })
            ->get()
            ->keyBy('id_karyawan');

        $query = DB::table('master_karyawan')
            ->leftJoin('master_divisi', 'master_karyawan.id_department', '=', 'master_divisi.id')
            ->leftJoin('master_sallary', function ($join) {
                PayrollRecordSyncService::applyJoinMasterSalary($join);
            })
            ->leftJoin('rekening_karyawan', function ($join) {
                $join->on('master_karyawan.id', '=', 'rekening_karyawan.id_karyawan')
                    ->whereRaw(PayrollRecordSyncService::sqlJoinLatestRow('rekening_karyawan'));
            })
            ->where('master_karyawan.is_active', true)
            ->when($employeeId !== null, function ($query) use ($employeeId) {
                $query->where('master_karyawan.id', $employeeId);
            })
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
                'master_divisi.nama_divisi',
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

            if ($detail) {
                $rows[] = $this->detailRow($detail);
                $existing->forget($item->id_karyawan);
                continue;
            }

            $masa = $this->thrService->calculateMasaKerja($item->tgl_mulai_kerja, $referenceDate);
            $thrSebelum = $this->thrService->calculateThrSebelumPotongan(
                (float) $item->gaji_pokok,
                (int) $masa['bulan']
            );

            $calc = $this->thrService->calculateJumlahThr($thrSebelum, 0);

            $rows[] = [
                'thr_detail_id' => null,
                'thr_header_id' => (int) $header->id,
                'id_karyawan' => (int) $item->id_karyawan,
                'nik_karyawan' => $item->nik_karyawan,
                'nama_karyawan' => $item->nama_karyawan,
                'nama_divisi' => $item->nama_divisi,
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

        foreach ($existing as $detail) {
            $rows[] = $this->detailRow($detail);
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
