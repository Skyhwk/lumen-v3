<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\DataKodeAnalisa;
use App\Models\HasilAnalisaAir;
use App\Models\MasterKategori;
use App\Models\Ftc;
use App\Models\TemplateStp;
use App\Services\HasilAnalisaAirService;
use App\Services\InputHasilAnalisaUdaraService;
use App\Services\InputAnalystHeaderFooterService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class InputHasilAnalisaController extends Controller
{
    public function getCategory()
    {
        $data = MasterKategori::where('is_active', true)
            ->select('id', 'nama_kategori')
            ->get();

        return response()->json($data);
    }

    public function getTemplate(Request $request)
    {
        try {
            $data = TemplateStp::where('is_active', true)
                ->where('category_id', (int) $request->id_kategori)
                ->select('id', 'name')
                ->get();

            return response()->json($data);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal mengambil template: ' . $e->getMessage(),
                'status' => '500',
            ], 500);
        }
    }

    /**
     * Daftar kode analisa per kolom parameter (template STP), sumber: data_kode_analisa.
     * Filter tanggal = tanggal_scanned.
     */
    public function index(Request $request)
    {
        try {
            if (
                !isset($request->category) || $request->category === null
                || !isset($request->tgl) || $request->tgl === null
                || !isset($request->id_stp) || $request->id_stp === null
            ) {
                return response()->json([
                    'message' => 'Parameter tidak lengkap (kategori, tanggal, template) wajib diisi',
                    'code' => 400,
                ], 400);
            }

            $stp = TemplateStp::where('id', $request->id_stp)->where('is_active', true)->first();
            if (!$stp) {
                return response()->json([
                    'message' => 'Template tidak ditemukan',
                ], 404);
            }

            $columns = json_decode($stp->param, true);
            if (!is_array($columns) || count($columns) === 0) {
                return response()->json([
                    'message' => 'Parameter template kosong',
                ], 404);
            }

            $kodeTable = (new DataKodeAnalisa())->getTable();

            $kodeRows = DataKodeAnalisa::query()
                ->whereDate('tanggal_scanned', $request->tgl)
                ->whereIn('nama_parameter', $columns)
                ->whereExists(function ($sub) use ($request, $kodeTable) {
                    $sub->from('order_detail as od')
                        ->selectRaw('1')
                        ->whereColumn('od.no_sampel', $kodeTable . '.no_sampel')
                        ->where('od.kategori_2', $request->category)
                        ->where('od.is_active', true);
                })
                ->orderBy('kode_analisa')
                ->orderBy('no_urut')
                ->get()
                ->groupBy('nama_parameter');

            $categoryParts = explode('-', (string) $request->category, 2);
            $isAir = isset($categoryParts[1]) && $categoryParts[1] === 'Air';
            $isUdara = ($categoryParts[1] ?? '') === 'Udara';

            // Ver Sample (Air): t_ftc.no_sample = no_sampel, kolom ftc_verifier
            $ftcBySample = [];
            if ($isAir) {
                $allSamples = $kodeRows->flatten()->pluck('no_sampel')->unique()->filter();
                foreach ($allSamples->chunk(500) as $chunk) {
                    Ftc::query()
                        ->whereIn('no_sample', $chunk->all())
                        ->get(['no_sample', 'ftc_verifier'])
                        ->each(function (Ftc $ftc) use (&$ftcBySample) {
                            $ftcBySample[$ftc->no_sample] = $ftc->ftc_verifier;
                        });
                }
            }

            $hasilAktifGrid = collect();

            $noSampelList = $kodeRows->flatten()->pluck('no_sampel')->filter()->unique()->values()->all();
            if ($isUdara) {
                $hasilAktifGrid = InputHasilAnalisaUdaraService::activeResults($noSampelList, $columns);
            } elseif ($noSampelList !== []) {
                try {
                    // C2/C3: cocokkan per baris kode (kode+sample+parameter), tanpa filter id_stp di query
                    // agar centang tidak hilang jika id_stp simpan tidak sinkron dengan template filter.
                    $hasilAktifGrid = HasilAnalisaAir::query()
                        ->where('is_active', true)
                        ->whereIn('no_sampel', $noSampelList)
                        ->whereIn('nama_parameter', $columns)
                        ->get([
                            'kode_analisa',
                            'no_sampel',
                            'nama_parameter',
                            'id_stp',
                            'jenis_pengujian',
                            'percobaan_ke',
                            'approved_tc_by',
                            'input_analis',
                            'updated_at',
                        ]);
                } catch (\Throwable $e) {
                    Log::warning('Load hasil_analisa_air untuk centang grid gagal', [
                        'message' => $e->getMessage(),
                    ]);
                }
            }

            $data = [];
            $hasAny = false;

            foreach ($columns as $index => $paramName) {
                $rows = $kodeRows->get($paramName, collect());

                $data[$index] = $rows->map(function (DataKodeAnalisa $row) use (
                    $isAir,
                    $isUdara,
                    $ftcBySample,
                    $hasilAktifGrid
                ) {
                    $flags = $isUdara
                        ? InputHasilAnalisaUdaraService::flagsForKode($row, $hasilAktifGrid->get($row->no_sampel, collect()))
                        : self::resolveCheckFlagsForKodeRow($row, $hasilAktifGrid);

                    return [
                        'id' => $row->id,
                        'kode_analisa' => $row->kode_analisa,
                        'no_urut' => $row->no_urut,
                        'kode_lengkap' => $row->kode_lengkap,
                        'no_sampel' => $row->no_sampel,
                        'nama_parameter' => $row->nama_parameter,
                        'check1' => true,
                        'check2' => $flags['check2'],
                        'check3' => $flags['check3'],
                        'ket' => $flags['ket'],
                        'ftc_date' => $isAir ? ($ftcBySample[$row->no_sampel] ?? null) : null,
                    ];
                })->values()->all();

                if (count($data[$index]) > 0) {
                    $hasAny = true;
                }
            }

            if (!$hasAny) {
                return response()->json([
                    'status' => 0,
                    'message' => 'data tidak ditemukan',
                ], 404);
            }

            $emptyTracks = array_fill(0, count($columns), []);

            $docCategory = InputAnalystHeaderFooterService::documentCategoryFromKategori2(
                (string) $request->category
            );
            $columnHeaders = [];
            $columnFooters = [];
            foreach ($columns as $paramName) {
                $meta = InputAnalystHeaderFooterService::resolve(
                    $docCategory,
                    (string) $paramName
                );
                $columnHeaders[] = $meta['header'];
                $columnFooters[] = $meta['footer'];
            }

            return response()->json([
                'status' => 0,
                'columns' => $columns,
                'column_headers' => $columnHeaders,
                'column_footers' => $columnFooters,
                'headers' => $columnHeaders,
                'footers' => $columnFooters,
                'data' => $data,
                'nilai' => $emptyTracks,
                'approve' => $emptyTracks,
                'ftc' => [],
            ], 200);
        } catch (\Exception $e) {
            return response()->json([
                'message' => 'Gagal mengambil data kode analisa: ' . $e->getMessage(),
                'line' => $e->getLine(),
                'file' => $e->getFile(),
            ], 500);
        }
    }

    /**
     * Centang grid Input Hasil Analisa (Air / hasil_analisa_air).
     * Daftar baris SELALU dari data_kode_analisa; hasil_analisa_air hanya mengubah flag C2/C3/ket.
     *
     * - C1: baris kode analisa tampil di grid (= data kode ada).
     * - C2: ada minimal satu baris is_active dengan kode_analisa + id_stp + nama_parameter
     *   (fallback: no_sampel + nama_parameter + id_stp). Sample & retest aktif sama-sama dihitung.
     * - C3: C2 true dan salah satu baris match punya approved_tc_by terisi (approve TC saja).
     * - ket: note dari input_analis baris aktif terakhir (updated_at).
     */
    private static function resolveCheckFlagsForKodeRow(
        DataKodeAnalisa $kodeRow,
        $hasilAktifGrid
    ): array {
        $matches = $hasilAktifGrid->filter(function (HasilAnalisaAir $hasil) use ($kodeRow) {
            return HasilAnalisaAirService::hasilMatchesKodeRow($hasil, $kodeRow);
        });

        $check2 = $matches->isNotEmpty();
        $check3 = $check2 && $matches->contains(function (HasilAnalisaAir $hasil) {
            return trim((string) $hasil->approved_tc_by) !== '';
        });

        $ket = '';
        if ($check2) {
            /** @var HasilAnalisaAir|null $latest */
            $latest = $matches->sortByDesc('updated_at')->first();
            $input = $latest->input_analis ?? [];
            if (is_array($input) && isset($input['note'])) {
                $ket = trim((string) $input['note']);
            }
        }

        return [
            'check2' => $check2,
            'check3' => $check3,
            'ket' => $ket,
        ];
    }

    public function resolveByKode(Request $request): JsonResponse
    {
        $kodeAnalisa = trim((string) $request->input('kode_analisa', ''));
        $noUrut = trim((string) $request->input('no_urut', ''));
        $id = $request->input('id_data_kode_analisa');

        if (($kodeAnalisa === '' || $noUrut === '') && empty($id)) {
            return response()->json([
                'message' => 'Referensi kode analisa wajib diisi (kode_analisa dan no_urut)',
            ], 400);
        }

        $query = DataKodeAnalisa::query();
        if ($id) {
            $query->whereKey($id);
        }
        if ($kodeAnalisa !== '' && $noUrut !== '') {
            $query->where('kode_analisa', $kodeAnalisa)->where('no_urut', $noUrut);
        }

        $row = $query->first();
        if (!$row) {
            return response()->json([
                'message' => 'Kode analisa tidak ditemukan',
            ], 404);
        }

        return response()->json([
            'id' => $row->id,
            'kode_analisa' => $row->kode_analisa,
            'no_urut' => $row->no_urut,
            'kode_lengkap' => $row->kode_lengkap,
            'no_sampel' => $row->no_sampel,
            'nama_parameter' => $row->nama_parameter,
            'id_parameter' => $row->id_parameter,
        ], 200);
    }

    public function storeInput(Request $request)
    {
        $stp = TemplateStp::with('sample')->find($request->id_stp);
        if (!$stp || !$stp->is_active || !$stp->sample) {
            return response()->json(['message' => 'Template tidak tersedia.'], 422);
        }
        if ($stp->sample->nama_kategori === 'Udara') {
            return InputHasilAnalisaUdaraService::persistFromInputHasilAnalisa($request, $stp);
        }
        if (str_ends_with((string) $request->input('category'), '-Udara')) {
            return response()->json(['message' => 'Template tidak sesuai dengan kategori Udara.'], 422);
        }

        DB::beginTransaction();
        try {
            $result = HasilAnalisaAirService::persistFromInputHasilAnalisa($request, $this->karyawan);
            DB::commit();

            return response()->json([
                'message' => $result['message'],
                'percobaan_ke' => $result['percobaan_ke'],
                'status' => 200,
            ], 200);
        } catch (\InvalidArgumentException $e) {
            DB::rollBack();

            return response()->json([
                'message' => $e->getMessage(),
                'status' => 400,
            ], 400);
        } catch (\Exception $e) {
            DB::rollBack();

            return response()->json([
                'message' => 'Gagal menyimpan hasil analisa: ' . $e->getMessage(),
                'status' => 500,
            ], 500);
        }
    }
}
