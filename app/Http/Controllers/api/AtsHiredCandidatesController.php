<?php

namespace App\Http\Controllers\api;

use App\Helpers\MasterKaryawanAgamaHelper;
use App\Helpers\ShioElemenHelper;
use App\Http\Controllers\Controller;
use App\Models\AsetKaryawan;
use App\Models\KeahlianBahasaKaryawan;
use App\Models\KeahlianKaryawan;
use App\Models\MasterAsetKaryawan;
use App\Services\HrAset\HrGaAssetLinkService;
use App\Models\MasterKaryawan;
use App\Models\MedicalCheckup;
use App\Models\NewRecruitment;
use App\Models\PendidikanKaryawan;
use App\Models\PengalamanKerjaKaryawan;
use App\Models\RfidCard;
use App\Models\SertifikatKaryawan;
use App\Models\User;
use App\Models\HiredLog;
use App\Services\GenerateDokumenKaryawanService;
use App\Services\HiredLogService;
use App\Services\KaryawanArsipDokumenService;
use App\Services\RecruitmentPictureService;
use App\Services\AtsNotificationService;
use App\Services\AtsStakeholderEmailService;
use App\Services\RecruitmentStatusService;
use Carbon\Carbon;
use Exception;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use App\Helpers\MasterKaryawanCompanyPhoneHelper;
use Yajra\DataTables\Facades\DataTables;
use App\Http\Controllers\api\Concerns\OrdersAtsDataTableColumns;
use App\Http\Controllers\api\Concerns\ServesAtsClientSideList;

class AtsHiredCandidatesController extends Controller
{
    use OrdersAtsDataTableColumns;
    use ServesAtsClientSideList;

    // ─── Helpers ─────────────────────────────────────────────────────────────

    private function getTtlString($row)
    {
        if (!empty($row->tempat_tanggal_lahir)) {
            return $row->tempat_tanggal_lahir;
        }
        $parts = [];
        if (!empty($row->tempat_lahir)) $parts[] = $row->tempat_lahir;
        if (!empty($row->tanggal_lahir)) $parts[] = $row->tanggal_lahir;
        return count($parts) > 0 ? implode(', ', $parts) : null;
    }

    private function extractBirthYear($row)
    {
        $ttl = is_string($row) ? $row : $this->getTtlString($row);

        if (is_object($row) && !empty($row->tanggal_lahir)) {
            try {
                $dt = Carbon::parse($row->tanggal_lahir);
                $year = (int) $dt->year;
                if ($year >= 1930 && $year <= Carbon::now()->year) {
                    return $year;
                }
                if ($year > 0) {
                    $last2 = $year % 100;
                    $currentYY = Carbon::now()->year % 100;
                    return $last2 <= $currentYY ? (2000 + $last2) : (1900 + $last2);
                }
            } catch (\Exception $e) {
            }
        }

        if (!$ttl) return null;

        if (preg_match('/\b(19\d\d|20\d\d)\b/', $ttl, $matches)) {
            return (int) $matches[1];
        }

        if (preg_match('/\b(\d{4})\b/', $ttl, $matches)) {
            $year = (int) $matches[1];
            if ($year >= 1930 && $year <= Carbon::now()->year) {
                return $year;
            }
            if ($year > 0) {
                $last2 = $year % 100;
                $currentYY = Carbon::now()->year % 100;
                return $last2 <= $currentYY ? (2000 + $last2) : (1900 + $last2);
            }
        }

        return null;
    }

    private function resolvePositionName($applicant)
    {
        if (!$applicant) {
            return '-';
        }

        $pos = null;
        $pr  = $applicant->personalRequest ?? null;

        if ($pr) {
            $masterJabatan = $pr->masterJabatan ?? null;
            if ($masterJabatan && !empty($masterJabatan->nama_jabatan)) {
                $pos = $masterJabatan->nama_jabatan;
            } elseif (!empty($pr->posisi_name)) {
                $pos = $pr->posisi_name;
            } elseif (!empty($pr->posisi) && !is_numeric($pr->posisi)) {
                $pos = $pr->posisi;
            }
        }

        if (!$pos && !empty($applicant->posisi_dilamar) && !is_numeric($applicant->posisi_dilamar)) {
            $pos = $applicant->posisi_dilamar;
        }

        return $pos ?: '-';
    }

    private function newRecruitmentHasColumn($column)
    {
        static $columns = null;

        if ($columns === null) {
            $columns = Schema::hasTable('new_recruitment')
                ? array_flip(Schema::getColumnListing('new_recruitment'))
                : [];
        }

        return isset($columns[$column]);
    }

    private function whereAnyExistingLike($query, array $columns, $keyword)
    {
        $query->where(function ($sub) use ($columns, $keyword) {
            $applied = false;

            foreach ($columns as $column) {
                if (!$this->newRecruitmentHasColumn($column)) {
                    continue;
                }

                if (!$applied) {
                    $sub->where($column, 'like', "%{$keyword}%");
                    $applied = true;
                    continue;
                }

                $sub->orWhere($column, 'like', "%{$keyword}%");
            }

            if (!$applied) {
                $sub->whereRaw('1 = 0');
            }
        });
    }

    // ─── Index — DataTables list of hired candidates ─────────────────────────

