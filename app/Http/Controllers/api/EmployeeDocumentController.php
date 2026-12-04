<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\EmployeeDocument;
use App\Models\MasterKaryawan;
use App\Models\MasterSallary;
use App\Services\EmployeeDocumentService;
use App\Services\GenerateDokumenKaryawanService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Yajra\Datatables\Datatables;

class EmployeeDocumentController extends Controller
{
    protected $service;

    public function __construct(Request $request)
    {
        parent::__construct($request);
        $this->service = new EmployeeDocumentService();
    }

    public function index(Request $request)
    {
        $data = MasterKaryawan::query()
            ->select([
                'master_karyawan.*',
                'master_jabatan.nama_jabatan',
                'master_cabang.nama_cabang',
            ])
            ->leftJoin('master_jabatan', function ($join) {
                $join->on('master_karyawan.id_jabatan', '=', 'master_jabatan.id')
                    ->where('master_jabatan.is_active', true);
            })
            ->leftJoin('master_cabang', function ($join) {
                $join->on('master_karyawan.id_cabang', '=', 'master_cabang.id')
                    ->where('master_cabang.is_active', true);
            })
            // ->where('master_karyawan.is_active', true)
            ->where('master_karyawan.grade', '!=', 'DIRECTOR')
            ->addSelect([
                'satuan_jangka_waktu' => MasterSallary::query()
                    ->select('satuan_jangka_waktu')
                    ->whereColumn('master_sallary.id_karyawan', 'master_karyawan.id')
                    ->where('master_sallary.is_active', true)
                    ->orderByDesc('master_sallary.id')
                    ->limit(1),
                'jumlah_jangka_waktu' => MasterSallary::query()
                    ->select('jumlah_jangka_waktu')
                    ->whereColumn('master_sallary.id_karyawan', 'master_karyawan.id')
                    ->where('master_sallary.is_active', true)
                    ->orderByDesc('master_sallary.id')
                    ->limit(1),
            ])
            ->withCount(['employeeDocuments as dokumen_count' => function ($query) {
                $query->where('is_active', 1);
            }]);

        return Datatables::of($data)
            ->filterColumn('nama_jabatan', function ($query, $keyword) {
                $query->where('master_jabatan.nama_jabatan', 'like', "%{$keyword}%");
            })
            ->orderColumn('nama_jabatan', function ($query, $order) {
                $query->orderBy('master_jabatan.nama_jabatan', $order);
            })
            ->filterColumn('nama_cabang', function ($query, $keyword) {
                $query->where('master_cabang.nama_cabang', 'like', "%{$keyword}%");
            })
            ->orderColumn('nama_cabang', function ($query, $order) {
                $query->orderBy('master_cabang.nama_cabang', $order);
            })
            ->make(true);
    }

    public function documentTypes()
    {
        return response()->json([
            'message' => 'Jenis dokumen berhasil dimuat.',
            'data' => $this->service->documentTypes(),
        ], 200);
    }

