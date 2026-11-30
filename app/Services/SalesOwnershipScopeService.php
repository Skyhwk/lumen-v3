<?php

namespace App\Services;

use App\Models\MasterKaryawan;
use App\Models\QuotationKontrakH;
use App\Models\QuotationNonKontrak;
use Illuminate\Http\JsonResponse;

/**
 * Scope akses customer / quotation berdasarkan sales ownership.
 *
 * SO(24) / CRO(148) / SE — milik sendiri.
 * Sales Manager(15) / SPV(21) / CRM Manager(157) — tree atasan_langsung (tanpa SE).
 * Lainnya (22, Senior Manager, admin, …) — tidak dibatasi.
 */
class SalesOwnershipScopeService
{
    /** @var int[] */
    private array $leadershipJabatanIds = [15, 21, 157];

    /**
     * @return int[]
     */
    public function salesExecutiveIds(): array
    {
        return array_values(array_filter(array_map(
            'intval',
            array_map('trim', explode(',', (string) env('SALES_EXECUTIVE', '41')))
        )));
    }

    /**
     * @return int[]
     */
    public function salesLeadershipJabatanIds(): array
    {
        return $this->leadershipJabatanIds;
    }

    /**
     * null = tidak dibatasi; int[] = whereIn/where sales_id.
     *
     * @return int[]|null
     */
    public function resolveSalesIds(?int $userId = null, ?int $jabatan = null): ?array
    {
        $userId = $userId ?? $this->viewerUserId();
        if (!$userId) {
            return [];
        }

        $karyawan = $this->viewerKaryawan($userId);
        $jabatan = $jabatan ?? (int) (optional($karyawan)->id_jabatan ?? 0);

        if (
            in_array($jabatan, [24, 148], true)
            || in_array($userId, $this->salesExecutiveIds(), true)
        ) {
            return [$userId];
        }

        if (in_array($jabatan, $this->salesLeadershipJabatanIds(), true)) {
            $rootId = (int) (optional($karyawan)->id ?? $userId);

            return $this->collectDescendantSalesIds($rootId);
        }

        return null;
    }

    /**
     * Nama karyawan dalam scope (Request QR filter via created_by).
     *
     * @return string[]|null
     */
    public function resolveSalesNames(?int $userId = null): ?array
    {
        $ids = $this->resolveSalesIds($userId);
        if ($ids === null) {
            return null;
        }
        if ($ids === []) {
            return [];
        }

        return MasterKaryawan::whereIn('id', $ids)
            ->pluck('nama_lengkap')
            ->filter()
            ->values()
            ->all();
    }

    /**
     * @param  \Illuminate\Database\Eloquent\Builder|\Illuminate\Database\Query\Builder  $query
     * @return mixed
     */
    public function applyToQuery($query, string $column = 'sales_id', ?int $userId = null)
    {
        $ids = $this->resolveSalesIds($userId);
        if ($ids === null) {
            return $query;
        }
        if ($ids === []) {
            return $query->whereRaw('0 = 1');
        }
        if (count($ids) === 1) {
            return $query->where($column, $ids[0]);
        }

        return $query->whereIn($column, $ids);
    }

    public function canAccess($salesId, ?int $userId = null): bool
    {
        $ids = $this->resolveSalesIds($userId);
        if ($ids === null) {
            return true;
        }

        return in_array((int) $salesId, array_map('intval', $ids), true);
    }

    public function denyIfCannotAccess($salesId, ?int $userId = null): ?JsonResponse
    {
        if ($this->canAccess($salesId, $userId)) {
            return null;
        }

        return response()->json([
            'message' => 'Anda tidak memiliki akses ke data ini.',
        ], 403);
    }

    /**
     * @return array{0: mixed, 1: JsonResponse|null}
     */
    public function loadQuotationWithAccess($id, $mode, ?int $userId = null): array
    {
        $mode = strtolower(trim((string) $mode));
        if ($mode === 'kontrak') {
            $row = QuotationKontrakH::where('id', $id)->where('is_active', true)->first();
        } else {
            $row = QuotationNonKontrak::where('id', $id)->where('is_active', true)->first();
        }

        if (!$row) {
            return [null, response()->json(['message' => 'Data quotation tidak ditemukan.'], 404)];
        }

        return [$row, $this->denyIfCannotAccess($row->sales_id ?? null, $userId)];
    }

    public function isSalesDepartmentKaryawan(MasterKaryawan $karyawan): bool
    {
        $karyawan->loadMissing('divisi');

        $divisiName = strtoupper(trim((string) optional($karyawan->divisi)->nama_divisi));
        if ($divisiName !== '' && $this->containsSalesDeptKeyword($divisiName)) {
            return true;
        }

        $departemen = strtoupper(trim((string) ($karyawan->departemen ?? '')));
        if ($departemen !== '' && $this->containsSalesDeptKeyword($departemen)) {
            return true;
        }

        $grade = strtoupper(trim((string) ($karyawan->grade ?? '')));

        return in_array($grade, ['SENIOR MANAGER', 'MANAGER', 'SUPERVISOR'], true);
    }

    /**
     * @return int[]
     */
    public function collectDescendantSalesIds(int $rootId): array
    {
        $executiveSet = array_flip($this->salesExecutiveIds());

        if (isset($executiveSet[$rootId])) {
            return [$rootId];
        }

        $result = [$rootId];
        $queue = [$rootId];
        $seen = [$rootId => true];

        while ($queue) {
            $current = array_shift($queue);
            $children = MasterKaryawan::where('is_active', true)
                ->where(function ($q) use ($current) {
                    $q->whereJsonContains('atasan_langsung', (string) $current)
                        ->orWhereJsonContains('atasan_langsung', $current);
                })
                ->pluck('id')
                ->all();

            foreach ($children as $childId) {
                $childId = (int) $childId;
                if (isset($seen[$childId]) || isset($executiveSet[$childId])) {
                    continue;
                }
                $seen[$childId] = true;
                $result[] = $childId;
                $queue[] = $childId;
            }
        }

        return $result;
    }

    private function containsSalesDeptKeyword(string $value): bool
    {
        return str_contains($value, 'SALES')
            || str_contains($value, 'PENJUALAN')
            || str_contains($value, 'MARKETING SALES');
    }

    private function viewerUserId(): ?int
    {
        $user = request()->attributes->get('user');
        $id = optional(optional($user)->karyawan)->id;

        return $id ? (int) $id : null;
    }

    private function viewerKaryawan(?int $userId = null): ?MasterKaryawan
    {
        if ($userId) {
            return MasterKaryawan::find($userId);
        }

        $user = request()->attributes->get('user');

        return optional($user)->karyawan;
    }
}
