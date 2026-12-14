<?php
namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\Subkontrak;
use App\Models\WsValueAir;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use App\Services\WorksheetAirIndex;

class OthersController extends Controller
{
    public function index(Request $request)
    {
        return WorksheetAirIndex::make($request, new Subkontrak());
    }

    public function deleteData(Request $request)
    {
        DB::beginTransaction();
        try {
            $data                      = Subkontrak::where('id', $request->id)->first();
            $data->is_active           = false;
            $data->deleted_at          = Carbon::now()->format('Y-m-d H:i:s');
            $data->deleted_by          = $this->karyawan;
            $data->is_retest           = 1;
            $data->notes_reject_retest = $request->note;
            $data->save();

            $ws_value = WsValueAir::where('id_colorimetri', $request->id)->where('is_active', true)->first();
            if ($ws_value) {
                $ws_value->is_active = false;
                $ws_value->save();
            }

            DB::commit();

            return response()->json([
                'status'  => true,
                "success" => true,
                'message' => 'Data colorimetri no sample ' . $data->no_sampel . ' berhasil dihapus .!',
            ], 200);

        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'status'  => false,
                'message' => 'Terjadi kesalahan! ' . $th->getMessage(),
            ], 401);
        }
    }
}