    public function listByKaryawan(Request $request)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
        ]);

        $karyawan = MasterKaryawan::where('id', $request->karyawan_id)->first();
        if (!$karyawan) {
            return response()->json(['message' => 'Karyawan tidak ditemukan.'], 404);
        }

        return response()->json([
            'message' => 'Dokumen karyawan berhasil dimuat.',
            'data' => [
                'karyawan' => [
                    'id' => $karyawan->id,
                    'nik_karyawan' => $karyawan->nik_karyawan,
                    'nama_lengkap' => $karyawan->nama_lengkap,
                    'department' => $karyawan->department,
                ],
                'documents' => $this->service->listByKaryawan($karyawan->id),
                'disipliner_documents' => $this->service->listDisiplinerByKaryawan($karyawan->id),
            ],
        ], 200);
    }

    public function store(Request $request)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
            'document_type' => 'nullable|string|max:255',
        ]);

        if (!$request->hasFile('file')) {
            return response()->json(['message' => 'File dokumen wajib diunggah.'], 422);
        }

        $karyawan = MasterKaryawan::where('id', $request->karyawan_id)->first();
        if (!$karyawan) {
            return response()->json(['message' => 'Karyawan tidak ditemukan.'], 404);
        }

        if (!Schema::hasTable('employee_documents')) {
            return response()->json(['message' => 'Tabel employee_documents belum tersedia.'], 500);
        }

        try {
            $document = $this->service->storeUploadedFile(
                $karyawan->id,
                $request->file('file'),
                $request->document_type,
                $this->karyawan
            );

            return response()->json([
                'message' => 'Dokumen karyawan berhasil diunggah.',
                'data' => $document,
            ], 201);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function download(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer',
            'karyawan_id' => 'required|integer',
        ]);

        $file = $this->service->resolveDownload($request->id, $request->karyawan_id);
        if (!$file) {
            return response()->json(['message' => 'Dokumen tidak ditemukan.'], 404);
        }

        return response()->download($file['path'], $file['name']);
    }

    public function downloadAll(Request $request)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
        ]);

        $karyawan = MasterKaryawan::where('id', $request->karyawan_id)->first();
        if (!$karyawan) {
            return response()->json(['message' => 'Karyawan tidak ditemukan.'], 404);
        }

        try {
            $zip = $this->service->buildZip($karyawan->id, $karyawan->nik_karyawan ?: $karyawan->nama_lengkap);
            return response()->download($zip['path'], $zip['name'])->deleteFileAfterSend(true);
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
    }

    public function destroy(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer',
            'karyawan_id' => 'required|integer',
        ]);

        $deleted = $this->service->deleteDocument($request->id, $request->karyawan_id);
        if (!$deleted) {
            return response()->json(['message' => 'Dokumen tidak ditemukan.'], 404);
        }

        return response()->json(['message' => 'Dokumen karyawan berhasil dihapus.'], 200);
    }

    public function getAllManagers()
    {
        $managers = $this->activeManagers()
            ->orderBy('nama_lengkap')
            ->get(['id', 'nama_lengkap', 'grade', 'id_jabatan'])
            ->map(function ($row) {
                return [
                    'id' => $row->id,
                    'nama_lengkap' => $row->nama_lengkap,
                    'grade' => $row->grade,
                    'jabatan' => optional($row->getRelation('jabatan'))->nama_jabatan,
                ];
            })
            ->values();

        return response()->json(['message' => 'Managers berhasil dimuat.', 'data' => $managers], 200);
    }

    private function activeManagers()
    {
        return MasterKaryawan::with('jabatan')
            ->where('is_active', true)
            ->whereIn('grade', ['MANAGER', 'SENIOR MANAGER']);
    }

    public function generateDocument(Request $request)
    {
        $this->validate($request, [
            'karyawan_id' => 'required|integer',
            'penanggung_jawab_karyawan_id' => 'required|integer',
        ]);

        $karyawan = MasterKaryawan::where('id', $request->karyawan_id)
            // ->where('is_active', true)
            ->first();
        if (!$karyawan) {
            return response()->json(['message' => 'Karyawan tidak ditemukan.'], 404);
        }
        $penanggungJawab = $this->activeManagers()->find($request->penanggung_jawab_karyawan_id);
        if (!$penanggungJawab) {
            return response()->json([
                'message' => 'Penanggung jawab harus karyawan aktif dengan grade Manager atau Senior Manager.',
            ], 422);
        }

        $hasSalary = MasterSallary::where('id_karyawan', $karyawan->id)
            // ->where('is_active', true)
            ->exists();
        if (!$hasSalary) {
            return response()->json([
                'message' => 'Data gaji aktif belum ada.',
            ], 422);
        }

        $recruitmentId = EmployeeDocument::query()
            ->where('karyawan_id', $karyawan->id)
            ->whereNotNull('new_recruitment_id')
            ->orderByDesc('id')
            ->value('new_recruitment_id');

        try {
            $documents = app(GenerateDokumenKaryawanService::class)->generate(
                (int) $karyawan->id,
                $recruitmentId ? (int) $recruitmentId : null,
                $penanggungJawab,
                false,
                $this->karyawan
            );
        } catch (\Throwable $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json([
            'message' => 'Dokumen karyawan berhasil dibuat.',
            'data' => $documents,
        ], 200);
    }
}