    /**
     * List candidates with status hired (belum migrasi) atau training (sudah migrasi).
     */
    public function index(Request $request)
    {
        $query = NewRecruitment::with(['personalRequest.masterJabatan', 'hrdInterview', 'userInterview', 'salaryOffer', 'candidateDataOffer', 'candidateProfile'])
            ->where(function ($q) {
                $q->whereRaw('LOWER(status) IN (?)', ['hired']);
            })
            ->whereNotNull('personnel_request_id')
            ->where('personnel_request_id', '!=', '')
            ->when($request->filled('year'), function ($q) use ($request) {
                return $q->where(function ($sub) use ($request) {
                    $sub->whereYear('created_at', $request->year)
                        ->orWhereNull('created_at');
                });
            })
            ->orderBy('id', 'desc');

        $datatable = DataTables::of($query)
            ->addColumn('no_request', function ($row) {
                return optional($row->personalRequest)->no_request ?? '-';
            })
            ->addColumn('request_by', function ($row) {
                return optional($row->personalRequest)->created_by ?: '-';
            })
            ->filterColumn('no_request', function ($q, $keyword) {
                $q->whereHas('personalRequest', function ($sub) use ($keyword) {
                    $sub->where('no_request', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('request_by', function ($q, $keyword) {
                $q->whereHas('personalRequest', function ($sub) use ($keyword) {
                    $sub->where('created_by', 'like', "%{$keyword}%");
                });
            })
            ->filterColumn('nama_lengkap', function ($q, $keyword) {
                $q->where('nama_lengkap', 'like', "%{$keyword}%");
            })
            ->editColumn('posisi_dilamar', function ($row) {
                return $this->resolvePositionName($row);
            })
            ->filterColumn('posisi_dilamar', function ($q, $keyword) {
                $q->where(function ($sub) use ($keyword) {
                    $sub->where('posisi_dilamar', 'like', "%{$keyword}%")
                        ->orWhereHas('personalRequest.masterJabatan', function ($j) use ($keyword) {
                            $j->where('nama_jabatan', 'like', "%{$keyword}%");
                        });
                });
            })
            ->addColumn('usia', function ($row) {
                $birthYear = $this->extractBirthYear($row);
                if ($birthYear) {
                    return (Carbon::now()->year - $birthYear) . ' Yrs';
                }
                return '-';
            })
            ->filterColumn('usia', function ($q, $keyword) {
                $cleanDigits = preg_replace('/[^0-9]/', '', $keyword);
                $q->where(function ($sub) use ($keyword, $cleanDigits) {
                    if ($cleanDigits !== '') {
                        $targetYear = Carbon::now()->year - (int) $cleanDigits;
                        if ($this->newRecruitmentHasColumn('tanggal_lahir')) {
                            $sub->whereYear('tanggal_lahir', $targetYear);
                        }
                        foreach (['tempat_tanggal_lahir', 'tempat_lahir'] as $column) {
                            if ($this->newRecruitmentHasColumn($column)) {
                                $sub->orWhere($column, 'like', "%{$cleanDigits}%");
                            }
                        }
                        return;
                    }

                    $this->whereAnyExistingLike($sub, ['tempat_tanggal_lahir', 'tempat_lahir'], $keyword);
                });
            })
            ->editColumn('shio', function ($row) {
                $birthDate  = $row->tanggal_lahir ?? $this->getTtlString($row);
                $shioElemen = ShioElemenHelper::resolve($birthDate, $row->shio, $row->elemen);
                $shio       = $shioElemen['shio']   ?? null;
                $elemen     = $shioElemen['elemen'] ?? null;
                if ($shio && $elemen) {
                    return "{$shio} ({$elemen})";
                }
                return $shio ?: ($elemen ?: '-');
            })
            ->filterColumn('shio', function ($q, $keyword) {
                $this->whereAnyExistingLike($q, [
                    'shio',
                    'elemen',
                    'tempat_tanggal_lahir',
                    'tempat_lahir',
                    'tanggal_lahir',
                ], $keyword);
            })
            ->editColumn('nilai_kecocokan', function ($row) {
                $score = $row->nilai_kecocokan !== null && $row->nilai_kecocokan !== ''
                    ? $row->nilai_kecocokan
                    : ($this->newRecruitmentHasColumn('matching_score') ? ($row->matching_score ?? null) : null);

                if ($score === null || $score === '') {
                    return '-';
                }

                return $score . '%';
            })
            ->filterColumn('nilai_kecocokan', function ($q, $keyword) {
                $cleanVal = preg_replace('/[^0-9.]/', '', $keyword);
                if ($cleanVal === '' || $cleanVal === null) {
                    return;
                }

                $this->whereAnyExistingLike($q, ['nilai_kecocokan', 'matching_score'], $cleanVal);
            })
            ->filterColumn('status', function ($q, $keyword) {
                $q->where('new_recruitment.status', 'like', "%{$keyword}%");
            })
            ->editColumn('status', function ($row) {
                $status = strtolower(trim((string) ($row->status ?? 'hired')));
                if ($status === 'training' || $this->isEmployeeMigrated($row)) {
                    return 'training';
                }

                return 'hired';
            })
            ->addColumn('onboarding_checklist', function ($row) {
                if (Schema::hasTable('candidate_onboarding_verification')) {
                    $verification = DB::table('candidate_onboarding_verification')
                        ->where('new_recruitment_id', $row->id)
                        ->first();

                    if ($verification) {
                        return (array) $verification;
                    }
                }
                return null;
            })
            ->addColumn('candidate_data_offer', function ($row) {
                if (!empty($row->candidateDataOffer)) {
                    $tglMulai = $row->candidateDataOffer->tanggal_mulai_kerja;
                    if ($tglMulai) {
                        // If it's already a string, use it; if it's a Carbon instance, format it
                        $tglMulai = is_string($tglMulai)
                            ? substr($tglMulai, 0, 10)
                            : $tglMulai->format('Y-m-d');
                    }

                    return [
                        'id' => $row->candidateDataOffer->id ?? null,
                        'gaji_pokok' => $row->candidateDataOffer->gaji_pokok ?? null,
                        'tunjangan_kerja' => $row->candidateDataOffer->tunjangan_kerja ?? null,
                        'tanggal_mulai_kerja' => $tglMulai,
                        'potongan_bpjs_kes' => $row->candidateDataOffer->potongan_bpjs_kes ?? null,
                        'potongan_bpjs_tk' => $row->candidateDataOffer->potongan_bpjs_tk ?? null,
                        'pot_pph21' => $row->candidateDataOffer->pot_pph21 ?? null,
                        'pencadangan_upah' => $row->candidateDataOffer->pencadangan_upah ?? null,
                    ];
                }
                return null;
            })
            ->addColumn('onboarding_data', function ($row) {
                $profile = $row->candidateProfile;
                $offer = $row->candidateDataOffer;

                return [
                    'nik_ktp' => optional($profile)->nik_ktp,
                    'email' => $row->email ?? null,
                    'tanggal_mulai_kerja' => optional($offer)->tanggal_mulai_kerja,
                    'gaji_pokok' => optional($offer)->gaji_pokok,
                    'potongan_bpjs_kes' => optional($offer)->potongan_bpjs_kes,
                    'potongan_bpjs_tk' => optional($offer)->potongan_bpjs_tk,
                    'pot_pph21' => optional($offer)->pot_pph21,
                    'pencadangan_upah' => optional($offer)->pencadangan_upah,
                ];
            })
            ->addColumn('is_migrated', function ($row) {
                return $this->isEmployeeMigrated($row);
            })
            ->addColumn('can_migrate', function ($row) {
                return !$this->isEmployeeMigrated($row);
            })
            ->addColumn('migration_block_reason', function ($row) {
                return $this->migrationBlockReason($row);
            })
            ->rawColumns([]);

        $clientSide = $this->serveAtsClientSideList($datatable);
        if ($clientSide) {
            return $clientSide;
        }

        return $this->applyRecruitmentCoreDataTableOrdering($datatable)->make(true);
    }

    public function previewMigration(Request $request)
    {
        $recruitment = $this->findRecruitmentForMigration($request->input('id'));
        if (!$recruitment) {
            return response()->json(['status' => false, 'message' => 'Data kandidat tidak ditemukan.'], 404);
        }

        $payload = $this->buildMigrationPreview($recruitment);

        return response()->json([
            'status' => true,
            'data' => $payload,
        ]);
    }

    /**
     * Options master aset karyawan untuk section aset di modal migrasi FE.
     */
    public function getMasterAsetKaryawanOptions(Request $request)
    {
        if (!Schema::hasTable('master_aset_karyawan')) {
            return response()->json([
                'status' => true,
                'message' => 'Options loaded successfully',
                'data' => [],
            ], 200);
        }

        $data = MasterAsetKaryawan::where('is_active', true)
            ->whereRaw('LOWER(TRIM(nama)) <> ?', ['id card'])
            ->orderBy('nama')
            ->get(['id', 'nama'])
            ->map(function ($item) {
                $label = $item->nama;
                if (
                    Schema::hasColumn('master_aset_karyawan', 'sub_kategori_aset_id')
                    && !empty($item->sub_kategori_aset_id)
                ) {
                    $label .= ' [GA mapped]';
                }

                return [
                    'id' => $item->id,
                    'nama' => $item->nama,
                    'text' => $label,
                    'sub_kategori_aset_id' => $item->sub_kategori_aset_id ?? null,
                    'ga_link_status' => $item->ga_link_status ?? null,
                ];
            })
            ->values();

        return response()->json([
            'status' => true,
            'message' => 'Options loaded successfully',
            'data' => $data,
        ], 200);
    }

    /**
     * Options RFID Card Available untuk section aset migrasi.
     */
    public function getAvailableRfidCardOptions(Request $request)
    {
        if (!Schema::hasTable('rfid_card')) {
            return response()->json([
                'status' => true,
                'message' => 'Options loaded successfully',
                'data' => [],
            ], 200);
        }

        $data = RfidCard::where('status', 0)
            ->where(function ($query) {
                $query->whereNull('userid')->orWhere('userid', '');
            })
            ->orderBy('kode_kartu')
            ->get(['id', 'kode_kartu'])
            ->map(function ($item) {
                return [
                    'id' => $item->id,
                    'kode_kartu' => $item->kode_kartu,
                    'text' => $item->kode_kartu,
                ];
            })
            ->values();

        return response()->json([
            'status' => true,
            'message' => 'Options loaded successfully',
            'data' => $data,
        ], 200);
    }

    /**
     * Simpan snapshot Step Payroll saat tombol Lanjut (riwayat append-only).
     */
    public function savePayrollStepLog(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer',
            'payroll' => 'required|array',
        ]);

        $service = app(HiredLogService::class);
        if (!$service->tableReady()) {
            return response()->json([
                'status' => false,
                'message' => 'Tabel hired_log belum tersedia. Jalankan migrasi database terlebih dahulu.',
            ], 500);
        }

        $payrollSettingsError = $this->validatePayrollSettings($request);
        if ($payrollSettingsError !== null) {
            return response()->json(['status' => false, 'message' => $payrollSettingsError], 422);
        }

        $tipePengembalian = data_get($request, 'payroll.tipe_pengembalian');
        if ($tipePengembalian !== null && !in_array($tipePengembalian, ['setelah_potongan', 'setelah_kontrak'], true)) {
            return response()->json(['status' => false, 'message' => 'Tipe pengembalian tidak valid.'], 422);
        }

        $recruitment = $this->findRecruitmentForMigration($request->input('id'), false);
        if (!$recruitment) {
            return response()->json(['status' => false, 'message' => 'Data kandidat tidak ditemukan.'], 404);
        }

        if ($this->isEmployeeMigrated($recruitment)) {
            return response()->json([
                'status' => false,
                'message' => 'Data karyawan sudah pernah dimigrasikan ke Master Karyawan.',
            ], 409);
        }

        $rawPayroll = $service->normalizePayrollPayload(data_get($request, 'payroll', []));
        $log = $service->record(
            (int) $recruitment->id,
            HiredLog::ACTION_PAYROLL_STEP_SAVE,
            $rawPayroll,
            $this->karyawan
        );

        if (!$log) {
            return response()->json(['status' => false, 'message' => 'Gagal menyimpan hired log.'], 500);
        }

        // Pengirim sudah memegang isian; kembalikan snapshot utuh untuk verifikasi match.
        return response()->json([
            'status' => true,
            'message' => 'Snapshot Step Payroll berhasil disimpan.',
            'data' => $service->presentLog($log, true),
        ], 201);
    }

    /**
     * Riwayat hired_log per kandidat (rekening & nominal hanya untuk hak akses payroll).
     */
    public function listHiredLogs(Request $request)
    {
        $this->validate($request, [
            'id' => 'required|integer',
        ]);

        $service = app(HiredLogService::class);
        if (!$service->tableReady()) {
            return response()->json([
                'status' => true,
                'message' => 'Hired log belum tersedia.',
                'data' => [],
            ], 200);
        }

        $canView = $service->canAccessPayrollLog($this->grade, $this->department, $this->user_id);
        if (!$canView) {
            return response()->json([
                'status' => false,
                'message' => 'Anda tidak memiliki hak akses untuk melihat data payroll pada hired log.',
            ], 403);
        }

        $recruitment = $this->findRecruitmentForMigration($request->input('id'), false);
        if (!$recruitment) {
            return response()->json(['status' => false, 'message' => 'Data kandidat tidak ditemukan.'], 404);
        }

        $rows = $service->listByRecruitment((int) $recruitment->id)
            ->map(function ($log) use ($service) {
                return $service->presentLog($log, true);
            })
            ->values();

        return response()->json([
            'status' => true,
            'message' => 'Hired log berhasil dimuat.',
            'data' => $rows,
        ], 200);
    }

    public function migrateToMasterKaryawan(Request $request)
    {
        $tipePengembalian = data_get($request, 'payroll.tipe_pengembalian');
        if ($tipePengembalian !== null && !in_array($tipePengembalian, ['setelah_potongan', 'setelah_kontrak'], true)) {
            return response()->json(['status' => false, 'message' => 'Tipe pengembalian tidak valid.'], 422);
        }
        $payrollSettingsError = $this->validatePayrollSettings($request);
        if ($payrollSettingsError !== null) {
            return response()->json(['status' => false, 'message' => $payrollSettingsError], 422);
        }
        if (!$request->id) {
            return response()->json(['status' => false, 'message' => 'Data kandidat wajib dipilih.'], 422);
        }

        try {
            $result = DB::transaction(function () use ($request) {
                $recruitment = $this->findRecruitmentForMigration($request->input('id'), true);
                if (!$recruitment) {
                    return response()->json(['status' => false, 'message' => 'Data kandidat tidak ditemukan.'], 404);
                }

                if ($this->isEmployeeMigrated($recruitment)) {
                    return response()->json(['status' => false, 'message' => 'Data karyawan sudah pernah dimigrasikan ke Master Karyawan.'], 409);
                }

                $nikKaryawan = trim((string) data_get($request, 'employee.nik', ''));
                $email = trim((string) data_get($request, 'employee.email', ''));
                $username = trim((string) data_get($request, 'access.username', ''));

                if ($nikKaryawan === '') {
                    return response()->json(['status' => false, 'message' => 'NIK karyawan wajib diisi.'], 422);
                }
                if ($email === '') {
                    return response()->json(['status' => false, 'message' => 'Email karyawan wajib diisi.'], 422);
                }
                if ($username === '') {
                    return response()->json(['status' => false, 'message' => 'Username akun sistem wajib diisi.'], 422);
                }
                if (trim((string) data_get($request, 'access.password', '')) === '') {
                    return response()->json(['status' => false, 'message' => 'Password akun sistem wajib diisi.'], 422);
                }

                if (MasterKaryawan::where('nik_karyawan', $nikKaryawan)->exists()) {
                    return response()->json(['status' => false, 'message' => 'NIK karyawan sudah terdaftar di Master Karyawan.'], 400);
                }
                if (MasterKaryawan::where('email', $email)->exists()) {
                    return response()->json(['status' => false, 'message' => 'Email karyawan sudah terdaftar di Master Karyawan.'], 400);
                }
                if (User::where('email', $email)->where('is_active', 1)->exists()) {
                    return response()->json(['status' => false, 'message' => 'Email sudah digunakan akun sistem lain.'], 400);
                }
                if (User::where('username', $username)->where('is_active', 1)->exists()) {
                    return response()->json(['status' => false, 'message' => 'Username sudah digunakan akun sistem lain.'], 400);
                }

                return $this->performEmployeeMigrationFromForm($recruitment, $request);
            });

            if ($result instanceof JsonResponse) {
                return $result;
            }

            $dokumenKaryawan = null;
            $documentWarning = null;
            try {
                $dokumenKaryawan = app(GenerateDokumenKaryawanService::class)->generate(
                    (int) $result['karyawan_id'],
                    (int) $request->input('id'),
                    null,
                    true
                );
            } catch (\Throwable $documentError) {
                $documentWarning = 'Migrasi berhasil, tetapi dokumen karyawan gagal dibuat.';
                Log::error('Gagal membuat dokumen setelah migrasi karyawan', [
                    'karyawan_id' => $result['karyawan_id'],
                    'new_recruitment_id' => $request->input('id'),
                    'message' => $documentError->getMessage(),
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => $documentWarning
                    ?: 'Data kandidat berhasil dimigrasikan ke Master Karyawan, payroll, arsip dokumen, akun sistem, dan dokumen karyawan.',
                'data' => array_merge($result, [
                    'dokumen_karyawan' => $dokumenKaryawan,
                    'dokumen_warning' => $documentWarning,
                ]),
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'status' => false,
                'message' => 'Terdapat kesalahan: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function storeEmployee(Request $request)
    {
        if (!$request->id) {
            return response()->json(['status' => false, 'message' => 'Data kandidat wajib dipilih.'], 422);
        }

        return DB::transaction(function () use ($request) {
            $recruitment = NewRecruitment::lockForUpdate()->find($request->id);
            if (!$recruitment) {
                return response()->json(['status' => false, 'message' => 'Data kandidat tidak ditemukan.'], 404);
            }

            $now = Carbon::now();
            $checklistData = [
                'new_recruitment_id' => $recruitment->id,
                'has_id_card' => filter_var($request->has_id_card, FILTER_VALIDATE_BOOLEAN),
                'has_email' => filter_var($request->has_email, FILTER_VALIDATE_BOOLEAN),
                'has_server_account' => filter_var($request->has_server_account, FILTER_VALIDATE_BOOLEAN),
                'has_all_documents' => filter_var($request->has_all_documents, FILTER_VALIDATE_BOOLEAN),
                'verified_by' => $this->karyawan,
                'verified_at' => $now,
                'updated_at' => $now,
            ];

            if (Schema::hasTable('candidate_onboarding_verification')) {
                DB::table('candidate_onboarding_verification')->updateOrInsert(
                    ['new_recruitment_id' => $recruitment->id],
                    array_merge($checklistData, ['created_at' => $now])
                );
            }

            return response()->json([
                'status' => true,
                'message' => 'Verifikasi onboarding berhasil disimpan.',
            ]);
        });
    }

    private function findRecruitmentForMigration($id, $lock = false)
    {
        $query = NewRecruitment::with([
            'personalRequest.divisiName',
            'candidateProfile.workExperiences',
            'candidateDataOffer',
            'salaryOffer',
            'candidateEducations',
            'candidateWorkExperiences',
            'candidateMedicalInformation',
        ]);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->find($id);
    }

    private function isEmployeeMigrated($recruitment)
    {
        $recruitmentId = is_object($recruitment)
            ? ($recruitment->id ?? null)
            : ($recruitment['id'] ?? null);

        if (!$recruitmentId || !Schema::hasTable('candidate_onboarding_verification')) {
            return false;
        }

        $migratedAt = DB::table('candidate_onboarding_verification')
            ->where('new_recruitment_id', $recruitmentId)
            ->value('employee_migrated_at');

        return !empty($migratedAt);
    }

    private function migrationBlockReason($recruitment): ?string
    {
        if (!$this->isEmployeeMigrated($recruitment)) {
            return null;
        }

        return 'Data karyawan sudah pernah dimigrasikan ke Master Karyawan.';
    }

    private function buildMigrationPreview($recruitment)
    {
        $profile = $recruitment->candidateProfile;
        $offer = $recruitment->candidateDataOffer;
        $pr = $recruitment->personalRequest;
        $medical = $recruitment->candidateMedicalInformation;
        $nikKtp = trim((string) optional($profile)->nik_ktp);
        $birthDate = $this->formatDateInput($recruitment->tanggal_lahir);
        $startDate = $this->formatDateInput(optional($offer)->tanggal_mulai_kerja);
        $gajiPokok = (float) (optional($offer)->gaji_pokok ?? optional($recruitment->salaryOffer)->final_sallary ?? 0);
        $bpjsKes = (float) (optional($offer)->potongan_bpjs_kes ?? 0);
        $bpjsTk = (float) (optional($offer)->potongan_bpjs_tk ?? 0);
        $pph21 = (float) (optional($offer)->pot_pph21 ?? 0);
        $pencadangan = (float) (optional($offer)->pencadangan_upah ?? 0);
        $tunjangan = (float) (optional($offer)->tunjangan_kerja ?? 0);
        $isMigrated = $this->isEmployeeMigrated($recruitment);
        $shioElemen = ShioElemenHelper::resolve($birthDate, $recruitment->shio ?? null, $recruitment->elemen ?? null);

        $educationRows = $this->mapCandidateEducations($recruitment);
        $experienceRows = $this->mapCandidateExperiences($recruitment);
        $pictureUrl = app(RecruitmentPictureService::class)->toDataUri($recruitment->picture ?? null);

        $personal = [
            'id_kandidat' => $recruitment->id,
            'nama_lengkap' => $recruitment->nama_lengkap,
            'nik_ktp' => $nikKtp,
            'salutation' => optional($profile)->nama_panggilan,
            'birth_place' => $recruitment->tempat_lahir,
            'date_birth' => $birthDate,
            'gender' => $recruitment->jenis_kelamin,
            'religion' => optional($profile)->agama,
            'marital_status' => $this->normalizeMaritalStatus(optional($profile)->status_pernikahan) ?: optional($profile)->status_pernikahan,
            'status_nikah' => optional($profile)->status_pernikahan,
            'status_pernikahan' => optional($profile)->status_pernikahan,
            'marital_date' => '',
            'marital_place' => '',
            'nationality' => 'Indonesia',
            'shio' => $shioElemen['shio'] ?? null,
            'elemen' => $shioElemen['elemen'] ?? null,
            'foto_selfie' => $recruitment->picture,
            'picture_url' => $pictureUrl,
            'pernah_bekerja_perusahaan' => $this->normalizePernahBekerjaPerusahaan($recruitment->pernah_bekerja_perusahaan ?? null),
        ];

        $contact = [
            'address' => optional($profile)->alamat_domisili ?: optional($profile)->alamat_ktp,
            'country' => 'Indonesia',
            'province' => optional($profile)->provinsi_domisili ?: optional($profile)->provinsi_ktp,
            'city' => optional($profile)->kota_domisili ?: optional($profile)->kota_ktp,
            'phone' => $recruitment->no_telepon,
            'postal_code' => optional($profile)->kode_pos_domisili ?: optional($profile)->kode_pos_ktp,
            'company_phone' => '',
        ];

        $grade = strtoupper(trim((string) optional($pr)->grade_master_karyawan));
        if (!in_array($grade, ['STAFF', 'SUPERVISOR', 'MANAGER'], true)) {
            $grade = 'STAFF';
        }

        $endContractDate = $this->resolveContractEndDate($startDate);
        $costCenter = $this->resolveDepartmentCostCenter($pr);

        $employee = [
            'nik' => '',
            'email' => '',
            'email_pribadi' => $recruitment->email,
            'estatus' => 'Training',
            'sdate' => $startDate,
            'ecdate' => $endContractDate,
            'branch' => $this->normalizeMasterId(optional($pr)->lokasi_penempatan_cabang),
            'departement' => $this->normalizeMasterId(optional($pr)->divisi),
            'position' => $this->normalizeMasterId(optional($pr)->posisi),
            'grade' => $grade,
            'gradec' => $grade,
            'jstatus' => 'Full Time',
            'ccenter' => $costCenter,
            'dsupervisor' => [],
            'ppdate' => '',
            'pdate' => '',
        ];

        $medicalData = [
            'tinggi_badan' => optional($medical)->tinggi_badan,
            'berat_badan' => optional($medical)->berat_badan,
            'keterangan_mata' => $this->normalizeKeteranganMata(optional($medical)->mata),
            'mata' => $this->normalizeKeteranganMata(optional($medical)->mata),
            'golongan_darah' => optional($medical)->golongan_darah,
            'penyakit_bawaan_lahir' => optional($medical)->penyakit_bawaan_lahir,
            'penyakit_kronis' => optional($medical)->penyakit_kronis,
            'riwayat_kecelakaan' => optional($medical)->riwayat_kecelakaan,
            'obat_rutin' => optional($medical)->obat_rutin,
            'gangguan_mental' => optional($medical)->gangguan_mental,
            'alergi' => optional($medical)->alergi,
        ];

        $payroll = [
            'gaji_pokok' => $gajiPokok,
            'tunjangan_kerja' => $tunjangan,
            'potongan_bpjs_kes' => $bpjsKes,
            'potongan_bpjs_tk' => $bpjsTk,
            'sumber_potongan_bpjs_tk' => 'gaji_pokok',
            'sumber_potongan_bpjs_kes' => 'gaji_pokok',
            'pot_pph21' => $pph21,
            'pencadangan_upah' => $pencadangan,
            'no_bpjs_ks' => optional($profile)->no_bpjs_ks,
            'no_bpjs_tk' => optional($profile)->no_bpjs_tk,
        ];

        $access = [
            'username' => $this->suggestUsername($recruitment),
            'password' => '',
            'priv_branch' => is_numeric(optional($pr)->lokasi_penempatan_cabang)
                ? [(string) $pr->lokasi_penempatan_cabang]
                : [],
        ];

        return array_merge([
            'id' => $recruitment->id,
            'nama_lengkap' => $recruitment->nama_lengkap,
            'nik_ktp' => $nikKtp,
            'tempat_lahir' => $recruitment->tempat_lahir,
            'tanggal_lahir' => $birthDate,
            'gender' => $recruitment->jenis_kelamin,
            'status_nikah' => optional($profile)->status_pernikahan,
            'status_pernikahan' => optional($profile)->status_pernikahan,
            'agama' => optional($profile)->agama,
            'nama_panggilan' => optional($profile)->nama_panggilan,
            'email' => $recruitment->email,
            'picture' => $recruitment->picture,
            'picture_url' => $pictureUrl,
            'pernah_bekerja_perusahaan' => $this->normalizePernahBekerjaPerusahaan($recruitment->pernah_bekerja_perusahaan ?? null),
            'no_telepon' => $recruitment->no_telepon,
            'tgl_kerja' => $startDate,
            'posisi_di_lamar' => $this->resolvePositionName($recruitment),
            'status_karyawan' => 'Training',
            'salary_user' => optional($offer)->gaji_pokok ?? optional($recruitment->salaryOffer)->final_sallary ?? '',
            'tinggi_badan' => optional($medical)->tinggi_badan,
            'berat_badan' => optional($medical)->berat_badan,
            'mata' => $this->normalizeKeteranganMata(optional($medical)->mata) ?? '',
            'golongan_darah' => optional($medical)->golongan_darah,
            'pendidikan' => json_encode($educationRows),
            'sertifikat' => '[]',
            'skill' => '[]',
            'skill_bahasa' => '[]',
            'personal' => $personal,
            'contact' => $contact,
            'employee' => $employee,
            'medical' => $medicalData,
            'education' => $educationRows,
            'certificate' => [],
            'experience' => $experienceRows,
            'languages' => [],
            'payroll' => $payroll,
            'access' => $access,
            'candidate' => [
                'id' => $recruitment->id,
                'nama_lengkap' => $recruitment->nama_lengkap,
                'posisi_dilamar' => $this->resolvePositionName($recruitment),
                'no_request' => optional($pr)->no_request,
            ],
            'is_migrated' => $isMigrated,
            'can_migrate' => !$isMigrated,
            'block_reason' => $isMigrated ? 'Data karyawan sudah pernah dimigrasikan.' : null,
        ]);
    }

    private function performEmployeeMigrationFromForm($recruitment, Request $request)
    {
        $now = Carbon::now();
        $timestamp = $now->format('Y-m-d H:i:s');
        $profile = $recruitment->candidateProfile;
        $imageName = $this->resolveEmployeeProfileImage($recruitment, $request, $profile);

        $shioElemen = ShioElemenHelper::resolve(
            data_get($request, 'personal.date_birth'),
            data_get($request, 'personal.shio'),
            data_get($request, 'personal.elemen')
        );

        $supervisors = $this->normalizeStringArray(data_get($request, 'employee.dsupervisor', []));
        $privBranches = $this->normalizeStringArray(data_get($request, 'access.priv_branch', []));

        $karyawan = new MasterKaryawan();
        $karyawan->created_by = $this->karyawan;
        $karyawan->created_at = $timestamp;
        $karyawan->nama_lengkap = ucwords(strtolower(trim((string) (data_get($request, 'personal.nama_lengkap') ?: $recruitment->nama_lengkap))));
        $karyawan->nik_ktp = data_get($request, 'personal.nik_ktp') ?: optional($profile)->nik_ktp;
        $karyawan->nama_panggilan = ucwords(strtolower(data_get($request, 'personal.salutation') ?: optional($profile)->nama_panggilan));
        $karyawan->kebangsaan = data_get($request, 'personal.nationality', 'Indonesia');
        $karyawan->tempat_lahir = ucwords(strtolower(data_get($request, 'personal.birth_place') ?: $recruitment->tempat_lahir));
        $karyawan->tanggal_lahir = data_get($request, 'personal.date_birth') ?: $recruitment->tanggal_lahir;
        $karyawan->jenis_kelamin = data_get($request, 'personal.gender') ?: $recruitment->jenis_kelamin;
        $karyawan->agama = MasterKaryawanAgamaHelper::normalize(
            (string) ($this->resolvePersonalField($request, [
                'personal.religion',
                'personal.agama',
            ], optional($profile)->agama) ?? '')
        );
        $karyawan->status_pernikahan = $this->normalizeMaritalStatus(
            $this->resolvePersonalField($request, [
                'personal.marital_status',
                'personal.status_pernikahan',
                'personal.status_nikah',
            ])
        ) ?: optional($profile)->status_pernikahan;
        $karyawan->tempat_nikah = data_get($request, 'personal.marital_place') ?: null;
        $karyawan->tgl_nikah = data_get($request, 'personal.marital_date') ?: null;
        $karyawan->shio = $shioElemen['shio'] ?? null;
        $karyawan->elemen = $shioElemen['elemen'] ?? null;
        $karyawan->nik_karyawan = data_get($request, 'employee.nik');
        $karyawan->email = data_get($request, 'employee.email');
        $karyawan->email_pribadi = data_get($request, 'employee.email_pribadi') ?: data_get($request, 'employee.email');
        $karyawan->id_cabang = data_get($request, 'employee.branch') ?: null;
        $karyawan->status_karyawan = data_get($request, 'employee.estatus', 'Training');
        $karyawan->tgl_mulai_kerja = data_get($request, 'employee.sdate') ?: null;
        $endContractDate = data_get($request, 'employee.ecdate');
        $karyawan->tgl_berakhir_kontrak = ($endContractDate !== null && trim((string) $endContractDate) !== '')
            ? $endContractDate
            : null;
        $karyawan->id_jabatan = data_get($request, 'employee.position') ?: null;
        $karyawan->kategori_grade = data_get($request, 'employee.gradec');
        $karyawan->grade = data_get($request, 'employee.grade');
        $karyawan->status_pekerjaan = data_get($request, 'employee.jstatus');
        $karyawan->id_department = data_get($request, 'employee.departement') ?: null;
        $karyawan->atasan_langsung = json_encode($supervisors);
        $karyawan->cost_center = data_get($request, 'employee.ccenter');
        $karyawan->tgl_pra_pensiun = data_get($request, 'employee.ppdate') ?: null;
        $karyawan->tgl_pensiun = data_get($request, 'employee.pdate') ?: null;
        $karyawan->alamat = data_get($request, 'contact.address');
        $karyawan->negara = data_get($request, 'contact.country', 'Indonesia');
        $karyawan->provinsi = data_get($request, 'contact.province');
        $karyawan->kota = data_get($request, 'contact.city');
        $karyawan->no_telpon = data_get($request, 'contact.phone') ?: $recruitment->no_telepon;
        if (Schema::hasColumn('master_karyawan', 'no_telpon_perusahaan')) {
            $karyawan->no_telpon_perusahaan = MasterKaryawanCompanyPhoneHelper::resolve(
                [
                    'phone' => $karyawan->no_telpon,
                    'company_phone' => data_get($request, 'contact.company_phone'),
                ],
                data_get($request, 'employee.position')
            );
        }
        $karyawan->kode_pos = data_get($request, 'contact.postal_code');
        $karyawan->privilage_cabang = json_encode($privBranches);
        $karyawan->image = $imageName;
        $karyawan->is_active = 1;

        if (Schema::hasColumn('master_karyawan', 'pernah_bekerja_perusahaan')) {
            $formerEmployee = $this->normalizePernahBekerjaPerusahaan(
                $recruitment->pernah_bekerja_perusahaan
                    ?? data_get($request, 'personal.pernah_bekerja_perusahaan')
            );
            $karyawan->pernah_bekerja_perusahaan = json_encode($formerEmployee);
        }

        $karyawan->save();

        $savedCounts = [
            'medical' => 0,
            'education' => 0,
            'certificate' => 0,
            'experience' => 0,
            'skill' => 0,
            'languages' => 0,
            'supporting_info_answers' => 0,
            'assets' => 0,
        ];

        $medicalData = [
            'tinggi_badan' => $this->parseDecimalNullable(data_get($request, 'medical.tinggi_badan')),
            'berat_badan' => $this->parseDecimalNullable(data_get($request, 'medical.berat_badan')),
            'rate_mata' => trim((string) data_get($request, 'medical.rate_mata')) ?: null,
            'golongan_darah' => trim((string) data_get($request, 'medical.golongan_darah')) ?: null,
            'penyakit_bawaan_lahir' => trim((string) data_get($request, 'medical.penyakit_bawaan_lahir')) ?: null,
            'penyakit_kronis' => trim((string) data_get($request, 'medical.penyakit_kronis')) ?: null,
            'riwayat_kecelakaan' => trim((string) data_get($request, 'medical.riwayat_kecelakaan')) ?: null,
            'obat_rutin' => trim((string) data_get($request, 'medical.obat_rutin')) ?: null,
            'gangguan_mental' => trim((string) data_get($request, 'medical.gangguan_mental')) ?: null,
            'alergi' => trim((string) data_get($request, 'medical.alergi')) ?: null,
            'keterangan_mata' => $this->normalizeKeteranganMata(data_get($request, 'medical.keterangan_mata')),
        ];

        if (collect($medicalData)->filter(function ($v) {
            return $v !== null && $v !== '';
        })->isNotEmpty()) {
            $medis = new MedicalCheckup();
            $medis->karyawan_id = $karyawan->id;
            $medis->tinggi_badan = $medicalData['tinggi_badan'];
            $medis->berat_badan = $medicalData['berat_badan'];
            $medis->rate_mata = $medicalData['rate_mata'];
            $medis->golongan_darah = $medicalData['golongan_darah'];
            $medis->penyakit_bawaan_lahir = $medicalData['penyakit_bawaan_lahir'];
            $medis->penyakit_kronis = $medicalData['penyakit_kronis'];
            $medis->riwayat_kecelakaan = $medicalData['riwayat_kecelakaan'];
            $medis->obat_rutin = $medicalData['obat_rutin'];
            $medis->gangguan_mental = $medicalData['gangguan_mental'];
            $medis->alergi = $medicalData['alergi'];
            $medis->keterangan_mata = $medicalData['keterangan_mata'];
            $medis->created_by = $this->karyawan;
            $medis->created_at = $timestamp;
            $medis->is_active = 1;
            $medis->save();
            $savedCounts['medical'] = 1;
        }

        foreach ($this->normalizeRequestArray(data_get($request, 'education')) as $education) {
            $pendidikan = new PendidikanKaryawan();
            $pendidikan->karyawan_id = $karyawan->id;
            $pendidikan->institusi = $education['institusi'] ?? null;
            $pendidikan->jenjang = $education['jenjang'] ?? null;
            $pendidikan->jurusan = $education['jurusan'] ?? null;
            $pendidikan->tahun_masuk = $education['tahun_masuk'] ?? null;
            $pendidikan->tahun_lulus = $education['tahun_lulus'] ?? null;
            $pendidikan->kota = $education['kota'] ?? null;
            $pendidikan->created_by = $this->karyawan;
            $pendidikan->created_at = $timestamp;
            $pendidikan->save();
            $savedCounts['education']++;
        }

        foreach ($this->normalizeRequestArray(data_get($request, 'certificate')) as $certificate) {
            $sertifikat = new SertifikatKaryawan();
            $sertifikat->karyawan_id = $karyawan->id;
            $sertifikat->nama_sertifikat = $certificate['nama_sertifikat'] ?? $certificate['nama'] ?? null;
            $sertifikat->tipe_sertifikat = $certificate['tipe_sertifikat'] ?? $certificate['tipe'] ?? null;
            $sertifikat->nomor_sertifikat = $certificate['nomor_sertifikat'] ?? $certificate['nomor'] ?? null;
            $sertifikat->deskripsi_sertifikat = $certificate['deskripsi_sertifikat'] ?? $certificate['deskripsi'] ?? null;
            $sertifikat->tgl_sertifikat = $this->nullableDate($certificate['tgl_sertifikat'] ?? $certificate['tanggal_sertifikasi'] ?? null);
            $sertifikat->tgl_exp_sertifikat = $this->nullableDate($certificate['tgl_exp_sertifikat'] ?? $certificate['tanggal_expired'] ?? null);
            $sertifikat->created_by = $this->karyawan;
            $sertifikat->created_at = $timestamp;
            $sertifikat->save();
            $savedCounts['certificate']++;
        }

        foreach ($this->normalizeRequestArray(data_get($request, 'experience')) as $experience) {
            $pengalaman = new PengalamanKerjaKaryawan();
            $pengalaman->karyawan_id = $karyawan->id;
            $pengalaman->nama_perusahaan = $experience['nama_perusahaan'] ?? null;
            $pengalaman->lokasi_perusahaan = $experience['lokasi_perusahaan'] ?? null;
            $pengalaman->posisi_kerja = $experience['posisi_kerja'] ?? null;
            $pengalaman->tgl_mulai_kerja = $this->nullableDate($experience['tgl_mulai_kerja'] ?? null);
            $pengalaman->tgl_berakhir_kerja = $this->nullableDate($experience['tgl_berakhir_kerja'] ?? null);
            $pengalaman->alasan_keluar = $experience['alasan_keluar'] ?? null;
            $pengalaman->created_by = $this->karyawan;
            $pengalaman->created_at = $timestamp;
            $pengalaman->save();
            $savedCounts['experience']++;
        }

        foreach ($this->normalizeRequestArray(data_get($request, 'skill')) as $skill) {
            $keahlian = new KeahlianKaryawan();
            $keahlian->karyawan_id = $karyawan->id;
            $keahlian->keahlian = $skill['keahlian'] ?? null;
            $keahlian->rate = $skill['rate'] ?? null;
            $keahlian->save();
            $savedCounts['skill']++;
        }

        foreach ($this->normalizeRequestArray(data_get($request, 'languages')) as $language) {
            $bahasa = new KeahlianBahasaKaryawan();
            $bahasa->karyawan_id = $karyawan->id;
            $bahasa->bahasa = $language['bahasa'] ?? null;
            $bahasa->baca = $language['baca'] ?? null;
            $bahasa->tulis = $language['tulis'] ?? null;
            $bahasa->dengar = $language['dengar'] ?? null;
            $bahasa->bicara = $language['bicara'] ?? null;
            $bahasa->save();
            $savedCounts['languages']++;
        }

        $savedCounts['supporting_info_answers'] = $this->migrateSupportingInfoAnswers(
            $recruitment->id,
            $karyawan->id,
            $timestamp
        );

        $user = new User();
        $user->created_by = $this->karyawan;
        $user->created_at = $timestamp;
        $user->username = data_get($request, 'access.username');
        $user->email = data_get($request, 'employee.email');
        $user->password = Hash::make((string) data_get($request, 'access.password'));
        $user->is_active = 1;
        $user->save();

        $karyawan->user_id = $user->id;
        $karyawan->updated_by = $this->karyawan;
        $karyawan->updated_at = $timestamp;
        $karyawan->save();

        // Snapshot migrasi di transaksi yang sama, sebelum transform ke tabel payroll tujuan.
        app(HiredLogService::class)->record(
            (int) $recruitment->id,
            HiredLog::ACTION_MIGRATE,
            data_get($request, 'payroll', []),
            $this->karyawan,
            (int) $karyawan->id,
            $timestamp
        );

        $nikKaryawan = $karyawan->nik_karyawan;
        $namaKaryawan = $karyawan->nama_lengkap;
        $startDate = data_get($request, 'employee.sdate') ?: $now->toDateString();
        $effectiveMonth = $this->resolveEffectiveMonth(
            data_get($request, 'payroll.bulan_efektif'),
            $startDate,
            $now
        );

        $gajiPokok = $this->parseNumeric(data_get($request, 'payroll.gaji_pokok'));
        $tunjangan = $this->parseNumeric(data_get($request, 'payroll.tunjangan_kerja'));
        $bpjsKes = $this->parseNumeric(data_get($request, 'payroll.potongan_bpjs_kes'));
        $bpjsTk = $this->parseNumeric(data_get($request, 'payroll.potongan_bpjs_tk'));
        $pph21 = $this->parseNumeric(data_get($request, 'payroll.pot_pph21'));
        $pencadangan = $this->parseNumeric(data_get($request, 'payroll.pencadangan_upah'));
        $tenor = max(1, (int) data_get($request, 'payroll.tenor', 1));
        $noBpjsKs = data_get($request, 'payroll.no_bpjs_ks') ?: optional($profile)->no_bpjs_ks;
        $noBpjsTk = data_get($request, 'payroll.no_bpjs_tk') ?: optional($profile)->no_bpjs_tk;

        $payrollSettings = $this->payrollSettingsPayload($request);
        $payrollCounts = [
            'master_sallary' => 0,
            'rekening_karyawan' => 0,
            'bpjs_kesehatan' => 0,
            'bpjs_tk' => 0,
            'pph_21' => 0,
            'pencadangan_upah' => 0,
        ];

        $this->upsertPayroll('master_sallary', $karyawan->id, $nikKaryawan, $namaKaryawan, array_merge([
            'gaji_pokok' => $gajiPokok,
            'tunjangan_kerja' => $tunjangan,
            'bulan_efektif' => $effectiveMonth,
        ], $payrollSettings), $now);
        $payrollCounts['master_sallary'] = 1;

        $punyaRekening = data_get($request, 'payroll.punya_rekening_payroll', null);
        $simpanRekening = $punyaRekening === null
            || !in_array($punyaRekening, [0, '0', false, 'false'], true);
        if ($simpanRekening) {
            $rekening = $this->payrollRekeningPayload($request);
            if ($rekening !== []) {
                $this->upsertPayroll('rekening_karyawan', $karyawan->id, $nikKaryawan, $namaKaryawan, $rekening, $now);
                $payrollCounts['rekening_karyawan'] = 1;
            }
        }

        $adaBpjsKes = data_get($request, 'payroll.ada_bpjs_kes', null);
        $bpjsKesEnabled = $adaBpjsKes === null
            ? ($bpjsKes > 0 || !empty($noBpjsKs))
            : !in_array($adaBpjsKes, [0, '0', false, 'false'], true);

        if ($bpjsKesEnabled && ($bpjsKes > 0 || !empty($noBpjsKs))) {
            $rateKaryawanKes = $this->parsePercentRate(data_get($request, 'payroll.potongan_karyawan_bpjs_kes'), 0.5);
            $rateKantorKes = $this->parsePercentRate(data_get($request, 'payroll.potongan_kantor_bpjs_kes'), 2);
            $this->upsertPayroll('bpjs_kesehatan', $karyawan->id, $nikKaryawan, $namaKaryawan, [
                'gaji_pokok' => $gajiPokok,
                'no_bpjs' => $noBpjsKs,
                'potongan_karyawan' => $rateKaryawanKes,
                'nominal_potongan_karyawan' => $bpjsKes,
                'sumber_potongan' => data_get($request, 'payroll.sumber_potongan_bpjs_kes'),
                'potongan_kantor' => $rateKantorKes,
                'nominal_potongan_kantor' => $gajiPokok * $rateKantorKes,
                'bulan_efektif' => $effectiveMonth,
            ], $now);
            $payrollCounts['bpjs_kesehatan'] = 1;
        }

        $adaBpjsTk = data_get($request, 'payroll.ada_bpjs_tk', null);
        $bpjsTkEnabled = $adaBpjsTk === null
            ? ($bpjsTk > 0 || !empty($noBpjsTk))
            : !in_array($adaBpjsTk, [0, '0', false, 'false'], true);

        if ($bpjsTkEnabled && ($bpjsTk > 0 || !empty($noBpjsTk))) {
            $rateKaryawanTk = $this->parsePercentRate(data_get($request, 'payroll.potongan_karyawan_bpjs_tk'), 3);
            $rateKantorTk = $this->parsePercentRate(data_get($request, 'payroll.potongan_kantor_bpjs_tk'), 1);
            $this->upsertPayroll('bpjs_tk', $karyawan->id, $nikKaryawan, $namaKaryawan, [
                'gaji_pokok' => $gajiPokok,
                'no_bpjs_tk' => $noBpjsTk,
                'potongan_karyawan' => $rateKaryawanTk,
                'nominal_potongan_karyawan' => $bpjsTk,
                'sumber_potongan' => data_get($request, 'payroll.sumber_potongan_bpjs_tk'),
                'potongan_kantor' => $rateKantorTk,
                'nominal_potongan_kantor' => $gajiPokok * $rateKantorTk,
                'bulan_efektif' => $effectiveMonth,
            ], $now);
            $payrollCounts['bpjs_tk'] = 1;
        }

        $adaPph21 = data_get($request, 'payroll.ada_pph21', null);
        $pph21Enabled = $adaPph21 === null
            ? ($pph21 > 0)
            : !in_array($adaPph21, [0, '0', false, 'false'], true);

        if ($pph21Enabled && $pph21 > 0) {
            $this->upsertPayroll('pph_21', $karyawan->id, $nikKaryawan, $namaKaryawan, [
                'pajak_bulanan' => $pph21,
                'pajak_tahunan' => $pph21 * 12,
                'bulan_mulai_pemotongan' => $effectiveMonth,
            ], $now);
            $payrollCounts['pph_21'] = 1;
        }

        $adaPencadangan = data_get($request, 'payroll.ada_pencadangan', null);
        $pencadanganEnabled = $adaPencadangan === null
            ? ($pencadangan > 0)
            : !in_array($adaPencadangan, [0, '0', false, 'false'], true);

        if ($pencadanganEnabled && $pencadangan > 0) {
            $this->upsertPayroll('pencadangan_upah', $karyawan->id, $nikKaryawan, $namaKaryawan, [
                'nominal' => $pencadangan,
                'nominal_berjalan' => -$pencadangan,
                'tipe_pengembalian' => data_get($request, 'payroll.tipe_pengembalian') ?? 'setelah_potongan',
                'tenor' => $tenor,
                'tenor_berjalan' => -$tenor,
                'bulan_efektif' => $effectiveMonth,
                'status' => 'ONGOING',
            ], $now);
            $payrollCounts['pencadangan_upah'] = 1;
        }

        // ------ ASET KARYAWAN ------
        $savedCounts['assets'] = $this->saveAsetKaryawanFromMigration(
            $karyawan,
            $recruitment,
            $request,
            $timestamp
        );

        $arsipService = new KaryawanArsipDokumenService();
        $archivedDocuments = $arsipService->migrateFromCandidateDocuments($recruitment->id, $karyawan->id, $this->karyawan);

        if (Schema::hasTable('candidate_onboarding_verification')) {
            DB::table('candidate_onboarding_verification')->updateOrInsert(
                ['new_recruitment_id' => $recruitment->id],
                $this->existingColumns('candidate_onboarding_verification', [
                    'employee_migrated_at' => $timestamp,
                    'employee_migrated_by' => $this->karyawan,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ])
            );
        }

        app(RecruitmentStatusService::class)->update(
            $recruitment->id,
            'training',
            $now,
            'employee_migrated_to_master',
            ['by' => $this->karyawan]
        );

        $personnelRequestSync = $this->syncPersonnelRequestAfterMigration($recruitment, $timestamp);

        $personnelRequest = DB::table('personnel_requests')
            ->where('id', $personnelRequestSync['personnel_request_id'] ?? $recruitment->personnel_request_id)
            ->first();

        if (!empty($personnelRequestSync['request_closed'])) {
            app(AtsNotificationService::class)->personnelRequestFulfilled($personnelRequest);
        }

        $emailService = app(AtsStakeholderEmailService::class);
        $migrationSummary = $emailService->enrichMigrationSummary([
            'nama_kandidat' => $karyawan->nama_lengkap,
            'nik_karyawan' => $karyawan->nik_karyawan,
            'tgl_mulai_kerja' => $karyawan->tgl_mulai_kerja,
            'status_karyawan' => $karyawan->status_karyawan,
            'id_jabatan' => $karyawan->id_jabatan,
            'id_department' => $karyawan->id_department,
            'id_cabang' => $karyawan->id_cabang,
            'cabang' => trim((string) data_get($request, 'employee.branch_name', '')),
            'posisi_jabatan' => trim((string) data_get($request, 'employee.position_name', '')),
            'migrated_by' => $this->karyawan,
            'migrated_at' => $timestamp,
        ]);
        $emailService->sendEmployeeMigrated($recruitment, $migrationSummary, $this->karyawan);

        app(AtsNotificationService::class)->employeeMigrated(
            $recruitment,
            $personnelRequest,
            $migrationSummary['tgl_mulai_kerja_formatted'] ?? null
        );

        return [
            'karyawan_id' => $karyawan->id,
            'nik_karyawan' => $karyawan->nik_karyawan,
            'user_id' => $user->id,
            'saved' => $savedCounts,
            'payroll' => $payrollCounts,
            'archived_documents' => $archivedDocuments,
            'personnel_request' => $personnelRequestSync,
        ];
    }

    private function migrateSupportingInfoAnswers($recruitmentId, $karyawanId, $timestamp): int
    {
        if (
            !Schema::hasTable('candidate_supporting_info_answers')
            || !Schema::hasTable('supporting_info_answers')
        ) {
            return 0;
        }

        $answers = DB::table('candidate_supporting_info_answers')
            ->where('new_recruitment_id', $recruitmentId)
            ->where('is_active', 1)
            ->orderBy('id')
            ->get();

        foreach ($answers as $answer) {
            DB::table('supporting_info_answers')->updateOrInsert(
                ['source_candidate_answer_id' => $answer->id],
                [
                    'karyawan_id' => $karyawanId,
                    'new_recruitment_id' => $answer->new_recruitment_id,
                    'candidate_profile_id' => $answer->candidate_profile_id,
                    'question_category_id' => $answer->question_category_id,
                    'question_id' => $answer->question_id,
                    'category_name' => $answer->category_name,
                    'question_text' => $answer->question_text,
                    'question_type' => $answer->question_type,
                    'answer_text' => $answer->answer_text,
                    'answer_payload' => $answer->answer_payload,
                    'is_active' => 1,
                    'created_by' => $this->karyawan,
                    'updated_by' => $this->karyawan,
                    'created_at' => $timestamp,
                    'updated_at' => $timestamp,
                ]
            );
        }

        return $answers->count();
    }

    private function mapCandidateEducations($recruitment)
    {
        $rows = $recruitment->candidateEducations ?? collect();
        if ($rows->isEmpty()) {
            $rows = DB::table('candidate_educations')
                ->where('new_recruitment_id', $recruitment->id)
                ->get();
        }

        return collect($rows)->map(function ($item) {
            return [
                'institusi' => $item->nama_institusi ?? $item->institusi ?? '',
                'jenjang' => $item->jenjang_pendidikan ?? $item->jenjang ?? '',
                'jurusan' => $item->jurusan ?? '',
                'tahun_masuk' => $item->tahun_masuk ?? '',
                'tahun_lulus' => $item->tahun_lulus ?? '',
                'kota' => $item->kota ?? '',
            ];
        })->values()->all();
    }

    private function mapCandidateExperiences($recruitment)
    {
        if (!Schema::hasTable('candidate_work_experiences')) {
            return $this->mapLegacyPengalamanKerja($recruitment);
        }

        $rows = collect();

        if ($recruitment->relationLoaded('candidateWorkExperiences')) {
            $rows = $rows->merge($recruitment->candidateWorkExperiences);
        } else {
            $rows = $rows->merge(
                DB::table('candidate_work_experiences')
                    ->where('new_recruitment_id', $recruitment->id)
                    ->orderBy('id')
                    ->get()
            );
        }

        $profile = $recruitment->candidateProfile;
        if ($profile) {
            if ($profile->relationLoaded('workExperiences')) {
                $rows = $rows->merge($profile->workExperiences);
            } else {
                $rows = $rows->merge(
                    DB::table('candidate_work_experiences')
                        ->where('candidate_profile_id', $profile->id)
                        ->orderBy('id')
                        ->get()
                );
            }
        }

        $rows = $rows->unique(function ($item) {
            return is_object($item) ? (string) ($item->id ?? spl_object_hash($item)) : json_encode($item);
        });

        if ($rows->isNotEmpty()) {
            return $rows->map(function ($item) {
                return $this->normalizeExperienceRow($item);
            })->values()->all();
        }

        return $this->mapLegacyPengalamanKerja($recruitment);
    }

    private function normalizePernahBekerjaPerusahaan($raw): array
    {
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (!is_array($raw)) {
            return [
                'pernah' => false,
                'keterangan' => null,
            ];
        }

        $pernah = filter_var($raw['pernah'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return [
            'pernah' => $pernah,
            'keterangan' => $pernah ? (trim((string) ($raw['keterangan'] ?? '')) ?: null) : null,
        ];
    }

    private function mapLegacyPengalamanKerja($recruitment)
    {
        $raw = $recruitment->pengalaman_kerja ?? null;
        if (is_string($raw)) {
            $raw = json_decode($raw, true);
        }

        if (!is_array($raw) || count($raw) === 0) {
            return [];
        }

        return collect($raw)
            ->filter(function ($exp) {
                return is_array($exp);
            })
            ->map(function ($exp) {
                $mulai = $exp['mulai_kerja'] ?? $exp['mulai'] ?? $exp['tanggal_mulai'] ?? $exp['tgl_mulai_kerja'] ?? null;
                $akhir = $exp['akhir_kerja'] ?? $exp['akhir'] ?? $exp['tanggal_selesai'] ?? $exp['tgl_berakhir_kerja'] ?? null;
                $startDate = $this->formatDateInput($mulai);
                $endDate = $this->formatDateInput($akhir);
                $posisi = $exp['posisi_kerja'] ?? $exp['posisi_terakhir'] ?? '';
                $alasan = $exp['alasan_keluar'] ?? $exp['alasan_resign'] ?? '';

                return [
                    'id' => null,
                    'nama_perusahaan' => $exp['nama_perusahaan'] ?? '',
                    'posisi_terakhir' => $posisi,
                    'posisi_kerja' => $posisi,
                    'lokasi_perusahaan' => $exp['lokasi_perusahaan'] ?? '',
                    'tanggal_mulai' => $startDate,
                    'tanggal_selesai' => $endDate,
                    'tgl_mulai_kerja' => $startDate,
                    'tgl_berakhir_kerja' => $endDate,
                    'alasan_resign' => $alasan,
                    'alasan_keluar' => $alasan,
                ];
            })
            ->values()
            ->all();
    }

    private function normalizeExperienceRow($item)
    {
        $startDate = $this->formatDateInput($item->tanggal_mulai ?? null);
        $endDate = $this->formatDateInput($item->tanggal_selesai ?? null);

        return [
            'id' => $item->id ?? null,
            'nama_perusahaan' => $item->nama_perusahaan ?? '',
            'posisi_terakhir' => $item->posisi_terakhir ?? '',
            'posisi_kerja' => $item->posisi_terakhir ?? '',
            'tanggal_mulai' => $startDate,
            'tanggal_selesai' => $endDate,
            'tgl_mulai_kerja' => $startDate,
            'tgl_berakhir_kerja' => $endDate,
            'alasan_resign' => $item->alasan_resign ?? '',
            'alasan_keluar' => $item->alasan_resign ?? '',
        ];
    }

    private function suggestUsername($recruitment)
    {
        $email = trim((string) $recruitment->email);
        if ($email !== '' && str_contains($email, '@')) {
            return strtolower(strtok($email, '@'));
        }

        $name = preg_replace('/\s+/', '.', strtolower(trim((string) $recruitment->nama_lengkap)));
        return substr($name, 0, 30);
    }

    private function resolveContractEndDate($startDate)
    {
        if (empty($startDate)) {
            return '';
        }

        try {
            return Carbon::parse($startDate)->addYear()->format('Y-m-d');
        } catch (\Exception $e) {
            return '';
        }
    }

    private function resolveDepartmentCostCenter($personnelRequest)
    {
        if (!$personnelRequest) {
            return '';
        }

        $alias = trim((string) ($personnelRequest->divisi_alias ?? ''));
        if ($alias !== '') {
            return $alias;
        }

        $divisionName = trim((string) optional($personnelRequest->divisiName)->nama_divisi);
        if ($divisionName !== '') {
            return $divisionName;
        }

        if (!empty($personnelRequest->divisi) && Schema::hasTable('master_divisi')) {
            $name = DB::table('master_divisi')->where('id', $personnelRequest->divisi)->value('nama_divisi');
            return trim((string) ($name ?? ''));
        }

        return '';
    }

    private function normalizeMasterId($value)
    {
        if ($value === null || $value === '') {
            return '';
        }

        if (is_numeric($value)) {
            return (string) (int) $value;
        }

        return trim((string) $value);
    }

    private function formatDateInput($value)
    {
        if (empty($value)) {
            return '';
        }

        try {
            $value = trim((string) $value);
            if (preg_match('/^\d{4}-\d{2}$/', $value)) {
                return $value . '-01';
            }

            return Carbon::parse($value)->format('Y-m-d');
        } catch (\Exception $e) {
            return '';
        }
    }

    private function validatePayrollSettings(Request $request): ?string
    {
        $thr = trim((string) data_get($request, 'payroll.jadwal_pembayaran_thr', ''));
        if ($thr === '') {
            return 'Jadwal pembayaran THR wajib diisi.';
        }
        if (mb_strlen($thr) > 100) {
            return 'Jadwal pembayaran THR maksimal 100 karakter.';
        }

        $adaBpjsTk = data_get($request, 'payroll.ada_bpjs_tk', 1);
        $bpjsTkEnabled = !in_array($adaBpjsTk, [0, '0', false, 'false'], true);
        $sumberPotonganBpjsTk = trim((string) data_get($request, 'payroll.sumber_potongan_bpjs_tk', ''));
        if ($bpjsTkEnabled && !in_array($sumberPotonganBpjsTk, ['gaji_pokok', 'umr_kota', 'lainnya'], true)) {
            return 'Sumber potongan BPJS Ketenagakerjaan harus Gaji Pokok, UMR Kota, atau Lainnya.';
        }

        $adaBpjsKes = data_get($request, 'payroll.ada_bpjs_kes', 1);
        $bpjsKesEnabled = !in_array($adaBpjsKes, [0, '0', false, 'false'], true);
        $sumberPotonganBpjsKes = trim((string) data_get($request, 'payroll.sumber_potongan_bpjs_kes', ''));
        if ($bpjsKesEnabled && !in_array($sumberPotonganBpjsKes, ['gaji_pokok', 'umr_kota', 'lainnya'], true)) {
            return 'Sumber potongan BPJS Kesehatan harus Gaji Pokok, UMR Kota, atau Lainnya.';
        }

        $satuanJangkaWaktu = trim((string) data_get($request, 'payroll.satuan_jangka_waktu', ''));
        if (!in_array($satuanJangkaWaktu, ['bulan', 'tahun'], true)) {
            return 'Jangka waktu perjanjian harus Bulanan atau Tahunan.';
        }
        $jangkaWaktuError = $this->validatePayrollPositiveInteger(
            data_get($request, 'payroll.jumlah_jangka_waktu'),
            'Jumlah jangka waktu perjanjian'
        );
        if ($jangkaWaktuError !== null) {
            return $jangkaWaktuError;
        }
        if (trim((string) data_get($request, 'employee.sdate', '')) === '') {
            return 'Tanggal masuk kerja wajib diisi untuk menghitung periode jangka waktu perjanjian di SPRJ.';
        }

        if ($this->payrollUsesFixedDate($request)) {
            $tanggalError = $this->validatePayrollInteger(
                data_get($request, 'payroll.tanggal_penggajian'),
                'Tanggal penggajian',
                1,
                31
            );
            if ($tanggalError !== null) {
                return $tanggalError;
            }

            $penyesuaian = strtolower(trim((string) data_get($request, 'payroll.penyesuaian_hari_libur', 'setelah')));
            if (!in_array($penyesuaian, ['sebelum', 'setelah'], true)) {
                return 'Penyesuaian hari libur harus Sebelum atau Setelah.';
            }
        } else {
            $jadwalError = $this->validatePayrollInteger(
                data_get($request, 'payroll.jadwal_penggajian'),
                'Jadwal penggajian',
                0,
                99
            );
            if ($jadwalError !== null) {
                return $jadwalError;
            }
        }

        $punyaRekening = data_get($request, 'payroll.punya_rekening_payroll', null);
        $periksaRekening = $punyaRekening === null
            || !in_array($punyaRekening, [0, '0', false, 'false'], true);
        if ($periksaRekening) {
            $limits = [
                'nama_bank' => [255, 'Nama bank'],
                'cabang_bank' => [150, 'Cabang bank'],
                'nomor_rekening' => [40, 'Nomor rekening'],
                'nama_pemilik_rekening' => [150, 'Nama pemilik rekening'],
            ];
            foreach ($limits as $field => $rule) {
                $value = trim((string) data_get($request, 'payroll.' . $field, ''));
                if (mb_strlen($value) > $rule[0]) {
                    return $rule[1] . ' maksimal ' . $rule[0] . ' karakter.';
                }
            }
        }

        return null;
    }

    private function validatePayrollPositiveInteger($value, string $label): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return $label . ' wajib diisi.';
        }
        if (!preg_match('/^\d+$/', trim((string) $value)) || (int) $value < 1) {
            return $label . ' harus berupa angka minimal 1.';
        }

        return null;
    }

    private function validatePayrollInteger($value, string $label, int $min, int $max): ?string
    {
        if ($value === null || trim((string) $value) === '') {
            return $label . ' wajib diisi.';
        }
        if (!preg_match('/^\d+$/', trim((string) $value))) {
            return $label . ' harus berupa angka.';
        }

        $number = (int) $value;
        if ($number < $min || $number > $max) {
            return $label . ' harus antara ' . $min . ' dan ' . $max . '.';
        }

        return null;
    }

    private function payrollUsesFixedDate(Request $request): bool
    {
        $sources = [
            data_get($request, 'employee.grade'),
            data_get($request, 'employee.gradec'),
            data_get($request, 'employee.position_name'),
        ];
        $text = strtoupper(implode(' ', array_map(function ($value) {
            return trim((string) $value);
        }, $sources)));

        return (bool) preg_match('/\b(SUPERVISOR|MANAGER|MANAJER|DIREKTUR|DIRECTOR)\b/', $text);
    }

    private function payrollHolidayAdjustment(Request $request, bool $fixedDate): string
    {
        if (!$fixedDate) {
            return 'setelah';
        }

        $value = strtolower(trim((string) data_get($request, 'payroll.penyesuaian_hari_libur', 'setelah')));

        return in_array($value, ['sebelum', 'setelah'], true) ? $value : 'setelah';
    }

    private function payrollSettingsPayload(Request $request): array
    {
        $fixedDate = $this->payrollUsesFixedDate($request);

        return [
            'jadwal_pembayaran_thr' => trim((string) data_get($request, 'payroll.jadwal_pembayaran_thr')),
            'metode_pembayaran_gaji' => 'transfer',
            'jadwal_penggajian' => $fixedDate ? null : (int) data_get($request, 'payroll.jadwal_penggajian'),
            'tanggal_penggajian' => $fixedDate ? (int) data_get($request, 'payroll.tanggal_penggajian') : null,
            'penyesuaian_hari_libur' => $this->payrollHolidayAdjustment($request, $fixedDate),
            'satuan_jangka_waktu' => trim((string) data_get($request, 'payroll.satuan_jangka_waktu')),
            'jumlah_jangka_waktu' => (int) data_get($request, 'payroll.jumlah_jangka_waktu'),
        ];
    }

    private function payrollRekeningPayload(Request $request): array
    {
        $rekening = [
            'nama_bank' => $this->nullablePayrollText(data_get($request, 'payroll.nama_bank')),
            'cabang_bank' => $this->nullablePayrollText(data_get($request, 'payroll.cabang_bank')),
            'no_rekening' => $this->nullablePayrollText(data_get($request, 'payroll.nomor_rekening')),
            'nama_pemilik_rekening' => $this->nullablePayrollText(data_get($request, 'payroll.nama_pemilik_rekening')),
        ];

        return array_filter($rekening, function ($value) {
            return $value !== null;
        });
    }

    private function nullablePayrollText($value): ?string
    {
        $text = trim((string) $value);
        return $text === '' ? null : $text;
    }

    private function parseNumeric($value)
    {
        if ($value === null || $value === '') {
            return 0;
        }

        return (float) preg_replace('/[^\d.-]/', '', (string) $value);
    }

    private function parsePercentRate($value, float $fallbackPercent): float
    {
        if ($value === null || trim((string) $value) === '') {
            return $fallbackPercent / 100;
        }

        return $this->parseNumeric($value) / 100;
    }

    private function parseDecimalNullable($value): ?float
    {
        if ($value === null || trim((string) $value) === '') {
            return null;
        }

        $cleaned = trim(preg_replace('/[^\d.-]/', '', (string) $value));
        if ($cleaned === '' || !is_numeric($cleaned)) {
            return null;
        }

        return (float) $cleaned;
    }

    private function normalizeRequestArray($value)
    {
        if (is_array($value)) {
            return array_values(array_filter($value, function ($item) {
                return is_array($item);
            }));
        }

        if (is_string($value) && trim($value) !== '') {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return $this->normalizeRequestArray($decoded);
            }
        }

        return [];
    }

    /**
     * Simpan aset yang diterima karyawan saat migrasi Hired Candidate.
     * Request shape: assets[] = {
     *   is_id_card?: bool,
     *   master_aset_karyawan_id?,  // wajib jika bukan ID Card
     *   rfid_card_id?,             // wajib jika is_id_card
     *   qty?, satuan?
     * }
     * ID Card dikontrol dari FE.
     * satuan disimpan di aset_karyawan (bukan master).
     */
    private function saveAsetKaryawanFromMigration($karyawan, $recruitment, Request $request, $timestamp): int
    {
        if (!Schema::hasTable('aset_karyawan') || !Schema::hasTable('master_aset_karyawan')) {
            return 0;
        }

        $assets = $this->normalizeRequestArray(data_get($request, 'assets'));
        if ($assets === []) {
            return 0;
        }

        $saved = 0;
        $usedRfidIds = [];

        foreach ($assets as $asset) {
            $isIdCard = filter_var($asset['is_id_card'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $rfidCardId = !empty($asset['rfid_card_id']) ? (int) $asset['rfid_card_id'] : null;

            // ID Card: assign RFID + simpan baris aset_karyawan (master ID Card).
            if ($isIdCard) {
                if (!$rfidCardId) {
                    throw new Exception('ID Card wajib memilih RFID Card yang Available.');
                }

                if (in_array($rfidCardId, $usedRfidIds, true)) {
                    throw new Exception('RFID Card yang sama tidak boleh digunakan lebih dari sekali dalam satu migrasi.');
                }

                $rfid = RfidCard::where('id', $rfidCardId)
                    ->where('status', 0)
                    ->where(function ($query) {
                        $query->whereNull('userid')->orWhere('userid', '');
                    })
                    ->lockForUpdate()
                    ->first();

                if (!$rfid) {
                    throw new Exception('RFID Card tidak tersedia / sudah terpakai.');
                }

                // Pola link menu RFID: userid = master_karyawan.id
                $rfid->userid = $karyawan->id;
                $rfid->save();
                $usedRfidIds[] = $rfidCardId;

                $masterIdCard = MasterAsetKaryawan::where('is_active', true)
                    ->whereRaw('LOWER(TRIM(nama)) = ?', ['id card'])
                    ->first();

                if (!$masterIdCard) {
                    $masterIdCard = MasterAsetKaryawan::create([
                        'nama' => 'ID Card',
                        'created_by' => $this->karyawan,
                        'created_at' => $timestamp,
                        'is_active' => true,
                    ]);
                }

                AsetKaryawan::create([
                    'master_karyawan_id' => $karyawan->id,
                    'new_recruitment_id' => $recruitment->id,
                    'master_aset_karyawan_id' => $masterIdCard->id,
                    'rfid_card_id' => $rfid->id,
                    'qty' => max(1, (int) ($asset['qty'] ?? 1)),
                    'satuan' => trim((string) ($asset['satuan'] ?? '')) ?: 'Pcs',
                    'ga_link_status' => HrGaAssetLinkService::ROW_STATUS_NOT_APPLICABLE,
                    'created_by' => $this->karyawan,
                    'created_at' => $timestamp,
                    'is_active' => true,
                ]);

                $saved++;
                continue;
            }

            $masterAsetId = (int) ($asset['master_aset_karyawan_id'] ?? 0);
            if ($masterAsetId <= 0) {
                continue;
            }

            $masterAset = MasterAsetKaryawan::where('id', $masterAsetId)
                ->where('is_active', true)
                ->first();

            if (!$masterAset) {
                throw new Exception('Master aset karyawan tidak ditemukan atau tidak aktif.');
            }

            AsetKaryawan::create([
                'master_karyawan_id' => $karyawan->id,
                'new_recruitment_id' => $recruitment->id,
                'master_aset_karyawan_id' => $masterAset->id,
                'rfid_card_id' => null,
                'qty' => max(1, (int) ($asset['qty'] ?? 1)),
                'satuan' => trim((string) ($asset['satuan'] ?? '')) ?: null,
                'ga_link_status' => HrGaAssetLinkService::ROW_STATUS_UNLINKED,
                'created_by' => $this->karyawan,
                'created_at' => $timestamp,
                'is_active' => true,
            ]);

            $saved++;
        }

        return $saved;
    }

    private function normalizeStringArray($value)
    {
        if (!is_array($value)) {
            $stringValue = trim((string) $value);
            return $stringValue !== '' ? [$stringValue] : [];
        }

        return array_values(array_filter(array_map(function ($item) {
            return trim((string) $item);
        }, $value), function ($item) {
            return $item !== '';
        }));
    }

    private function resolveEmployeeProfileImage($recruitment, Request $request, $profile)
    {
        $nik = data_get($request, 'personal.nik_ktp') ?: optional($profile)->nik_ktp ?: 'karyawan';
        $nama = str_replace(' ', '_', (string) (data_get($request, 'personal.nama_lengkap') ?: $recruitment->nama_lengkap ?: 'karyawan'));

        if ($request->hasFile('personal.image')) {
            $profilePicture = $request->file('personal.image');
            $imageName = $nik . '_' . $nama . '.' . $profilePicture->getClientOriginalExtension();
            $destinationPath = public_path('Foto_Karyawan');
            if (!is_dir($destinationPath)) {
                mkdir($destinationPath, 0755, true);
            }
            $profilePicture->move($destinationPath, $imageName);
            return $imageName;
        }

        if ($request->hasFile('image')) {
            $profilePicture = $request->file('image');
            $imageName = $nik . '_' . $nama . '.' . $profilePicture->getClientOriginalExtension();
            $destinationPath = public_path('Foto_Karyawan');
            if (!is_dir($destinationPath)) {
                mkdir($destinationPath, 0755, true);
            }
            $profilePicture->move($destinationPath, $imageName);
            return $imageName;
        }

        $picture = $recruitment->picture;
        if (empty($picture)) {
            return null;
        }

        $fotoKaryawanPath = public_path('Foto_Karyawan/' . $picture);
        if (is_file($fotoKaryawanPath)) {
            return $picture;
        }

        $recruitmentPath = public_path('recruitment/' . $picture);
        if (!is_file($recruitmentPath)) {
            return $picture;
        }

        $extension = pathinfo($picture, PATHINFO_EXTENSION) ?: 'jpg';
        $imageName = $nik . '_' . $nama . '.' . $extension;
        $destinationPath = public_path('Foto_Karyawan');
        if (!is_dir($destinationPath)) {
            mkdir($destinationPath, 0755, true);
        }

        if (@copy($recruitmentPath, $destinationPath . DIRECTORY_SEPARATOR . $imageName)) {
            return $imageName;
        }

        return $picture;
    }

    private function hasMedicalPayload(Request $request)
    {
        $fields = [
            'medical.tinggi_badan',
            'medical.berat_badan',
            'medical.rate_mata',
            'medical.golongan_darah',
            'medical.penyakit_bawaan_lahir',
            'medical.penyakit_kronis',
            'medical.riwayat_kecelakaan',
            'medical.obat_rutin',
            'medical.gangguan_mental',
            'medical.alergi',
        ];

        foreach ($fields as $field) {
            if (trim((string) data_get($request, $field, '')) !== '') {
                return true;
            }
        }

        return $this->normalizeKeteranganMata(data_get($request, 'medical.keterangan_mata')) !== null;
    }

    private function normalizeKeteranganMata($value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '' || in_array($normalized, ['normal', 'true', 'null'], true)) {
            return null;
        }

        $aliases = [
            'minus' => 'Rabun Jauh/Minus',
            'rabun jauh/minus' => 'Rabun Jauh/Minus',
            'plus' => 'Rabun Dekat/Plus',
            'rabun dekat/plus' => 'Rabun Dekat/Plus',
        ];

        $mapped = $aliases[$normalized] ?? trim((string) $value);
        $allowed = [
            'Rabun Jauh/Minus',
            'Rabun Dekat/Plus',
            'Buta Warna Partial',
            'Katarak',
            'Presbiopia',
            'Glaukoma',
            'Retinopati Diabetik',
        ];

        return in_array($mapped, $allowed, true) ? $mapped : null;
    }

    private function resolvePersonalField(Request $request, array $keys, $fallback = null)
    {
        foreach ($keys as $key) {
            $value = trim((string) data_get($request, $key, ''));
            if ($value !== '') {
                return $value;
            }
        }

        return $fallback;
    }

    private function normalizeMaritalStatus($value): ?string
    {
        $normalized = strtolower(trim((string) $value));
        if ($normalized === '') {
            return null;
        }

        $aliases = [
            'menikah' => 'Menikah',
            'married' => 'Menikah',
            'belum menikah' => 'Belum Menikah',
            'single' => 'Belum Menikah',
            'cerai hidup' => 'Cerai Hidup',
            'cerai' => 'Cerai Hidup',
            'divorced' => 'Cerai Hidup',
            'cerai mati' => 'Cerai Mati',
            'death divorced' => 'Cerai Mati',
            'death divorce' => 'Cerai Mati',
        ];

        if (isset($aliases[$normalized])) {
            return $aliases[$normalized];
        }

        $trimmed = trim((string) $value);
        $allowed = ['Belum Menikah', 'Menikah', 'Cerai Hidup', 'Cerai Mati'];

        return in_array($trimmed, $allowed, true) ? $trimmed : null;
    }

    private function nullableDate($value)
    {
        $formatted = $this->formatDateInput($value);
        return $formatted !== '' ? $formatted : null;
    }

    private function resolveEffectiveMonth($payrollMonth, $startDate, Carbon $fallback)
    {
        $source = trim((string) ($payrollMonth ?: $startDate));

        try {
            if (preg_match('/^\d{4}-\d{2}$/', $source)) {
                return $source;
            }

            return Carbon::parse($source)->startOfMonth()->format('Y-m');
        } catch (\Exception $e) {
            return $fallback->copy()->startOfMonth()->format('Y-m');
        }
    }

    private function resolvePersonnelRequestId($recruitment)
    {
        if (!$recruitment) {
            return null;
        }

        return $recruitment->personnel_request_id
            ?? $recruitment->personal_request_id
            ?? null;
    }

    private function countMigratedEmployeesByPersonnelRequest($personnelRequestId)
    {
        if (!$personnelRequestId || !Schema::hasTable('new_recruitment')) {
            return 0;
        }

        $foreignKey = Schema::hasColumn('new_recruitment', 'personnel_request_id')
            ? 'personnel_request_id'
            : (Schema::hasColumn('new_recruitment', 'personal_request_id') ? 'personal_request_id' : null);

        if (!$foreignKey) {
            return 0;
        }

        $query = DB::table('new_recruitment as nr')
            ->where('nr.' . $foreignKey, $personnelRequestId);

        if (Schema::hasTable('candidate_onboarding_verification')) {
            return (int) $query
                ->join('candidate_onboarding_verification as cov', 'cov.new_recruitment_id', '=', 'nr.id')
                ->whereNotNull('cov.employee_migrated_at')
                ->distinct()
                ->count('nr.id');
        }

        return (int) $query
            ->whereRaw('LOWER(nr.status) = ?', ['hired'])
            ->count();
    }

    private function syncPersonnelRequestAfterMigration($recruitment, $timestamp)
    {
        $personnelRequestId = $this->resolvePersonnelRequestId($recruitment);

        if (!$personnelRequestId || !Schema::hasTable('personnel_requests')) {
            return [
                'updated' => false,
                'request_closed' => false,
                'reason' => 'personnel_request_not_linked',
            ];
        }

        $personnelRequest = DB::table('personnel_requests')->where('id', $personnelRequestId)->first();
        if (!$personnelRequest) {
            return [
                'updated' => false,
                'request_closed' => false,
                'personnel_request_id' => $personnelRequestId,
                'reason' => 'personnel_request_not_found',
            ];
        }

        $requiredHeadcount = (int) ($personnelRequest->jumlah_personal ?? 0);
        $migratedCount = $this->countMigratedEmployeesByPersonnelRequest($personnelRequestId);

        $result = [
            'updated' => false,
            'request_closed' => false,
            'personnel_request_id' => (int) $personnelRequestId,
            'no_request' => $personnelRequest->no_request,
            'jumlah_dibutuhkan' => $requiredHeadcount,
            'jumlah_karyawan_migrasi' => $migratedCount,
            'sisa_kebutuhan' => max(0, $requiredHeadcount - $migratedCount),
        ];

        if ($requiredHeadcount <= 0) {
            $result['reason'] = 'jumlah_personal_not_set';
            $result['message'] = 'Personnel request tidak ditutup karena jumlah personal belum diisi.';
            return $result;
        }

        if ($migratedCount < $requiredHeadcount) {
            $result['message'] = "Progress migrasi karyawan {$migratedCount}/{$requiredHeadcount}. Lamaran masih dibuka.";
            return $result;
        }

        $updatePayload = [
            'is_publish' => 0,
            'is_active' => 1,
            'is_completed' => 1,
            'completed_at' => $timestamp,
            'completed_by' => $this->karyawan,
            'updated_by' => $this->karyawan,
            'updated_at' => $timestamp,
        ];

        DB::table('personnel_requests')
            ->where('id', $personnelRequestId)
            ->update($this->existingColumns('personnel_requests', $updatePayload));

        $result['updated'] = true;
        $result['request_closed'] = true;
        $result['sisa_kebutuhan'] = 0;
        $result['message'] = "Personnel request {$personnelRequest->no_request} ditutup karena kebutuhan {$requiredHeadcount} karyawan sudah terpenuhi.";

        return $result;
    }

    private function existingColumns($table, array $data)
    {
        if (!Schema::hasTable($table)) {
            return [];
        }

        $columns = Schema::getColumnListing($table);
        return array_filter($data, function ($value, $column) use ($columns) {
            return in_array($column, $columns, true) && $value !== null;
        }, ARRAY_FILTER_USE_BOTH);
    }

    private function upsertPayroll($table, $idKaryawan, $nikKaryawan, $namaKaryawan, array $data, Carbon $now)
    {
        if (!Schema::hasTable($table)) {
            return;
        }

        $timestamp = $now->format('Y-m-d H:i:s');

        $payload = $this->existingColumns($table, array_merge($data, [
            'id_karyawan' => $idKaryawan,
            'nik_karyawan' => $nikKaryawan,
            'karyawan' => $namaKaryawan,
            'is_active' => 1,
            'updated_at' => $timestamp,
            'updated_by' => $this->karyawan,
        ]));

        $existing = Schema::hasColumn($table, 'id_karyawan') && $idKaryawan
            ? DB::table($table)->where('is_active', 1)->where('id_karyawan', $idKaryawan)->first()
            : null;

        if ($existing) {
            DB::table($table)->where('id', $existing->id)->update($payload);
            return;
        }

        DB::table($table)->insert(array_merge($payload, $this->existingColumns($table, [
            'created_at' => $timestamp,
            'created_by' => $this->karyawan,
        ])));
    }

    public function void(Request $request)
    {
        $id = $request->id;
        $reason = trim((string) ($request->reason ?? ''));

        if (!$id || $reason === '') {
            return response()->json([
                'message' => 'ID dan alasan wajib diisi',
                'status' => false,
            ], 400);
        }

        $by = $this->karyawan;
        $at = Carbon::now();

        $recruitment = DB::table('new_recruitment')->where('id', $id)->first();
        if (!$recruitment) {
            return response()->json([
                'message' => 'Data kandidat tidak ditemukan',
                'status' => false,
            ], 404);
        }

        if ((int) ($recruitment->is_active ?? 1) === 0 || strtolower(trim((string) ($recruitment->status ?? ''))) === 'void') {
            return response()->json([
                'message' => 'Kandidat sudah divoid sebelumnya',
                'status' => false,
            ], 422);
        }

        if ($this->isEmployeeMigrated($recruitment)) {
            return response()->json([
                'message' => 'Kandidat yang sudah dimigrasikan ke Master Karyawan tidak dapat divoid dari menu ini',
                'status' => false,
            ], 422);
        }

        $status = strtolower(trim((string) ($recruitment->status ?? '')));
        if ($status !== 'hired') {
            return response()->json([
                'message' => 'Void hanya dapat dilakukan untuk kandidat dengan status hired',
                'status' => false,
            ], 422);
        }

        try {
            DB::beginTransaction();

            $history = json_decode($recruitment->meta_history ?: '[]', true);
            $history = is_array($history) ? $history : [];
            $history[] = [
                'status' => 'hired_void',
                'reason' => $reason,
                'by' => $by,
                'at' => $at->toDateTimeString(),
                'previous_status' => $recruitment->status ?? null,
            ];

            DB::table('new_recruitment')->where('id', $id)->update(
                $this->existingColumns('new_recruitment', [
                    'status' => 'void',
                    'is_rejected_kandidat' => true,
                    'is_rejected_kandidat_by' => $by ?: null,
                    'is_rejected_kandidat_at' => $at,
                    'is_rejected_kandidat_reason' => $reason,
                    'meta_history' => json_encode(array_values($history)),
                    'updated_at' => $at,
                ])
            );

            DB::commit();

            $personnelRequest = DB::table('personnel_requests')
                ->where('id', $recruitment->personnel_request_id ?? 0)
                ->first();

            app(AtsStakeholderEmailService::class)->sendHiredVoid(
                $recruitment,
                $reason,
                $by,
                $this->karyawan
            );
            app(AtsNotificationService::class)->hiredCandidateVoided($recruitment, $personnelRequest, $reason);

            return response()->json([
                'message' => 'Kandidat hired berhasil divoid',
                'status' => true,
            ], 200);
        } catch (\Throwable $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal void kandidat: ' . $e->getMessage(),
                'status' => false,
            ], 500);
        }
    }
}
