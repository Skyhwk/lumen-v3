<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;
use App\Models\MasterKategoriSkK3;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;

class MasterKategoriSkK3Controller extends Controller
{
    public function index()
    {
        try {
            $query = MasterKategoriSkK3::query()
                ->where('is_active', true)
                ->select(['id', 'nama_kategori', 'created_by', 'created_at', 'updated_by', 'updated_at'])
                ->orderBy('nama_kategori');

            return Datatables::of($query)
                ->filterColumn('nama_kategori', function ($query, $keyword) {
                    $keyword = trim((string) $keyword);
                    if ($keyword === '') {
                        return;
                    }
                    $query->where('nama_kategori', 'like', '%' . $keyword . '%');
                })
                ->make(true);
        } catch (\Throwable $th) {
            return response()->json([
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    /**
     * Daftar aktif untuk checklist form Ticket SK K3.
     */
    public function listActive()
    {
        $data = MasterKategoriSkK3::query()
            ->where('is_active', true)
            ->orderBy('nama_kategori')
            ->get(['id', 'nama_kategori']);

        return response()->json([
            'success' => true,
            'data' => $data,
        ], 200);
    }

    public function store(Request $request)
    {
        $nama = trim((string) $request->input('nama_kategori', ''));

        if ($nama === '') {
            return response()->json([
                'success' => false,
                'message' => 'Nama kategori wajib diisi.',
            ], 422);
        }

        $id = $request->filled('id') ? (int) $request->input('id') : null;

        $duplicate = MasterKategoriSkK3::query()
            ->where('is_active', true)
            ->whereRaw('LOWER(nama_kategori) = ?', [mb_strtolower($nama)])
            ->when($id, fn ($q) => $q->where('id', '!=', $id))
            ->exists();

        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => 'Nama kategori "' . $nama . '" sudah ada (tidak membedakan huruf besar/kecil).',
            ], 422);
        }

        DB::beginTransaction();
        try {
            if ($id) {
                $row = MasterKategoriSkK3::where('id', $id)->where('is_active', true)->first();
                if (!$row) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => 'Data kategori tidak ditemukan.',
                    ], 404);
                }

                $row->nama_kategori = $nama;
                $row->updated_by = $this->karyawan;
                $row->updated_at = date('Y-m-d H:i:s');
                $row->save();

                DB::commit();
                return response()->json([
                    'success' => true,
                    'message' => 'Kategori berhasil diperbarui.',
                    'data' => $row,
                ], 200);
            }

            $row = MasterKategoriSkK3::create([
                'nama_kategori' => $nama,
                'is_active' => 1,
                'created_by' => $this->karyawan,
                'created_at' => date('Y-m-d H:i:s'),
            ]);

            DB::commit();
            return response()->json([
                'success' => true,
                'message' => 'Kategori berhasil ditambahkan.',
                'data' => $row,
            ], 201);
        } catch (\Throwable $th) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => $th->getMessage(),
            ], 500);
        }
    }

    public function destroy(Request $request)
    {
        $row = MasterKategoriSkK3::where('id', $request->id)->where('is_active', true)->first();
        if (!$row) {
            return response()->json([
                'success' => false,
                'message' => 'Data kategori tidak ditemukan.',
            ], 404);
        }

        $row->is_active = false;
        $row->deleted_by = $this->karyawan;
        $row->deleted_at = date('Y-m-d H:i:s');
        $row->save();

        return response()->json([
            'success' => true,
            'message' => 'Kategori berhasil dihapus.',
        ], 200);
    }
}
