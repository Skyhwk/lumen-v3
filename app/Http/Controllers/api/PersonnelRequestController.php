<?php

namespace App\Http\Controllers\api;

use Illuminate\Http\Request;
use App\Http\Controllers\Controller;
use App\Models\{PersonnelRequest,NewRecruitment,MasterKaryawan,MasterDivisi,MasterJabatan,MasterCabang,RecruitmentInterview,Question,DecisionSalary};
use App\Services\SallaryOfferService;
use App\Services\GenerateAssessmentDocumentService;
use App\Services\CandidateDocumentAttachmentService;
use App\Services\RecruitmentDecisionActionTelegramService;
use App\Services\{GetBawahanAll,GetAtasan,GenerateMessageAtsEmail,SendEmail,GenerateToken,GenerateMessageAtsWhatsapp,SendWhatsapp,RecruitmentPictureService,AtsNotificationService,UserAssessmentCategoryService,RecruitmentStatusService,RequesterSalaryApprovalService,RecruitmentManagerAccess};
use App\Http\Controllers\api\Concerns\BuildsCandidateAssessmentPreview;
use App\Helpers\ShioElemenHelper;
use Yajra\Datatables\Datatables;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Carbon\Carbon;
Carbon::setLocale('id');
class PersonnelRequestController extends Controller
{
    use BuildsCandidateAssessmentPreview;

    public function candidatePreview(Request $request)
    {
        $id = $request->input('id');
        if (!$id) {
            return response()->json(['message' => 'ID request tidak ditemukan'], 400);
        }

        $personnelRequest = $this->ownedPersonnelRequestQuery()
            ->with(['detailPosisi', 'detailDivisi', 'masterJabatan', 'masterDivisi'])
            ->withCount(['newRecruitments as total_pelamar' => function ($query) {
                $query->where('is_active', 1);
            }])
            ->find($id);

        if (!$personnelRequest) {
            return response()->json(['message' => 'Data personel request tidak ditemukan'], 404);
        }

        $candidates = NewRecruitment::with(['hrdInterview', 'userInterview'])
            ->where('personnel_request_id', $id)
            ->where('is_active', 1)
            ->orderByDesc('created_at')
            ->get()
            ->filter(function ($candidate) {
                return !RecruitmentStatusService::isRejectedKandidat($candidate);
            })
            ->values();

        $statusCounts = $candidates
            ->groupBy(function ($candidate) {
                return strtolower((string) $candidate->status);
            })
            ->map(function ($group) {
                return $group->count();
            })
            ->toArray();

        $pictureService = app(RecruitmentPictureService::class);

        $candidateItems = $candidates->map(function ($candidate) use ($pictureService) {
            return $this->formatCandidatePreviewItem($candidate, $pictureService);
        })->values();

        $posisiName = optional($personnelRequest->detailPosisi)->nama_jabatan 
            ?: (optional($personnelRequest->masterJabatan)->nama_jabatan ?: $personnelRequest->posisi);
        $divisiName = optional($personnelRequest->detailDivisi)->nama_divisi 
            ?: (optional($personnelRequest->masterDivisi)->nama_divisi ?: ($personnelRequest->divisi_alias ?: $personnelRequest->divisi));

        return response()->json([
            'status' => 'success',
            'data' => [
                'request' => [
                    'id' => $personnelRequest->id,
                    'no_request' => $personnelRequest->no_request,
                    'posisi' => $posisiName,
                    'divisi' => $divisiName,
                    'jumlah_personal' => (int) $personnelRequest->jumlah_personal,
                    'divisi_alias' => $personnelRequest->divisi_alias,
                    'minimum_matching' => $personnelRequest->minimum_matching,
                    'published_at' => $personnelRequest->published_at,
                    'published_by' => $personnelRequest->published_by,
                    'is_approve' => (int) $personnelRequest->is_approve,
                    'is_reject' => (int) $personnelRequest->is_reject,
                    'is_publish' => (int) $personnelRequest->is_publish,
                    'total_pelamar' => (int) ($personnelRequest->total_pelamar ?? $candidates->count()),
                ],
                'summary' => [
                    'total_pelamar' => $candidates->count(),
                    'assessment' => (int) ($statusCounts['assessment'] ?? 0),
                    'screening' => (int) ($statusCounts['screening'] ?? 0),
                    'interview_hrd' => (int) ($statusCounts['interview_hrd'] ?? 0),
                    'profile_completion' => (int) ($statusCounts['profile_completion'] ?? 0),
                    'interview_user' => (int) ($statusCounts['interview_user'] ?? 0),
                    'management_decision' => (int) ($statusCounts['management_decision'] ?? 0),
                    'salary_offer' => (int) (($statusCounts['internal_sallary_offer'] ?? 0) + ($statusCounts['salary_offer'] ?? 0) + ($statusCounts['sallary_offer'] ?? 0) + ($statusCounts['approved'] ?? 0)),
                    'hired' => (int) ($statusCounts['hired'] ?? 0),
                    'rejected' => (int) ($statusCounts['rejected'] ?? 0),
                ],
                'candidates' => $candidateItems,
            ],
        ], 200);
    }

    /**
     * Generate auto-increment no_request
     * Format: YYYYXXXX (e.g. 20260001)
     */
    private function generateNoRequest(): string
    {
        $microtime = str_replace('.', '', (string) microtime(true));

        return $microtime;
    }

    private function nullableValue($value)
    {
        return ($value === '' || $value === null) ? null : $value;
    }

    private function nullableInt($value)
    {
        if ($value === '' || $value === null) {
            return null;
        }

        return (int) $value;
    }

    private function normalizeAssessmentCategoryConfigs($value): array
    {
        if ($value === '' || $value === null) {
            return [];
        }

        $raw = is_string($value) ? json_decode($value, true) : $value;
        if (!is_array($raw)) {
            if (is_numeric($raw)) {
                $raw = [(int) $raw];
            } else {
                return [];
            }
        }

        $configs = [];
        foreach ($raw as $item) {
            if (is_array($item) && isset($item['id'])) {
                $hasTimeLimit = $this->parseFormBoolean($item['has_time_limit'] ?? false);
                $config = [
                    'id' => (int) $item['id'],
                    'name' => trim((string) ($item['name'] ?? '')),
                    'question_count' => max(1, (int) ($item['question_count'] ?? 1)),
                    'duration_minutes' => $hasTimeLimit ? max(1, (int) ($item['duration_minutes'] ?? 30)) : 0,
                    'has_time_limit' => $hasTimeLimit,
                    'nilai_minimum' => max(0, (int) ($item['nilai_minimum'] ?? 0)),
                ];
                if (($item['type'] ?? $item['question_scope'] ?? '') === 'hr') {
                    $config['type'] = 'hr';
                }
                $configs[] = $config;
            } elseif (is_numeric($item)) {
                $configs[] = [
                    'id' => (int) $item,
                    'name' => '',
                    'question_count' => 10,
                    'duration_minutes' => 0,
                    'has_time_limit' => false,
                    'nilai_minimum' => 0,
                ];
            }
        }

        return $configs;
    }

    private function enrichAssessmentCategoryConfigs(array $configs): array
    {
        foreach ($configs as &$config) {
            $category = \App\Models\QuestionCategory::find($config['id']);
            if ($category && $config['name'] === '') {
                $config['name'] = (string) $category->name;
            }

            if (!$config['has_time_limit']) {
                $config['duration_minutes'] = 0;
            }
        }
        unset($config);

        return $configs;
    }

    private function legacyUserAssessmentFieldsFromConfigs(array $configs): array
    {
        if (empty($configs)) {
            return [
                'user_assessment_question_count' => null,
                'user_assessment_has_time_limit' => false,
                'user_assessment_duration_minutes' => null,
            ];
        }

        $totalQuestions = array_sum(array_column($configs, 'question_count'));
        $hasTimeLimit = collect($configs)->contains(fn ($config) => !empty($config['has_time_limit']));
        $maxDuration = collect($configs)
            ->filter(fn ($config) => !empty($config['has_time_limit']))
            ->max('duration_minutes');

        return [
            'user_assessment_question_count' => (int) $totalQuestions,
            'user_assessment_has_time_limit' => $hasTimeLimit,
            'user_assessment_duration_minutes' => $hasTimeLimit ? (int) ($maxDuration ?: 0) : null,
        ];
    }

    private function normalizeAssessmentCategoryIds($value): array
    {
        return array_values(array_unique(array_map(
            fn ($config) => (int) $config['id'],
            $this->normalizeAssessmentCategoryConfigs($value)
        )));
    }

    private function assessmentCategoryPayload($value): ?array
    {
        $configs = $this->normalizeAssessmentCategoryConfigs($value);

        return empty($configs) ? null : $this->enrichAssessmentCategoryConfigs($configs);
    }

    private function validatedHrAssessmentCategoryPayload(Request $request): ?array
    {
        $configs = array_values(array_filter(
            $this->normalizeAssessmentCategoryConfigs($request->input('assesment_question_category')),
            fn ($config) => ($config['type'] ?? '') === 'hr'
        ));
        if (!$configs) {
            return [];
        }

        foreach ($configs as $config) {
            $category = \App\Models\QuestionCategory::query()
                ->where('id', $config['id'])
                ->where('category_scope', 'hr')
                ->where('is_active', true)
                ->where('is_show', 1)
                ->first();

            if (!$category) {
                abort(422, 'Kategori soal HR tidak valid.');
            }

            $categoryName = strtoupper(trim((string) $category->name));
            $isPsychometric = in_array($categoryName, ['DISC', 'KOSTICK PAPI', 'PAPI KOSTICK'], true);

            if (!$isPsychometric) {
                $availableQuestions = \App\Models\Question::query()
                    ->where('question_category_id', $category->id)
                    ->where('question_scope', 'hr')
                    ->where('status', '!=', 'retired')
                    ->where('is_active', 1)
                    ->count();

                if ($availableQuestions < 1) {
                    abort(422, 'Kategori "' . $category->name . '" belum memiliki soal HR aktif.');
                }

                if ((int) $config['question_count'] > $availableQuestions) {
                    abort(422, 'Jumlah soal kategori "' . $category->name . '" tidak boleh melebihi soal tersedia (' . $availableQuestions . ' soal).');
                }
            }

            if (!empty($config['has_time_limit']) && (int) $config['duration_minutes'] < 1) {
                abort(422, 'Durasi test HR kategori "' . $category->name . '" wajib diisi minimal 1 menit apabila batas waktu aktif.');
            }
        }

        return $configs;
    }

    private function combinedAssessmentCategoryPayload(Request $request): array
    {
        $userConfigs = array_values(array_filter(
            $this->normalizeAssessmentCategoryConfigs($request->input('assesment_question_category')),
            fn ($config) => ($config['type'] ?? '') !== 'hr'
        ));

        return array_merge(
            $this->enrichAssessmentCategoryConfigs($userConfigs),
            $this->enrichAssessmentCategoryConfigs($this->validatedHrAssessmentCategoryPayload($request))
        );
    }

    private function ownedPersonnelRequestQuery()
    {
        // Dapatkan semua ID bawahan (termasuk diri sendiri)
        $allowedIds = $this->getAllowedEmployeeIds();

        // Cari nama_lengkap dari semua ID tersebut karena field created_by menggunakan nama_lengkap
        $allowedNames = \App\Models\MasterKaryawan::whereIn('id', $allowedIds)
            ->pluck('nama_lengkap')
            ->toArray();

        return PersonnelRequest::query()
            ->whereIn('created_by', $allowedNames)
            ->where(function($q) {
                $q->whereNull('is_active')->orWhere('is_active', '!=', 0);
            });
    }

    private function findOwnedPersonnelRequest($id)
    {
        return $this->ownedPersonnelRequestQuery()->find($id);
    }

    private function findOwnedRecruitment($newRecruitmentId)
    {
        return NewRecruitment::query()
            ->where('id', $newRecruitmentId)
            // ->whereHas('personnelRequest', function ($query) {
            //     $query->where('created_by', $this->karyawan);
            // })
            ->first();
    }

