<?php

namespace App\Http\Controllers\api;

use App\Helpers\ShioElemenHelper;
use App\Http\Controllers\Controller;
use App\Models\MasterDivisi;
use App\Models\MasterKaryawan;
use App\Models\NewRecruitment;
use App\Models\RecruitmentInterview;
use App\Services\GenerateMessageAtsEmail;
use App\Services\GenerateMessageAtsWhatsapp;
use App\Services\MpdfService;
use App\Services\RecruitmentStatusService;
use App\Services\SendEmail;
use App\Services\SendWhatsapp;
use App\Services\AtsNotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Yajra\DataTables\Facades\DataTables;
use Mpdf\Output\Destination;

use App\Http\Controllers\api\Concerns\OrdersAtsDataTableColumns;
use App\Http\Controllers\api\Concerns\ServesAtsClientSideList;

class AtsInterviewHrdController extends Controller
{
    use OrdersAtsDataTableColumns;
    use ServesAtsClientSideList;
    /**
     * Get tab counts for HRD Interview schedule (today / upcoming / past)
     */
    public function counts(Request $request)
    {
        $year = $request->input('year');
        $todayStr = Carbon::today()->toDateString();

        return response()->json([
            'data' => [
                'counts' => [
                    'today' => $this->buildHrdInterviewQuery('today', $year, $todayStr)->count(),
                    'upcoming' => $this->buildHrdInterviewQuery('upcoming', $year, $todayStr)->count(),
                    'past' => $this->buildHrdInterviewQuery('past', $year, $todayStr)->count(),
                ],
                'can_bypass_hrd_interview' => $this->canPerformHrdInterviewBypass(),
            ],
            'message' => 'HRD Interview tab counts retrieved successfully',
        ], 200);
    }

