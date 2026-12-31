<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Datatables;

use App\Http\Controllers\api\Concerns\TqcDirectApprovalActions;
use App\Models\OrderDetail;
use App\Models\TqcApproval;
use App\Models\HasilDirectUdara;
use App\Services\TqcDirectBakuMutuValidationService;
use App\Models\KebisinganHeader;
use App\Models\LhpsKebisinganHeader;
use App\Models\LhpsKebisinganDetail;

class TqcKebisinganController extends Controller
{
    use TqcDirectApprovalActions;

    protected function tqcDirectMenu(Request $request = null): string
    {
        return TqcApproval::MENU_KEBISINGAN;
    }

    public function getTrend(Request $request)
    {
        $orderDetails = $this->tqcSamples($request)
            ->where('cfr', $request->cfr)
            ->where('cfr', '<>', '')
            ->orderBy('id')
            ->get();

        $lhpsKebisinganHeader = LhpsKebisinganHeader::where('no_lhp', $request->cfr)->first();

        $data = [];
        try {
            $source = $orderDetails->isNotEmpty() ? $this->tqcSnapshots($request, $orderDetails->first()->cfr) : null;

            foreach ($orderDetails as $orderDetail) {
                $results = $source->rows($orderDetail);
                $lhpsKebisinganHeader = LhpsKebisinganHeader::where('nama_pelanggan', $orderDetail->nama_perusahaan)->first();
                $lhpsKebisinganDetail = LhpsKebisinganDetail::where('lokasi_keterangan', $orderDetail->keterangan_1)
                    ->pluck('hasil_uji')
                    ->toArray();

                foreach ($results as $idParameter => $ws) {
                    $officers = $this->tqcOfficers($orderDetail, $ws);
                    // Sound Meter menyimpan LEQ siang dan malam pada ls dan lm, seperti yang dibaca WS Final.
                    $soundMeter = ($ws->kode_menu ?? null) === 'KEBISINGAN_SOUND_METER';
                    $row = [
                        'no_sampel' => $orderDetail->no_sampel,
                        'titik' => $orderDetail->keterangan_1,
                        'history' => $lhpsKebisinganDetail,
                        'hasil' => $this->tqcValue($ws->hasil1 ?? $ws->leq ?? null),
                        'min' => $this->tqcValue($ws->min ?? null),
                        'max' => $this->tqcValue($ws->max ?? null),
                        'leq_ls' => $this->tqcValue($ws->leq_ls ?? ($soundMeter ? ($ws->ls ?? null) : null)),
                        'leq_lm' => $this->tqcValue($ws->leq_lm ?? ($soundMeter ? ($ws->lm ?? null) : null)),
                        'analyst' => $officers['analyst'],
                        'approved_by' => $officers['approved_by']
                    ];
                    if (count($results) > 1) {
                        $row['parameter'] = $ws->parameter;
                    }
                    $data[] = $row;
                }
            }
        } catch (\DomainException $e) {
            return $this->tqcError($e);
        }

        return response()->json([
            'data' => $data,
            'message' => 'Data retrieved successfully',
        ], 200);
    }

    public function detailLapangan(Request $request)
    {
        try {
            $results = $this->tqcFieldResults($request);
        } catch (\DomainException $e) {
            return $this->tqcError($e);
        }
        $ws = $results ? reset($results) : null;

        $model = ($ws->kode_menu ?? null) === 'KEBISINGAN_SOUND_METER'
            ? \App\Models\DataLapanganKebisinganBySoundMeter::class
            : \App\Models\DataLapanganKebisingan::class;
        $data = ($ws ? $this->tqcFieldData($model, $ws, $request->no_sampel) : null)
            ?: \App\Models\DataLapanganKebisingan::where('no_sampel', $request->no_sampel)->first()
            ?: \App\Models\DataLapanganKebisinganPersonal::where('no_sampel', $request->no_sampel)->first();

        if (!$data) {
            return response()->json(['status' => false, 'message' => 'Data lapangan tidak ditemukan.'], 404);
        }

        return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
    }

    private function tqcSamples(Request $request)
    {
        return (new TqcDirectBakuMutuValidationService())->querySamples($this->tqcDirectMenu($request));
    }

    /** Pertahankan tipe data respons lama (string / JSON string) tanpa menghilangkan nilai nol. */
    private function tqcValue($value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_array($value) || is_object($value) || is_float($value)) {
            return json_encode($value, JSON_UNESCAPED_UNICODE);
        }

        return (string) $value;
    }

    /** Hanya informasi petugas; nilai hasil tetap berasal dari snapshot. */
    private function tqcOfficers(OrderDetail $order, $ws): array
    {
        $approval = $ws->approval ?? [];
        if (($approval['status'] ?? null) !== 'snapshot') {
            return ['analyst' => $ws->created_by ?? null, 'approved_by' => $ws->approved_by ?? null];
        }

        $snapshot = $approval['snapshot'] ?? [];
        $header = !empty($snapshot['legacy_header_id'])
            ? KebisinganHeader::where('id', $snapshot['legacy_header_id'])->where('no_sampel', $order->no_sampel)->first(['created_by', 'approved_by'])
            : null;
        $analyst = optional($header)->created_by ?: ($snapshot['analyst'] ?? null);
        $approvedBy = optional($header)->approved_by;

        $isDirect = ($snapshot['tipe_sumber'] ?? 'direct') === 'direct';
        if ((!$analyst || !$approvedBy) && $isDirect && !empty($approval['id_hasil'])) {
            $direct = HasilDirectUdara::where('id', $approval['id_hasil'])->where('id_order_detail', $order->id)
                ->first(['created_by', 'approved_atasan_by']);
            $analyst = $analyst ?: optional($direct)->created_by;
            $approvedBy = $approvedBy ?: optional($direct)->approved_atasan_by;
        }

        return ['analyst' => $analyst ?: null, 'approved_by' => $approvedBy ?: ($approval['approved_by'] ?? null)];
    }

    private function tqcFieldResults(Request $request): array
    {
        $order = $this->tqcSamples($request)
            ->where('no_sampel', $request->no_sampel)
            ->when($request->filled('cfr'), function ($query) use ($request) {
                $query->where('cfr', $request->cfr);
            })
            ->whereNotNull('cfr')
            ->where('cfr', '<>', '')
            ->orderBy('id')
            ->first();

        return $order ? $this->tqcSnapshots($request, $order->cfr)->rows($order) : [];
    }

    private function tqcFieldData(string $model, $ws, $noSampel)
    {
        $input = $ws->input_fdl ?? [];
        $ids = array_filter((array) (is_array($input) ? ($input['id_fdl'] ?? []) : []), 'is_numeric');

        return $ids ? $model::where('no_sampel', $noSampel)->whereIn('id', $ids)->orderBy('id')->first() : null;
    }

    private function tqcError(\DomainException $e)
    {
        return response()->json([
            'status' => false,
            'message' => $e->getMessage()
        ], 422);
    }
}
