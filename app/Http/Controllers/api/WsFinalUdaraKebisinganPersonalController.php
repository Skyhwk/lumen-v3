<?php

namespace App\Http\Controllers\api;

use App\Http\Controllers\Controller;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

use Datatables;
use Carbon\Carbon;

use App\Models\Parameter;
use App\Models\Subkontrak;
use App\Models\OrderDetail;
use App\Models\WsValueUdara;
use App\Models\MasterKaryawan;
use App\Models\HasilDirectUdara;
use App\Models\KebisinganHeader;
use App\Models\LingkunganHeader;
use App\Models\HistoryAppReject;
use App\Models\WsValueLingkungan;
use App\Models\DataLapanganKebisingan;
use App\Models\DataLapanganKebisinganPersonal;
use App\Models\MasterRegulasi;


class WsFinalUdaraKebisinganPersonalController extends Controller
{
	private $categoryKebisingan = [23];

	public function index(Request $request)
	{
		$data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
			$this->collectKebisinganPersonalRows($request),
			$request
		);

		return Datatables::of($data)->make(true);
	}

	public function tabCounts(Request $request)
	{
		try {
			$data = \App\Services\WsFinalApprovalService::appendProgressAndFilter(
				$this->collectKebisinganPersonalRows($request),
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

	private function collectKebisinganPersonalRows(Request $request)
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
			->where('kategori_2', '4-Udara')
			->where('kategori_3', "23-Kebisingan")
			->where('status', 0)
			->whereNotNull('tanggal_terima')
			->where('parameter', 'like', '%Kebisingan (P8J)%')
			->when($request->filled('year'), function ($q) use ($request) {
				return $q->whereYear('tanggal_sampling', $request->year);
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
		$data = OrderDetail::where('cfr', $request->cfr)
			->where('status', 0)
			->orderByDesc('id')
			->get()
			->map(function ($item) {
                $item->getAnyHeaderUdara();
                return $item;
            })->values()
			->map(function ($item) {
				$item->getAnyDataLapanganUdara();
				return $item;
			});

		return response()->json([
			'data' => $data,
			'message' => 'Data retrieved successfully',
		], 200);
	}

	public function detail(Request $request)
	{
		DB::beginTransaction();
		try {
			$parameters = json_decode(html_entity_decode($request->parameter), true);
			$parameterArray = is_array($parameters) ? array_map('trim', explode(';', $parameters[0])) : [];
			if (in_array($request->kategori, $this->categoryKebisingan)) {
				$idParameter = isset($parameterArray[0]) && $parameterArray[0] !== '' ? (int) $parameterArray[0] : null;

				$hasilDirectUdara = HasilDirectUdara::where('no_sampel', $request->no_sampel)
					->where('kelompok_hasil', 'KEBISINGAN')
					->where('is_active', 1)
					->when($idParameter, function ($q) use ($idParameter) {
						$q->where('id_parameter', $idParameter);
					})
					->first();

				if ($hasilDirectUdara) {
					if (!$hasilDirectUdara->is_approved) {
						DB::commit();
						return response()->json([
							'data' => [],
							'message' => 'Berhasil mendapatkan data',
							'success' => true,
							'status' => 200,
						], 200);
					}

					$inputFdl     = is_array($hasilDirectUdara->input_fdl) ? $hasilDirectUdara->input_fdl : [];
					$hasilAnalisa = is_array($hasilDirectUdara->hasil_analisa) ? $hasilDirectUdara->hasil_analisa : [];
					$hasilKoreksi = is_array($hasilDirectUdara->hasil_analisa_koreksi) ? $hasilDirectUdara->hasil_analisa_koreksi : [];
					$evaluasiTc   = is_array($hasilDirectUdara->evaluasi_tc) ? $hasilDirectUdara->evaluasi_tc : [];
					$legacyWs     = $hasilDirectUdara->legacy_ws_value_udara_id
						? WsValueUdara::find($hasilDirectUdara->legacy_ws_value_udara_id)
						: null;

					$fdlId = $inputFdl['id_fdl'][0] ?? null;
					$dataLapanganPersonal = $fdlId
						? DataLapanganKebisinganPersonal::find($fdlId)
						: DataLapanganKebisinganPersonal::where('no_sampel', $request->no_sampel)->first();

					$method = Parameter::where('id', $idParameter ?: $hasilDirectUdara->id_parameter)->value('method') ?? '-';
					$nab    = $evaluasiTc['nab'] ?? $hasilAnalisa['nab'] ?? ($legacyWs->nab ?? null);

					$row = [
						'id'                     => $hasilDirectUdara->id,
						'no_sampel'              => $hasilDirectUdara->no_sampel,
						'id_parameter'           => $hasilDirectUdara->id_parameter,
						'parameter'              => $hasilDirectUdara->nama_parameter,
						'method'                 => $method,
						'nab'                    => $nab,
						'created_by'             => $hasilDirectUdara->approved_atasan_by ?? $hasilDirectUdara->created_by,
						'catatan'                => $hasilDirectUdara->note,
						'lhps'                   => (int) $hasilDirectUdara->lhps,
						'is_approved'            => (int) $hasilDirectUdara->is_approved,
						'data_lapangan_personal' => $dataLapanganPersonal ? $dataLapanganPersonal->toArray() : [
							'waktu_pengukuran' => $hasilAnalisa['waktu_pengukuran'] ?? $inputFdl['waktu_pengukuran'] ?? null,
							'waktu_paparan'    => $hasilAnalisa['waktu_paparan'] ?? $inputFdl['waktu_paparan'] ?? null,
						],
						'ws_udara'               => [
							'id'       => $hasilDirectUdara->id,
							'hasil1'   => $hasilKoreksi['hasil1'] ?? $hasilAnalisa['hasil1'] ?? null,
							'hasil2'   => $hasilKoreksi['hasil2'] ?? $hasilAnalisa['hasil2'] ?? null,
							'hasil3'   => $hasilKoreksi['hasil3'] ?? $hasilAnalisa['hasil3'] ?? null,
							'nab'      => $nab,
							'satuan'   => $hasilAnalisa['satuan'] ?? 'dBA',
							'tindakan' => $evaluasiTc['tindakan'] ?? ($legacyWs->tindakan ?? null),
						],
					];

					DB::commit();

					return response()->json([
						'data' => [$row],
						'message' => 'Berhasil mendapatkan data',
						'success' => true,
						'status' => 200,
					], 200);
				} else {
					DB::commit();
					return response()->json([
						'data' => [],
						'message' => 'Berhasil mendapatkan data',
						'success' => true,
						'status' => 200,
					], 200);
				}

				// $data = KebisinganHeader::with(['ws_udara', 'data_lapangan_personal', 'orderDetail'])
				// 	->where('no_sampel', $request->no_sampel)
				// 	->where('is_approved', 1)
				// 	->where('status', 0)
				// 	->where('is_active', 1)
				// 	->first();
				// if($data) {
				// 	$data = [$data];
				// } else {
				// 	$data = [];
				// }

				// return response()->json([
				// 	'data' => $data,
				// 	'message' => 'Berhasil mendapatkan data',
				// 	'success' => true,
				// 	'status' => 200,
				// ], 200);
			} else {
				DB::rollBack();
				return response()->json([
					'message' => 'Kategori tidak sesuai',
					'status' => 404,
				], 404);
			}
		} catch (\Throwable $th) {
			DB::rollBack();
			dd($th);
			return response()->json([
				'message' => $th->getMessage(),
			], 401);
		}
	}

	public function detailLapangan(Request $request)
	{
		$parameterNames = [];

		if(!isset($request->parameter) || $request->parameter == null || $request->parameter == '') {
			return response()->json(['message' => 'Parameter tidak ditemukan'], 401);
		}

		if (is_array($request->parameter)) {
			foreach ($request->parameter as $param) {
				$paramParts = explode(";", $param);
				if (isset($paramParts[1])) {
					$parameterNames[] = trim($paramParts[1]);
				}
			}
		}
		if (in_array($request->kategori, $this->categoryKebisingan)) {
			$noOrder = explode('/', $request->no_sampel)[0] ?? null;

			$Lapangan = OrderDetail::where('no_order', $noOrder)->get();

			$lapangan2 = $Lapangan->map(function ($item) {
				return $item->no_sampel;
			})->unique()->sortBy(function ($item) {
				return (int) explode('/', $item)[1];
			})->values();

			$totLapangan = $lapangan2->count();

			try {
				$data = [];

				$data = DataLapanganKebisinganPersonal::where('no_sampel', $request->no_sampel)->first();

				if (!$data) return response()->json(['message' => 'Data Lapangan Tidak Ditemukan'], 401);

				$urutan = $lapangan2->search($data->no_sampel);
				$urutanDisplay = $urutan + 1;
				$data['urutan'] = "{$urutanDisplay}/{$totLapangan}";
				$data['parameter'] = $parameterNames[0];
				
				if ($data) {
					return response()->json(['data' => $data, 'message' => 'Berhasil mendapatkan data', 'success' => true, 'status' => 200]);
				}
			} catch (\Exception $ex) {
				dd($ex);
			}
		} else {
			$data = [];
		}
	}
	
	public function rejectAnalys(Request $request)
	{
		if (!$request->filled('id')) {
			return response()->json([
				'message' => 'ID tidak ditemukan.',
				'success' => false,
				'status'  => 422,
			], 422);
		}

		DB::beginTransaction();
		try {
			$direct = HasilDirectUdara::where('id', $request->id)
				->where('kelompok_hasil', 'KEBISINGAN')
				->where('is_active', 1)
				->first();

			if (!$direct) {
				DB::rollBack();
				return response()->json([
					'message' => 'Data hasil direct tidak ditemukan.',
					'success' => false,
					'status'  => 404,
				], 404);
			}

			$now = Carbon::now()->format('Y-m-d H:i:s');

			$direct->is_approved    = 0;
			$direct->lhps           = 0;
			$direct->approved_tc_by = null;
			$direct->approved_tc_at = null;
			$direct->notes_reject   = $request->note;
			$direct->rejected_by    = $this->karyawan;
			$direct->rejected_at    = $now;
			$direct->updated_by     = $this->karyawan;
			$direct->updated_at     = $now;
			$direct->save();

			if ($direct->legacy_header_id) {
				KebisinganHeader::where('id', $direct->legacy_header_id)->update([
					'is_approved'  => 0,
					'lhps'         => 0,
					'notes_reject' => $request->note,
					'rejected_by'  => $this->karyawan,
					'rejected_at'  => $now,
					'approved_by'  => null,
					'approved_at'  => null,
				]);
			}

			\App\Services\WsFinalApprovalService::rejectDirectUdara($direct);

			DB::commit();
			return response()->json([
				'message' => 'Berhasil, Silahkan Cek di Analys!',
				'success' => true,
				'status'  => 200,
			], 200);
		} catch (\Throwable $ex) {
			DB::rollBack();
			return response()->json([
				'message' => 'Gagal mereject data: ' . $ex->getMessage(),
				'success' => false,
				'status'  => 500,
			], 500);
		}
	}

	public function approveWSApi(Request $request)
	{
		if (!$request->filled('id')) {
			return response()->json([
				'message' => 'Gagal Approve',
				'success' => false,
				'status'  => 401,
			], 401);
		}

		DB::beginTransaction();
		try {
			$direct = HasilDirectUdara::where('id', $request->id)
				->where('kelompok_hasil', 'KEBISINGAN')
				->where('is_active', 1)
				->first();

			if (!$direct) {
				DB::rollBack();
				return response()->json([
					'message' => 'Data hasil direct tidak ditemukan.',
					'success' => false,
					'status'  => 404,
				], 404);
			}

			if ($request->filled('no_sampel') && $direct->no_sampel !== $request->no_sampel) {
				DB::rollBack();
				return response()->json([
					'message' => 'Nomor sampel tidak sesuai dengan baris hasil direct.',
					'success' => false,
					'status'  => 422,
				], 422);
			}

			if ($request->filled('parameter') && $direct->nama_parameter && $direct->nama_parameter !== $request->parameter) {
				DB::rollBack();
				return response()->json([
					'message' => 'Parameter tidak sesuai dengan baris hasil direct.',
					'success' => false,
					'status'  => 422,
				], 422);
			}

			$now = Carbon::now()->format('Y-m-d H:i:s');
			$cancelling = (int) $direct->lhps === 1;

			if ($cancelling) {
				$direct->lhps           = 0;
				$direct->approved_tc_at = null;
				$direct->approved_tc_by = null;
			} else {
				$direct->lhps           = 1;
				$direct->approved_tc_at = $now;
				$direct->approved_tc_by = $this->karyawan;

				if ($request->filled('nab')) {
					$evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
					$evaluasiTc['nab'] = $request->nab;
					$direct->evaluasi_tc = $evaluasiTc;
				}
			}

			$direct->updated_at = $now;
			$direct->updated_by = $this->karyawan;
			$direct->save();

			if ($direct->legacy_header_id) {
				KebisinganHeader::where('id', $direct->legacy_header_id)
					->update(['lhps' => $cancelling ? 0 : 1]);
			}

			if (!$cancelling && $request->filled('nab') && $direct->legacy_ws_value_udara_id) {
				WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
					->update(['nab' => $request->nab]);
			}

			\App\Services\WsFinalApprovalService::approveDirectUdara($direct, $this->karyawan);

			DB::commit();
			return response()->json([
				'message' => 'Data has been Updated',
				'success' => true,
				'status'  => 200,
			], 200);
		} catch (\Throwable $th) {
			DB::rollBack();
			return response()->json([
				'message' => 'Gagal Approve: ' . $th->getMessage(),
				'success' => false,
				'status'  => 500,
			], 500);
		}
	}

	public function AddSubKontrak(Request $request)
	{
		DB::beginTransaction();
		try {
			if ($request->subCategory == 11 || $request->subCategory == 27) {
				$data = new Subkontrak();
				$data->no_sampel = $request->no_sampel;
				$data->category_id = $request->category;
				$data->parameter = $request->parameter;
				$data->note = $request->keterangan;
				$data->jenis_pengujian = $request->jenis_pengujian;
				$data->is_active = true;
				$data->is_approve = 1;
				$data->approved_at = Carbon::now()->format('Y-m-d H:i:s');
				$data->approved_by = $this->karyawan;
				$data->created_at = Carbon::now()->format('Y-m-d H:i:s');
				$data->created_by = $this->karyawan;
				$data->save();

				$ws = new WsValueLingkungan();
				$ws->no_sampel = $request->no_sampel;
				$ws->id_subkontrak = $data->id;
				$ws->flow = $request->flow;
				$ws->durasi = $request->durasi;
				$ws->C = $request->C;
				$ws->C1 = $request->C1;
				$ws->C2 = $request->C2;
				$ws->is_active = true;
				$ws->status = 0;
				$ws->save();
			}

			DB::commit();
			return response()->json([
				'message' => 'Data has ben Added',
				'success' => true,
				'status' => 200,
			], 200);
		} catch (Exception $e) {
			DB::rollBack();
			return response()->json([
				'message' => $e->getMessage(),
				'status' => 401
			], 401);
		}
	}

	public function validasiApproveWSApi(Request $request)
	{
		DB::beginTransaction();
		try {
			if (!$request->filled('id')) {
				DB::rollBack();
				return response()->json([
					'message' => 'Data Not Found.!',
					'status'  => 401,
					'success' => false,
				], 401);
			}

			$data = OrderDetail::where('id', $request->id)
				->where('is_active', 1)
				->first();

			if (!$data) {
				DB::rollBack();
				return response()->json([
					'message' => 'Data Not Found.!',
					'status'  => 404,
					'success' => false,
				], 404);
			}

			$now = Carbon::now()->format('Y-m-d H:i:s');

			$data->status       = 1;
			$data->keterangan_1 = $request->keterangan_1;
			$data->save();

			HistoryAppReject::insert([
				'no_lhp'      => $data->cfr,
				'no_sampel'   => $data->no_sampel,
				'kategori_2'  => $data->kategori_2,
				'kategori_3'  => $data->kategori_3,
				'menu'        => 'WS Final Udara',
				'status'      => 'approve',
				'approved_at' => $now,
				'approved_by' => $this->karyawan,
			]);

			$directs = HasilDirectUdara::where('is_active', 1)
				->where('kelompok_hasil', 'KEBISINGAN')
				->where('is_approved', 1)
				->where('id_order_detail', $data->id)
				->get();

			foreach ($directs as $direct) {
				$direct->lhps           = 1;
				$direct->approved_tc_at = $now;
				$direct->approved_tc_by = $this->karyawan;
				$direct->updated_at     = $now;
				$direct->updated_by     = $this->karyawan;
				$direct->save();
			}

			if ($directs->isNotEmpty()) {
				$legacyHeaderIds = $directs->pluck('legacy_header_id')->filter()->unique()->values()->all();
				if (!empty($legacyHeaderIds)) {
					KebisinganHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
				}

				\App\Services\WsFinalApprovalService::approveDirectUdaraBatch(
					$directs,
					$this->karyawan,
					collect([$data])
				);
			} else {
				KebisinganHeader::where('no_sampel', $data->no_sampel)
					->where('is_active', 1)
					->update(['lhps' => 1]);

				\App\Services\WsFinalApprovalService::finalizeSample($data, true, $this->karyawan);
			}

			DB::commit();
			$this->resultx = 'Data hasbeen Approved.!';
			return response()->json([
				'message' => $this->resultx,
				'status'  => 200,
				'success' => true,
			], 200);
		} catch (\Throwable $e) {
			DB::rollback();
			return response()->json([
				'message' => $e->getMessage(),
			], 401);
		}
	}

	public function getKaryawan(Request $request)
	{
		$data = MasterKaryawan::where('is_active', true)
			->get();
		return $data;
	}

	public function updateTindakan(Request $request)
	{
		try {
			if (!$request->filled('id')) {
				return response()->json([
					'message' => 'ID tidak ditemukan.',
					'status'  => 422,
				], 422);
			}

			$direct = HasilDirectUdara::where('kelompok_hasil', 'KEBISINGAN')
				->where('is_active', 1)
				->where('id', $request->id)
				->first();

			if (!$direct) {
				return response()->json([
					'message' => 'Data hasil direct tidak ditemukan.',
					'status'  => 404,
				], 404);
			}

			$evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
			$evaluasiTc['tindakan'] = $request->tindakan;
			$direct->evaluasi_tc = $evaluasiTc;
			$direct->save();

			if ($direct->legacy_ws_value_udara_id) {
				WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
					->update(['tindakan' => $request->tindakan]);
			}

			return response()->json([
				'message' => 'Data berhasil diupdate.',
				'status'  => 200,
			]);
		} catch (\Throwable $e) {
			return response()->json([
				'message' => $e->getMessage(),
				'status'  => 401,
			], 401);
		}
	}

	public function updateNab(Request $request)
	{
		try {
			if (!$request->filled('id')) {
				return response()->json([
					'message' => 'ID tidak ditemukan.',
					'status'  => 422,
				], 422);
			}

			$direct = HasilDirectUdara::where('kelompok_hasil', 'KEBISINGAN')
				->where('is_active', 1)
				->where('id', $request->id)
				->first();

			if (!$direct) {
				return response()->json([
					'message' => 'Data hasil direct tidak ditemukan.',
					'status'  => 404,
				], 404);
			}

			$evaluasiTc = is_array($direct->evaluasi_tc) ? $direct->evaluasi_tc : [];
			$evaluasiTc['nab'] = $request->nab;
			$direct->evaluasi_tc = $evaluasiTc;
			$direct->save();

			if ($direct->legacy_ws_value_udara_id) {
				WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
					->update(['nab' => $request->nab]);
			}

			return response()->json([
				'message' => 'Data berhasil diupdate.',
				'status'  => 200,
			]);
		} catch (\Throwable $e) {
			return response()->json([
				'message' => $e->getMessage(),
				'status'  => 401,
			], 401);
		}
	}

	public function handleReject(Request $request)
	{
		DB::beginTransaction();
		try {
			$now = Carbon::now()->format('Y-m-d H:i:s');
			$orderDetail = OrderDetail::where('no_sampel', $request->no_sampel)
				->where('is_active', 1)
				->first();

			$directs = HasilDirectUdara::where('is_active', 1)
				->where('kelompok_hasil', 'KEBISINGAN')
				->when($orderDetail, function ($q) use ($orderDetail) {
					$q->where('id_order_detail', $orderDetail->id);
				}, function ($q) use ($request) {
					$q->where('no_sampel', $request->no_sampel);
				})
				->get();

			$updatedFdl = false;
			$legacyHeaderIds = [];

			foreach ($directs as $direct) {
				$direct->is_approved    = 0;
				$direct->lhps           = 0;
				$direct->approved_tc_by = null;
				$direct->approved_tc_at = null;
				$direct->rejected_by    = $this->karyawan;
				$direct->rejected_at    = $now;
				if ($request->filled('note')) {
					$direct->notes_reject = $request->note;
				}
				$direct->updated_by = $this->karyawan;
				$direct->updated_at = $now;
				$direct->save();

				if ($direct->legacy_header_id) {
					$legacyHeaderIds[] = $direct->legacy_header_id;
				}

				$fdlIds = is_array($direct->input_fdl['id_fdl'] ?? null)
					? array_filter($direct->input_fdl['id_fdl'])
					: [];

				$q = DataLapanganKebisinganPersonal::where('no_sampel', $request->no_sampel);
				if (!empty($fdlIds)) {
					$q->whereIn('id', $fdlIds);
				}
				$updatedFdl = $q->update(['is_approve' => 0]) > 0 || $updatedFdl;

				\App\Services\WsFinalApprovalService::rejectDirectUdara($direct, $orderDetail);
			}

			if (!$updatedFdl) {
				DataLapanganKebisinganPersonal::where('no_sampel', $request->no_sampel)->update([
					'is_approve' => 0,
				]);
			}

			$legacyHeaderIds = array_values(array_unique($legacyHeaderIds));
			if (!empty($legacyHeaderIds)) {
				KebisinganHeader::whereIn('id', $legacyHeaderIds)->update([
					'is_approved' => 0,
					'lhps'        => 0,
					'rejected_by' => $this->karyawan,
					'rejected_at' => $now,
				]);
			} else {
				KebisinganHeader::where('no_sampel', $request->no_sampel)
					->where('is_active', 1)
					->update([
						'is_approved' => 0,
						'lhps'        => 0,
					]);
			}

			DB::commit();

			return response()->json([
				'message' => 'Data berhasil direject.',
				'success' => true,
				'status'  => 200,
			], 200);
		} catch (\Throwable $th) {
			DB::rollBack();
			return response()->json([
				'message' => 'Gagal mereject data: ' . $th->getMessage(),
				'success' => false,
				'status'  => 500,
			], 500);
		}
	}

	public function handleApproveSelected(Request $request)
	{
		DB::beginTransaction();
		try {
			$now = Carbon::now()->format('Y-m-d H:i:s');
			$noSampelList = is_array($request->no_sampel_list) ? $request->no_sampel_list : [];

			$orderDetails = OrderDetail::whereIn('no_sampel', $noSampelList)
				->where('is_active', 1)
				->get();

			$orderDetailIds = $orderDetails->pluck('id')->all();

			OrderDetail::whereIn('id', $orderDetailIds)->update(['status' => 1]);

			foreach ($orderDetails as $detail) {
				HistoryAppReject::insert([
					'no_lhp'      => $detail->cfr,
					'no_sampel'   => $detail->no_sampel,
					'kategori_2'  => $detail->kategori_2,
					'kategori_3'  => $detail->kategori_3,
					'menu'        => 'WS Final Udara',
					'status'      => 'approve',
					'approved_at' => $now,
					'approved_by' => $this->karyawan,
				]);
			}

			$directs = HasilDirectUdara::where('is_active', 1)
				->where('kelompok_hasil', 'KEBISINGAN')
				->where('is_approved', 1)
				->whereIn('id_order_detail', $orderDetailIds)
				->get();

			foreach ($directs as $direct) {
				$direct->lhps           = 1;
				$direct->approved_tc_at = $now;
				$direct->approved_tc_by = $this->karyawan;
				$direct->updated_at     = $now;
				$direct->updated_by     = $this->karyawan;
				$direct->save();
			}

			$legacyHeaderIds = $directs->pluck('legacy_header_id')->filter()->unique()->values()->all();
			if (!empty($legacyHeaderIds)) {
				KebisinganHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
			}

			if ($directs->isNotEmpty()) {
				\App\Services\WsFinalApprovalService::approveDirectUdaraBatch(
					$directs,
					$this->karyawan,
					$orderDetails
				);
			}

			$directOrderIds = $directs->pluck('id_order_detail')->unique()->all();
			$legacyOnlyDetails = $orderDetails->whereNotIn('id', $directOrderIds)->values();
			if ($legacyOnlyDetails->isNotEmpty()) {
				KebisinganHeader::whereIn('no_sampel', $legacyOnlyDetails->pluck('no_sampel')->all())
					->where('is_active', 1)
					->update(['lhps' => 1]);

				\App\Services\WsFinalApprovalService::finalizeSamples($legacyOnlyDetails, true, $this->karyawan);
			}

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

	public function getRegulasi(Request $request)
	{
		$data = MasterRegulasi::where('id_kategori', 4)
			->where('is_active', true)
			->get();
		return response()->json([
			'data' => $data
		], 200);
	}

	public function getTableRegulasi(Request $request)
	{
		$data = DB::table('tabel_regulasi')
			->whereJsonContains('id_regulasi', (string)$request->id)
			->first();

		return response()->json([
			'data' => $data
		], 200);
	}
}
