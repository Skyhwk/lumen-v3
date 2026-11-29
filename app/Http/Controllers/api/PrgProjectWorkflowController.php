<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Http\Controllers\api\Concerns\PrgProjectAccess;
use App\Models\PrgProject;
use App\Models\PrgTimeLog;
use App\Models\PrgWorkPackage;
use App\Services\PrgProjectRules;
use App\Services\PrgProjectWorkflowService;
use Carbon\Carbon;
use Illuminate\Http\Request;

class PrgProjectWorkflowController extends Controller
{
    use PrgProjectAccess;

    protected $workflow;

    public function __construct(Request $request, PrgProjectWorkflowService $workflow)
    {
        parent::__construct($request);
        $this->workflow = $workflow;
    }

    private function loadOwnedPackage(int $id): ?PrgWorkPackage
    {
        $pkg = PrgWorkPackage::where('is_active', true)->find($id);
        if (!$pkg) {
            return null;
        }

        if (!$this->isProgrammingSpv() && (int) $pkg->assignee_karyawan_id !== (int) $this->user_id) {
            return null;
        }

        return $pkg;
    }

    private function rejectIfFrozen(PrgWorkPackage $pkg)
    {
        $status = PrgProject::query()->where('id', $pkg->project_id)->value('status');
        $message = $this->frozenProjectMessage($status);
        if ($message) {
            return response()->json(['message' => $message], 422);
        }

        return null;
    }

    public function startDev(Request $request)
    {
        try {
            $this->ensureItProgramming();
            $pkg = $this->loadOwnedPackage((int) $request->id);
            if (!$pkg) {
                return response()->json(['message' => 'Paket tidak ditemukan atau bukan assignee'], 403);
            }
            if ($blocked = $this->rejectIfFrozen($pkg)) {
                return $blocked;
            }

            if (!in_array($pkg->status, ['todo', 'rework', 'in_dev'], true)) {
                return response()->json(['message' => 'Status paket tidak valid untuk start dev'], 422);
            }

            if (in_array($pkg->status, ['todo', 'rework'], true)) {
                $depId = (int) ($pkg->depends_on_package_id ?? 0);
                $depStatus = null;
                if ($depId > 0) {
                    $dep = PrgWorkPackage::query()->where('is_active', true)->find($depId);
                    $depStatus = $dep->status ?? null;
                    if (!$dep || !PrgProjectRules::isDependencySatisfied($depId, $depStatus)) {
                        $label = $dep
                            ? ($dep->code . ' — ' . $dep->title)
                            : 'paket prasyarat';

                        return response()->json([
                            'message' => 'Paket ini berurutan. Selesaikan dulu ' . $label . ' sebelum mulai develop.',
                        ], 422);
                    }
                }
            }

            $openDev = PrgTimeLog::query()
                ->where('work_package_id', $pkg->id)
                ->where('log_type', 'dev')
                ->whereNull('ended_at')
                ->first();
            if ($pkg->status === 'in_dev' && $openDev) {
                return response()->json(['success' => true, 'message' => 'Develop sudah berjalan']);
            }

            $pkg->status = 'in_dev';
            $pkg->dev_started_at = $pkg->dev_started_at ?? Carbon::now();
            $pkg->updated_by = $this->user_id;
            $pkg->save();

            $this->workflow->startTimeLog($pkg->id, 'dev', $this->user_id);
            $this->workflow->markProjectInProgressIfNeeded($pkg->project_id, $this->user_id);

            return response()->json(['success' => true, 'message' => 'Develop dimulai']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function finishDev(Request $request)
    {
        try {
            $this->ensureItProgramming();
            $pkg = $this->loadOwnedPackage((int) $request->id);
            if (!$pkg) {
                return response()->json(['message' => 'Paket tidak ditemukan atau bukan assignee'], 403);
            }
            if ($blocked = $this->rejectIfFrozen($pkg)) {
                return $blocked;
            }

            if ($pkg->status !== 'in_dev') {
                return response()->json(['message' => 'Paket belum dalam develop'], 422);
            }

            $this->workflow->closeOpenTimeLog($pkg->id, $this->user_id);
            $pkg->dev_finished_at = Carbon::now();
            $pkg->status = 'in_test';
            $pkg->updated_by = $this->user_id;
            $pkg->save();

            $this->workflow->recalcProjectActualHours($pkg->project_id);

            return response()->json(['success' => true, 'message' => 'Develop selesai, lanjut tes']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function startTest(Request $request)
    {
        try {
            $this->ensureItProgramming();
            $pkg = $this->loadOwnedPackage((int) $request->id);
            if (!$pkg) {
                return response()->json(['message' => 'Paket tidak ditemukan atau bukan assignee'], 403);
            }
            if ($blocked = $this->rejectIfFrozen($pkg)) {
                return $blocked;
            }

            if ($pkg->status !== 'in_test') {
                return response()->json(['message' => 'Paket belum siap ditest'], 422);
            }

            $pkg->test_started_at = Carbon::now();
            $pkg->updated_by = $this->user_id;
            $pkg->save();

            $this->workflow->startTimeLog($pkg->id, 'test', $this->user_id);

            return response()->json(['success' => true, 'message' => 'Tes dimulai']);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }

    public function finishTest(Request $request)
    {
        try {
            $this->ensureItProgramming();
            $pkg = $this->loadOwnedPackage((int) $request->id);
            if (!$pkg) {
                return response()->json(['message' => 'Paket tidak ditemukan atau bukan assignee'], 403);
            }
            if ($blocked = $this->rejectIfFrozen($pkg)) {
                return $blocked;
            }

            if ($pkg->status !== 'in_test') {
                return response()->json(['message' => 'Paket belum dalam fase tes'], 422);
            }

            $passed = filter_var($request->input('passed', true), FILTER_VALIDATE_BOOLEAN);
            $notes = $request->input('notes');
            if ($passed) {
                $pkg->handoff_note = $notes;
            }

            $attachmentPath = null;
            if ($request->hasFile('attachment')) {
                $file = $request->file('attachment');
                $ext = strtolower((string) $file->getClientOriginalExtension());
                if (!in_array($ext, ['jpg', 'jpeg', 'png', 'pdf', 'webp'], true)) {
                    return response()->json(['message' => 'Lampiran hanya jpg, png, pdf, atau webp'], 422);
                }
                $folder = public_path('uploads/prg-package-qa');
                if (!is_dir($folder) && !mkdir($folder, 0755, true) && !is_dir($folder)) {
                    return response()->json(['message' => 'Gagal membuat folder lampiran'], 500);
                }
                $fileName = 'pkg-' . $pkg->id . '-' . date('YmdHis') . '.' . $ext;
                if (!$file->move($folder, $fileName)) {
                    return response()->json(['message' => 'Gagal menyimpan lampiran'], 500);
                }
                $attachmentPath = 'uploads/prg-package-qa/' . $fileName;
            }

            $this->workflow->finishPackageTest(
                $pkg,
                $this->user_id,
                $passed ? 'passed' : 'failed',
                $notes,
                $attachmentPath
            );

            return response()->json([
                'success' => true,
                'message' => $passed ? 'Tes lulus, paket selesai' : 'Tes gagal, kembali develop',
            ]);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 500);
        }
    }
}