    /**
     * Get Datatable list of candidates in HRD Interview stage
     * mode = 'today' | 'upcoming' | 'past' (legacy: 'upcoming_past' = upcoming + past)
     */
    public function index(Request $request)
    {
        $mode = $request->input('mode', 'today');
        $todayStr = Carbon::today()->toDateString();
        $year = $request->filled('year') ? $request->year : null;

        $query = $this->buildHrdInterviewQuery($mode, $year, $todayStr)
            ->with(['personalRequest.masterJabatan', 'hrdInterview', 'userInterview'])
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
            ->filterColumn('status', function ($q, $keyword) {
                $q->where('new_recruitment.status', 'like', "%{$keyword}%");
            })
            ->filterColumn('reject_reason', function ($q, $keyword) {
                $this->whereAnyExistingLike($q, [
                    'alasan_reject',
                    'is_rejected_kandidat_reason',
                    'rejected_decision_reason',
                ], $keyword);
            })
            ->addColumn('decision_by', function ($row) {
                $hrd = $row->hrdInterview;
                if (!$hrd) {
                    $hrdRaw = DB::table('recruitment_interviews')
                        ->where('new_recruitment_id', $row->id)
                        ->where('stage', 'hrd')
                        ->where('is_active', 1)
                        ->orderBy('id', 'desc')
                        ->first();
                    if (!$hrdRaw) {
                        $hrdRaw = DB::table('recruitment_interviews')
                            ->where('new_recruitment_id', $row->id)
                            ->where('stage', 'hrd')
                            ->orderBy('id', 'desc')
                            ->first();
                    }

                    return ($hrdRaw && !empty($hrdRaw->created_by)) ? $hrdRaw->created_by : '-';
                }

                return $hrd->created_by ?: '-';
            })
            ->filterColumn('decision_by', function ($q, $keyword) {
                $q->whereHas('hrdInterview', function ($sub) use ($keyword) {
                    $sub->where('created_by', 'like', "%{$keyword}%");
                });
            })
            ->addColumn('jadwal_interview', function ($row) {
                $hrd = $row->hrdInterview;
                if ($hrd && $hrd->tgl_interview) {
                    $dt = Carbon::parse($hrd->tgl_interview);
                    $modeStr = $hrd->jenis_interview === 'Online' ? 'Online (GMeet)' : 'Offline (' . ($hrd->ruangan_interview ?: 'Office Room') . ')';
                    return $dt->format('d M Y, H:i') . ' WIB - ' . $modeStr;
                }
                return '-';
            })
            ->filterColumn('jadwal_interview', function ($q, $keyword) {
                $q->whereHas('hrdInterview', function ($sub) use ($keyword) {
                    $sub->where('tgl_interview', 'like', "%{$keyword}%")
                        ->orWhere('jenis_interview', 'like', "%{$keyword}%")
                        ->orWhere('ruangan_interview', 'like', "%{$keyword}%")
                        ->orWhere('link_gmeet', 'like', "%{$keyword}%");
                });
            })
            ->addColumn('hrd_interview', function ($row) {
                $hrd = $row->hrdInterview;
                if (!$hrd) {
                    $hrdRaw = DB::table('recruitment_interviews')
                        ->where('new_recruitment_id', $row->id)
                        ->where('stage', 'hrd')
                        ->where('is_active', 1)
                        ->orderBy('id', 'desc')
                        ->first();
                    if (!$hrdRaw) {
                        $hrdRaw = DB::table('recruitment_interviews')
                            ->where('new_recruitment_id', $row->id)
                            ->where('stage', 'hrd')
                            ->orderBy('id', 'desc')
                            ->first();
                    }
                    return $hrdRaw ? (array) $hrdRaw : null;
                }
                return $hrd ? $hrd->toArray() : null;
            })
            ->addColumn('usia', function ($row) {
                $birthYear = $this->extractBirthYear($row);
                if ($birthYear) {
                    $age = Carbon::now()->year - $birthYear;
                    return $age . ' Yrs';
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
                $birthDate = $row->tanggal_lahir ?? $this->getTtlString($row);
                $shioElemen = ShioElemenHelper::resolve($birthDate, $row->shio, $row->elemen);
                $shio = $shioElemen['shio'] ?? null;
                $elemen = $shioElemen['elemen'] ?? null;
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
            ->editColumn('status', function ($row) {
                return $row->status ?: 'interview_hrd';
            })
            ->addColumn('pipeline_status', function ($row) {
                $pipelineStatus = RecruitmentStatusService::resolvePipelineStatus($row);

                return $pipelineStatus['code'] ?? null;
            })
            ->addColumn('pipeline_status_label', function ($row) {
                $pipelineStatus = RecruitmentStatusService::resolvePipelineStatus($row);

                return $pipelineStatus['label'] ?? null;
            })
            ->addColumn('is_returned_from_user_interview', function ($row) {
                return (int) RecruitmentStatusService::isReturnedFromUserInterview($row);
            })
            ->addColumn('reject_reason', function ($row) {
                if (RecruitmentStatusService::isRejectedKandidat($row) && !RecruitmentStatusService::isReturnedFromDirectorManagementRejection($row)) {
                    $reason = trim((string) ($row->alasan_reject ?? ''));

                    return $reason !== '' ? $reason : null;
                }

                return RecruitmentStatusService::getDirectorManagementRejectReason($row);
            })
            ->addColumn('has_reschedule_history', function ($row) {
                $count = DB::table('recruitment_interviews')
                    ->where('new_recruitment_id', $row->id)
                    ->where('stage', 'hrd')
                    ->count();
                return $count > 1;
            });

        $clientSide = $this->serveAtsClientSideList($datatable);
        if ($clientSide) {
            return $clientSide;
        }

        return $this->applyHrdInterviewDataTableOrdering($datatable)->make(true);
    }

    /**
     * Input or update HRD Interview score & evaluation results
     */
    public function inputHrdResult(Request $request, $id = null)
    {
        $id = $id ?? $request->header('id') ?? $request->input('id');
        $applicant = NewRecruitment::find($id);

        if (!$applicant) {
            return response()->json([
                'status' => 404,
                'message' => 'Candidate data not found',
            ], 404);
        }

        try {
            $this->storeHrdSelfieDocument($request, $applicant);
        } catch (\InvalidArgumentException $e) {
            return response()->json([
                'status' => 422,
                'message' => $e->getMessage(),
            ], 422);
        } catch (\RuntimeException $e) {
            return response()->json([
                'status' => 500,
                'message' => $e->getMessage(),
            ], 500);
        }

        $user = $this->karyawan ?? $request->header('user') ?? 'HRD Admin';

        $nilaiHrd = $request->input('nilai_interview');
        $statusResult = $request->input('status_result', 'evaluated');
        $catatan = $request->input('catatan') ?: $request->input('catatan_interview');

        $applicant->update([
            'is_input_review_hrd' => 1,
        ]);

        $interviewPayload = [
            'nilai_interview' => $nilaiHrd,
            'status_result' => $statusResult,
            'catatan_interview' => $catatan,
            'updated_by' => $user,
        ];
        if (RecruitmentInterview::hasTanggalJoinColumn() && $request->exists('tanggal_join')) {
            $interviewPayload['tanggal_join'] = RecruitmentInterview::normalizeTanggalJoin($request->input('tanggal_join'));
        }

        $interview = RecruitmentInterview::updateOrCreate(
            [
                'new_recruitment_id' => $applicant->id,
                'stage' => 'hrd',
                'is_active' => 1,
            ],
            $interviewPayload
        );

        return response()->json([
            'status' => 200,
            'message' => 'HRD Interview score and evaluation saved successfully.',
            'data' => $interview,
        ], 200);
    }

    private function storeHrdSelfieDocument(Request $request, NewRecruitment $applicant): void
    {
        if (!Schema::hasTable('candidate_documents')) {
            throw new \RuntimeException('Tabel candidate_documents tidak tersedia.');
        }

        $file = $request->file('selfie');
        if (!$file || !method_exists($file, 'isValid') || !$file->isValid()) {
            return;
        }

        $allowed = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
        ];
        $mime = strtolower((string) $file->getMimeType());
        if (!isset($allowed[$mime])) {
            throw new \InvalidArgumentException('Foto selfie harus berupa gambar JPG, PNG, atau WEBP.');
        }

        $fileSize = (int) $file->getSize();
        if ($fileSize > 5 * 1024 * 1024) {
            throw new \InvalidArgumentException('Ukuran foto selfie maksimal 5 MB.');
        }

        $directory = public_path('recruitment/candidate-documents');
        if (!is_dir($directory) && !mkdir($directory, 0755, true) && !is_dir($directory)) {
            throw new \RuntimeException('Folder penyimpanan dokumen kandidat tidak dapat dibuat.');
        }

        $extension = $allowed[$mime];
        $originalName = trim((string) ($file->getClientOriginalName() ?: ('selfie.' . $extension)));
        $fileName = 'candidate-' . $applicant->id . '-foto-selfie-' . time() . '-' . substr(md5($originalName . microtime(true)), 0, 6) . '.' . $extension;
        $file->move($directory, $fileName);

        $now = Carbon::now();
        $profileId = DB::table('candidate_profiles')
            ->where('new_recruitment_id', $applicant->id)
            ->value('id');

        DB::table('candidate_documents')
            ->where('new_recruitment_id', $applicant->id)
            ->where('is_active', 1)
            ->where('jenis_dokumen', 'FOTO SELFIE')
            ->update(['is_active' => 0, 'updated_at' => $now]);

        DB::table('candidate_documents')->insert([
            'candidate_profile_id' => $profileId,
            'new_recruitment_id' => $applicant->id,
            'jenis_dokumen' => 'FOTO SELFIE',
            'nama_file' => $originalName,
            'path_file' => 'recruitment/candidate-documents/' . $fileName,
            'mime_type' => $mime,
            'ukuran_file' => $fileSize,
            'catatan' => 'Selfie terbaru evaluasi HRD',
            'is_active' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * Reschedule HRD Interview schedule & notify candidate
     */
    public function reschedule(Request $request, $id)
    {
        $applicant = NewRecruitment::with('personalRequest.masterJabatan')->find($id);

        if (!$applicant) {
            return response()->json([
                'status' => 404,
                'message' => 'Candidate data not found',
            ], 404);
        }

        $user = $this->karyawan ?? $request->header('user') ?? 'HRD Admin';

        $tglInterview = $request->input('tgl_interview');
        $jenisInterview = $request->input('jenis_interview', 'Online');
        $linkGmeet = $request->input('link_gmeet');
        $ruanganInterview = $request->input('ruangan_interview');

        // Deactivate previous HRD interview schedules for this candidate
        RecruitmentInterview::where('new_recruitment_id', $applicant->id)
            ->where('stage', 'hrd')
            ->update([
                'is_active' => 0,
                'status_result' => 'rescheduled',
            ]);

        // Create new active schedule record
        $interview = RecruitmentInterview::create([
            'new_recruitment_id' => $applicant->id,
            'stage' => 'hrd',
            'is_active' => 1,
            'tgl_interview' => $tglInterview,
            'jenis_interview' => $jenisInterview,
            'link_gmeet' => $jenisInterview === 'Online' ? $linkGmeet : null,
            'ruangan_interview' => $jenisInterview === 'Offline' ? $ruanganInterview : null,
            'status_result' => 'pending',
            'created_by' => $user,
            'updated_by' => $user,
        ]);

        // Send Reschedule Email & WhatsApp notifications
        try {
            $dt = Carbon::parse($tglInterview);
            $days = [
                'Monday' => 'Senin',
                'Tuesday' => 'Selasa',
                'Wednesday' => 'Rabu',
                'Thursday' => 'Kamis',
                'Friday' => 'Jumat',
                'Saturday' => 'Sabtu',
                'Sunday' => 'Minggu'
            ];
            $hariIndonesia = $days[$dt->format('l')] ?? $dt->format('l');
            $tglInter = $dt->format('d F Y');
            $jamInterview = $dt->format('H:i');

            $applicant->loadMissing(['personnelRequest', 'personalRequest']);
            $applicant->hariIndonesia = $hariIndonesia;
            $applicant->tglInter = $tglInter;
            $applicant->jam_interview = $jamInterview;
            $applicant->jam_interview_hrd = $jamInterview;
            $applicant->jenis_interview_hrd = $jenisInterview;
            $applicant->link_gmeet_hrd = $jenisInterview === 'Online' ? $linkGmeet : null;
            $applicant->alamat_cabang = $jenisInterview === 'Offline' ? $ruanganInterview : 'Online Meeting';

            if (!empty($applicant->email)) {
                $bodyEmail = GenerateMessageAtsEmail::bodyEmailApproveKandidat($applicant);
                SendEmail::where('to', $applicant->email)
                    ->where('subject', 'Reschedule Undangan Interview HRD - PT Inti Surya Laboratorium')
                    ->where('body', $bodyEmail)
                    ->where('karyawan', $user)
                    ->noReply()
                    ->where('cc', GenerateMessageAtsEmail::hrManagementCcEmails())->replyToAtsHrd()
                    ->send();
            }

            $phone = $applicant->no_telepon ?: ($applicant->no_hp ?? null);
            if (!empty($phone)) {
                $waObj = new GenerateMessageAtsWhatsapp($applicant);
                $waMessage = $waObj->PassedCandidateSelection();

                $sendWa = new SendWhatsapp($phone, $waMessage);
                $sendWa->send();
            }
        } catch (\Exception $e) {
            // Silence exception
        }

        app(AtsNotificationService::class)->hrdInterviewRescheduled($applicant);

        return response()->json([
            'status' => 200,
            'message' => 'HRD Interview rescheduled successfully and candidate notified.',
            'data' => $interview,
        ], 200);
    }

    /**
     * Approve candidate HRD Interview result — does NOT change candidate status.
     * Status will be changed to 'interview_user' only when the department/user schedules the next interview.
     */
    public function passToUser(Request $request, $id)
    {
        $applicant = NewRecruitment::with(['personalRequest'])->find($id);

        if (!$applicant) {
            return response()->json([
                'status' => 404,
                'message' => 'Candidate data not found',
            ], 404);
        }

        $user = $this->karyawan ?? $request->header('user') ?? 'HRD Admin';
        $skipProfileCompletion = RecruitmentStatusService::shouldSkipProfileCompletionOnHrdPass($applicant);
        $nextStatus = $skipProfileCompletion ? 'interview_user' : 'profile_completion';

        (new RecruitmentStatusService())->update($applicant->id, $nextStatus, Carbon::now());

        $applicant->update([
            'status'                    => $nextStatus,
            'is_approved_interview_hrd' => 1,
            'approved_interview_hrd_by' => $user,
            'approved_interview_hrd_at' => Carbon::now(),
        ]);

        // Mark HRD Interview stage result as 'passed'
        RecruitmentInterview::where('new_recruitment_id', $applicant->id)
            ->where('stage', 'hrd')
            ->where('is_active', 1)
            ->update([
                'status_result' => 'passed',
                'updated_by' => $user,
            ]);

        try {
            $this->sendHrdStageAdvanceNotifications($applicant, $user, $skipProfileCompletion, null, true);
        } catch (\Exception $e) {
            // Silence — notification/email/wa failure must not block the approval response
        }

        return response()->json([
            'status' => 200,
            'message' => $skipProfileCompletion
                ? 'HRD Interview approved. Kandidat langsung siap untuk penjadwalan Interview User (profil sudah lengkap).'
                : 'HRD Interview approved. Candidate is ready for User Interview scheduling.',
            'skipped_profile_completion' => $skipProfileCompletion,
            'data' => $applicant->fresh(),
        ], 200);
    }

    /**
     * Bypass HRD Interview evaluation — advance to profile completion with audit trail.
     * Notifications use the same templates and recipients as passToUser.
     */
    public function bypassToProfileCompletion(Request $request, $id)
    {
        if ($deny = $this->denyUnlessAllowedHrdInterviewBypass()) {
            return $deny;
        }

        $applicant = NewRecruitment::with(['personalRequest'])->find($id);

        if (!$applicant) {
            return response()->json([
                'status' => 404,
                'message' => 'Candidate data not found',
            ], 404);
        }

        if ((int) ($applicant->is_approved_interview_hrd ?? 0) === 1) {
            return response()->json([
                'status' => 422,
                'message' => 'Kandidat sudah disetujui / bypass pada tahap HRD Interview.',
            ], 422);
        }

        if ((int) ($applicant->is_rejected_kandidat ?? 0) === 1) {
            return response()->json([
                'status' => 422,
                'message' => 'Kandidat sudah ditolak dan tidak dapat di-bypass.',
            ], 422);
        }

        $reason = trim((string) ($request->input('description') ?? ''));
        $plainReason = preg_replace('/[\s\x{00A0}]+/u', ' ', html_entity_decode(strip_tags($reason), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        if (trim($plainReason) === '') {
            return response()->json([
                'status' => 422,
                'message' => 'Alasan bypass wajib diisi.',
            ], 422);
        }

        $user = trim((string) ($request->input('bypass_by') ?? ''));
        if ($user === '') {
            $user = $this->karyawan ?? $request->header('user') ?? 'HRD Admin';
        }

        $bypassAt = $request->filled('bypass_at')
            ? Carbon::parse($request->input('bypass_at'))
            : Carbon::now();

        $nextStatus = 'profile_completion';

        (new RecruitmentStatusService())->update($applicant->id, $nextStatus, $bypassAt);

        $updatePayload = [
            'status'                    => $nextStatus,
            'is_approved_interview_hrd' => 1,
            'approved_interview_hrd_by' => $user,
            'approved_interview_hrd_at' => $bypassAt,
        ];

        $bypass = is_array($applicant->bypass) ? $applicant->bypass : (json_decode($applicant->bypass ?? '{}', true) ?: []);
        $bypass['hrd_interview'] = [
            'description' => $reason,
            'by' => $user,
            'at' => $bypassAt->toDateTimeString(),
        ];
        $updatePayload['bypass'] = $bypass;

        $applicant->update($updatePayload);

        try {
            $this->sendHrdStageAdvanceNotifications($applicant, $user, false, null, true);
        } catch (\Exception $e) {
            // Silence — notification/email failure must not block the bypass response
        }

        return response()->json([
            'status'  => 200,
            'message' => 'HRD Interview bypassed. Kandidat diminta melengkapi profil (notifikasi terkirim).',
            'data'    => $applicant->fresh(),
        ], 200);
    }

    /**
     * Reject candidate during HRD Interview stage
     */
    public function reject(Request $request, $id)
    {
        $applicant = NewRecruitment::find($id);

        if (!$applicant) {
            return response()->json([
                'status' => 404,
                'message' => 'Candidate data not found',
            ], 404);
        }

        $user = $this->karyawan ?? $request->header('user') ?? 'HRD Admin';
        $reason = $request->input('alasan_reject') ?? 'Did not pass HRD Interview evaluation';

        // Update candidate status to 'rejected' with RecruitmentStatusService meta_history tracking
        (new RecruitmentStatusService())->update($applicant->id, 'rejected', Carbon::now());

        RecruitmentStatusService::markRejectedKandidat((int) $applicant->id, (string) $user, $reason, Carbon::now());

        $applicant->update([
            // 'status' => 'interview_hrd',
            'rejected_by' => $user,
            'rejected_at' => Carbon::now(),
            'alasan_reject' => $reason,
            'is_rejected_kandidat' => 1,
            'is_rejected_kandidat_by' => $user,
            'is_rejected_kandidat_at' => Carbon::now(),
        ]);

        $this->markHrdInterviewFailed((int) $applicant->id, $user, $reason);

        // Send dignified rejection email & WhatsApp
        try {
            $posisiName = $this->resolvePositionName($applicant);

            $dataArray = (object) [
                'nama_lengkap' => $applicant->nama_lengkap,
                'jenis_kelamin' => $applicant->jenis_kelamin,
                'posisi_di_lamar' => $posisiName,
                'nama_jabatan' => $posisiName,
                'alasan_reject' => $reason,
                'hrd_name' => $user,
            ];

            // if (!empty($applicant->email)) {
            //     $bodyEmail = GenerateMessageAtsEmail::bodyEmailRejectKandidat($dataArray);
            //     SendEmail::where('to', $applicant->email)
            //         ->where('subject', 'Selection Result Notification - PT Inti Surya Laboratorium')
            //         ->where('body', $bodyEmail)
            //         ->where('karyawan', $user)
            //         ->noReply()
            //         ->replyToAtsHrd()
            //         ->send();
            // }

            // $phone = $applicant->no_telepon ?: ($applicant->no_hp ?? null);
            // if (!empty($phone)) {
            //     $waObj = new GenerateMessageAtsWhatsapp($dataArray);
            //     $waMessage = $waObj->RejectedCandidateSelection();

            //     $sendWa = new SendWhatsapp($phone, $waMessage);
            //     $sendWa->send();
            // }
        } catch (\Exception $e) {
            // Silence exception
        }

        $applicant->loadMissing('personalRequest');
        app(AtsNotificationService::class)->hrdInterviewRejected(
            $applicant,
            $applicant->personalRequest
        );

        return response()->json([
            'status' => 200,
            'message' => 'Candidate application has been rejected.',
            'data' => $applicant,
        ], 200);
    }

    private function buildHrdInterviewQuery($mode, $year = null, $todayStr = null)
    {
        $todayStr = $todayStr ?: Carbon::today()->toDateString();

        return NewRecruitment::query()
            ->where('is_active', 1)
            ->where('is_rejected_kandidat', 0)
            ->whereNotNull('personnel_request_id')
            ->where('personnel_request_id', '!=', '')
            ->where(function ($q) {
                $q->where('status', 'interview_hrd')
                    ->orWhereHas('hrdInterview');
            })
            ->where('is_approved_interview_hrd', '!=', 1)
            ->where(function ($q) use ($mode, $todayStr) {
                if ($mode === 'today') {
                    $q->whereHas('hrdInterview', function ($sub) use ($todayStr) {
                        $sub->whereDate('tgl_interview', '=', $todayStr);
                    });
                    return;
                }

                if ($mode === 'upcoming') {
                    $q->where(function ($sub) use ($todayStr) {
                        $sub->whereDoesntHave('hrdInterview')
                            ->orWhereHas('hrdInterview', function ($sub2) use ($todayStr) {
                                $sub2->whereDate('tgl_interview', '>', $todayStr);
                            });
                    });
                    return;
                }

                if ($mode === 'past') {
                    $q->whereHas('hrdInterview', function ($sub) use ($todayStr) {
                        $sub->whereDate('tgl_interview', '<', $todayStr);
                    });
                    return;
                }

                // Legacy mode: upcoming_past (everything except today)
                $q->where(function ($sub) use ($todayStr) {
                    $sub->whereHas('hrdInterview', function ($sub2) use ($todayStr) {
                        $sub2->whereDate('tgl_interview', '!=', $todayStr);
                    })->orWhereDoesntHave('hrdInterview');
                });
            })
            ->when($year, function ($q) use ($year) {
                return $q->where(function ($sub) use ($year) {
                    $sub->whereYear('created_at', $year)
                        ->orWhereNull('created_at');
                });
            });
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

    /**
     * Helper to resolve TTL string
     */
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

    /**
     * Helper to extract birth year
     */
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
            } catch (\Exception $e) {}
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

    protected function isElevatedGradeForHrdInterviewBypass(): bool
    {
        $grade = strtoupper(trim((string) ($this->grade ?? '')));

        return in_array($grade, ['MANAGER', 'DIRECTOR', 'SENIOR MANAGER'], true);
    }

    /**
     * Semua grade di divisi IT Programming boleh bypass HR Interview.
     */
    protected function isItProgrammingDivisionMember(): bool
    {
        $departmentId = (int) env('ATS_IT_PROGRAMMING_DEPARTMENT_ID', 0);
        if ($departmentId > 0 && (int) $this->department === $departmentId) {
            return true;
        }

        if (!$this->user_id) {
            return false;
        }

        $employee = MasterKaryawan::query()
            ->where('id', $this->user_id)
            ->first(['department', 'id_department']);

        if (!$employee) {
            return false;
        }

        $deptLabel = strtoupper(trim((string) ($employee->department ?? '')));
        if ($this->isItProgrammingDivisionName($deptLabel)) {
            return true;
        }

        $divisiName = MasterDivisi::query()
            ->where('id', $employee->id_department)
            ->value('nama_divisi');

        return $this->isItProgrammingDivisionName((string) $divisiName);
    }

    protected function canPerformHrdInterviewBypass(): bool
    {
        return $this->isElevatedGradeForHrdInterviewBypass();
    }

    protected function isItProgrammingDivisionName(string $name): bool
    {
        $normalized = strtoupper(trim($name));

        if ($normalized === '') {
            return false;
        }

        if (in_array($normalized, ['IT SUPPORT & PROGRAMMING', 'IT PROGRAMMING'], true)) {
            return true;
        }

        return strpos($normalized, 'IT') !== false && strpos($normalized, 'PROGRAMMING') !== false;
    }

    protected function denyUnlessAllowedHrdInterviewBypass()
    {
        if ($this->canPerformHrdInterviewBypass()) {
            return null;
        }

        return response()->json([
            'status'  => 403,
            'message' => 'Bypass HR Interview hanya untuk divisi IT Programming (semua grade) atau grade Manager / Senior Manager / Director.',
        ], 403);
    }

    /**
     * Shared notifications after HRD pass or bypass (same email templates as passToUser).
     *
     * @param string|null $redirectAllEmailTo When set, PR creator & candidate emails go here (no WhatsApp if false).
     */
    private function sendHrdStageAdvanceNotifications(
        NewRecruitment $applicant,
        string $user,
        bool $skipProfileCompletion,
        ?string $redirectAllEmailTo,
        bool $sendWhatsapp
    ): void {
        $applicant->loadMissing('personalRequest');
        $posisiName  = $this->resolvePositionName($applicant);
        $noRequest   = $applicant->personalRequest->no_request ?? '-';
        $prCreatedBy = $applicant->personalRequest->created_by ?? null;

        if ($prCreatedBy) {
            $mk = DB::table('master_karyawan')
                ->where('nama_lengkap', $prCreatedBy)
                ->first();

            app(AtsNotificationService::class)->hrdInterviewPassed(
                $applicant,
                $applicant->personalRequest
            );

            $creatorEmail = $redirectAllEmailTo ?: (($mk && !empty($mk->email)) ? $mk->email : null);
            if ($creatorEmail) {
                $bodyEmail = GenerateMessageAtsEmail::bodyEmailHrdApprovalNotifUser((object) [
                    'nama_user'     => $prCreatedBy,
                    'nama_kandidat' => $applicant->nama_lengkap,
                    'posisi'        => $posisiName,
                    'no_request'    => $noRequest,
                    'approved_by'   => $user,
                    'approved_at'   => Carbon::now()->format('d M Y, H:i') . ' WIB',
                ]);

                SendEmail::where('to', $creatorEmail)
                    ->where('subject', "HRD Interview Approval — {$applicant->nama_lengkap} ({$posisiName})")
                    ->where('body', $bodyEmail)
                    ->where('karyawan', $user)
                    ->noReply()
                    ->send();
            }
        }

        if (!$skipProfileCompletion) {
            $token = $applicant->token ?? '';
            $baseUrl = rtrim(env('PORTALV4', 'https://portal.intilab.com'), '/');
            $profileUrl = "{$baseUrl}/public/recruitment/complete-profile/" . rawurlencode($token);

            $candidateDataObj = (object) [
                'id'                    => $applicant->id,
                'nama_lengkap'          => $applicant->nama_lengkap,
                'jenis_kelamin'         => $applicant->jenis_kelamin,
                'posisi_di_lamar'       => $posisiName,
                'nama_jabatan'          => $posisiName,
                'link_complete_profile' => $profileUrl,
            ];

            $candidateEmail = $redirectAllEmailTo ?: ($applicant->email ?? null);
            if (!empty($candidateEmail)) {
                $bodyCandidateEmail = GenerateMessageAtsEmail::bodyEmailCompleteProfileCandidate($candidateDataObj);
                SendEmail::where('to', $candidateEmail)
                    ->where('subject', 'Permintaan Kelengkapan Data Diri - PT Inti Surya Laboratorium')
                    ->where('body', $bodyCandidateEmail)
                    ->where('karyawan', $user)
                    ->noReply()
                    ->where('cc', GenerateMessageAtsEmail::hrManagementCcEmails())->replyToAtsHrd()
                    ->send();
            }

            if ($sendWhatsapp && !$redirectAllEmailTo) {
                $candidatePhone = $applicant->no_telepon ?? $applicant->no_hp ?? $applicant->no_whatsapp ?? null;
                if (!empty($candidatePhone)) {
                    $genWa = new GenerateMessageAtsWhatsapp($candidateDataObj);
                    $waMessage = $genWa->CompleteProfileCandidate();

                    $sendWa = new SendWhatsapp($candidatePhone, $waMessage);
                    $sendWa->send();
                }
            }
        }
    }

    /**
     * Helper to resolve applicant position title safely in PHP 7.4
     */
    private function resolvePositionName($applicant)
    {
        if (!$applicant) {
            return 'Applied Position';
        }

        $pos = null;
        $pr = $applicant->personalRequest ?? null;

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

        return $pos ?: 'Applied Position';
    }

    /**
     * Get interview history list for candidate
     */
    public function getHistory(Request $request, $id)
    {
        $applicant = NewRecruitment::with(['hrdInterviewHistories'])->find($id);

        if (!$applicant) {
            return response()->json([
                'status' => 404,
                'message' => 'Candidate data not found',
            ], 404);
        }

        return response()->json([
            'status' => 200,
            'message' => 'Interview history fetched successfully',
            'data' => [
                'candidate' => $applicant,
                'histories' => $applicant->hrdInterviewHistories,
            ],
        ], 200);
    }

    private function markHrdInterviewFailed(int $recruitmentId, string $user, string $reason): void
    {
        $payload = [
            'status_result' => 'failed',
            'catatan_interview' => $reason,
            'updated_by' => $user,
        ];

        $updated = RecruitmentInterview::where('new_recruitment_id', $recruitmentId)
            ->where('stage', 'hrd')
            ->where('is_active', 1)
            ->update($payload);

        if ($updated > 0) {
            return;
        }

        $interview = RecruitmentInterview::where('new_recruitment_id', $recruitmentId)
            ->where('stage', 'hrd')
            ->whereNotIn('status_result', ['failed', 'gagal', 'passed'])
            ->orderByDesc('id')
            ->first();

        if ($interview) {
            $interview->update($payload);
        }
    }
}