    private function parseFormBoolean($value, bool $default = false): bool
    {
        if ($value === null || $value === '') {
            return $default;
        }

        if (is_bool($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value === 1;
        }

        $normalized = strtolower(trim((string) $value));

        if (in_array($normalized, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }

        if (in_array($normalized, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return filter_var($normalized, FILTER_VALIDATE_BOOLEAN);
    }

    private function getEffectiveKaryawanName()
    {
        $isDevMode = env('APP_ENV') !== 'production' && env('DEV_BYPASS_USER_ID') !== null;
        $devUserId = env('DEV_BYPASS_USER_ID');
        
        if ($isDevMode && $devUserId) {
            $devKaryawan = \App\Models\MasterKaryawan::where('id', $devUserId)->first();
            if ($devKaryawan) {
                return $devKaryawan->nama_lengkap;
            }
        }
        return $this->karyawan;
    }

    private function validatedUserAssessmentFlag(Request $request): int
    {
        return $this->parseFormBoolean($request->input('use_user_assessment'), false) ? 1 : 0;
    }

    private function managerHierarchyNames(): array
    {
        $allowedIds = $this->getAllowedEmployeeIds();
        $allowedNames = \App\Models\MasterKaryawan::whereIn('id', $allowedIds)
            ->pluck('nama_lengkap')
            ->toArray();
        $allowedNames[] = $this->getEffectiveKaryawanName();
        return array_unique($allowedNames);
    }

    private function syncUserAssessmentCategoryConfig(Request $request): void{
        $useAssessment = $this->parseFormBoolean($request->input('use_user_assessment'), false);
        if (!$useAssessment) {
            return;
        }

        $configs = array_values(array_filter(
            $this->normalizeAssessmentCategoryConfigs($request->input('assesment_question_category')),
            fn ($config) => ($config['type'] ?? '') !== 'hr'
        ));
        if (empty($configs)) {
            abort(422, 'Kategori soal wajib dipilih apabila tes teknis diaktifkan.');
        }

        $allowedNames = $this->managerHierarchyNames();
        if ($this->isRecruitmentManager() && (int) $request->input('divisi') > 0) {
            $allowedNames = RecruitmentManagerAccess::namesInDivisi((int) $request->input('divisi'));
        }

        foreach ($configs as $config) {
            $categoryId = (int) $config['id'];
            $questionCount = (int) $config['question_count'];
            $hasTimeLimit = !empty($config['has_time_limit']);
            $durationMinutes = $hasTimeLimit ? (int) ($config['duration_minutes'] ?? 0) : 0;

            if ($questionCount < 1) {
                abort(422, 'Jumlah soal test user wajib diisi minimal 1.');
            }

            $category = \App\Models\QuestionCategory::where('id', $categoryId)
                ->where(function ($query) use ($allowedNames) {
                    $query->whereIn('owner_karyawan', $allowedNames)
                          ->orWhereIn('assigned_manager', $allowedNames);
                })
                ->first();

            if (!$category) {
                abort(422, 'Kategori soal tidak valid atau Anda tidak memiliki akses.');
            }

            $availableQuestions = Question::query()
                ->where('question_category_id', $categoryId)
                ->where('question_scope', 'manager')
                ->where('status', 'active')
                ->where('is_active', 1)
                ->where('question_type', 'single_choice')
                ->count();

            if ($availableQuestions < 1) {
                abort(422, 'Bank Soal User Anda belum memiliki soal aktif. Silakan tambahkan soal terlebih dahulu.');
            }

            if ($questionCount > $availableQuestions) {
                $label = $config['name'] ?: $category->name;
                abort(422, 'Jumlah soal kategori "' . $label . '" tidak boleh melebihi soal tersedia (' . $availableQuestions . ' soal).');
            }

            if ($hasTimeLimit && $durationMinutes < 1) {
                $label = $config['name'] ?: $category->name;
                abort(422, 'Durasi test user kategori "' . $label . '" wajib diisi minimal 1 menit apabila batas waktu aktif.');
            }

            $category->update([
                'question_count' => $questionCount,
                'has_time_limit' => $hasTimeLimit,
                'duration_minutes' => $hasTimeLimit ? $durationMinutes : 0,
            ]);
        }
    }

    public function getUserAssessmentCategoryConfig()
    {
        $service = app(UserAssessmentCategoryService::class);
        $category = $service->findOwnerCategory((string) $this->karyawan);
        $config = $service->toConfigObject($category);

        return response()->json([
            'success' => true,
            'data' => $config ? [
                'question_count' => (int) $config->question_count,
                'has_time_limit' => (bool) $config->has_time_limit,
                'duration_minutes' => (int) $config->duration_minutes,
            ] : null,
        ], 200);
    }

    /**
     * Request dianggap selesai jika jumlah terpenuhi (hired + sudah migrasi/training) memenuhi kebutuhan.
     */
    private function isPersonnelRequestFulfilled($row): bool
    {
        $required = (int) ($row->jumlah_personal ?? 0);
        if ($required <= 0) {
            return false;
        }

        $totalHired = (int) ($row->total_hired ?? 0);

        return $totalHired >= $required;
    }

    private function applyCompletionFilter($query, ?string $filter)
    {
        if (!$filter || !in_array($filter, ['on_progress', 'completed'], true)) {
            return $query;
        }

        $query->where('is_reject', '!=', 1);

        if (Schema::hasColumn('personnel_requests', 'is_completed')) {
            if ($filter === 'completed') {
                $query->where('is_completed', 1);
            } else {
                $query->where(function ($q) {
                    $q->whereNull('is_completed')
                        ->orWhere('is_completed', '!=', 1);
                });
            }

            return $query;
        }

        $hiredSub = '(SELECT COUNT(*) FROM new_recruitment nr WHERE nr.personnel_request_id = personnel_requests.id AND LOWER(TRIM(COALESCE(nr.status, \'\'))) IN (\'hired\', \'training\', \'completed\'))';
        $pelamarSub = '(SELECT COUNT(*) FROM new_recruitment nr WHERE nr.personnel_request_id = personnel_requests.id)';

        if ($filter === 'completed') {
            $query->where('is_approve', 1)
                ->where('jumlah_personal', '>', 0)
                ->whereRaw("{$pelamarSub} >= personnel_requests.jumlah_personal")
                ->whereRaw("{$hiredSub} >= personnel_requests.jumlah_personal");
        } else {
            $query->where(function ($q) use ($hiredSub, $pelamarSub) {
                $q->where('is_approve', 0)
                    ->orWhere(function ($q2) use ($hiredSub, $pelamarSub) {
                        $q2->where('is_approve', 1)
                            ->where(function ($q3) use ($hiredSub, $pelamarSub) {
                                $q3->where('jumlah_personal', '<=', 0)
                                    ->orWhereRaw("{$pelamarSub} < personnel_requests.jumlah_personal")
                                    ->orWhereRaw("{$hiredSub} < personnel_requests.jumlah_personal");
                            });
                    });
            });
        }

        return $query;
    }

    private function candidateActionCategoryConstants(): array
    {
        return [
            'shortlisted' => [
                'assessment',
                'screening',
                'approved',
                'interview_hrd',
                'profile_completion',
                'interview_user',
            ],
            'excluded_shortlisted' => [
                'management_decision',
                'internal_sallary_offer',
                'salary_offer',
                'sallary_offer',
                'hired',
                'rejected',
                'finance_review',
                'training',
            ],
            'terminal' => ['rejected', 'void', 'hired', 'selesai', 'pr_rejected'],
        ];
    }

    private function isCandidateTerminalStatus($row, string $status): bool
    {
        $constants = $this->candidateActionCategoryConstants();

        return in_array($status, $constants['terminal'], true)
            || (int) ($row->is_rejected_kandidat ?? 0) === 1;
    }

    private function isReadyToScheduleUserInterview(string $status, bool $profileDone, $userInterview): bool
    {
        return !($userInterview && $userInterview->id)
            && ($status === 'interview_user' || ($status === 'profile_completion' && $profileDone));
    }

    private function belongsToShortlistedCandidate($row, string $status): bool
    {
        $constants = $this->candidateActionCategoryConstants();

        return in_array($status, $constants['shortlisted'], true)
            && !in_array($status, $constants['excluded_shortlisted'], true)
            && !$this->isCandidateTerminalStatus($row, $status);
    }

    private function isUserInterviewDecisionPending($row, $userInterview): bool
    {
        if (!$userInterview || !$userInterview->id) {
            return false;
        }

        $approved = $row->is_approve_interview_user ?? 0;

        return !($approved === 1 || $approved === true || $approved === '1');
    }

    private function resolveCandidateActionCategory($row): ?string
    {
        $status = strtolower(trim((string) ($row->status ?? '')));
        $userInterview = $row->userInterview ?? null;
        $profileDone = $row->candidateProfile !== null;

        $intDateStr = '';
        if ($userInterview && !empty($userInterview->tgl_interview)) {
            try {
                $intDateStr = Carbon::parse($userInterview->tgl_interview)->format('Y-m-d');
            } catch (\Throwable $e) {
                $intDateStr = '';
            }
        }

        $todayStr = Carbon::today()->format('Y-m-d');

        if ($this->isUserInterviewDecisionPending($row, $userInterview)) {
            if ($intDateStr === $todayStr) {
                return 'today_scheduled';
            }

            if ($intDateStr > $todayStr) {
                return 'scheduled';
            }

            return 'overdue';
        }

        if ($this->isReadyToScheduleUserInterview($status, $profileDone, $userInterview)) {
            return 'unscheduled';
        }

        if ($this->belongsToShortlistedCandidate($row, $status)) {
            return 'shortlisted';
        }

        return null;
    }

    private function scopeExcludeRejectedKandidat($query)
    {
        return $query->whereRaw('COALESCE(is_rejected_kandidat, 0) = 0');
    }

    private function ownedCandidateBaseQuery()
    {
        $ownedRequestIds = $this->ownedPersonnelRequestQuery()->pluck('id');

        return NewRecruitment::query()
            ->with([
                'personnelRequest.detailCabang',
                'personnelRequest.detailDivisi',
                'personnelRequest.detailPosisi',
                'userInterview',
                'hrdInterview',
                'candidateProfile',
            ])
            ->where('is_active', 1)
            ->where('is_rejected_kandidat', 0)
            ->whereIn('personnel_request_id', $ownedRequestIds->isEmpty() ? [-1] : $ownedRequestIds);
    }

    private function approvedCandidatePipelineStatuses(): array
    {
        return [
            'management_decision',
            'internal_sallary_offer',
            'salary_offer',
            'sallary_offer',
            'finance_review',
            'waiting_approve_finance',
            'approved',
            'selesai',
        ];
    }

    private function resolveApprovedCandidateIds(): array
    {
        return $this->scopeExcludeRejectedKandidat(
            $this->ownedCandidateBaseQuery()
                ->whereIn('status', $this->approvedCandidatePipelineStatuses())
        )
            ->orderByDesc('id')
            ->pluck('id')
            ->values()
            ->all();
    }

    private function candidateStatusDisplayLabel($row): string
    {
        return RecruitmentStatusService::resolveApprovedCandidateUserStatusLabel($row);
    }

    private function resolveCandidateActionIds(?string $category): array
    {
        if (!$category) {
            return [];
        }

        if ($category === 'salary_approval') {
            return $this->resolveSalaryApprovalIds();
        }

        if ($category === 'approved_candidate') {
            return $this->resolveApprovedCandidateIds();
        }

        return $this->ownedCandidateBaseQuery()
            ->orderByDesc('id')
            ->get()
            ->filter(function ($row) use ($category) {
                return $this->resolveCandidateActionCategory($row) === $category;
            })
            ->pluck('id')
            ->values()
            ->all();
    }

    private function resolveSalaryApprovalIds(): array
    {
        $ownedRequestIds = $this->ownedPersonnelRequestQuery()->pluck('id');
        if ($ownedRequestIds->isEmpty()) {
            return [];
        }

        // pending / rejected / approved (approved stay sampai HRD kirim offering ke kandidat)
        $openDecisions = DecisionSalary::query()
            ->whereIn('personnel_request_id', $ownedRequestIds)
            ->whereHas('sallaryOffer', function ($query) {
                $query->where('is_active', true)->whereIn('requester_salary_status', [
                    RequesterSalaryApprovalService::STATUS_PENDING,
                    RequesterSalaryApprovalService::STATUS_REJECTED,
                    RequesterSalaryApprovalService::STATUS_APPROVED,
                ]);
            })
            ->whereIn('decision', [
                DecisionSalary::DECISION_PENDING,
                DecisionSalary::DECISION_REJECTED,
                DecisionSalary::DECISION_NEGOTIATED,
                DecisionSalary::DECISION_APPROVED,
            ])
            ->whereIn('id', function ($q) {
                $q->selectRaw('MAX(id)')
                    ->from('decision_salary')
                    ->whereIn('decision', [
                        DecisionSalary::DECISION_PENDING,
                        DecisionSalary::DECISION_REJECTED,
                        DecisionSalary::DECISION_NEGOTIATED,
                        DecisionSalary::DECISION_APPROVED,
                    ])
                    ->groupBy('new_recruitment_id');
            })
            ->orderByDesc('id')
            ->get(['id', 'new_recruitment_id', 'decision', 'decided_at']);

        if ($openDecisions->isEmpty()) {
            return [];
        }

        $recruitments = NewRecruitment::query()
            ->whereIn('id', $openDecisions->pluck('new_recruitment_id')->unique()->values())
            ->get(['id', 'meta_history'])
            ->keyBy('id');

        return $openDecisions
            ->filter(function ($decision) use ($recruitments) {
                if (in_array($decision->decision, [
                    DecisionSalary::DECISION_PENDING,
                    DecisionSalary::DECISION_REJECTED,
                ], true)) {
                    return true;
                }

                // approved: hilang dari tab setelah HRD approve & kirim offering ke kandidat
                $row = $recruitments->get($decision->new_recruitment_id);
                if (!$row) {
                    return true;
                }

                return !$this->hasCandidateOfferingSentAfterDecision($row, $decision->decided_at);
            })
            ->pluck('new_recruitment_id')
            ->unique()
            ->values()
            ->all();
    }

    private function hasCandidateOfferingSentAfterDecision($recruitment, $decidedAt): bool
    {
        $history = RecruitmentStatusService::parseMetaHistory($recruitment);
        if (empty($history)) {
            return false;
        }

        $cutoff = null;
        if ($decidedAt) {
            try {
                $cutoff = Carbon::parse($decidedAt);
            } catch (\Throwable $e) {
                $cutoff = null;
            }
        }

        foreach (array_reverse($history) as $entry) {
            if ((string) ($entry['status'] ?? '') !== 'candidate_offering_sent') {
                continue;
            }

            if (!$cutoff) {
                return true;
            }

            $at = $entry['at'] ?? null;
            if (!$at) {
                return true;
            }

            try {
                if (Carbon::parse($at)->greaterThanOrEqualTo($cutoff)) {
                    return true;
                }
            } catch (\Throwable $e) {
                return true;
            }
        }

        return false;
    }

    /**
     * Tab counts untuk Personnel Request user view
     */
    public function tabCounts()
    {
        try {
            $onProgress = $this->applyCompletionFilter(
                $this->ownedPersonnelRequestQuery(),
                'on_progress'
            )->count();

            $completed = $this->applyCompletionFilter(
                $this->ownedPersonnelRequestQuery(),
                'completed'
            )->count();

            $candidateCounts = [
                'shortlisted' => 0,
                'unscheduled' => 0,
                'scheduled' => 0,
                'today_scheduled' => 0,
                'overdue' => 0,
                'salary_approval' => count($this->resolveSalaryApprovalIds()),
                'approved_candidate' => count($this->resolveApprovedCandidateIds()),
            ];

            $this->ownedCandidateBaseQuery()
                ->orderByDesc('id')
                ->get()
                ->each(function ($row) use (&$candidateCounts) {
                    $category = $this->resolveCandidateActionCategory($row);
                    if ($category && isset($candidateCounts[$category]) && $category !== 'salary_approval') {
                        $candidateCounts[$category]++;
                    }
                });

            return response()->json([
                'data' => array_merge([
                    'on_progress' => $onProgress,
                    'completed' => $completed,
                ], $candidateCounts),
            ], 200);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * DataTables kandidat yang perlu tindakan user (pengganti Kanban)
     */
    public function candidateActionIndex(Request $request)
    {
        try {
            $category = $request->input('action_category');
            $allowed = ['shortlisted', 'unscheduled', 'scheduled', 'today_scheduled', 'overdue', 'salary_approval', 'approved_candidate'];
            if (!in_array($category, $allowed, true)) {
                return response()->json(['message' => 'Kategori tindakan kandidat tidak valid.'], 422);
            }

            $ids = $this->resolveCandidateActionIds($category);

            $data = NewRecruitment::query()
                ->with([
                    'personnelRequest.detailCabang',
                    'personnelRequest.detailDivisi',
                    'personnelRequest.detailPosisi',
                    'userInterview',
                    'hrdInterview',
                    'candidateProfile',
                    'sallaryOffer',
                    'candidateDataOffer',
                    'pendingDecisionSalary',
                    'openDecisionSalary',
                ])
                ->where('is_rejected_kandidat', 0)
                ->whereIn('id', $ids ?: [-1]);

            if ($category === 'approved_candidate') {
                $this->scopeExcludeRejectedKandidat($data);
                $data->whereNotIn('status', ['hired', 'training']);
            }

            $data->orderByDesc('id');

            return Datatables::of($data)
                ->addColumn('no_request', function ($row) {
                    return optional($row->personnelRequest)->no_request ?? '-';
                })
                ->addColumn('posisi_divisi', function ($row) {
                    $pr = $row->personnelRequest;
                    $posisi = optional($pr->detailPosisi)->nama_jabatan ?? $pr->posisi ?? '-';
                    $divisi = optional($pr->detailDivisi)->nama_divisi ?? $pr->divisi ?? '-';

                    return "{$posisi}|||{$divisi}";
                })
                ->addColumn('has_completed_profile', function ($row) {
                    return $row->candidateProfile !== null;
                })
                ->addColumn('interview_schedule', function ($row) {
                    return optional($row->userInterview)->tgl_interview;
                })
                ->addColumn('action_category', function ($row) use ($category) {
                    if ($category === 'salary_approval') {
                        return 'salary_approval';
                    }
                    if ($category === 'approved_candidate') {
                        return 'approved_candidate';
                    }

                    return $this->resolveCandidateActionCategory($row);
                })
                ->addColumn('status_display', function ($row) {
                    return $this->candidateStatusDisplayLabel($row);
                })
                ->addColumn('pipeline_status_label', function ($row) {
                    $pipeline = RecruitmentStatusService::resolvePipelineStatus($row);

                    return $pipeline['label'] ?? null;
                })
                ->addColumn('decision_salary_id', function ($row) {
                    return optional($row->openDecisionSalary)->id
                        ?? optional($row->pendingDecisionSalary)->id;
                })
                ->addColumn('decision_salary_decision', function ($row) {
                    return optional($row->openDecisionSalary)->decision
                        ?? optional($row->pendingDecisionSalary)->decision;
                })
                ->addColumn('user_amount', function ($row) {
                    return optional($row->openDecisionSalary)->user_amount
                        ?? optional($row->pendingDecisionSalary)->user_amount
                        ?? optional($row->sallaryOffer)->sallary_offer_user
                        ?? 0;
                })
                ->addColumn('tunjangan_gaji_user', function ($row) {
                    return optional($row->sallaryOffer)->tunjangan_gaji_user ?? 0;
                })
                ->addColumn('hrd_amount', function ($row) {
                    return optional($row->openDecisionSalary)->hrd_amount
                        ?? optional($row->pendingDecisionSalary)->hrd_amount
                        ?? optional($row->sallaryOffer)->sallary_offer_hrd
                        ?? 0;
                })
                ->addColumn('pencadangan_upah', function ($row) {
                    return optional($row->openDecisionSalary)->pencadangan_upah
                        ?? optional($row->pendingDecisionSalary)->pencadangan_upah
                        ?? optional($row->candidateDataOffer)->pencadangan_upah
                        ?? 0;
                })
                ->addColumn('decision_round', function ($row) {
                    return optional($row->openDecisionSalary)->round
                        ?? optional($row->pendingDecisionSalary)->round
                        ?? null;
                })
                ->addColumn('requester_salary_status', function ($row) {
                    return optional($row->sallaryOffer)->requester_salary_status
                        ?? RequesterSalaryApprovalService::STATUS_NOT_REQUIRED;
                })
                ->addColumn('decision_reason', function ($row) {
                    return optional($row->openDecisionSalary)->reason;
                })
                ->filterColumn('no_request', function ($q, $keyword) {
                    $q->whereHas('personnelRequest', function ($pr) use ($keyword) {
                        $pr->where('no_request', 'like', "%{$keyword}%");
                    });
                })
                ->filterColumn('nama_lengkap', fn($q, $k) => $q->where('nama_lengkap', 'like', "%{$k}%"))
                ->filterColumn('posisi_divisi', function ($q, $keyword) {
                    $q->where(function ($sub) use ($keyword) {
                        $sub->where('posisi_dilamar', 'like', "%{$keyword}%")
                            ->orWhereHas('personnelRequest', function ($pr) use ($keyword) {
                                $pr->where('posisi', 'like', "%{$keyword}%")
                                    ->orWhere('divisi', 'like', "%{$keyword}%")
                                    ->orWhereHas('detailPosisi', fn($p) => $p->where('nama_jabatan', 'like', "%{$keyword}%"))
                                    ->orWhereHas('detailDivisi', fn($d) => $d->where('nama_divisi', 'like', "%{$keyword}%"));
                            });
                    });
                })
                ->filterColumn('status', fn($q, $k) => $q->where('status', 'like', "%{$k}%"))
                ->filterColumn('status_display', function ($q, $keyword) {
                    $q->where('status', 'like', "%{$keyword}%");
                })
                ->addColumn('usia', function ($row) {
                    $birthYear = $this->extractCandidateBirthYear($row);
                    if ($birthYear) {
                        return (Carbon::now()->year - $birthYear) . ' thn';
                    }

                    return '-';
                })
                ->filterColumn('usia', function ($q, $keyword) {
                    $this->filterCandidateUsiaColumn($q, $keyword);
                })
                ->addColumn('display_shio', function ($row) {
                    $shioElemen = $this->resolveCandidateShioElemen($row);

                    return !empty($shioElemen['shio']) ? $shioElemen['shio'] : '-';
                })
                ->filterColumn('display_shio', function ($q, $keyword) {
                    $this->whereAnyExistingNewRecruitmentLike($q, [
                        'shio',
                        'tempat_tanggal_lahir',
                        'tempat_lahir',
                        'tanggal_lahir',
                    ], $keyword);
                })
                ->addColumn('display_elemen', function ($row) {
                    $shioElemen = $this->resolveCandidateShioElemen($row);

                    return !empty($shioElemen['elemen']) ? $shioElemen['elemen'] : '-';
                })
                ->filterColumn('display_elemen', function ($q, $keyword) {
                    $this->whereAnyExistingNewRecruitmentLike($q, [
                        'elemen',
                        'tempat_tanggal_lahir',
                        'tempat_lahir',
                        'tanggal_lahir',
                    ], $keyword);
                })
                ->filterColumn('nilai_kecocokan', fn($q, $k) => $q->where('nilai_kecocokan', 'like', "%{$k}%"))
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile(),
            ], 500);
        }
    }

    /**
     * Preview detail putaran nego gaji (read-only untuk User).
     */
    public function requesterSalaryPreview(Request $request)
    {
        try {
            $recruitment = $this->findOwnedRecruitment($request->input('new_recruitment_id'));
            if (!$recruitment) {
                return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
            }

            $recruitment->load([
                'sallaryOffer',
                'candidateDataOffer',
                'personnelRequest.detailPosisi',
                'appliedPositionJabatan',
            ]);

            $pending = null;
            if ($request->filled('decision_salary_id')) {
                $pending = DecisionSalary::query()
                    ->where('id', $request->input('decision_salary_id'))
                    ->where('new_recruitment_id', $recruitment->id)
                    ->first();
            }
            if (!$pending) {
                $pending = RequesterSalaryApprovalService::getPendingForRecruitment((int) $recruitment->id);
            }
            // Setelah reject / negotiated, putaran tetap ditampilkan di tab User sampai HRD re-input / User approve
            if (!$pending) {
                $pending = DecisionSalary::query()
                    ->where('new_recruitment_id', $recruitment->id)
                    ->whereIn('decision', [DecisionSalary::DECISION_REJECTED, DecisionSalary::DECISION_NEGOTIATED])
                    ->orderByDesc('id')
                    ->first();
            }

            $historyEntries = json_decode($recruitment->meta_history ?: '[]', true);
            $historyEntries = is_array($historyEntries) ? $historyEntries : [];
            $lastNegoHistory = null;
            foreach (array_reverse($historyEntries) as $entry) {
                if (($entry['status'] ?? '') === RequesterSalaryApprovalService::HISTORY_NEGOTIATED) {
                    $lastNegoHistory = $entry;
                    break;
                }
            }

            $posisiName = optional($recruitment->personnelRequest->detailPosisi)->nama_jabatan
                ?? optional($recruitment->appliedPositionJabatan)->nama_jabatan
                ?? optional($recruitment->personnelRequest)->posisi
                ?? null;

            if (!$posisiName || is_numeric($posisiName)) {
                $rawPosisi = $recruitment->posisi_dilamar;
                $posisiName = (!empty($rawPosisi) && !is_numeric($rawPosisi)) ? $rawPosisi : '-';
            }

            $recruitment->setAttribute('posisi_name', $posisiName);

            return response()->json([
                'data' => [
                    'recruitment' => $recruitment,
                    'decision_salary' => $pending,
                    'sallary_offer' => $recruitment->sallaryOffer,
                    'candidate_data_offer' => $recruitment->candidateDataOffer,
                    'posisi_name' => $posisiName,
                    'allow_hrd_transfer_jabatan' => (bool) ($lastNegoHistory['allow_hrd_transfer_jabatan'] ?? false),
                    'allow_hrd_transfer_divisi' => (bool) ($lastNegoHistory['allow_hrd_transfer_divisi'] ?? false),
                    'tanggal_join_nego' => $lastNegoHistory['tanggal_join_nego'] ?? null,
                ],
            ], 200);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * User approve / reject mismatch gaji (decision_salary).
     */
    public function submitRequesterSalaryDecision(Request $request)
    {
        DB::beginTransaction();
        try {
            $recruitment = $this->findOwnedRecruitment($request->input('new_recruitment_id'));
            if (!$recruitment) {
                DB::rollBack();
                return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
            }

            $decision = strtolower(trim((string) $request->input('decision')));
            if ($decision === 'nego') {
                $decision = 'negotiate';
            }
            if (!in_array($decision, ['approve', 'approved', 'reject', 'rejected', 'negotiate'], true)) {
                DB::rollBack();
                return response()->json(['message' => 'Keputusan tidak valid.'], 422);
            }

            if (in_array($decision, ['approve', 'approved'], true)) {
                $normalized = DecisionSalary::DECISION_APPROVED;
            } elseif ($decision === 'negotiate') {
                $normalized = DecisionSalary::DECISION_NEGOTIATED;
            } else {
                $normalized = DecisionSalary::DECISION_REJECTED;
            }

            $row = null;
            if ($request->filled('decision_salary_id')) {
                $row = DecisionSalary::query()
                    ->where('id', $request->input('decision_salary_id'))
                    ->where('new_recruitment_id', $recruitment->id)
                    ->pending()
                    ->first();
            }
            if (!$row) {
                if ($request->filled('decision_salary_id')) {
                    DB::rollBack();
                    return response()->json(['message' => 'Putaran approval sudah diproses atau berubah. Silakan muat ulang data.'], 422);
                }
                $row = RequesterSalaryApprovalService::getPendingForRecruitment((int) $recruitment->id);
            }
            if (!$row) {
                DB::rollBack();
                return response()->json(['message' => 'Tidak ada pengajuan gaji yang menunggu approval.'], 404);
            }

            $pokokNormalized = null;
            if ($request->exists('sallary_offer_user')) {
                $pokokNormalized = RequesterSalaryApprovalService::normalizeAmount(
                    $request->input('sallary_offer_user')
                );
                if ($pokokNormalized === null) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Gaji Pokok User wajib diisi.',
                    ], 422);
                }
            }

            $tunjanganNormalized = null;
            if ($request->exists('tunjangan_gaji_user') && SallaryOfferService::hasTunjanganGajiUserColumn()) {
                $tunjanganNormalized = RequesterSalaryApprovalService::normalizeAmount(
                    $request->input('tunjangan_gaji_user'),
                    true
                );
                if ($tunjanganNormalized === null) {
                    $tunjanganNormalized = 0;
                }
            }

            $activeOffer = SallaryOfferService::getActive((int) $recruitment->id);
            if ($activeOffer && $pokokNormalized !== null) {
                $offerUpdate = [
                    'sallary_offer_user' => $pokokNormalized,
                    'updated_by' => $this->karyawan,
                ];
                if ($tunjanganNormalized !== null) {
                    $offerUpdate['tunjangan_gaji_user'] = $tunjanganNormalized;
                }
                $activeOffer->update($offerUpdate);
            }

            $joinRaw = trim((string) $request->input('tanggal_join', ''));
            $normalizedJoin = $joinRaw !== '' ? RecruitmentInterview::normalizeTanggalJoin($joinRaw) : null;

            $cdo = $recruitment->candidateDataOffer;
            $hrdTunjangan = $cdo
                ? (RequesterSalaryApprovalService::normalizeAmount($cdo->tunjangan_kerja, true) ?? 0)
                : 0;
            $userTunjangan = $tunjanganNormalized !== null
                ? $tunjanganNormalized
                : (RequesterSalaryApprovalService::normalizeAmount(optional($activeOffer)->tunjangan_gaji_user, true) ?? 0);

            $extraHistory = array_filter([
                'allow_hrd_transfer_jabatan' => $request->boolean('allow_hrd_transfer_jabatan') ?: null,
                'allow_hrd_transfer_divisi' => $request->boolean('allow_hrd_transfer_divisi') ?: null,
                'tanggal_join_nego' => $normalizedJoin,
                'user_tunjangan_amount' => $normalized === DecisionSalary::DECISION_NEGOTIATED ? $userTunjangan : null,
                'hrd_tunjangan_amount' => $normalized === DecisionSalary::DECISION_NEGOTIATED ? $hrdTunjangan : null,
            ], static function ($value) {
                return $value !== null && $value !== false && $value !== '';
            });

            if ($normalized === DecisionSalary::DECISION_NEGOTIATED && RecruitmentInterview::hasTanggalJoinColumn()) {
                if ($normalizedJoin !== null) {
                    $interview = RecruitmentInterview::where('new_recruitment_id', $recruitment->id)
                        ->where('stage', 'user')
                        ->where('is_active', 1)
                        ->orderByDesc('id')
                        ->first();
                    if ($interview) {
                        $interview->update([
                            'tanggal_join' => $normalizedJoin,
                            'updated_by' => $this->getEffectiveKaryawanName(),
                        ]);
                    }
                }
            }

            $saved = RequesterSalaryApprovalService::recordDecision(
                $row,
                $normalized,
                $this->karyawan,
                $request->input('reason'),
                $extraHistory
            );

            DB::commit();

            $message = $normalized === DecisionSalary::DECISION_APPROVED
                ? 'Gaji HRD disetujui. HRD dapat melanjutkan kirim offering ke kandidat.'
                : ($normalized === DecisionSalary::DECISION_NEGOTIATED
                    ? 'Usulan negosiasi gaji berhasil dikirim ke HRD.'
                    : 'Gaji HRD ditolak. HRD perlu menginput ulang penawaran.');

            return response()->json([
                'message' => $message,
                'data' => $saved,
            ], 200);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\RuntimeException $e) {
            DB::rollBack();
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * Riwayat putaran nego gaji User ↔ HRD.
     */
    public function requesterSalaryApprovalHistory(Request $request)
    {
        try {
            $recruitment = $this->findOwnedRecruitment($request->input('new_recruitment_id'));
            if (!$recruitment) {
                return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
            }

            $history = RequesterSalaryApprovalService::historyForRecruitment((int) $recruitment->id);

            return response()->json(['data' => $history], 200);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    /**
     * Index - DataTables server-side
     */
    public function index(Request $request)
    {
        try {
            $completionFilter = $request->input('completion_filter');

            // Fetch records with counts for NewRecruitment and eager load relations
            $data = $this->ownedPersonnelRequestQuery()->select('personnel_requests.*')->with([
                'detailCabang', 
                'detailDivisi', 
                'detailPosisi',
                'newRecruitments' => function($q) {
                    $q->select('id', 'personnel_request_id', 'status');
                }
            ])->withCount([
                'newRecruitments as total_pelamar' => function ($query) {
                    $this->constrainCountedApplicants($query);
                },
                'newRecruitments as total_hired' => function ($query) {
                    $this->constrainCountedFulfilledRecruitments($query);
                },
                'newRecruitments as total_keterima' => function ($query) {
                    $this->constrainCountedFulfilledRecruitments($query);
                },
            ])->orderBy('id', 'desc');

            $data = $this->applyCompletionFilter($data, $completionFilter);
    
            $assessmentCategoryService = app(UserAssessmentCategoryService::class);

            return Datatables::of($data)
                ->editColumn('no_request', function ($row) use ($assessmentCategoryService) {
                    $assessmentCategoryService->appendLegacyConfigFields($row);

                    return $row->no_request;
                })
                ->addColumn('total_pelamar', function ($row) {
                    return $row->total_pelamar ?? 0;
                })
                ->addColumn('total_hired', function ($row) {
                    return (int) ($row->total_hired ?? 0);
                })
                ->addColumn('total_keterima', function ($row) {
                    return $row->total_keterima ?? 0;
                })
                ->addColumn('is_fulfilled', function ($row) {
                    if (isset($row->is_completed)) {
                        return (int) $row->is_completed === 1;
                    }

                    return $this->isPersonnelRequestFulfilled($row);
                })
                ->addColumn('highest_status', function ($row) {
                    if ($row->is_reject == 1) {
                        return 'pr_rejected';
                    }
                    if ($row->is_approve == 0) {
                        return 'pr_pending_approval';
                    }
                    if ($row->is_approve == 1 && $row->is_publish == 0) {
                        return 'pr_pending_publish';
                    }
                    return 'pr_published';
                })
                ->filterColumn('no_request', fn($q, $k) => $q->where('personnel_requests.no_request', 'like', "%{$k}%"))
                ->filterColumn('request_type', fn($q, $k) => $q->where('personnel_requests.request_type', 'like', "%{$k}%"))
                ->filterColumn('prioritas', fn($q, $k) => $q->where('personnel_requests.prioritas', 'like', "%{$k}%"))
                ->filterColumn('tanggal_dibutuhkan', fn($q, $k) => $q->where('personnel_requests.tanggal_dibutuhkan', 'like', "%{$k}%"))
                ->filterColumn('created_by', fn($q, $k) => $q->where('personnel_requests.created_by', 'like', "%{$k}%"))
                ->filterColumn('created_at', fn($q, $k) => $q->where('personnel_requests.created_at', 'like', "%{$k}%"))
                ->filterColumn('posisi', function ($q, $keyword) {
                    $q->where(function ($sub) use ($keyword) {
                        $sub->where('personnel_requests.posisi', 'like', "%{$keyword}%")
                            ->orWhere('personnel_requests.divisi', 'like', "%{$keyword}%")
                            ->orWhereHas('detailPosisi', function ($posisi) use ($keyword) {
                                $posisi->where('nama_jabatan', 'like', "%{$keyword}%");
                            })
                            ->orWhereHas('detailDivisi', function ($divisi) use ($keyword) {
                                $divisi->where('nama_divisi', 'like', "%{$keyword}%");
                            });
                    });
                })
                ->filterColumn('highest_status', function ($q, $keyword) {
                    $keyword = strtolower(trim($keyword));
                    if ($keyword === '') {
                        return;
                    }

                    $isCancelled = strpos('cancelled', $keyword) !== false
                        || strpos('canceled', $keyword) !== false
                        || strpos('reject', $keyword) !== false
                        || strpos('pr_rejected', $keyword) !== false;
                    $isApproval = strpos('pending hr approval', $keyword) !== false
                        || strpos('approval', $keyword) !== false
                        || strpos('pr_pending_approval', $keyword) !== false;
                    $isPendingPublish = strpos('pending publish', $keyword) !== false
                        || strpos('pr_pending_publish', $keyword) !== false;
                    $isPublished = strpos('published', $keyword) !== false
                        || strpos('pr_published', $keyword) !== false;

                    if (!$isCancelled && !$isApproval && !$isPendingPublish && !$isPublished) {
                        $q->whereRaw('1 = 0');
                        return;
                    }

                    $q->where(function ($sub) use ($isCancelled, $isApproval, $isPendingPublish, $isPublished) {
                        if ($isCancelled) {
                            $sub->orWhere('personnel_requests.is_reject', 1);
                        }
                        if ($isApproval) {
                            $sub->orWhere(function ($pending) {
                                $pending->where('personnel_requests.is_approve', 0)
                                    ->where(function ($reject) {
                                        $reject->whereNull('personnel_requests.is_reject')
                                            ->orWhere('personnel_requests.is_reject', '!=', 1);
                                    });
                            });
                        }
                        if ($isPendingPublish) {
                            $sub->orWhere(function ($pending) {
                                $pending->where('personnel_requests.is_approve', 1)
                                    ->where(function ($publish) {
                                        $publish->whereNull('personnel_requests.is_publish')
                                            ->orWhere('personnel_requests.is_publish', 0);
                                    })
                                    ->where(function ($reject) {
                                        $reject->whereNull('personnel_requests.is_reject')
                                            ->orWhere('personnel_requests.is_reject', '!=', 1);
                                    });
                            });
                        }
                        if ($isPublished) {
                            $sub->orWhere(function ($published) {
                                $published->where('personnel_requests.is_publish', 1)
                                    ->where(function ($reject) {
                                        $reject->whereNull('personnel_requests.is_reject')
                                            ->orWhere('personnel_requests.is_reject', '!=', 1);
                                    });
                            });
                        }
                    });
                })
                ->make(true);
        } catch (\Throwable $th) {
            //throw $th;
            return response()->json(["message"=>$th->getMessage(),"line"=>$th->getLine(),"file"=>$th->getFile()],500);
        }
    }

    /**
     * Kanban - get all records for Kanban board
     */
    public function kanban()
    {
        try {
            $ownedRequestIds = $this->ownedPersonnelRequestQuery()->pluck('id');
            if ($ownedRequestIds->isEmpty()) {
                return response()->json([], 200);
            }

            // Fetch records milik user login; Kanban component will handle categorization
            $data = NewRecruitment::with([
                'personnelRequest.detailCabang',
                'personnelRequest.detailDivisi',
                'personnelRequest.detailPosisi',
                'userInterview',
                'hrdInterview',
                'candidateProfile',
            ])
                ->whereIn('personnel_request_id', $ownedRequestIds)
                ->orderBy('id', 'desc')
                ->get()
                ->map(function ($item) {
                    $item->has_completed_profile = $item->candidateProfile !== null;

                    return $item;
                })
                ->values();

            return response()->json($data, 200);
        } catch (\Throwable $th) {
            return response()->json(["message"=>$th->getMessage(),"line"=>$th->getLine(),"file"=>$th->getFile()], 400);
        }
    }

    /**
     * Store - insert new personal request
     */
    public function store(Request $request)
    {
        DB::beginTransaction();
        try {
            $noRequest = $this->generateNoRequest();

            $useUserAssessment = $this->validatedUserAssessmentFlag($request);
            $this->syncUserAssessmentCategoryConfig($request);
            $assessmentCategoryConfigs = $this->combinedAssessmentCategoryPayload($request);
            $legacyAssessmentFields = $this->legacyUserAssessmentFieldsFromConfigs(
                array_values(array_filter(
                    $assessmentCategoryConfigs,
                    fn ($config) => ($config['type'] ?? '') !== 'hr'
                ))
            );

            // === DEV MODE: Otomatis membaca konfigurasi dari .env ===
            // Menggunakan helper agar logic impersonasi lebih tersentralisasi
            $createdBy = $this->getEffectiveKaryawanName();

            $data = PersonnelRequest::create([
                'no_request'                => $noRequest,
                'request_type'              => $request->request_type,
                'karyawan_lama_nama'        => $this->nullableValue($request->karyawan_lama_nama),
                'karyawan_lama_nik'         => $this->nullableValue($request->karyawan_lama_nik),
                'alasan_replacement'        => $this->nullableValue($request->alasan_replacement),
                'alasan_replacement_lainnya'=> $this->nullableValue($request->alasan_replacement_lainnya),
                'divisi'                    => $request->divisi,
                'posisi'                    => $request->posisi,
                'jumlah_personal'           => $request->jumlah_personal,
                'lokasi_penempatan_cabang'  => $this->nullableInt($request->lokasi_penempatan_cabang),
                'grade_master_karyawan'     => $this->nullableValue($request->grade_master_karyawan),
                'alasan_kebutuhan'          => $this->nullableValue($request->alasan_kebutuhan),
                'job_description'           => $this->nullableValue($request->job_description),
                'pendidikan'                => $this->nullableValue($request->pendidikan),
                'pengalaman_kerja'          => $this->nullableValue($request->pengalaman_kerja),
                'usia_maksimum'             => $this->nullableInt($request->usia_maksimum),
                'minimum_matching'          => $this->nullableInt($request->minimum_matching),
                'assesment_question_category'=> $assessmentCategoryConfigs ?: null,
                'gender'                    => $request->gender,
                'skill_wajib'               => $this->nullableValue($request->skill_wajib),
                'sertifikasi'               => $this->nullableValue($request->sertifikasi),
                'tanggal_dibutuhkan'        => $this->nullableValue($request->tanggal_dibutuhkan),
                'prioritas'                 => $request->prioritas,
                'max_salary'                => $this->nullableValue($request->max_salary),
                'use_user_assessment'       => $useUserAssessment,
                'user_assessment_question_count' => $useUserAssessment ? $legacyAssessmentFields['user_assessment_question_count'] : null,
                'user_assessment_has_time_limit' => $useUserAssessment ? $legacyAssessmentFields['user_assessment_has_time_limit'] : false,
                'user_assessment_duration_minutes' => $useUserAssessment ? $legacyAssessmentFields['user_assessment_duration_minutes'] : null,
                'created_by'                => $createdBy,
            ]);

            DB::commit();
            app(AtsNotificationService::class)->personnelRequestSubmitted($data);

            return response()->json([
                'status'     => 'success',
                'message'    => 'Personal Request berhasil dibuat.',
                'no_request' => $noRequest,
            ], 201);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('PersonnelRequestController@store: ' . $th->getMessage());
            return response()->json([
                'status'  => 'error',
                'message' => 'Terjadi kesalahan sistem, silakan hubungi administrator.',
            ], 500);
        }
    }

    public function update(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = $this->findOwnedPersonnelRequest($request->id);
            if (!$data) {
                return response()->json(['message' => 'Data tidak ditemukan'], 404);
            }
            if ($data->is_approve == 1) {
                return response()->json(['message' => 'Request yang sudah disetujui HR tidak dapat diubah.'], 400);
            }

            $useUserAssessment = $this->validatedUserAssessmentFlag($request);
            $this->syncUserAssessmentCategoryConfig($request);
            $assessmentCategoryConfigs = $this->combinedAssessmentCategoryPayload($request);
            $legacyAssessmentFields = $this->legacyUserAssessmentFieldsFromConfigs(
                array_values(array_filter(
                    $assessmentCategoryConfigs,
                    fn ($config) => ($config['type'] ?? '') !== 'hr'
                ))
            );

            $data->update([
                'request_type'              => $request->request_type,
                'karyawan_lama_nama'        => $this->nullableValue($request->karyawan_lama_nama),
                'karyawan_lama_nik'         => $this->nullableValue($request->karyawan_lama_nik),
                'alasan_replacement'        => $this->nullableValue($request->alasan_replacement),
                'alasan_replacement_lainnya'=> $this->nullableValue($request->alasan_replacement_lainnya),
                'divisi'                    => $request->divisi,
                'posisi'                    => $request->posisi,
                'jumlah_personal'           => $request->jumlah_personal,
                'lokasi_penempatan_cabang'  => $this->nullableInt($request->lokasi_penempatan_cabang),
                'grade_master_karyawan'     => $this->nullableValue($request->grade_master_karyawan),
                'alasan_kebutuhan'          => $this->nullableValue($request->alasan_kebutuhan),
                'job_description'           => $this->nullableValue($request->job_description),
                'pendidikan'                => $this->nullableValue($request->pendidikan),
                'pengalaman_kerja'          => $this->nullableValue($request->pengalaman_kerja),
                'usia_maksimum'             => $this->nullableInt($request->usia_maksimum),
                'minimum_matching'          => $this->nullableInt($request->minimum_matching),
                'assesment_question_category'=> $assessmentCategoryConfigs ?: null,
                'gender'                    => $request->gender,
                'skill_wajib'               => $this->nullableValue($request->skill_wajib),
                'sertifikasi'               => $this->nullableValue($request->sertifikasi),
                'tanggal_dibutuhkan'        => $this->nullableValue($request->tanggal_dibutuhkan),
                'prioritas'                 => $request->prioritas,
                'max_salary'                => $this->nullableValue($request->max_salary),
                'use_user_assessment'       => $useUserAssessment,
                'user_assessment_question_count' => $useUserAssessment ? $legacyAssessmentFields['user_assessment_question_count'] : null,
                'user_assessment_has_time_limit' => $useUserAssessment ? $legacyAssessmentFields['user_assessment_has_time_limit'] : false,
                'user_assessment_duration_minutes' => $useUserAssessment ? $legacyAssessmentFields['user_assessment_duration_minutes'] : null,
                'updated_by'                => $this->getEffectiveKaryawanName(),
            ]);

            DB::commit();
            return response()->json([
                'status'     => 'success',
                'message'    => 'Personal Request berhasil diupdate.',
            ], 200);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            DB::rollBack();
            return response()->json([
                'status'  => 'error',
                'message' => $e->getMessage(),
            ], $e->getStatusCode());
        } catch (\Throwable $th) {
            DB::rollBack();
            Log::error('PersonnelRequestController@update: ' . $th->getMessage());
            return response()->json([
                'status'  => 'error',
                'message' => 'Terjadi kesalahan sistem, silakan hubungi administrator.',
            ], 500);
        }
    }

    public function destroy(Request $request)
    {
        DB::beginTransaction();
        try {
            $data = $this->findOwnedPersonnelRequest($request->id);
            if (!$data) {
                return response()->json(['message' => 'Data tidak ditemukan'], 404);
            }
            if ($data->is_approve == 1) {
                return response()->json(['message' => 'Request yang sudah disetujui HR tidak dapat dibatalkan.'], 400);
            }
            $data->update([
                'is_active' => 0,
                'cancled_at' => \Carbon\Carbon::now(),
                'cancled_by' => $this->getEffectiveKaryawanName()
            ]);
            DB::commit();
            return response()->json(['message' => 'Request berhasil dibatalkan']);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(["message" => $th->getMessage()], 500);
        }
    }

    /**
     * Show one record
     */
    public function show(Request $request)
    {
        $data = $this->findOwnedPersonnelRequest($request->id);
        if (!$data) {
            return response()->json(['message' => 'Data personel request tidak ditemukan'], 404);
        }

        $data->load(['detailCabang', 'detailDivisi', 'detailPosisi']);
        $data->loadCount([
            'newRecruitments as total_pelamar' => function ($query) {
                $this->constrainCountedApplicants($query);
            },
            'newRecruitments as total_hired' => function ($query) {
                $this->constrainCountedFulfilledRecruitments($query);
            },
            'newRecruitments as total_keterima' => function ($query) {
                $this->constrainCountedFulfilledRecruitments($query);
            },
        ]);

        app(UserAssessmentCategoryService::class)->appendLegacyConfigFields($data);

        return response()->json($data, 200);
    }

    /**
     * Detail kandidat milik personnel request user (untuk modal detail kandidat)
     */
    public function candidateDetail(Request $request)
    {
        $id = $request->input('id');
        if (!$id) {
            return response()->json(['message' => 'ID kandidat tidak ditemukan'], 400);
        }

        $ownedRequestIds = $this->ownedPersonnelRequestQuery()->pluck('id');
        if ($ownedRequestIds->isEmpty()) {
            return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
        }

        $candidate = NewRecruitment::with([
            'personalRequest.masterJabatan',
            'personalRequest.masterDivisi',
            'personalRequest.detailDivisi',
            'personalRequest.detailPosisi',
            'appliedPositionJabatan',
            'masterJabatan',
            'hrdInterview',
            'userInterview',
            'candidateProfile',
        ])
            ->whereIn('personnel_request_id', $ownedRequestIds)
            ->find($id);

        if (!$candidate) {
            return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
        }

        $pictureService = app(RecruitmentPictureService::class);
        $personnelRequest = $candidate->personalRequest;

        return response()->json([
            'status' => 'success',
            'data' => [
                'candidate' => $this->formatCandidatePreviewItem($candidate, $pictureService),
                'request' => $personnelRequest ? [
                    'id' => $personnelRequest->id,
                    'no_request' => $personnelRequest->no_request,
                    'posisi' => optional($personnelRequest->detailPosisi)->nama_jabatan
                        ?: optional($personnelRequest->masterJabatan)->nama_jabatan
                        ?: $personnelRequest->posisi,
                    'divisi' => optional($personnelRequest->detailDivisi)->nama_divisi
                        ?: optional($personnelRequest->masterDivisi)->nama_divisi
                        ?: ($personnelRequest->divisi_alias ?: $personnelRequest->divisi),
                    'minimum_matching' => $personnelRequest->minimum_matching,
                ] : null,
            ],
        ], 200);
    }

    /**
     * Get list of active karyawan for replacement dropdown (Select2)
     *
     * NOTE: master_karyawan has NO `id` column — its primary key is
     * `user_id`. The previous version did `->select('id', ...)`, which
     * throws "Unknown column 'id' in 'field list'" on every call. That
     * exception was swallowed by the catch block below (400 response),
     * so the frontend's .catch() silently set the options list to [] —
     * meaning the "Nama Karyawan Lama" dropdown was ALWAYS empty, and
     * therefore Divisi/Posisi could never auto-fill either, since there
     * was nothing to select in the first place.
     */
    /**
     * Helper to get allowed employee IDs based on hierarchy
     */
    private function getEffectiveKaryawanId()
    {
        $isDevMode = env('APP_ENV') !== 'production' && env('DEV_BYPASS_USER_ID') !== null;
        $devUserId = env('DEV_BYPASS_USER_ID');

        if ($isDevMode && $devUserId) {
            return (int) $devUserId;
        }

        return (int) $this->user_id;
    }

    private function isRecruitmentManager(): bool
    {
        return RecruitmentManagerAccess::forKaryawanId($this->getEffectiveKaryawanId());
    }

    private function getAllowedEmployeeIds()
    {
        $bawahanAll = GetBawahanAll::where('id', $this->getEffectiveKaryawanId())->get();

        return $bawahanAll->pluck('id')->toArray();
    }

    public function getKaryawan()
    {
        try {
            $listQuery = MasterKaryawan::select('user_id', 'nik_karyawan', 'nama_lengkap', 'id_department', 'id_jabatan', 'id_cabang', 'grade')
                ->where('is_active', true);

            if (!$this->isRecruitmentManager()) {
                $listQuery->whereIn('id', $this->getAllowedEmployeeIds());
            }

            $list = $listQuery
                ->orderBy('nama_lengkap')
                ->get()
                ->map(function ($k) {
                    return [
                        'id'          => $k->user_id, // Select2 option value -> master_karyawan.user_id
                        'nik'         => $k->nik_karyawan,
                        'nama_lengkap'=> $k->nama_lengkap,
                        'grade_master_karyawan'=> $k->grade,
                        'divisi'      => $k->id_department, // -> master_divisi.id
                        'posisi'      => $k->id_jabatan,    // -> master_jabatan.id
                        'cabang'      => $k->id_cabang,     // -> master_cabang.id
                        'text'        => $k->nama_lengkap . ($k->nik_karyawan ? ' (' . $k->nik_karyawan . ')' : ''),
                    ];
                });

            return response()->json($list, 200);
        } catch (\Throwable $th) {
            return response()->json(["message"=>$th->getMessage(),"line"=>$th->getLine(),"file"=>$th->getFile()],400);
        }
    }

    /**
     * Get distinct grade list from master_karyawan (for Select2)
     */
    public function getGrade()
    {
        try {
            $gradeQuery = MasterKaryawan::select('grade')
                ->where('is_active', true);

            if (!$this->isRecruitmentManager()) {
                $gradeQuery->whereIn('id', $this->getAllowedEmployeeIds());
            }

            $grades = $gradeQuery
                ->whereNotNull('grade')
                ->where('grade', '!=', '')
                ->distinct()
                ->orderBy('grade')
                ->pluck('grade')
                ->map(fn($g) => ['id' => $g, 'text' => $g]);

            return response()->json($grades, 200);
        } catch (\Throwable $th) {
            return response()->json(["message"=>$th->getMessage(),"line"=>$th->getLine(),"file"=>$th->getFile()],400);
        }
    }

    /**
     * Get list of active divisi (for Select2)
     */
    public function getDivisi()
    {
        try {
            $divisiQuery = MasterDivisi::where('is_active', 1);

            if (!$this->isRecruitmentManager()) {
                $allowedIds = $this->getAllowedEmployeeIds();
                $allowedDivisiIds = MasterKaryawan::whereIn('id', $allowedIds)->whereNotNull('id_department')->pluck('id_department')->unique()->toArray();
                $divisiQuery->whereIn('id', $allowedDivisiIds);
            }

            $divisi = $divisiQuery
                ->orderBy('nama_divisi')
                ->get()
                ->map(fn($d) => ['id' => $d->id, 'text' => $d->nama_divisi]);

            return response()->json($divisi, 200);
        } catch (\Throwable $th) {
            return response()->json(["message"=>$th->getMessage(),"line"=>$th->getLine(),"file"=>$th->getFile()],400);
        }
    }

    /**
     * Get list of active posisi/jabatan (for Select2)
     */
    public function getPosisi(Request $request)
    {
        try {
            $divisiId = $request->input('divisi_id');

            $query = MasterJabatan::where('is_active', 1);

            if ($divisiId) {
                $query->where('id_divisi', $divisiId);
            } elseif (!$this->isRecruitmentManager()) {
                $allowedIds = $this->getAllowedEmployeeIds();
                $allowedDivisiIds = MasterKaryawan::whereIn('id', $allowedIds)
                    ->where('is_active',1)->whereNotNull('id_department')->pluck('id_department')->unique()->toArray();
                $query->whereIn('id_divisi', $allowedDivisiIds);
            }

            $posisi = $query->orderBy('nama_jabatan')
                ->get()
                ->map(fn($j) => ['id' => $j->id, 'text' => $j->nama_jabatan]);

            return response()->json($posisi, 200);
        } catch (\Throwable $th) {
            return response()->json(["message"=>$th->getMessage(),"line"=>$th->getLine(),"file"=>$th->getFile()],400);
        }
    }

    /**
     * Get list of all active cabang (for Select2)
     */
    public function getCabang()
    {
        try {
            $cabang = MasterCabang::where('is_active', 1)
                ->orderBy('nama_cabang')
                ->get()
                ->map(fn($c) => ['id' => $c->id, 'text' => $c->nama_cabang]);

            return response()->json($cabang, 200);
        } catch (\Throwable $th) {
            return response()->json(["message"=>$th->getMessage(),"line"=>$th->getLine(),"file"=>$th->getFile()],400);
        }
    }

    /**
     * Schedule Interview - save to recruitment_interviews
     */
    public function scheduleInterview(Request $request)
    {
        DB::beginTransaction();
        try {
            $recruitment = $this->findOwnedRecruitment($request->new_recruitment_id);
            if (!$recruitment) {
                return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
            }

            if ((int) ($recruitment->is_approve_interview_user ?? 0) === 1) {
                return response()->json([
                    'message' => 'Jadwal interview tidak dapat diubah karena keputusan interview user sudah final.',
                ], 400);
            }

            $existingInterview = RecruitmentInterview::where('new_recruitment_id', $request->new_recruitment_id)
                ->where('stage', 'user')
                ->where('is_active', 1)
                ->orderBy('id', 'desc')
                ->first();

            $isReschedule = (bool) $existingInterview;
            $previousNotes = $existingInterview ? $existingInterview->catatan_interview : null;

            // Nonaktifkan jadwal interview user sebelumnya (jika ada reschedule)
            RecruitmentInterview::where('new_recruitment_id', $request->new_recruitment_id)
                ->where('stage', 'user')
                ->where('is_active', 1)
                ->update(['is_active' => 0]);

            // Saat reschedule, link/ruangan dari HR otomatis dihapus agar HR mengisi ulang
            $linkGmeet = $isReschedule ? null : $this->nullableValue($request->link_gmeet);
            $ruanganInterview = $isReschedule ? null : $this->nullableValue($request->ruangan_interview);

            // Save to recruitment_interviews
            $interview = RecruitmentInterview::create([
                'new_recruitment_id' => $request->new_recruitment_id,
                'stage'              => 'user',
                'tgl_interview'      => $request->tgl_interview,
                'jenis_interview'    => $request->jenis_interview,
                'link_gmeet'         => $linkGmeet,
                'ruangan_interview'  => $ruanganInterview,
                'catatan'            => $request->catatan,
                'catatan_interview'  => $previousNotes,
                'created_by'         => $this->karyawan ?? 'System',
                'is_active'          => 1,
            ]);

            $recruitment->load(['personnelRequest.detailDivisi', 'personnelRequest.detailPosisi', 'personnelRequest.detailCabang']);
            
            $recruitment->update([
                'status' => 'interview_user'
            ]);

            // Cari data HRD beserta atasannya berdasarkan ID dari environment
            $hrdId = env('HRD_ID', '');
            $hrds = !empty($hrdId) ? GetAtasan::where('id', $hrdId)->get() : collect([]);
            
            if ($hrds->isNotEmpty()) {
                // Siapkan data untuk template email
                $dataArray = (object)[
                    'nama_user'         => $this->karyawan ?? 'User',
                    'nama_kandidat'     => $recruitment->nama_lengkap,
                    'divisi'            => $recruitment->personnelRequest->detailDivisi->nama_divisi ?? $recruitment->personnelRequest->divisi,
                    'posisi'            => GenerateMessageAtsEmail::posisiLabelInternal($recruitment),
                    'cabang'            => $recruitment->personnelRequest->detailCabang->nama_cabang ?? $recruitment->personnelRequest->lokasi_penempatan_cabang,
                    'tgl_interview'     => $request->tgl_interview,
                    'jenis_interview'   => $request->jenis_interview,
                    'catatan_interview' => $request->input('catatan'),
                ];

                foreach ($hrds as $user) {
                    if (!$user->email) continue; // Skip jika tidak ada email

                    $bodyEmail = GenerateMessageAtsEmail::bodyEmailHrdSchaduled($dataArray);
                    
                    SendEmail::where('to', $user->email)
                        ->where('subject', 'Jadwal Interview User - PT Inti Surya Laboratorium')
                        ->where('body', $bodyEmail)
                        ->where('karyawan', $user->nama_lengkap)
                        ->noReply()
                        ->send();
                }
            }

            app(AtsNotificationService::class)->userInterviewScheduledByRequester(
                $recruitment,
                $recruitment->personnelRequest
            );

            DB::commit();
            return response()->json([
                'message' => $isReschedule
                    ? 'Berhasil mengubah jadwal interview. Link/ruangan dari HR direset dan perlu diisi ulang oleh HRD.'
                    : 'Berhasil menjadwalkan interview!',
                'data'    => $interview
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                "message" => $th->getMessage(),
                "line"    => $th->getLine(),
                "file"    => $th->getFile()
            ], 500);
        }
    }

    /**
     * Kembalikan kandidat dari tab Terlewat ke tahap HR Interview untuk ditinjau ulang HRD.
     */
    public function returnCandidateToHrd(Request $request)
    {
        DB::beginTransaction();
        try {
            $recruitment = $this->findOwnedRecruitment($request->new_recruitment_id);
            if (!$recruitment) {
                return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
            }

            $recruitment->load(['userInterview', 'candidateProfile', 'hrdInterview']);

            if ($this->resolveCandidateActionCategory($recruitment) !== 'overdue') {
                return response()->json([
                    'message' => 'Kandidat hanya dapat dikembalikan ke HRD dari tab Terlewat.',
                ], 422);
            }

            $reason = trim((string) ($request->input('reason') ?? ''));
            if ($reason === '') {
                return response()->json(['message' => 'Alasan pengembalian wajib diisi.'], 422);
            }

            $user = $this->getEffectiveKaryawanName();
            $now = Carbon::now();

            RecruitmentInterview::where('new_recruitment_id', $recruitment->id)
                ->where('stage', 'user')
                ->where('is_active', 1)
                ->update([
                    'is_active' => 0,
                    'updated_by' => $user,
                ]);

            (new RecruitmentStatusService())->update(
                $recruitment->id,
                'interview_hrd',
                $now,
                'returned_to_hrd_from_user_interview',
                [
                    'reason' => $reason,
                    'by' => $user,
                ]
            );

            $recruitment->update([
                'status' => 'interview_hrd',
                'is_approved_interview_hrd' => 0,
                'approved_interview_hrd_by' => null,
                'approved_interview_hrd_at' => null,
                'is_approve_interview_user' => 0,
                'is_input_review_hrd' => 1,
            ]);

            $latestHrdInterview = RecruitmentInterview::where('new_recruitment_id', $recruitment->id)
                ->where('stage', 'hrd')
                ->orderByDesc('id')
                ->first();

            if ($latestHrdInterview) {
                $latestHrdInterview->update(['is_active' => 1]);
            }

            DB::commit();

            return response()->json([
                'message' => 'Kandidat berhasil dikembalikan ke HR Interview. HRD akan meninjau ulang keputusan.',
            ], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'message' => $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile(),
            ], 500);
        }
    }

    /**
     * Save user interview notes
     */
    public function saveUserNotes(Request $request)
    {
        DB::beginTransaction();
        try {
            $recruitment = $this->findOwnedRecruitment($request->new_recruitment_id);
            if (!$recruitment) {
                return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
            }

            $interview = RecruitmentInterview::where('new_recruitment_id', $request->new_recruitment_id)
                ->where('stage', 'user')
                ->where('is_active', 1)
                ->orderBy('id', 'desc')
                ->first();

            if (!$interview) {
                return response()->json(['message' => 'Data interview user tidak ditemukan'], 404);
            }

            $notes = trim((string) $request->catatan_interview_user);
            $plain = trim(html_entity_decode(strip_tags($notes)));
            if ($plain === '') {
                return response()->json(['message' => 'Catatan interview user wajib diisi.'], 422);
            }

            $interviewPayload = [
                'catatan_interview' => $request->catatan_interview_user,
                'updated_by' => $this->getEffectiveKaryawanName(),
            ];
            if (RecruitmentInterview::hasTanggalJoinColumn()) {
                $joinRaw = trim((string) $request->input('tanggal_join', ''));
                $normalizedJoin = $joinRaw !== '' ? RecruitmentInterview::normalizeTanggalJoin($joinRaw) : null;
                if ($normalizedJoin !== null) {
                    $interviewPayload['tanggal_join'] = $normalizedJoin;
                }
            }

            $interview->update($interviewPayload);
            $interview->refresh();

            DB::commit();
            return response()->json([
                'message' => 'Berhasil menyimpan catatan interview user!',
                'data' => [
                    'catatan_interview' => $interview->catatan_interview,
                    'tanggal_join' => RecruitmentInterview::normalizeTanggalJoin($interview->getRawOriginal('tanggal_join')),
                    'updated_by' => $interview->updated_by,
                    'updated_at' => $interview->updated_at,
                ],
            ]);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(["message" => $th->getMessage(), "line" => $th->getLine(), "file" => $th->getFile()], 500);
        }
    }

    /**
     * Approve or reject the candidate by User
     */
    public function submitUserDecision(Request $request)
    {
        
        DB::beginTransaction();
        try {

            
            $recruitment = $this->findOwnedRecruitment($request->new_recruitment_id);
            if (!$recruitment) {
                return response()->json(['message' => 'Data kandidat tidak ditemukan'], 404);
            }
            
            $isApproved = $request->decision === 'approve' ? 1 : 0; 
            
            // Update interview status_result as well
            $interview = RecruitmentInterview::where('new_recruitment_id', $request->new_recruitment_id)
                ->where('stage', 'user')
                ->where('is_active', 1)
                ->orderBy('id', 'desc')
                ->first();

            if ($interview) {
                $interview->update([
                    'status_result' => $request->decision === 'approve' ? 'lulus' : 'gagal'
                ]);
            }
            
            $pr = PersonnelRequest::with(['detailDivisi', 'detailPosisi', 'detailCabang'])->find($recruitment->personnel_request_id);
           
            if ($request->decision === 'approve') {
                $salaryNormalized = RequesterSalaryApprovalService::normalizeAmount(
                    $request->input('sallary_offer_user')
                );
                if ($salaryNormalized === null) {
                    DB::rollBack();
                    return response()->json([
                        'message' => 'Salary Offer User wajib diisi saat merekomendasikan kandidat.',
                    ], 422);
                }

                $tunjanganNormalized = RequesterSalaryApprovalService::normalizeAmount(
                    $request->input('tunjangan_gaji_user'),
                    true
                );
                if ($tunjanganNormalized === null) {
                    $tunjanganNormalized = 0;
                }

                $tokenService = new GenerateToken();
                $tokenKey = $pr->id . $recruitment->nama_lengkap. 'approval' . str_replace('.', '', microtime(true));
                $token = $tokenService->encrypt(md5($tokenKey) . '|' . $tokenService->encrypt(DATE('Y-m-d')));
                
                $recruitment->update([
                    'approved_interview_user' => $this->karyawan,
                    'approved_interview_user_at' => Carbon::now(),
                    'is_approve_interview_user' => $isApproved,
                    'token_approval' => $token,
                    'status' => 'management_decision'
                ]);

                $offerPayload = [
                    'sallary_offer_user' => $salaryNormalized,
                    'requester_salary_status' => RequesterSalaryApprovalService::STATUS_NOT_REQUIRED,
                ];
                if (SallaryOfferService::hasTunjanganGajiUserColumn()) {
                    $offerPayload['tunjangan_gaji_user'] = $tunjanganNormalized;
                }

                SallaryOfferService::upsertActive(
                    (int) $recruitment->id,
                    $offerPayload,
                    $this->karyawan
                );
            } else {
                $rejectReason = trim((string) ($request->input('alasan_reject') ?? $interview->catatan_interview ?? ''));
                if ($rejectReason === '') {
                    $rejectReason = 'Tidak lulus interview user';
                }

                $rejectAt = Carbon::now();

                RecruitmentStatusService::markRejectedKandidat(
                    (int) $recruitment->id,
                    (string) $this->karyawan,
                    $rejectReason,
                    $rejectAt
                );

                $recruitment->update([
                    'reject_interview_user_by' => $this->karyawan,
                    'reject_interview_user_at' => $rejectAt,
                    'is_approve_interview_user' => $isApproved,
                    'alasan_reject' => $rejectReason,
                    'status' => 'rejected',
                ]);

                app(AtsNotificationService::class)->userInterviewRejected($recruitment, $pr);

                try {
                    $recruitment->loadMissing(['personnelRequest', 'personalRequest']);

                    if (!empty($recruitment->email)) {
                        $emailContent = GenerateMessageAtsEmail::bodyEmailRejectKandidat($recruitment);
                        $subject = "Informasi Hasil Seleksi - PT Inti Surya Laboratorium";
                        
                        SendEmail::where('to', $recruitment->email)
                                    ->where('subject', $subject)
                                    ->where('body', $emailContent)
                                    ->noReply()
                                    ->where('cc', \App\Services\GenerateMessageAtsEmail::hrManagementCcEmails())->replyToAtsHrd()
                                    ->send();
                    }

                    // DISABLED: WhatsApp rejection info (kebijakan HRD — notifikasi rejection via email saja)
                    // $phone = $recruitment->no_telepon ?: ($recruitment->no_hp ?? null);
                    // if (!empty($phone)) {
                    //     $waGen = new GenerateMessageAtsWhatsapp($recruitment);
                    //     $waMessage = $waGen->RejectedCandidateSelection();
                    //     $sendWa = new SendWhatsapp($phone, $waMessage);
                    //     $sendWa->send();
                    // }
                } catch (\Throwable $th) {
                    Log::error('Gagal mengirim notifikasi reject kandidat: ' . $th->getMessage());
                }
            }

            DB::commit();
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(["message" => $th->getMessage(), "line" => $th->getLine(), "file" => $th->getFile()], 500);
        }

        if ($request->decision === 'approve') {
            try {
                $this->dispatchHasilInterviewUserApprovalEmail(
                    $recruitment,
                    $pr,
                    $interview,
                    $request->decision
                );
            } catch (\Throwable $th) {
                Log::error('Gagal mengirim email persetujuan kandidat: ' . $th->getMessage(), [
                    'new_recruitment_id' => $recruitment->id ?? null,
                    'line' => $th->getLine(),
                    'file' => $th->getFile(),
                ]);
            }

            try {
                app(AtsNotificationService::class)->userInterviewApproved($recruitment, $pr);
            } catch (\Throwable $th) {
                Log::error('Gagal mengirim notifikasi persetujuan interview user: ' . $th->getMessage(), [
                    'new_recruitment_id' => $recruitment->id ?? null,
                ]);
            }

            app(RecruitmentDecisionActionTelegramService::class)->notifyCandidateApprovalRequest($recruitment, [
                'approved_by' => $this->karyawan,
                'sallary_offer_user' => $salaryNormalized ?? null,
            ]);
        }

        return response()->json(['message' => 'Keputusan berhasil disimpan!']);
    }

    private function dispatchHasilInterviewUserApprovalEmail(
        $recruitment,
        $pr,
        $interview,
        string $decision,
        $targetEmail = null
    ): array {
        $service = app(GenerateAssessmentDocumentService::class);
        $documentService = app(CandidateDocumentAttachmentService::class);

        $assessmentData = $service->tryGenerateTempAttachments((int) $recruitment->id);
        $assessmentAttachments = $service->mapDocumentsToAttachmentLabels(
            $assessmentData['documents'] ?? []
        );
        $candidateDocumentAttachments = $documentService->listAttachmentLabels((int) $recruitment->id);
        $candidateDocumentSendAttachments = $documentService->buildSendEmailAttachments((int) $recruitment->id);

        $emailContent = GenerateMessageAtsEmail::bodyEmailHasilInterviewUser(
            $recruitment,
            $pr,
            $interview,
            $decision,
            $assessmentAttachments,
            $candidateDocumentAttachments
        );

        return $this->sendHasilInterviewUserApprovalEmail(
            trim((string) ($targetEmail ?: env('EMAIL_DIREKTUR_IBU'))),
            'Permohonan Persetujuan Kandidat - ' . $recruitment->nama_lengkap,
            $emailContent,
            $assessmentData,
            $candidateDocumentSendAttachments,
            (int) $recruitment->id,
            (string) $recruitment->nama_lengkap
        );
    }

    private function sendHasilInterviewUserApprovalEmail(
        string $targetEmail,
        string $subject,
        string $emailContent,
        array $assessmentData = [],
        array $candidateDocumentAttachments = [],
        ?int $recruitmentIdForPush = null,
        ?string $candidateNameForPush = null
    ): array {
        if ($targetEmail === '') {
            throw new \RuntimeException('target_email atau EMAIL_DIREKTUR_IBU belum diisi');
        }

        $service = app(GenerateAssessmentDocumentService::class);
        $documents = $assessmentData['documents'] ?? [];
        $attachments = array_merge(
            $service->buildSendEmailAttachments($documents),
            $candidateDocumentAttachments
        );
        $assessmentLabels = $service->mapDocumentsToAttachmentLabels($documents);

        try {
            $emailQuery = SendEmail::where('to', $targetEmail)
                ->where('subject', $subject)
                ->where('body', $emailContent)
                ->noReply();

            if (!empty($attachments)) {
                $emailQuery->where('attachment', $attachments);
            }

            $emailQuery->send();

            if ($recruitmentIdForPush !== null && $candidateNameForPush !== null) {
                app(\App\Services\ApprovalAppFcmService::class)->notifyPendingKandidatForIbuEmail(
                    $targetEmail,
                    $recruitmentIdForPush,
                    $candidateNameForPush
                );
            }

            return [
                'sent' => true,
                'assessment_attachment_count' => count($assessmentLabels),
                'assessment_attachments' => array_map(function ($label) {
                    return $label['name'] ?? '';
                }, $assessmentLabels),
                'candidate_document_attachment_count' => count($candidateDocumentAttachments),
                'candidate_document_attachments' => array_map(function ($attachment) {
                    return $attachment['name'] ?? '';
                }, $candidateDocumentAttachments),
                'assessment_failed_sessions' => $assessmentData['failed_sessions'] ?? [],
                'assessment_skipped_reason' => $assessmentData['skipped_reason'] ?? null,
            ];
        } finally {
            $service->cleanupDocuments($documents);
        }
    }

    /**
     * Testing endpoint: preview / kirim email Permohonan Persetujuan Kandidat.
     * Load data dari DB berdasarkan new_recruitment_id (mirror submitUserDecision approve).
     */
    public function testEmailHasilInterviewUser(Request $request)
    {
        $recruitmentId = (int) ($request->input('new_recruitment_id') ?? $request->input('id') ?? 0);
        if ($recruitmentId <= 0) {
            return response()->json(['message' => 'new_recruitment_id wajib diisi'], 422);
        }

        $decision = $request->input('decision') === 'reject' ? 'reject' : 'approve';
        $send = filter_var($request->input('send', false), FILTER_VALIDATE_BOOLEAN);
        $format = strtolower((string) $request->input('format', 'json')) === 'html' ? 'html' : 'json';
        $ensureToken = filter_var($request->input('ensure_token', true), FILTER_VALIDATE_BOOLEAN);

        $recruitment = NewRecruitment::find($recruitmentId);
        if (!$recruitment) {
            return response()->json([
                'message' => 'Data kandidat tidak ditemukan',
                'new_recruitment_id' => $recruitmentId,
            ], 404);
        }

        $pr = PersonnelRequest::with(['detailDivisi', 'detailPosisi', 'detailCabang'])
            ->find($recruitment->personnel_request_id);
        if (!$pr) {
            return response()->json(['message' => 'Data personnel request tidak ditemukan'], 422);
        }

        $interview = RecruitmentInterview::where('new_recruitment_id', $recruitmentId)
            ->where('stage', 'user')
            ->where('is_active', 1)
            ->orderBy('id', 'desc')
            ->first();

        $hrdInterview = RecruitmentInterview::where('new_recruitment_id', $recruitmentId)
            ->where('stage', 'hrd')
            ->where('is_active', 1)
            ->orderBy('id', 'desc')
            ->first();

        if ($ensureToken && empty($recruitment->token_approval)) {
            $tokenService = new GenerateToken();
            $tokenKey = $pr->id . $recruitment->nama_lengkap . 'approval-test' . str_replace('.', '', microtime(true));
            $recruitment->token_approval = $tokenService->encrypt(
                md5($tokenKey) . '|' . $tokenService->encrypt(date('Y-m-d'))
            );
        }

        try {
            $service = app(GenerateAssessmentDocumentService::class);
            $documentService = app(CandidateDocumentAttachmentService::class);
            $assessmentData = ['documents' => [], 'failed_sessions' => [], 'skipped_reason' => null];
            $assessmentAttachments = [];
            $candidateDocumentAttachments = [];
            $candidateDocumentSendAttachments = [];

            if ($decision === 'approve') {
                $candidateDocumentAttachments = $documentService->listAttachmentLabels($recruitmentId);

                if ($send) {
                    $assessmentData = $service->tryGenerateTempAttachments($recruitmentId);
                    $assessmentAttachments = $service->mapDocumentsToAttachmentLabels(
                        $assessmentData['documents'] ?? []
                    );
                    $candidateDocumentSendAttachments = $documentService->buildSendEmailAttachments($recruitmentId);
                } else {
                    $assessmentAttachments = $service->listAttachmentLabels($recruitmentId);
                }
            }

            $emailContent = GenerateMessageAtsEmail::bodyEmailHasilInterviewUser(
                $recruitment,
                $pr,
                $interview,
                $decision,
                $assessmentAttachments,
                $candidateDocumentAttachments
            );

            $subject = 'Permohonan Persetujuan Kandidat - ' . $recruitment->nama_lengkap;
            $targetEmail = trim((string) ($request->input('target_email') ?: env('EMAIL_DIREKTUR_IBU', '')));

            $meta = [
                'new_recruitment_id' => $recruitment->id,
                'nama_lengkap' => $recruitment->nama_lengkap,
                'personnel_request_id' => $pr->id,
                'decision' => $decision,
                'subject' => $subject,
                'target_email' => $targetEmail,
                'sent' => false,
                'sources' => [
                    'new_recruitment' => true,
                    'personnel_request' => true,
                    'master_jabatan' => (bool) optional($pr->detailPosisi)->nama_jabatan,
                    'master_cabang' => (bool) optional($pr->detailCabang)->nama_cabang,
                    'interview_user' => (bool) $interview,
                    'interview_hrd' => (bool) $hrdInterview,
                    'candidate_profile' => (bool) DB::table('candidate_profiles')
                        ->where('new_recruitment_id', $recruitmentId)->exists(),
                    'candidate_educations' => (int) DB::table('candidate_educations')
                        ->where('new_recruitment_id', $recruitmentId)->where('is_active', 1)->count(),
                    'candidate_medical' => (bool) DB::table('candidate_medical_informations')
                        ->where('new_recruitment_id', $recruitmentId)->exists(),
                ],
                'token_approval_preview' => !empty($recruitment->token_approval),
                'picture' => $recruitment->picture,
            ];

            if ($decision === 'approve' && !$send) {
                $meta = array_merge($meta, [
                    'assessment_attachment_count' => count($assessmentAttachments),
                    'assessment_attachments' => array_map(function ($label) {
                        return $label['name'] ?? '';
                    }, $assessmentAttachments),
                    'candidate_document_attachment_count' => count($candidateDocumentAttachments),
                    'candidate_document_attachments' => array_map(function ($label) {
                        return $label['name'] ?? '';
                    }, $candidateDocumentAttachments),
                    'assessment_failed_sessions' => $assessmentData['failed_sessions'] ?? [],
                    'assessment_skipped_reason' => $assessmentData['skipped_reason'] ?? null,
                ]);
            }

            if ($send) {
                if ($targetEmail === '') {
                    return response()->json([
                        'message' => 'target_email atau EMAIL_DIREKTUR_IBU belum diisi',
                        'meta' => $meta,
                    ], 422);
                }

                if ($decision === 'approve') {
                    $sendResult = $this->sendHasilInterviewUserApprovalEmail(
                        $targetEmail,
                        $subject,
                        $emailContent,
                        $assessmentData,
                        $candidateDocumentSendAttachments,
                        (int) $recruitment->id,
                        (string) $recruitment->nama_lengkap
                    );
                    $meta = array_merge($meta, $sendResult);
                } else {
                    SendEmail::where('to', $targetEmail)
                        ->where('subject', $subject)
                        ->where('body', $emailContent)
                        ->noReply()
                        ->send();

                    $meta['sent'] = true;
                }
            }

            if ($format === 'html') {
                return response($emailContent)->header('Content-Type', 'text/html; charset=UTF-8');
            }

            return response()->json([
                'status' => 'success',
                'meta' => $meta,
                'html' => $emailContent,
            ]);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
                'line' => $th->getLine(),
                'file' => $th->getFile(),
            ], 500);
        }
    }

    public function generateDocumentAssessment(Request $request)
    {
        $recruitmentId = (int) ($request->input('new_recruitment_id') ?: $request->input('recruitment_id') ?: $request->input('id'));
        if ($recruitmentId <= 0) {
            return response()->json(['message' => 'Parameter new_recruitment_id wajib diisi'], 400);
        }

        try {
            $service = app(GenerateAssessmentDocumentService::class);
            $data = $service->generateForRecruitment($recruitmentId);

            return response()->json([
                'status' => 'success',
                'message' => 'Dokumen assessment berhasil dibuat.',
                'data' => $data,
            ], 200);
        } catch (\RuntimeException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        } catch (\Throwable $th) {
            Log::error('PersonnelRequestController@generateDocumentAssessment: ' . $th->getMessage(), [
                'recruitment_id' => $recruitmentId,
                'line' => $th->getLine(),
                'file' => $th->getFile(),
            ]);

            return response()->json([
                'message' => 'Gagal membuat dokumen assessment.',
                'error' => $th->getMessage(),
            ], 500);
        }
    }

    private function constrainCountedApplicants($query)
    {
        $query->where('is_active', 1)
            ->whereRaw('COALESCE(is_rejected_kandidat, 0) = 0')
            ->whereRaw("LOWER(TRIM(COALESCE(status, ''))) NOT IN ('assessment', 'hired', 'training')");
    }

    /**
     * Kandidat yang memenuhi kebutuhan: masih hired atau sudah migrasi ke master (training/completed).
     */
    private function constrainCountedFulfilledRecruitments($query)
    {
        $query->whereRaw("LOWER(TRIM(COALESCE(status, ''))) IN ('hired', 'training', 'completed')");
    }

    private function resolveCandidateBirthDateForShio($row): ?string
    {
        if (!empty($row->tanggal_lahir)) {
            return (string) $row->tanggal_lahir;
        }

        foreach (['tempat_tanggal_lahir', 'tempat_lahir'] as $field) {
            if (empty($row->{$field})) {
                continue;
            }
            $value = trim((string) $row->{$field});
            if ($value !== '' && ShioElemenHelper::parseBirthDateParts($value)) {
                return $value;
            }
        }

        $ttl = $this->getCandidateTtlString($row);
        if ($ttl && ShioElemenHelper::parseBirthDateParts($ttl)) {
            return $ttl;
        }

        return $ttl ?: null;
    }

    private function resolveCandidateShioElemen($row): array
    {
        $birthDate = $this->resolveCandidateBirthDateForShio($row);

        return ShioElemenHelper::resolve(
            $birthDate,
            $row->shio ?? null,
            $row->elemen ?? null
        );
    }

    private function getCandidateTtlString($row)
    {
        if (!empty($row->tempat_tanggal_lahir)) {
            return $row->tempat_tanggal_lahir;
        }
        $parts = [];
        if (!empty($row->tempat_lahir)) {
            $parts[] = $row->tempat_lahir;
        }
        if (!empty($row->tanggal_lahir)) {
            $parts[] = $row->tanggal_lahir;
        }

        return count($parts) > 0 ? implode(', ', $parts) : null;
    }

    private function extractCandidateBirthYear($row)
    {
        $ttl = is_string($row) ? $row : $this->getCandidateTtlString($row);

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

        if (!$ttl) {
            return null;
        }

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

    private function whereAnyExistingNewRecruitmentLike($query, array $columns, $keyword)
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

    private function filterCandidateUsiaColumn($q, $keyword)
    {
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

            $this->whereAnyExistingNewRecruitmentLike($sub, ['tempat_tanggal_lahir', 'tempat_lahir'], $keyword);
        });
    }

}
