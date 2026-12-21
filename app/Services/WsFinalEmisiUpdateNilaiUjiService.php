<?php

namespace App\Services;

use App\Models\EmisiCerobongHeader;
use App\Models\IsokinetikHeader;
use App\Models\Subkontrak;
use App\Models\WsValueEmisiCerobong;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class WsFinalEmisiUpdateNilaiUjiService
{
    public static function handle(Request $request, string $karyawan)
    {
        DB::beginTransaction();
        try {
            if (! $request->filled('nilai_uji') || ! trim((string) $request->catatan)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Nilai uji dan catatan wajib diisi',
                ], 422);
            }

            $wsList = WsValueEmisiCerobong::where('no_sampel', $request->no_sampel)
                ->where('is_active', 1)
                ->get();

            if ($wsList->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Data ws_value_emisi_cerobong tidak ditemukan.',
                ], 404);
            }

            $nilaiBaru = trim($request->nilai_uji);

            $applyNilai = function (WsValueEmisiCerobong $ws) use ($nilaiBaru) {
                $min = (int) config('column_ws.ws_value_emisi.min');
                $max = (int) config('column_ws.ws_value_emisi.max');
                for ($i = $min; $i <= $max; $i++) {
                    $key = $i === 0 ? 'f_koreksi_c' : 'f_koreksi_c' . $i;
                    $ws->{$key} = $nilaiBaru;
                }
                $ws->save();
            };

            foreach ($wsList as $ws) {
                if ($ws->id_subkontrak) {
                    $valid = Subkontrak::where('id', $ws->id_subkontrak)
                        ->where('parameter', $request->parameter)
                        ->where('is_active', 1)
                        ->exists();
                    if ($valid) {
                        $applyNilai($ws);
                        WsFinalResultEditLogService::record($request, $karyawan);

                        DB::commit();

                        return response()->json([
                            'success' => true,
                            'message' => 'Hasil berhasil direplace',
                        ]);
                    }
                }

                if ($ws->id_emisi_cerobong_header) {
                    $valid = EmisiCerobongHeader::where('id', $ws->id_emisi_cerobong_header)
                        ->where('parameter', $request->parameter)
                        ->where('is_active', 1)
                        ->exists();
                    if ($valid) {
                        $applyNilai($ws);
                        WsFinalResultEditLogService::record($request, $karyawan);

                        DB::commit();

                        return response()->json([
                            'success' => true,
                            'message' => 'Hasil berhasil direplace',
                        ]);
                    }
                }

                if ($ws->id_isokinetik) {
                    $valid = IsokinetikHeader::where('id', $ws->id_isokinetik)
                        ->where('parameter', $request->parameter)
                        ->where('is_active', 1)
                        ->exists();
                    if ($valid) {
                        $applyNilai($ws);
                        WsFinalResultEditLogService::record($request, $karyawan);

                        DB::commit();

                        return response()->json([
                            'success' => true,
                            'message' => 'Hasil berhasil direplace',
                        ]);
                    }
                }
            }

            $categoryId = 5;
            if ($request->filled('category_id')) {
                $categoryId = (int) $request->category_id;
            }

            $subkontrak = Subkontrak::create([
                'no_sampel'   => $request->no_sampel,
                'parameter'   => $request->parameter,
                'created_by'  => $karyawan,
                'category_id' => $categoryId,
                'is_approve'  => 1,
                'approved_by' => $karyawan,
                'approved_at' => Carbon::now(),
            ]);

            $ws = $wsList->first();
            $ws->id_emisi_cerobong_header = null;
            $ws->id_isokinetik = null;
            $ws->id_subkontrak = $subkontrak->id;
            $applyNilai($ws);

            WsFinalResultEditLogService::record($request, $karyawan);

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Hasil berhasil disimpan ke subkontrak baru',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            \Log::error($e);

            return response()->json([
                'success' => false,
                'message' => 'Terjadi kesalahan',
            ], 500);
        }
    }
}