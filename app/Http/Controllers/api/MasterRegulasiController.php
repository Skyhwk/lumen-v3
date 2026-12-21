<?php

namespace App\Http\Controllers\api;

use Illuminate\Http\Request;
use App\Models\MasterRegulasi;
use App\Models\MasterBakumutu;
use App\Models\MasterKategori;
use App\Models\Parameter;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;
use Yajra\Datatables\Datatables;

class MasterRegulasiController extends Controller
{
    public function index(Request $request)
    {
        $data = MasterRegulasi::with(['bakumutu'])
            ->selectRaw('master_regulasi.*, (
                SELECT COUNT(*)
                FROM master_bakumutu mb
                INNER JOIN parameter p ON p.id = mb.id_parameter
                WHERE mb.id_regulasi = master_regulasi.id
                AND mb.is_active = 1
                AND p.is_blocked = 1
            ) as blocked_count')
            ->where('is_active', true)
            ->orderBy('master_regulasi.id', 'asc');

        return Datatables::of($data)
            ->addColumn('is_blocked', function ($row) {
                return ($row->blocked_count > 0) ? 1 : 0;
            })
            ->rawColumns(['is_blocked'])
            ->make(true);
    }

    public function store(Request $request)
    {
        $koreksiError = $this->validateKoreksiO2($request);
        if ($koreksiError) {
            return response()->json(['message' => $koreksiError], 422);
        }

        DB::transaction(function () use ($request) {
            $timestamp = DATE('Y-m-d H:i:s');
            
            // Membersihkan teks dari spasi berlebih, tab dari excel, dan newline
            $peraturan_clean = trim(preg_replace('/\s+/u', ' ', $request->peraturan));

            if ($request->id != '') {
                // Update existing regulasi
                $dataregulasi = MasterRegulasi::find($request->id);

                if (!$dataregulasi) {
                    return response()->json(['message' => 'Regulasi tidak ditemukan'], 404);
                }

                $dataregulasi->peraturan = $peraturan_clean;
                $dataregulasi->deskripsi = $request->deskripsi;
                $dataregulasi->updated_by = $this->karyawan;
                $dataregulasi->updated_at = $timestamp;
                $dataregulasi->save();

                $existingBakumutuIds = MasterBakumutu::where('id_regulasi', $dataregulasi->id)->pluck('id')->toArray();
                $updatedBakumutuIds = $request->bakumutu['id'] ?? [];

                $isEmisi = $this->isEmisiKategori($dataregulasi->id_kategori, $dataregulasi->nama_kategori);
                $hasKoreksiPayload = $isEmisi && isset($request->bakumutu['koreksi_o2']) && is_array($request->bakumutu['koreksi_o2']);

                foreach ($request->bakumutu['id_parameter'] as $index => $id_parameter) {

                    $bakumutuData = [
                        'id_regulasi' => $dataregulasi->id,
                        'id_parameter' => $id_parameter,
                        'satuan' => $request->bakumutu['satuan'][$index],
                        'method' => $request->bakumutu['method'][$index],
                        'baku_mutu' => $request->bakumutu['baku_mutu'][$index] != '' ? $request->bakumutu['baku_mutu'][$index] : null,
                        'nama_header' => $request->bakumutu['nama_header'][$index] ?? null,
                        'durasi_pengukuran' => $request->bakumutu['durasi_pengukuran'][$index] ?? null,
                        'akreditasi' => $request->bakumutu['akreditasi'][$index] ?? null,
                    ];

                    if ($hasKoreksiPayload) {
                        $bakumutuData['koreksi_o2'] = $this->normalizeKoreksiO2($request->bakumutu['koreksi_o2'][$index] ?? null);
                    } elseif (!$isEmisi) {
                        $bakumutuData['koreksi_o2'] = null;
                    }

                    if (isset($request->bakumutu['id'][$index]) && in_array($request->bakumutu['id'][$index], $existingBakumutuIds)) {
                        $bakumutu = MasterBakumutu::find($request->bakumutu['id'][$index]);
                        $bakumutu->update($bakumutuData);
                    } else {
                        MasterBakumutu::create($bakumutuData);
                    }
                }

                $deletedBakumutuIds = array_diff($existingBakumutuIds, $updatedBakumutuIds);
                if (!empty($deletedBakumutuIds)) {
                    MasterBakumutu::whereIn('id', $deletedBakumutuIds)->update([
                        'is_active' => false
                    ]);
                }

            } else {
                // Create new regulasi
                $dataregulasi = $request->only([
                    // 'peraturan',
                    'deskripsi',
                    'id_kategori',
                ]);

                $existingRegulasi = MasterRegulasi::where('peraturan', $peraturan_clean)->where('is_active', true)->first();
                if ($existingRegulasi) {
                    return response()->json(['message' => 'Regulasi dengan data yang sama sudah ada'], 401);
                }

                $cek_kategori = MasterKategori::where('id', $request->id_kategori)->first();
                $dataregulasi['peraturan'] = $peraturan_clean;
                $dataregulasi['nama_kategori'] = trim($cek_kategori->nama_kategori);
                $dataregulasi['created_by'] = $this->karyawan;
                $dataregulasi['created_at'] = DATE('Y-m-d H:i:s');

                $regulasi = MasterRegulasi::create($dataregulasi);

                if ($request->has('bakumutu')) {
                    $isEmisi = $this->isEmisiKategori($regulasi->id_kategori, $regulasi->nama_kategori);

                    foreach ($request->bakumutu['id_parameter'] as $index => $id_parameter) {
                        if (!empty($id_parameter)) {

                            $bakumutu = [
                                'id_regulasi' => $regulasi->id,
                                'id_parameter' => $id_parameter,
                                'satuan' => $request->bakumutu['satuan'][$index],
                                'method' => $request->bakumutu['method'][$index],
                                'baku_mutu' => $request->bakumutu['baku_mutu'][$index],
                                'nama_header' => $request->bakumutu['nama_header'][$index],
                                'durasi_pengukuran' => $request->bakumutu['durasi_pengukuran'][$index] ?? null,
                                'akreditasi' => $request->bakumutu['akreditasi'][$index] ?? null,
                                'koreksi_o2' => $isEmisi
                                    ? $this->normalizeKoreksiO2($request->bakumutu['koreksi_o2'][$index] ?? null)
                                    : null,
                                'created_by' => $this->karyawan,
                                'created_at' => $timestamp,
                            ];

                            MasterBakumutu::create($bakumutu);
                        }
                    }
                }
            }
        });

        return response()->json(['message' => 'Data berhasil disimpan']);
    }

