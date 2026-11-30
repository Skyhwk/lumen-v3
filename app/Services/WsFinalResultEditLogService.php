<?php

namespace App\Services;

use App\Models\WsFinalResultEditLog;
use Carbon\Carbon;
use Illuminate\Http\Request;

class WsFinalResultEditLogService
{
    public static function record(Request $request, string $createdBy, ?string $hasilLama = null): void
    {
        WsFinalResultEditLog::create([
            'no_sampel' => $request->no_sampel,
            'parameter' => $request->parameter,
            'kategori' => $request->kategori,
            'hasil_lama' => $hasilLama ?? $request->hasil_lama,
            'hasil_baru' => $request->nilai_uji,
            'catatan' => $request->catatan,
            'created_by' => $createdBy,
            'created_at' => Carbon::now(),
        ]);
    }
}