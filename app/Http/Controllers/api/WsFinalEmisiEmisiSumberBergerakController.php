<?php

namespace App\Http\Controllers\api;

use App\Models\HistoryAppReject;
use App\Models\OrderDetail;
use App\Services\MdlEmisiKendaraanService;

use App\Http\Controllers\Controller;
use App\Models\DataLapanganEmisiKendaraan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Yajra\Datatables\Datatables;
use Carbon\Carbon;

class WsFinalEmisiEmisiSumberBergerakController extends Controller
{
	public function index(Request $request)
	{
		$data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
			$this->collectEmisiSumberBergerakRows($request),
			$request
		);

		return Datatables::of($data)->make(true);
	}

	public function tabCounts(Request $request)
	{
		try {
			$data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
				$this->collectEmisiSumberBergerakRows($request),
				$request
			);
			$data = $this->filterByColumnSearch($data, $request);
			$tested = 0;
			$notTested = 0;
			foreach ($data as $item) {
				if ($this->isProgressComplete($item->progress ?? '')) {
					$tested++;
				} else {
					$notTested++;
				}
			}

			return response()->json([
				'success' => true,
				'data' => [
					'tested' => $tested,
					'not_tested' => $notTested,
				],
			], 200);
		} catch (\Exception $e) {
			return response()->json([
				'success' => false,
				'message' => $e->getMessage(),
				'data' => [],
			], 500);
		}
	}

	private function collectEmisiSumberBergerakRows(Request $request)
	{
		return OrderDetail::select(
			DB::raw("MAX(id) as max_id"),
			DB::raw("GROUP_CONCAT(DISTINCT tanggal_sampling SEPARATOR ', ') as tanggal_sampling"),
			DB::raw("GROUP_CONCAT(DISTINCT tanggal_terima SEPARATOR ', ') as tanggal_terima"),
			DB::raw("GROUP_CONCAT(DISTINCT no_sampel SEPARATOR ', ') as no_sampel"),
			'no_order',
			'nama_perusahaan',
			'cfr',
			'kategori_2',
			'kategori_3',
		)
			->where('is_active', $request->is_active)
			->where('kategori_2', '5-Emisi')
			->whereNotIn('kategori_3', ['34-Emisi Sumber Tidak Bergerak', '119-Emisi Isokinetik'])
			->where('status', 0)
			->whereNotNull('tanggal_terima')
			->when($request->filled('year'), function ($q) use ($request) {
				$fromYear = $request->year;
				return $q->whereYear('tanggal_sampling', $fromYear);
			})
			->groupBy('cfr', 'kategori_2', 'kategori_3', 'nama_perusahaan', 'no_order')
			->orderBy('tanggal_sampling')
			->get();
	}

	private function isProgressComplete($progress)
	{
		$parts = array_map('trim', explode('/', (string) $progress, 2));
		if (count($parts) !== 2) {
			return false;
		}

		$tested = (int) $parts[0];
		$total = (int) $parts[1];

		return $total > 0 && $tested === $total;
	}

	private function filterByColumnSearch($data, Request $request)
	{
		$columns = $request->input('columns', []);
		if (!is_array($columns)) {
			return $data;
		}

		foreach ($columns as $column) {
			$keyword = $column['search']['value'] ?? '';
			if (!is_string($keyword) || $keyword === '') {
				continue;
			}
			$searchable = $column['searchable'] ?? true;
			if ($searchable === false || $searchable === 'false' || $searchable === '0' || $searchable === 0) {
				continue;
			}
			$name = $column['data'] ?? '';
			if (!is_string($name) || $name === '') {
				continue;
			}

			$needle = mb_strtolower($keyword);
			$data = $data->filter(function ($row) use ($name, $needle) {
				$value = data_get($row, $name);
				if ($value === null || is_array($value)) {
					return false;
				}

				return mb_strpos(mb_strtolower((string) $value), $needle) !== false;
			})->values();
		}

		return $data;
	}

	public function getDetailCfr(Request $request)
	{
		$mdlCtx = MdlEmisiKendaraanService::context();

		$data = OrderDetail::where('cfr', $request->cfr)
			->where('status', 0)
			->orderByDesc('id')
			->get()
			->map(function ($item) use ($mdlCtx) {
				$item->getAnyDataLapanganEmisi();
				$this->applyMdlKendaraan($item->dataLapanganEmisiKendaraan, $mdlCtx);

				return $item;
			});

		return response()->json([
			'data' => $data,
			'message' => 'Data retrieved successfully',
		], 200);
	}

	public function validasiApproveWSApi(Request $request)
	{
		// dd($request->all());

		DB::beginTransaction();

		try {
			if ($request->id) {
				$data = OrderDetail::where('id', $request->id)->first();
				$data->status = 1;
				$data->keterangan_1 = $request->keterangan_1;
				$data->save();

				\App\Services\WsFinalApprovalService::finalizeSample($data, true, $this->karyawan);

				HistoryAppReject::insert([
					'no_lhp' => $data->cfr,
					'no_sampel' => $data->no_sampel,
					'kategori_2' => $data->kategori_2,
					'kategori_3' => $data->kategori_3,
					'menu' => 'WS Final Emisi',
					'status' => 'approve',
					'approved_at' => Carbon::now(),
					'approved_by' => $this->karyawan
				]);

				DB::commit();

				$this->resultx = 'Data hasbeen Approved.!';

				return response()->json([
					'message' => $this->resultx,
					'status' => 200,
					'success' => true,
				], 200);
			} else {
				return response()->json([
					'message' => 'Data Not Found.!',
					'status' => 401,
					'success' => false,
				], 401);
			}
		} catch (Exception $e) {
			DB::rollback();

			return response()->json([
				'message' => $e->getMessage()
			], 401);
		}
	}

	public function handleReject(Request $request)
	{
		DB::beginTransaction();

		try {
			DataLapanganEmisiKendaraan::where('no_sampel', $request->no_sampel)->update([
				'is_approve' => 0,
			]);

			// KebisinganHeader::where('no_sampel', $request->no_sampel)
			// 	->update([
			// 		'is_approved' => 0
			// 	]);

			DB::commit();

			return response()->json([
				'message' => 'Data berhasil direject.',
				'success' => true,
				'status' => 200,
			], 200);
		} catch (\Throwable $th) {
			DB::rollBack();

			return response()->json([
				'message' => 'Gagal mereject data: ' . $th->getMessage(),
				'success' => false,
				'status' => 500,
			], 500);
		}
	}

	public function handleApproveSelected(Request $request)
	{
		DB::beginTransaction();

		try {
			$orderDetails = OrderDetail::whereIn('no_sampel', $request->no_sampel_list)->get();

			OrderDetail::whereIn('no_sampel', $request->no_sampel_list)->update(['status' => 1]);

			foreach ($orderDetails as $detail) {
				HistoryAppReject::insert([
					'no_lhp' => $detail->cfr,
					'no_sampel' => $detail->no_sampel,
					'kategori_2' => $detail->kategori_2,
					'kategori_3' => $detail->kategori_3,
					'menu' => 'WS Final Emisi',
					'status' => 'approve',
					'approved_at' => Carbon::now(),
					'approved_by' => $this->karyawan
				]);
			}

			\App\Services\WsFinalApprovalService::finalizeSamples($orderDetails, true, $this->karyawan);
			DB::commit();

			return response()->json([
				'message' => 'Data berhasil diapprove.',
				'success' => true,
			], 200);
		} catch (\Throwable $th) {
			DB::rollBack();

			return response()->json([
				'message' => 'Gagal mengapprove data: ' . $th->getMessage(),
				'success' => false,
			], 500);
		}
	}

	private function applyMdlKendaraan($lap, array $mdlCtx)
	{
		if (!$lap) {
			return;
		}

		$bakuList = optional(optional($lap->emisiOrder)->regulasi)->bakumutu ?? collect();
		$bakuParam = ['CO' => null, 'HC' => null, 'OP' => null];
		foreach ($bakuList as $baku) {
			if (in_array($baku->parameter, ['CO', 'Co', 'CO (Bensin)', 'CO (Gas)'])) {
				$bakuParam['CO'] = $baku;
			}
			if (in_array($baku->parameter, ['HC', 'HC (Bensin)', 'HC (Gas)'])) {
				$bakuParam['HC'] = $baku;
			}
			if (in_array($baku->parameter, ['Opasitas', 'Opasitas (Solar)'])) {
				$bakuParam['OP'] = $baku;
			}
		}

		$lap->co = MdlEmisiKendaraanService::format($lap->co, 'CO', $mdlCtx, $bakuParam['CO']);
		$lap->hc = MdlEmisiKendaraanService::format($lap->hc, 'HC', $mdlCtx, $bakuParam['HC']);
		$lap->opasitas = MdlEmisiKendaraanService::format($lap->opasitas, 'OP', $mdlCtx, $bakuParam['OP']);
		$lap->syncOriginal();
	}
}
