<?php

namespace App\Http\Controllers\api\Concerns;

use App\Services\TqcDirectApprovalService;
use App\Services\TqcDirectSnapshotService;
use Illuminate\Http\Request;

trait TqcDirectApprovalActions
{
    abstract protected function tqcDirectMenu(Request $request = null): string;

    protected function tqcSnapshots(Request $request, string $noLhp): TqcDirectSnapshotService
    {
        return $request->attributes->get(TqcDirectSnapshotService::class)
            ?? new TqcDirectSnapshotService($noLhp, $this->tqcDirectMenu($request));
    }

    protected function tqcDirectService(Request $request = null): TqcDirectApprovalService
    {
        return new TqcDirectApprovalService($this->tqcDirectMenu($request), $this->karyawan);
    }

    public function index(Request $request)
    {
        return $this->tqcDirectService($request)->index();
    }

    public function previewApproval(Request $request)
    {
        return $this->tqcDirectService($request)->previewApproval($request);
    }

    public function detailHasil(Request $request)
    {
        return $this->tqcDirectService($request)->detailHasil($request, function ($noLhp, $source) use ($request) {
            $clone = clone $request;
            if ($source !== null) {
                $clone->attributes->set(TqcDirectSnapshotService::class, $source);
            }
            $clone->merge(['cfr' => $noLhp, 'no_lhp' => $noLhp]);
            $response = $this->getTrend($clone);
            $payload = $response->getData(true);
            return $payload['data'] ?? [];
        });
    }

    public function approveData(Request $request)
    {
        return $this->tqcDirectService($request)->approveData($request);
    }

    public function handleApproveSelected(Request $request)
    {
        return $this->tqcDirectService($request)->handleApproveSelected($request);
    }

    public function handleRejectSelected(Request $request)
    {
        return $this->tqcDirectService($request)->handleRejectSelected($request);
    }

    public function rejectData(Request $request)
    {
        return $this->tqcDirectService($request)->rejectData($request);
    }
}
