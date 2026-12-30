<?php

namespace App\Services;

use App\Models\DebuPersonalHeader;
use App\Models\DirectLainHeader;
use App\Models\DustFallHeader;
use App\Models\ErgonomiHeader;
use App\Models\HasilAnalisaUdara;
use App\Models\HasilDirectUdara;
use App\Models\IklimHeader;
use App\Models\LingkunganHeader;
use App\Models\MedanLmHeader;
use App\Models\MicrobioHeader;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Models\PartikulatHeader;
use App\Models\PencahayaanHeader;
use App\Models\SinarUvHeader;
use App\Models\Subkontrak;
use App\Models\WsValueUdara;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class WsFinalUdaraApprovalService
{
    public const TIPE_DIRECT = 'direct';
    public const TIPE_ANALYST = 'analyst';
    public const TIPE_LEGACY = 'legacy';

    private const DIRECT_MENUS = [
        'LINGKUNGAN_HIDUP',
        'LINGKUNGAN_KERJA',
        'DIRECT_LAIN',
        'PARTIKULAT_METER',
        'IKLIM_PANAS',
        'IKLIM_DINGIN',
        'PENCAHAYAAN',
    ];

    private const DATA_TYPE_MAP = [
        'lingkungan' => [LingkunganHeader::class, 'lingkungan_header', 'is_approved'],
        'direct' => [DirectLainHeader::class, 'directlain_header', 'is_approve'],
        'partikulat' => [PartikulatHeader::class, 'partikulat_header', 'is_approve'],
        'microbio' => [MicrobioHeader::class, 'microbio_header', 'is_approved'],
        'debu_personal' => [DebuPersonalHeader::class, 'debu_personal_header', 'is_approved'],
        'dustfall' => [DustFallHeader::class, 'dustfall_header', 'is_approved'],
        'sinar_uv' => [SinarUvHeader::class, 'sinaruv_header', 'is_approve'],
        'medan_lm' => [MedanLmHeader::class, 'medanlm_header', 'is_approve'],
        'subKontrak' => [Subkontrak::class, 'subkontrak', 'is_approve'],
        'ergonomi' => [ErgonomiHeader::class, 'ergonomi_header', 'is_approve'],
        'iklim' => [IklimHeader::class, 'isbb_header', 'is_approve'],
        'pencahayaan' => [PencahayaanHeader::class, 'pencahayaan_header', 'is_approved'],
    ];

    public function findOrder(?string $noSampel, $orderId = null): ?OrderDetail
    {
        if ($orderId) {
            $order = OrderDetail::where('id', $orderId)->where('is_active', true)->first();
            if ($order) {
                return $order;
            }
        }
        if (!$noSampel) {
            return null;
        }

        return OrderDetail::where('no_sampel', $noSampel)
            ->where('is_active', true)
            ->orderByDesc('id')
            ->first();
    }

    public function orderParameters(OrderDetail $order): array
    {
        $raw = $order->parameter;
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        if (!is_array($raw)) {
            return [];
        }

        $parameters = [];
        foreach ($raw as $item) {
            $value = trim((string) $item);
            if ($value === '') {
                continue;
            }
            $parts = explode(';', $value, 2);
            $id = isset($parts[1]) && ctype_digit(trim($parts[0])) ? (int) trim($parts[0]) : null;
            $name = trim(isset($parts[1]) ? $parts[1] : $parts[0]);
            if ($name === '') {
                continue;
            }
            $parameters[] = [
                'id_parameter' => $id,
                'parameter' => $name,
                'token' => $value,
            ];
        }

        return $parameters;
    }

    public function resolveOrderSources(OrderDetail $order): array
    {
        $sources = [];
        foreach ($this->orderParameters($order) as $parameter) {
            $source = $this->resolveParameterSource($order, $parameter);
            if ($source) {
                $sources[] = $source;
            }
        }

        return $sources;
    }

    public function resolveParameterSource(OrderDetail $order, array $parameter, ?Request $request = null): ?array
    {
        if ($request && strtoupper((string) $request->sumber_hasil) === 'ANALIS') {
            $analyst = $this->findAnalyst($order, $parameter, $request);
            if ($analyst) {
                return $analyst;
            }
        }

        $direct = $this->findDirect($order, $parameter, $request);
        if ($direct) {
            $menu = (string) $direct->kode_menu;
            $readMode = $this->directReadMode($menu);
            if ($readMode === 'direct' || $readMode === 'compare') {
                return $this->sourceFromDirect($order, $direct, $parameter);
            }
        }

        $analyst = $this->findAnalyst($order, $parameter, $request);
        if ($analyst) {
            return $analyst;
        }

        if ($direct) {
            return $this->sourceFromDirect($order, $direct, $parameter);
        }

        return $this->findLegacySource($order, $parameter, $request);
    }

    public function syncParameterAction(Request $request, ?string $actor): void
    {
        $order = $this->findOrder($request->no_sampel, $request->id_order_detail ?? $request->order_id ?? null);
        if (!$order) {
            return;
        }

        $parameter = $this->parameterFromRequest($order, $request);
        $source = $this->resolveParameterSource($order, $parameter, $request);
        if (!$source) {
            return;
        }

        $approved = $this->parameterApprovedAfterAction($source, $request);
        $this->syncStoredApproval($source, $approved, $actor, $request->input('nab'));

        if ($approved) {
            $this->writeSnapshot($order, $source, $actor, $request->all());
        } else {
            $this->deleteParameterDetail($order, $source['parameter']);
        }
    }

    public function rejectParameterAction(Request $request, ?string $actor): void
    {
        $order = $this->findOrder($request->no_sampel, $request->id_order_detail ?? $request->order_id ?? null);
        if (!$order && $request->id) {
            $header = $this->legacyHeaderFromRequest($request);
            if ($header) {
                $order = $this->findOrder($header->getAttribute('no_sampel'));
                $request->merge([
                    'no_sampel' => $header->getAttribute('no_sampel'),
                    'parameter' => $request->parameter ?: $header->getAttribute('parameter'),
                ]);
            }
        }
        if (!$order) {
            return;
        }

        $parameter = $this->parameterFromRequest($order, $request);
        $source = $this->resolveParameterSource($order, $parameter, $request);
        $this->rejectStoredSource($order, $parameter, $source, $actor, $request->note);
        $this->deleteParameterDetail($order, $parameter['parameter']);
    }

    public function deleteSelectedDetail(OrderDetail $order, string $parameter): void
    {
        $this->deleteParameterDetail($order, $parameter);
    }

    public function snapshotWorksheet(OrderDetail $order, ?string $actor, array $detailData = [], bool $requireReady = false): array
    {
        $ready = $this->worksheetReady($order);
        if ($requireReady && !$ready['ready']) {
            return $ready;
        }

        $submitted = [];
        foreach ($detailData as $row) {
            if (!is_array($row)) {
                continue;
            }
            $name = trim((string) ($row['parameter'] ?? ''));
            if ($name !== '') {
                $submitted[mb_strtolower($name)] = $row;
            }
        }

        foreach ($this->resolveOrderSources($order) as $source) {
            if (!$source['tested'] || !$this->sourceLhpsApproved($source)) {
                continue;
            }
            $extra = $submitted[mb_strtolower($source['parameter'])] ?? [];
            if (!empty($extra['nilai_uji'])) {
                $source['hasil'] = (string) $extra['nilai_uji'];
            }
            $this->syncStoredApproval($source, true, $actor, $extra['nab'] ?? null);
            $this->writeSnapshot($order, $source, $actor, $extra);
        }

        return $ready;
    }

    public function markSampleApproved(OrderDetail $order, ?string $actor): void
    {
        $lingkungan = app(WsFinalUdaraLingkunganHasilService::class)->isLingkunganOrder($order);
        foreach ($this->resolveOrderSources($order) as $source) {
            if (!$source['tested']) {
                continue;
            }
            if ($lingkungan && !$this->sourceLhpsApproved($source)) {
                continue;
            }
            if (!$lingkungan) {
                $this->setLegacyLhps($source, true);
                $this->syncStoredApproval($source, true, $actor, null);
            }
        }
        $this->snapshotWorksheet($order, $actor, [], false);
    }

    public function rejectSample(OrderDetail $order, ?string $actor, ?string $note = null): void
    {
        foreach ($this->resolveOrderSources($order) as $source) {
            $this->rejectStoredSource($order, [
                'id_parameter' => $source['id_parameter'],
                'parameter' => $source['parameter'],
            ], $source, $actor, $note);
        }

        HasilDirectUdara::where('id_order_detail', $order->id)
            ->where('is_active', 1)
            ->update([
                'is_approved' => 0,
                'lhps' => 0,
                'approved_tc_by' => null,
                'approved_tc_at' => null,
                'rejected_by' => $actor,
                'rejected_at' => Carbon::now(),
                'notes_reject' => $note,
                'updated_by' => $actor,
                'updated_at' => Carbon::now(),
            ]);

        if ($this->analystTableReady()) {
            HasilAnalisaUdara::where('id_order_detail', $order->id)
                ->where('is_active', 1)
                ->where('sumber_analisa', 'ANALIS')
                ->update([
                    'is_approved' => 0,
                    'lhps' => 0,
                    'approved_tc_by' => null,
                    'approved_tc_at' => null,
                    'rejected_by' => $actor,
                    'rejected_at' => Carbon::now(),
                    'notes_reject' => $note,
                    'updated_by' => $actor,
                    'updated_at' => Carbon::now(),
                ]);
        }

        $this->deleteSampleDetails($order);
    }

    public function worksheetReady(OrderDetail $order): array
    {
        $required = $this->orderParameters($order);
        $sources = collect($this->resolveOrderSources($order))->keyBy(function ($source) {
            return mb_strtolower($source['parameter']);
        });

        $missing = [];
        $unapproved = [];
        foreach ($required as $parameter) {
            $source = $sources->get(mb_strtolower($parameter['parameter']));
            if (!$source || !$source['tested']) {
                $missing[] = $parameter['parameter'];
                continue;
            }
            if (!$this->sourceLhpsApproved($source)) {
                $unapproved[] = $parameter['parameter'];
            }
        }

        return [
            'ready' => $required && !$missing && !$unapproved,
            'missing' => $missing,
            'unapproved' => $unapproved,
            'tested' => count($required) - count($missing),
            'total' => count($required),
        ];
    }

    public function completeness(OrderDetail $order): array
    {
        $required = $this->orderParameters($order);
        $tested = 0;
        foreach ($this->resolveOrderSources($order) as $source) {
            if ($source['tested']) {
                $tested++;
            }
        }

        return [
            'tested' => $tested,
            'total' => count($required),
            'is_complete' => count($required) > 0 && $tested === count($required),
        ];
    }

    private function parameterFromRequest(OrderDetail $order, Request $request): array
    {
        $name = trim((string) $request->parameter);
        foreach ($this->orderParameters($order) as $parameter) {
            if ($name !== '' && mb_strtolower($parameter['parameter']) === mb_strtolower($name)) {
                return $parameter;
            }
            if ($request->id_parameter && (int) $parameter['id_parameter'] === (int) $request->id_parameter) {
                return $parameter;
            }
        }

        $header = $this->legacyHeaderFromRequest($request);
        if ($header) {
            return [
                'id_parameter' => $header->getAttribute('id_parameter'),
                'parameter' => (string) $header->getAttribute('parameter'),
                'token' => (string) $header->getAttribute('parameter'),
            ];
        }

        return [
            'id_parameter' => $request->id_parameter,
            'parameter' => $name,
            'token' => $name,
        ];
    }

    private function findDirect(OrderDetail $order, array $parameter, ?Request $request = null): ?HasilDirectUdara
    {
        if (!Schema::hasTable('hasil_direct_udara')) {
            return null;
        }

        if ($request && strtoupper((string) $request->sumber_hasil) === 'ANALIS') {
            return null;
        }

        if ($request && (strtoupper((string) $request->sumber_hasil) === 'DIRECT' || in_array((string) $request->data_type, ['hasil_direct_udara', 'direct_udara'], true)) && ($request->id_hasil || $request->id)) {
            $row = HasilDirectUdara::where('id', $request->id_hasil ?: $request->id)
                ->where('id_order_detail', $order->id)
                ->where('is_active', 1)
                ->first();
            if ($row) {
                return $row;
            }
        }

        $query = HasilDirectUdara::where('id_order_detail', $order->id)->where('is_active', 1);
        if (!empty($parameter['id_parameter'])) {
            $query->where('id_parameter', $parameter['id_parameter']);
        } elseif (!empty($parameter['parameter'])) {
            $query->where('nama_parameter', $parameter['parameter']);
        } else {
            return null;
        }

        $selected = (clone $query)->where('lhps', 1)->orderBy('id')->first();
        if ($selected) {
            return $selected;
        }

        $row = $query->orderBy('id')->first();
        if ($row) {
            return $row;
        }

        $header = $request ? $this->legacyHeaderFromRequest($request) : null;
        if ($header) {
            $paired = HasilDirectUdara::where('id_order_detail', $order->id)
                ->where('is_active', 1)
                ->where('legacy_header_type', $header->getTable())
                ->where('legacy_header_id', $header->getKey())
                ->orderByDesc('id')
                ->first();
            if ($paired) {
                return $paired;
            }
        }

        if ($this->isPencahayaanOrder($order)) {
            return HasilDirectUdara::where('id_order_detail', $order->id)
                ->where('is_active', 1)
                ->where('kode_menu', 'PENCAHAYAAN')
                ->orderByDesc('id')
                ->first();
        }

        return null;
    }

    private function findAnalyst(OrderDetail $order, array $parameter, ?Request $request = null): ?array
    {
        $lingkungan = app(WsFinalUdaraLingkunganHasilService::class)->isLingkunganOrder($order);
        if (($this->analystReadEnabled() || $lingkungan) && $this->analystTableReady()) {
            if ($request && strtoupper((string) $request->sumber_hasil) === 'DIRECT') {
                return null;
            }
            $query = HasilAnalisaUdara::where('id_order_detail', $order->id)
                ->where('is_active', 1)
                ->where('sumber_analisa', 'ANALIS');
            if ($request && (strtoupper((string) $request->sumber_hasil) === 'ANALIS' || $request->data_type === 'hasil_analisa_udara') && ($request->id_hasil || $request->id)) {
                $query->where('id', $request->id_hasil ?: $request->id);
                $row = $query->first();
                if ($row) {
                    return $this->sourceFromAnalyst($order, $row, $parameter);
                }
                $query = HasilAnalisaUdara::where('id_order_detail', $order->id)
                    ->where('is_active', 1)
                    ->where('sumber_analisa', 'ANALIS');
            }
            if (!empty($parameter['id_parameter'])) {
                $query->where('id_parameter', $parameter['id_parameter']);
            } else {
                $query->where('nama_parameter', $parameter['parameter']);
            }
            if ($lingkungan) {
                $query->where('is_approved', 1)->where('jenis_analisa', '<>', 'OTHER');
            }
            $selected = (clone $query)->where('lhps', 1)->orderBy('id')->first();
            $row = $selected ?: $query->orderBy('id')->first();
            if ($row) {
                return $this->sourceFromAnalyst($order, $row, $parameter);
            }
        }

        return null;
    }

    private function findLegacySource(OrderDetail $order, array $parameter, ?Request $request = null): ?array
    {
        $header = $request ? $this->legacyHeaderFromRequest($request) : null;
        if (!$header) {
            $header = $this->findLegacyHeader($order, $parameter);
        }
        if (!$header) {
            return null;
        }

        $approveColumn = $this->legacyApproveColumn($header);
        $tested = $approveColumn ? (int) $header->getAttribute($approveColumn) === 1 : false;
        $hasil = $this->legacyHasil($header);

        return [
            'tipe_sumber' => $this->legacySourceType($header, $order),
            'id_hasil' => $header->getKey(),
            'id_order_detail' => $order->id,
            'id_parameter' => $header->getAttribute('id_parameter') ?: ($parameter['id_parameter'] ?? null),
            'parameter' => (string) ($header->getAttribute('parameter') ?: $parameter['parameter']),
            'no_sampel' => $order->no_sampel,
            'hasil' => $hasil,
            'hasil_analisa' => $this->legacyHasilPayload($header),
            'analyst' => $header->getAttribute('approved_by') ?: $header->getAttribute('created_by'),
            'tested' => $tested,
            'lhps' => (int) $header->getAttribute('lhps') === 1,
            'legacy_header_type' => $header->getTable(),
            'legacy_header_id' => $header->getKey(),
            'kode_menu' => $this->menuFromLegacy($header, $order),
            'data_type' => $header->getTable(),
            'direct' => null,
            'analyst_row' => $this->matchingAnalystRow($order, $parameter),
            'legacy' => $header,
        ];
    }

    private function sourceFromDirect(OrderDetail $order, HasilDirectUdara $direct, array $parameter): array
    {
        $legacy = $this->legacyFromDirect($direct);
        $lhps = (int) $direct->lhps === 1 || ($legacy && (int) $legacy->getAttribute('lhps') === 1);

        return [
            'tipe_sumber' => self::TIPE_DIRECT,
            'id_hasil' => $direct->id,
            'id_order_detail' => $order->id,
            'id_parameter' => $direct->id_parameter ?: ($parameter['id_parameter'] ?? null),
            'parameter' => (string) ($direct->nama_parameter ?: $parameter['parameter']),
            'no_sampel' => $order->no_sampel,
            'hasil' => $this->directHasil($direct),
            'hasil_analisa' => is_array($direct->hasil_analisa) ? $direct->hasil_analisa : [],
            'analyst' => $direct->approved_atasan_by ?: $direct->created_by,
            'tested' => (bool) $direct->is_approved,
            'lhps' => $lhps,
            'legacy_header_type' => $direct->legacy_header_type,
            'legacy_header_id' => $direct->legacy_header_id,
            'kode_menu' => $direct->kode_menu,
            'data_type' => 'hasil_direct_udara',
            'direct' => $direct,
            'analyst_row' => null,
            'legacy' => $legacy,
            'evaluasi_tc' => $direct->evaluasi_tc,
        ];
    }

    private function sourceFromAnalyst(OrderDetail $order, HasilAnalisaUdara $row, array $parameter): array
    {
        $legacy = $this->legacyFromAnalyst($row);

        return [
            'tipe_sumber' => self::TIPE_ANALYST,
            'id_hasil' => $row->id,
            'id_order_detail' => $order->id,
            'id_parameter' => $row->id_parameter ?: ($parameter['id_parameter'] ?? null),
            'parameter' => (string) ($row->nama_parameter ?: $parameter['parameter']),
            'no_sampel' => $order->no_sampel,
            'hasil' => $this->arrayHasil(is_array($row->hasil_analisa) ? $row->hasil_analisa : []),
            'hasil_analisa' => is_array($row->hasil_analisa) ? $row->hasil_analisa : [],
            'analyst' => $row->approved_atasan_by ?: $row->created_by,
            'tested' => (bool) $row->is_approved,
            'lhps' => (int) $row->lhps === 1 || ($legacy && (int) $legacy->getAttribute('lhps') === 1),
            'legacy_header_type' => $row->legacy_header_type,
            'legacy_header_id' => $row->legacy_header_id,
            'kode_menu' => null,
            'data_type' => 'hasil_analisa_udara',
            'direct' => null,
            'analyst_row' => $row,
            'legacy' => $legacy,
        ];
    }

    private function sourceLhpsApproved(array $source): bool
    {
        if (!empty($source['lhps'])) {
            return true;
        }
        if (!empty($source['direct']) && (int) $source['direct']->lhps === 1) {
            return true;
        }
        if (!empty($source['legacy']) && (int) $source['legacy']->getAttribute('lhps') === 1) {
            return true;
        }

        return false;
    }

    private function parameterApprovedAfterAction(array $source, Request $request): bool
    {
        if ($request->filled('sumber_hasil')) {
            if (!empty($source['direct'])) {
                $direct = $source['direct']->fresh() ?: $source['direct'];
                return (int) $direct->lhps === 1;
            }
            if (!empty($source['analyst_row'])) {
                $analyst = $source['analyst_row']->fresh() ?: $source['analyst_row'];
                return (int) $analyst->lhps === 1;
            }

            return $this->sourceLhpsApproved($source);
        }

        $header = $this->legacyHeaderFromRequest($request);
        if ($header && Schema::hasColumn($header->getTable(), 'lhps')) {
            $header = $header->fresh() ?: $header;
            $direct = $source['direct'] ?? null;
            $requestHeaderId = (int) $header->getKey();
            $directHeaderId = $direct ? (int) $direct->legacy_header_id : 0;
            $sourceHeaderId = (int) ($source['legacy_header_id'] ?? 0);
            if ($direct && $directHeaderId > 0 && $directHeaderId !== $requestHeaderId && $sourceHeaderId !== $requestHeaderId) {
                return $this->sourceLhpsApproved($source);
            }

            return (int) $header->getAttribute('lhps') === 1;
        }

        if (!empty($source['legacy']) && Schema::hasColumn($source['legacy']->getTable(), 'lhps')) {
            $legacy = $source['legacy']->fresh() ?: $source['legacy'];

            return (int) $legacy->getAttribute('lhps') === 1;
        }

        return $this->sourceLhpsApproved($source);
    }

    private function syncStoredApproval(array $source, bool $approved, ?string $actor, $nab = null): void
    {
        $now = Carbon::now();
        if (!empty($source['direct'])) {
            $direct = $source['direct'];
            $direct->lhps = $approved ? 1 : 0;
            $direct->approved_tc_by = $approved ? $actor : null;
            $direct->approved_tc_at = $approved ? $now : null;
            if ($nab !== null && $nab !== '') {
                $evaluasi = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
                $evaluasi['nab'] = $nab;
                $direct->evaluasi_tc = $evaluasi;
            }
            $direct->updated_by = $actor;
            $direct->updated_at = $now;
            $direct->save();
        }

        $analyst = ($source['tipe_sumber'] ?? '') === self::TIPE_DIRECT
            ? null
            : ($source['analyst_row'] ?? $this->matchingAnalystRowFromSource($source));
        if ($analyst) {
            $analyst->lhps = $approved ? 1 : 0;
            $analyst->approved_tc_by = $approved ? $actor : null;
            $analyst->approved_tc_at = $approved ? $now : null;
            $analyst->updated_by = $actor;
            $analyst->updated_at = $now;
            $analyst->save();
        }
    }

    private function rejectStoredSource(OrderDetail $order, array $parameter, ?array $source, ?string $actor, ?string $note): void
    {
        $now = Carbon::now();
        $tipe = $source['tipe_sumber'] ?? null;
        $direct = ($tipe === self::TIPE_ANALYST) ? null : ($source['direct'] ?? $this->findDirect($order, $parameter));
        if ($direct) {
            $direct->is_approved = 0;
            $direct->lhps = 0;
            $direct->approved_tc_by = null;
            $direct->approved_tc_at = null;
            $direct->rejected_by = $actor;
            $direct->rejected_at = $now;
            $direct->notes_reject = $note;
            $direct->updated_by = $actor;
            $direct->updated_at = $now;
            $direct->save();
        }

        $analyst = ($tipe === self::TIPE_DIRECT) ? null : ($source['analyst_row'] ?? $this->matchingAnalystRow($order, $parameter));
        if ($analyst) {
            $analyst->is_approved = 0;
            $analyst->lhps = 0;
            $analyst->approved_tc_by = null;
            $analyst->approved_tc_at = null;
            $analyst->rejected_by = $actor;
            $analyst->rejected_at = $now;
            $analyst->notes_reject = $note;
            $analyst->updated_by = $actor;
            $analyst->updated_at = $now;
            $analyst->save();
        }
    }

    private function writeSnapshot(OrderDetail $order, array $source, ?string $actor, array $requestData = []): void
    {
        if (!Schema::hasTable('ws_final_approval_header') || !Schema::hasTable('ws_final_approval_detail')) {
            return;
        }

        $headerId = $this->upsertHeader($order);
        if ($headerId === 0) {
            return;
        }

        $snapshot = array_merge($requestData, [
            'id' => $source['legacy_header_id'] ?: $source['id_hasil'],
            'id_hasil' => $source['id_hasil'],
            'id_order_detail' => $order->id,
            'id_parameter' => $source['id_parameter'],
            'parameter' => $source['parameter'],
            'no_sampel' => $order->no_sampel,
            'hasil' => $source['hasil'],
            'hasil_analisa' => $source['hasil_analisa'],
            'analyst' => $source['analyst'],
            'data_type' => $source['data_type'],
            'tipe_sumber' => $source['tipe_sumber'],
            'kode_menu' => $source['kode_menu'],
            'legacy_header_type' => $source['legacy_header_type'],
            'legacy_header_id' => $source['legacy_header_id'],
            'evaluasi_tc' => $source['evaluasi_tc'] ?? null,
        ]);

        $parameterRegulasi = $this->parameterRegulasi($order, $source);
        $payload = [
            'parameter_regulasi' => $this->limit($parameterRegulasi, 100),
            'hasil' => $this->limit((string) $source['hasil'], 50),
            'snapshot' => json_encode($snapshot, JSON_UNESCAPED_UNICODE),
            'approved_by' => $this->limit($actor, 100),
            'approved_at' => Carbon::now(),
        ];
        if (Schema::hasColumn('ws_final_approval_detail', 'is_active')) {
            $payload['is_active'] = 1;
        }

        DB::table('ws_final_approval_detail')->updateOrInsert([
            'ws_final_approval_header_id' => $headerId,
            'no_sampel' => $order->no_sampel,
            'parameter_lab' => $this->limit($source['parameter'], 70),
        ], $payload);
    }

    private function deleteParameterDetail(OrderDetail $order, string $parameter): void
    {
        $headerId = $this->existingHeaderId($order);
        if (!$headerId) {
            return;
        }

        DB::table('ws_final_approval_detail')
            ->where('ws_final_approval_header_id', $headerId)
            ->where('no_sampel', $order->no_sampel)
            ->where('parameter_lab', $this->limit($parameter, 70))
            ->delete();

        $this->refreshHeader($order, $headerId);
    }

    private function deleteSampleDetails(OrderDetail $order): void
    {
        $headerId = $this->existingHeaderId($order);
        if (!$headerId) {
            return;
        }

        DB::table('ws_final_approval_detail')
            ->where('ws_final_approval_header_id', $headerId)
            ->where('no_sampel', $order->no_sampel)
            ->delete();

        $this->refreshHeader($order, $headerId);
    }

    private function upsertHeader(OrderDetail $order): int
    {
        $existing = DB::table('ws_final_approval_header')->where('no_lhp', $order->cfr)->first();
        $row = [
            'no_order' => $this->limit($order->no_order, 50),
            'no_lhp' => $this->limit($order->cfr, 50),
            'periode' => $this->limit($order->periode ?? '', 50),
            'parameter' => is_string($order->parameter) ? $order->parameter : json_encode($order->parameter),
            'kategori' => $this->limit($this->categoryName($order->kategori_2), 70),
            'sub_kategori' => $this->limit($this->categoryName($order->kategori_3), 70),
            'regulasi' => is_string($order->regulasi) ? $order->regulasi : json_encode($order->regulasi),
            'nama_titik' => $this->limit($order->keterangan_1, 50),
        ];

        if ($existing) {
            DB::table('ws_final_approval_header')->where('id', $existing->id)->update($row);
            return (int) $existing->id;
        }

        $row['is_approved'] = 0;
        return (int) DB::table('ws_final_approval_header')->insertGetId($row);
    }

    private function existingHeaderId(OrderDetail $order): ?int
    {
        if (!Schema::hasTable('ws_final_approval_header')) {
            return null;
        }
        $existing = DB::table('ws_final_approval_header')->where('no_lhp', $order->cfr)->first();

        return $existing ? (int) $existing->id : null;
    }

    private function refreshHeader(OrderDetail $order, int $headerId): void
    {
        $orders = OrderDetail::where('cfr', $order->cfr)->where('is_active', true)->get();
        $required = 0;
        foreach ($orders as $item) {
            $required += count($this->orderParameters($item));
        }
        $approved = DB::table('ws_final_approval_detail')
            ->where('ws_final_approval_header_id', $headerId)
            ->count();

        DB::table('ws_final_approval_header')->where('id', $headerId)->update([
            'is_approved' => $required > 0 && $approved >= $required ? 1 : 0,
            'approved_by' => $required > 0 && $approved >= $required ? ($order->approved_by ?? null) : null,
            'approved_at' => $required > 0 && $approved >= $required ? Carbon::now() : null,
        ]);
    }

    private function setLegacyLhps(array $source, bool $approved): void
    {
        if (empty($source['legacy'])) {
            return;
        }
        $legacy = $source['legacy'];
        if (!Schema::hasColumn($legacy->getTable(), 'lhps')) {
            return;
        }
        $legacy->lhps = $approved ? 1 : 0;
        $legacy->save();
    }

    private function legacyHeaderFromRequest(Request $request): ?Model
    {
        if (!$request->id) {
            return null;
        }
        $type = (string) $request->data_type;
        if ($type === '' && $this->isPencahayaanRequest($request)) {
            $type = 'pencahayaan';
        }
        if ($type === '') {
            $iklim = IklimHeader::find($request->id);
            if ($iklim && (!$request->filled('no_sampel') || $iklim->no_sampel === $request->no_sampel)) {
                return $iklim;
            }
            $cahaya = PencahayaanHeader::find($request->id);
            if ($cahaya && (!$request->filled('no_sampel') || $cahaya->no_sampel === $request->no_sampel)) {
                return $cahaya;
            }
            return null;
        }
        if (!isset(self::DATA_TYPE_MAP[$type])) {
            return null;
        }

        [$class] = self::DATA_TYPE_MAP[$type];
        return $class::find($request->id);
    }

    private function findLegacyHeader(OrderDetail $order, array $parameter): ?Model
    {
        foreach (self::DATA_TYPE_MAP as [$class, $table, $approveColumn]) {
            if (!class_exists($class) || !Schema::hasTable($table)) {
                continue;
            }
            $query = $class::where('no_sampel', $order->no_sampel);
            if (Schema::hasColumn($table, 'is_active')) {
                $query->where('is_active', 1);
            }
            if (!empty($parameter['id_parameter']) && Schema::hasColumn($table, 'id_parameter')) {
                $byId = $this->preferredLegacyHeader(clone $query, $table, $approveColumn)
                    ->where('id_parameter', $parameter['id_parameter'])
                    ->first();
                if ($byId) {
                    return $byId;
                }
            }
            if (!empty($parameter['parameter']) && Schema::hasColumn($table, 'parameter')) {
                $byName = $this->preferredLegacyHeader(clone $query, $table, $approveColumn)
                    ->where('parameter', $parameter['parameter'])
                    ->first();
                if ($byName) {
                    return $byName;
                }
            }
        }

        return null;
    }

    private function legacyFromDirect(HasilDirectUdara $direct): ?Model
    {
        if (!$direct->legacy_header_type || !$direct->legacy_header_id) {
            return null;
        }
        foreach (self::DATA_TYPE_MAP as [$class, $table]) {
            if ($table === $direct->legacy_header_type && class_exists($class)) {
                return $class::find($direct->legacy_header_id);
            }
        }

        return null;
    }

    private function legacyFromAnalyst(HasilAnalisaUdara $row): ?Model
    {
        if (!$row->legacy_header_type || !$row->legacy_header_id) {
            return null;
        }
        foreach (self::DATA_TYPE_MAP as [$class, $table]) {
            if ($table === $row->legacy_header_type && class_exists($class)) {
                return $class::find($row->legacy_header_id);
            }
        }

        return null;
    }

    private function matchingAnalystRow(OrderDetail $order, array $parameter): ?HasilAnalisaUdara
    {
        if (!$this->analystTableReady()) {
            return null;
        }
        $query = HasilAnalisaUdara::where('id_order_detail', $order->id)
            ->where('is_active', 1)
            ->where('sumber_analisa', 'ANALIS');
        if (!empty($parameter['id_parameter'])) {
            $query->where('id_parameter', $parameter['id_parameter']);
        } else {
            $query->where('nama_parameter', $parameter['parameter'] ?? '');
        }

        return $query->orderByDesc('id')->first();
    }

    private function matchingAnalystRowFromSource(array $source): ?HasilAnalisaUdara
    {
        if (($source['tipe_sumber'] ?? '') === self::TIPE_DIRECT) {
            return null;
        }
        $order = OrderDetail::find($source['id_order_detail']);
        if (!$order) {
            return null;
        }

        return $this->matchingAnalystRow($order, [
            'id_parameter' => $source['id_parameter'],
            'parameter' => $source['parameter'],
        ]);
    }

    private function legacyApproveColumn(Model $header): ?string
    {
        $table = $header->getTable();
        if (Schema::hasColumn($table, 'is_approve')) {
            return 'is_approve';
        }
        if (Schema::hasColumn($table, 'is_approved')) {
            return 'is_approved';
        }

        return null;
    }

    private function legacyHasil(Model $header): ?string
    {
        $payload = $this->legacyHasilPayload($header);
        return $this->arrayHasil($payload);
    }

    private function legacyHasilPayload(Model $header): array
    {
        $payload = [];
        $ws = $this->relatedWorksheet($header);
        if ($ws) {
            foreach (['hasil1', 'hasil2', 'hasil5', 'hasil8', 'hasil9', 'hasil12', 'hasil18', 'C', 'C4', 'C7', 'C11', 'C17', 'satuan', 'nab'] as $field) {
                if ($ws->getAttribute($field) !== null && $ws->getAttribute($field) !== '') {
                    $payload[$field] = $ws->getAttribute($field);
                }
            }
        }
        foreach (['hasil', 'hasil1', 'C', 'jumlah_mikroba'] as $field) {
            if ($header->getAttribute($field) !== null && $header->getAttribute($field) !== '') {
                $payload[$field] = $header->getAttribute($field);
            }
        }

        return $payload;
    }

    private function preferredLegacyHeader($query, string $table, string $approveColumn)
    {
        if (Schema::hasColumn($table, $approveColumn)) {
            $query->orderByDesc($approveColumn);
        }

        return $query->orderByDesc('id');
    }

    private function relatedWorksheet(Model $header): ?Model
    {
        $table = $header->getTable();
        $headerId = $header->getKey();

        $udaraKeys = [
            'lingkungan_header' => 'id_lingkungan_header',
            'directlain_header' => 'id_direct_lain_header',
            'partikulat_header' => 'id_partikulat_header',
            'microbio_header' => 'id_microbiologi_header',
            'debu_personal_header' => 'id_debu_personal_header',
            'dustfall_header' => 'id_dustfall_header',
            'sinaruv_header' => 'id_sinaruv_header',
            'medanlm_header' => 'id_medan_lm_header',
            'isbb_header' => 'id_iklim_header',
            'pencahayaan_header' => 'id_pencahayaan_header',
            'subkontrak' => 'id_subkontrak',
        ];
        if (isset($udaraKeys[$table]) && Schema::hasTable('ws_value_udara') && Schema::hasColumn('ws_value_udara', $udaraKeys[$table])) {
            $query = WsValueUdara::where($udaraKeys[$table], $headerId);
            if (Schema::hasColumn('ws_value_udara', 'is_active')) {
                $query->where('is_active', 1);
            }
            $row = $query->orderByDesc('id')->first();
            if ($row) {
                return $row;
            }
        }

        $lingkunganKeys = [
            'lingkungan_header' => 'lingkungan_header_id',
            'debu_personal_header' => 'debu_personal_header_id',
            'dustfall_header' => 'dustfall_header_id',
        ];
        if (isset($lingkunganKeys[$table]) && Schema::hasTable('ws_value_lingkungan') && Schema::hasColumn('ws_value_lingkungan', $lingkunganKeys[$table])) {
            $query = \App\Models\WsValueLingkungan::where($lingkunganKeys[$table], $headerId);
            if (Schema::hasColumn('ws_value_lingkungan', 'is_active')) {
                $query->where('is_active', 1);
            }
            $row = $query->orderByDesc('id')->first();
            if ($row) {
                return $row;
            }
        }

        if (in_array($table, ['isbb_header', 'pencahayaan_header'], true) && Schema::hasTable('ws_value_udara')) {
            return WsValueUdara::where('no_sampel', $header->getAttribute('no_sampel'))->orderByDesc('id')->first();
        }

        return null;
    }

    private function directHasil(HasilDirectUdara $direct): ?string
    {
        $koreksi = is_array($direct->hasil_analisa_koreksi) ? $direct->hasil_analisa_koreksi : [];
        foreach (['f_koreksi_1', 'hasil1', 'hasil'] as $field) {
            if (isset($koreksi[$field]) && $koreksi[$field] !== '' && $koreksi[$field] !== null) {
                return $this->scalarHasil($koreksi[$field]);
            }
        }

        return $this->arrayHasil(is_array($direct->hasil_analisa) ? $direct->hasil_analisa : []);
    }

    private function arrayHasil(array $hasil): ?string
    {
        foreach (['hasil1', 'hasil', 'hasil5', 'hasil8', 'hasil9', 'hasil12', 'hasil18', 'C', 'C4', 'C7', 'C11', 'C17', 'jumlah_mikroba'] as $field) {
            if (array_key_exists($field, $hasil) && $hasil[$field] !== null && $hasil[$field] !== '') {
                return $this->scalarHasil($hasil[$field]);
            }
        }

        return null;
    }

    private function scalarHasil($value): ?string
    {
        if (is_array($value) || is_object($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }
        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    private function parameterRegulasi(OrderDetail $order, array $source): string
    {
        if (!empty($source['id_parameter'])) {
            $name = Parameter::where('id', $source['id_parameter'])->value('nama_regulasi');
            if ($name) {
                return $name;
            }
        }

        return (string) $source['parameter'];
    }

    private function directReadMode(string $menu): string
    {
        if (!in_array($menu, self::DIRECT_MENUS, true)) {
            return 'legacy';
        }

        return (string) config('direct_udara_read.menus.' . $menu, 'legacy');
    }

    private function analystReadEnabled(): bool
    {
        return (string) config('input_analyst_udara.read_mode', 'legacy') === 'direct';
    }

    private function analystTableReady(): bool
    {
        return Schema::hasTable('hasil_analisa_udara');
    }

    private function legacySourceType(Model $header, OrderDetail $order): string
    {
        $menu = $this->menuFromLegacy($header, $order);
        if (in_array($menu, ['IKLIM_PANAS', 'IKLIM_DINGIN', 'PENCAHAYAAN', 'DIRECT_LAIN', 'PARTIKULAT_METER'], true)) {
            return self::TIPE_LEGACY;
        }
        if ($header->getTable() === 'lingkungan_header') {
            $direct = $this->findDirect($order, [
                'id_parameter' => $header->getAttribute('id_parameter'),
                'parameter' => $header->getAttribute('parameter'),
            ]);
            return $direct ? self::TIPE_LEGACY : self::TIPE_ANALYST;
        }

        return self::TIPE_ANALYST;
    }

    private function menuFromLegacy(Model $header, OrderDetail $order): ?string
    {
        $table = $header->getTable();
        if ($table === 'directlain_header') {
            return 'DIRECT_LAIN';
        }
        if ($table === 'partikulat_header') {
            return 'PARTIKULAT_METER';
        }
        if ($table === 'pencahayaan_header') {
            return 'PENCAHAYAAN';
        }
        if ($table === 'isbb_header') {
            $parameter = strtoupper((string) $header->getAttribute('parameter'));
            return strpos($parameter, 'IKD') !== false ? 'IKLIM_DINGIN' : 'IKLIM_PANAS';
        }
        if ($table === 'lingkungan_header') {
            $kategori = strtolower((string) $order->kategori_3);
            if (strpos($kategori, 'ambient') !== false || strpos($kategori, 'lingkungan hidup') !== false) {
                return 'LINGKUNGAN_HIDUP';
            }
            return 'LINGKUNGAN_KERJA';
        }

        return null;
    }

    private function isPencahayaanRequest(Request $request): bool
    {
        return (string) $request->kategori === '28';
    }

    private function isPencahayaanOrder(OrderDetail $order): bool
    {
        $kategori = strtolower((string) $order->kategori_3);

        return strpos($kategori, 'pencahayaan') !== false || strpos($kategori, '28-') === 0;
    }

    private function categoryName($value): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        $parts = explode('-', (string) $value, 2);

        return trim(count($parts) === 2 ? $parts[1] : $parts[0]);
    }

    private function limit($value, int $length): ?string
    {
        if ($value === null || $value === '') {
            return $value === '' ? '' : null;
        }

        return mb_substr((string) $value, 0, $length);
    }
}
