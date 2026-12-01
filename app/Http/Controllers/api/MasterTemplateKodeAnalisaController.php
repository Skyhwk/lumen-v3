<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\MasterKategori;
use App\Models\MasterTemplateKodeAnalisa as ModelsMasterTemplateKodeAnalisa;
use App\Models\Parameter;
use App\Services\DateColumnFilterService;
use DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Yajra\DataTables\DataTables;

class MasterTemplateKodeAnalisaController extends Controller
{
    public function index()
    {
        $data = ModelsMasterTemplateKodeAnalisa::query()
            ->whereNull('deleted_at')
            ->whereNull('deleted_by')
            ->orderBy('kode_analisa');
        return DataTables::of($data)
            ->filterColumn('created_at', DateColumnFilterService::datatablesFilter('created_at'))
            ->make(true);
    }

    public function getKategori()
    {
        try {
            $kategori = MasterKategori::where('is_active', true)
                ->select('id', 'nama_kategori')
                ->get();
            return response()->json(['data' => $kategori], 200);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 401);
        }
    }

    public function getParameter(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id_kategori' => 'required',
        ], [
            'id_kategori.required' => 'Kategori wajib dipilih.',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => implode(' ', $validator->errors()->all()),
            ], 400);
        }

        try {
            $parameter = Parameter::where('is_active', true)
                ->where('is_blocked', false)
                ->where('id_kategori', $request->id_kategori)
                ->select('id', 'nama_lab')
                ->orderBy('nama_lab')
                ->get();
            return response()->json(['data' => $parameter], 200);
        } catch (\Throwable $th) {
            return response()->json(['message' => $th->getMessage()], 400);
        }
    }

    public function store(Request $request)
    {
        $id = $request->id;
        $kodeRule = Rule::unique('master_template_kode_analisa', 'kode_analisa')
            ->where(function ($query) {
                $query->whereNull('deleted_at')->whereNull('deleted_by');
            });
        if ($id) {
            $kodeRule->ignore($id);
        }

        $validator = Validator::make($request->all(), [
            'kode_analisa' => ['required', 'string', 'size:3', 'regex:/^[A-Za-z0-9]{3}$/', $kodeRule],
            'id_kategori' => 'required',
            'nama_kategori' => 'required|string|max:255',
            'nama_parameter' => 'required|array',
            'keterangan' => 'nullable|string|max:255',
        ], [
            'kode_analisa.required' => 'Kode analisa wajib diisi.',
            'kode_analisa.size' => 'Kode analisa harus 3 karakter.',
            'kode_analisa.regex' => 'Kode analisa hanya boleh huruf dan angka.',
            'kode_analisa.unique' => 'Kode analisa sudah digunakan.',
            'id_kategori.required' => 'Nama kategori wajib diisi.',
            'nama_kategori.required' => 'Nama kategori wajib diisi.',
            'nama_kategori.max' => 'Nama kategori maksimal 255 karakter.',
            'nama_parameter.required' => 'Parameter wajib dipilih.',
            'nama_parameter.array' => 'Parameter tidak valid.',
            'keterangan.max' => 'Keterangan maksimal 255 karakter.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'message' => implode(' ', $validator->errors()->all()),
            ], 400);
        }

        $kategori = MasterKategori::where('id', $request->id_kategori)
            ->where('is_active', true)
            ->first();
        if (!$kategori || $kategori->nama_kategori !== $request->nama_kategori) {
            return response()->json(['message' => 'Nama kategori tidak sesuai.'], 400);
        }

        $parameterItems = collect($request->nama_parameter)->values();
        if ($parameterItems->isEmpty() || $parameterItems->contains(function ($item) {
            return !is_string($item) || !preg_match('/^\d+;.+$/u', $item);
        })) {
            return response()->json(['message' => 'Parameter tidak valid.'], 400);
        }

        $parameterIds = $parameterItems
            ->map(function ($item) {
                return (int) explode(';', $item, 2)[0];
            })
            ->unique()
            ->values();

        $parameters = Parameter::where('is_active', true)
            ->where('is_blocked', false)
            ->where('id_kategori', $kategori->id)
            ->whereIn('id', $parameterIds)
            ->get(['id', 'nama_lab'])
            ->keyBy('id');
        if ($parameters->count() !== $parameterIds->count()) {
            return response()->json(['message' => 'Parameter tidak sesuai dengan kategori yang dipilih.'], 400);
        }

        $namaParameter = $parameterIds->map(function ($id) use ($parameters) {
            $parameter = $parameters->get($id);
            return $parameter->id . ';' . $parameter->nama_lab;
        })->values();

        DB::beginTransaction();
        try {
            $now = date('Y-m-d H:i:s');
            $attributes = [
                'kode_analisa' => $request->kode_analisa,
                'nama_kategori' => $kategori->nama_kategori,
                'nama_parameter' => $namaParameter,
                'keterangan' => $request->keterangan,
            ];

            if ($id) {
                $masterTemplateKodeAnalisa = ModelsMasterTemplateKodeAnalisa::find($id);
                if (!$masterTemplateKodeAnalisa) {
                    DB::rollBack();
                    return response()->json(['message' => 'Data tidak ditemukan'], 404);
                }

                $masterTemplateKodeAnalisa->update(array_merge($attributes, [
                    'updated_at' => $now,
                    'updated_by' => $this->karyawan,
                ]));
            } else {
                $masterTemplateKodeAnalisa = ModelsMasterTemplateKodeAnalisa::create(array_merge($attributes, [
                    'created_at' => $now,
                    'created_by' => $this->karyawan,
                ]));
            }

            DB::commit();
            return response()->json(['message' => 'Data berhasil disimpan', 'data' => $masterTemplateKodeAnalisa], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(['message' => $th->getMessage()], 400);
        }
    }

    public function delete(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'id' => 'required',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'message' => implode(' ', $validator->errors()->all()),
            ], 400);
        }

        DB::beginTransaction();
        try {
            $masterTemplateKodeAnalisa = ModelsMasterTemplateKodeAnalisa::find($request->id);
            if (!$masterTemplateKodeAnalisa) {
                DB::rollBack();
                return response()->json(['message' => 'Data tidak ditemukan'], 404);
            }

            $masterTemplateKodeAnalisa->deleted_by = $this->karyawan;
            $masterTemplateKodeAnalisa->delete();

            DB::commit();
            return response()->json(['message' => 'Data berhasil dihapus', 'data' => $masterTemplateKodeAnalisa], 200);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json(['message' => $th->getMessage()], 400);
        }
    }
}