    public function delete(Request $request)
    {
        $data = MasterRegulasi::find($request->id);
        if ($data) {
            $data->deleted_by = $this->karyawan;
            $data->deleted_at = Date('Y-m-d H:i:s');
            $data->is_active = false;
            $data->save();
            return response()->json(['message' => 'Data Regulasi berhasil dinonaktifkan']);
        }

        return response()->json(['message' => 'Data Regulasi tidak ditemukan'], 404);
    }

    public function getKategori(Request $request)
    {
        $data = MasterKategori::where('is_active', true)->select('id', 'nama_kategori')->get();
        return response()->json([
            'message' => 'Data Kategori berhasil ditampilkan',
            'data' => $data
        ], 200);
    }

    public function getParameters(Request $request)
    {
        /* Perbaikan oleh 565 2025-04-30
        $data = Parameter::where('is_active', true)
            ->where('id_kategori', $request->id_kategori)
            ->select('id', 'nama_lab', 'nama_regulasi', 'nama_lhp', 'method', 'satuan')
            ->get();
        */

        $data = Parameter::with('hargaParameter')
            ->whereHas('hargaParameter')
            ->where('is_active', true)
            ->where('id_kategori', $request->id_kategori)
            ->select('id', 'nama_lab', 'nama_regulasi', 'nama_lhp', 'method', 'satuan', 'is_blocked')
            ->get();

        return response()->json([
            'message' => 'Data Parameter berhasil ditampilkan',
            'data' => $data
        ], 200);
    }

    private function validateKoreksiO2(Request $request)
    {
        $existing = null;
        if ($request->id != '') {
            $existing = MasterRegulasi::find($request->id);
        }

        $idKategori = $request->id_kategori ?: ($existing->id_kategori ?? null);
        $namaKategori = $existing->nama_kategori ?? null;
        if (!$this->isEmisiKategori($idKategori, $namaKategori)) {
            return null;
        }

        if (!$request->has('bakumutu') || !isset($request->bakumutu['koreksi_o2']) || !is_array($request->bakumutu['koreksi_o2'])) {
            return null;
        }

        foreach ($request->bakumutu['koreksi_o2'] as $index => $raw) {
            $error = $this->koreksiO2Error($raw, ((int) $index) + 1);
            if ($error) {
                return $error;
            }
        }

        return null;
    }

    private function koreksiO2Error($raw, $parameterNumber)
    {
        if ($raw === null) {
            return null;
        }

        if (is_array($raw) || is_bool($raw)) {
            return 'Koreksi O₂ parameter ke-' . $parameterNumber . ' harus berupa angka.';
        }

        $value = is_string($raw) ? trim($raw) : $raw;
        if ($value === '') {
            return null;
        }

        $text = (string) $value;
        if (is_numeric($text) && (float) $text < 0) {
            return 'Koreksi O₂ parameter ke-' . $parameterNumber . ' tidak boleh bernilai negatif.';
        }

        if (!preg_match('/^\d+(\.\d+)?$/', $text)) {
            return 'Koreksi O₂ parameter ke-' . $parameterNumber . ' harus berupa angka.';
        }

        return null;
    }

    private function normalizeKoreksiO2($raw)
    {
        if ($raw === null) {
            return null;
        }

        $value = is_string($raw) ? trim($raw) : $raw;
        if ($value === '') {
            return null;
        }

        return $value;
    }

    private function isEmisiKategori($idKategori, $namaKategori = null)
    {
        if ((int) $idKategori === 5) {
            return true;
        }

        return strcasecmp(trim((string) $namaKategori), 'Emisi') === 0;
    }
}
