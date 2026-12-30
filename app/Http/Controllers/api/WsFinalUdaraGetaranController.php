<?php

namespace App\Http\Controllers\api;

use App\Models\HistoryAppReject;
use App\Models\HasilDirectUdara;
use App\Models\OrderDetail;
use App\Models\Parameter;
use App\Models\WsValueLingkungan;
use App\Models\WsValueUdara;
use App\Models\DetailLingkunganHidup;
use App\Models\MicrobioHeader;
use App\Models\DataLapanganIklimPanas;
use App\Models\DataLapanganIklimDingin;
use App\Models\DetailLingkunganKerja;
use App\Models\DataLapanganKebisingan;
use App\Models\DataLapanganGetaran;
use App\Models\DataLapanganGetaranPersonal;
use App\Models\DataLapanganCahaya;
use App\Models\DataLapanganErgonomi;
use App\Models\DataLapanganSinarUV;
use App\Models\DataLapanganMedanLM;
use App\Models\DataLapanganKebisinganPersonal;
use App\Models\DataLapanganDebuPersonal;
use App\Models\MasterKaryawan;
use App\Models\Subkontrak;
use App\Models\IklimHeader;
use App\Models\GetaranHeader;
use App\Models\KebisinganHeader;
use App\Models\PencahayaanHeader;
use App\Models\LingkunganHeader;
use App\Models\DirectLainHeader;
use App\Models\ErgonomiHeader;
use App\Models\SinarUvHeader;
use App\Models\MedanLmHeader;
use App\Models\DebuPersonalHeader;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Yajra\Datatables\Datatables;
use Carbon\Carbon;

class WsFinalUdaraGetaranController extends Controller
{
	private $categoryGetaran = [13, 14, 15, 16, 18, 19];

	public function index(Request $request)
	{
		$columns = $request->input('columns', []);
		$data = OrderDetail::select(
			DB::raw("MAX(id) as max_id"),
			DB::raw("GROUP_CONCAT(DISTINCT tanggal_sampling SEPARATOR ', ') as tanggal_sampling"),
			DB::raw("GROUP_CONCAT(DISTINCT tanggal_terima SEPARATOR ', ') as tanggal_terima"),
			DB::raw("GROUP_CONCAT(DISTINCT no_sampel SEPARATOR ', ') as no_sampel"),
			'no_order',
			'nama_perusahaan',
			'cfr',
			'kategori_2',
			'kategori_3',
		)->where('is_active', $request->is_active)
			->where('kategori_2', '4-Udara')
			->where('status', 0)
			->whereIn('kategori_3', ["13-Getaran", "14-Getaran (Bangunan)", "15-Getaran (Kejut Bangunan)", "16-Getaran (Kenyamanan & Kesehatan)", "18-Getaran (Lingkungan)", "19-Getaran (Mesin)"])
			->whereNotNull('tanggal_terima')
			->when($request->filled('year'), function ($q) use ($request) {
				return $q->whereYear('tanggal_sampling', (int) $request->year);
			})
			->groupBy('cfr', 'kategori_2', 'kategori_3', 'nama_perusahaan', 'no_order')
			->orderBy('tanggal_sampling')
			->get();

		$progressRequest = Request::create('/', 'POST', $request->except('uji_status'));
		$rows = \App\Services\WsFinalApprovalService::appendProgressAndFilter($data, $progressRequest);
		$rows = $this->attachCompletion($rows);
		$rows = $this->applyColumnSearch($rows, is_array($columns) ? $columns : []);

		$tabCounts = [
			'lengkap' => $rows->filter(function ($row) {
				return (bool) $row->is_complete;
			})->count(),
			'belum_lengkap' => $rows->filter(function ($row) {
				return !(bool) $row->is_complete;
			})->count(),
		];

		$status = $request->input('uji_status');
		if ($status === 'lengkap' || $status === 'belum_lengkap') {
			$expectComplete = $status === 'lengkap';
			$rows = $rows->filter(function ($row) use ($expectComplete) {
				return (bool) $row->is_complete === $expectComplete;
			})->values();
		}

		$rows->each(function ($row) {
			if (is_object($row) && method_exists($row, 'offsetUnset')) {
				$row->offsetUnset('is_complete');
			}
		});

		$this->clearDataTableSearch($request);

		return Datatables::of($rows)->with(['tab_counts' => $tabCounts])->make(true);
	}

	private function attachCompletion($rows)
	{
		return collect($rows)->each(function ($row) {
			$tested = 0;
			$total = 0;
			if (preg_match('/(\d+)\s*\/\s*(\d+)/', (string) data_get($row, 'progress'), $match)) {
				$tested = (int) $match[1];
				$total = (int) $match[2];
			}
			$row->is_complete = $total > 0 && $tested === $total;
		})->values();
		
	}

	private function applyColumnSearch($rows, array $columns)
	{
		$fields = [
			2 => 'tanggal_sampling',
			3 => 'tanggal_terima',
			4 => 'no_order',
			5 => 'nama_perusahaan',
			6 => 'cfr',
			7 => 'kategori_2',
			8 => 'kategori_3',
			9 => 'progress',
		];

		foreach ($fields as $index => $field) {
			$searchable = data_get($columns, $index . '.searchable', true);
			if ($searchable === false || $searchable === 'false' || $searchable === 0 || $searchable === '0') {
				continue;
			}

			$keyword = trim((string) data_get($columns, $index . '.search.value', ''));
			if ($keyword === '') {
				continue;
			}

			$needle = mb_strtolower($keyword);
			$rows = $rows->filter(function ($row) use ($field, $needle) {
				$value = data_get($row, $field);
				if (is_array($value)) {
					$value = implode(', ', $value);
				}

				return mb_strpos(mb_strtolower((string) $value), $needle) !== false;
			})->values();
		}

		return $rows;
	}

	private function clearDataTableSearch(Request $request): void
	{
		$columns = $request->input('columns', []);
		if (is_array($columns)) {
			foreach ($columns as $index => $column) {
				if (isset($columns[$index]['search']) && is_array($columns[$index]['search'])) {
					$columns[$index]['search']['value'] = '';
				}
			}
		}

		$search = $request->input('search', []);
		if (!is_array($search)) {
			$search = [];
		}
		$search['value'] = '';

		$request->merge([
			'columns' => $columns,
			'search' => $search,
		]);
	}

	public function convertHourToMinute($hour)
	{
		$minutes = $hour * 60;
		return $minutes;
	}

	private function getNabKebisingan($menit)
	{
		if ($menit >= 0.94 && $menit < 1.88) {
			return 112;
		} elseif ($menit >= 1.88 && $menit < 3.75) {
			return 109;
		} elseif ($menit >= 3.75 && $menit < 7.5) {
			return 106;
		} elseif ($menit >= 7.5 && $menit < 15) {
			return 103;
		} elseif ($menit >= 15 && $menit < 30) {
			return 100;
		} elseif ($menit >= 30 && $menit < 60) {
			return 97;
		} elseif ($menit >= 60 && $menit < 120) {
			return 94;
		} elseif ($menit >= 120 && $menit < 240) {
			return 91;
		} elseif ($menit >= 240 && $menit < 480) {
			return 88;
		} elseif ($menit >= 480) {
			return 85;
		}
		return null;
	}

	public function detail(Request $request)
	{
		try {
			$parameters = json_decode(html_entity_decode($request->parameter), true);
			$parameterArray = is_array($parameters) ? array_map('trim', explode(';', $parameters[0])) : [];
			$idParameter = isset($parameterArray[0]) && $parameterArray[0] !== '' ? (int) $parameterArray[0] : null;
			$namaParam = $parameterArray[1] ?? null;

			$hasilDirectUdara = HasilDirectUdara::where('no_sampel', $request->no_sampel)
				->where('kelompok_hasil', 'GETARAN')
				->where('is_active', 1)
				->when($idParameter, function ($q) use ($idParameter) {
					$q->where('id_parameter', $idParameter);
				})
				->first();

			if ($hasilDirectUdara) {
				if (!$hasilDirectUdara->is_approved) {
					return Datatables::of(collect())->make(true);
				}

				$hasilAnalisa = is_array($hasilDirectUdara->hasil_analisa) ? $hasilDirectUdara->hasil_analisa : [];
				$hasilKoreksi = is_array($hasilDirectUdara->hasil_analisa_koreksi) ? $hasilDirectUdara->hasil_analisa_koreksi : [];
				$evaluasiTc   = is_array($hasilDirectUdara->evaluasi_tc) ? $hasilDirectUdara->evaluasi_tc : [];
				$legacyWs     = $hasilDirectUdara->legacy_ws_value_udara_id
					? WsValueUdara::find($hasilDirectUdara->legacy_ws_value_udara_id)
					: null;

				$hasil1Raw = $hasilKoreksi['hasil1'] ?? $hasilAnalisa['hasil1'] ?? null;
				$hasil2Raw = $hasilKoreksi['hasil2'] ?? $hasilAnalisa['hasil2'] ?? null;
				$hasil3Raw = $hasilKoreksi['hasil3'] ?? $hasilAnalisa['hasil3'] ?? null;

				$hasil1Str = is_array($hasil1Raw) ? json_encode($hasil1Raw) : $hasil1Raw;
				$hasil2Str = is_array($hasil2Raw) ? json_encode($hasil2Raw) : $hasil2Raw;
				$hasil3Str = is_array($hasil3Raw) ? json_encode($hasil3Raw) : $hasil3Raw;

				$parameterHeader = $hasilDirectUdara->nama_parameter;
				$kategori3 = explode('-', (string) $request->kategori)[0];
				$hasilUji = null;
				if (str_contains(strtolower($parameterHeader), 'hz') || $kategori3 === '18') {
					if (is_array($hasil1Raw)) {
						$hasilUji = $hasil1Raw['Kecepatan'] ?? null;
					} elseif (is_string($hasil1Raw) && $hasil1Raw !== '') {
						$decodedHasil = json_decode($hasil1Raw, true);
						$hasilUji = is_array($decodedHasil) ? ($decodedHasil['Kecepatan'] ?? null) : null;
					}
					if ($hasilUji === null) {
						$hasilUji = $hasilKoreksi['f_koreksi_1'] ?? ($legacyWs->f_koreksi_1 ?? null);
					}
				}
				$hasilUjiFormatted = ($hasilUji !== null && $hasilUji !== '')
					? (is_numeric($hasilUji) ? floatval($hasilUji) : $hasilUji)
					: null;

				$nab = $evaluasiTc['nab'] ?? $hasilAnalisa['nab'] ?? ($legacyWs->nab ?? 0);
				$method = Parameter::where('id', $idParameter ?: $hasilDirectUdara->id_parameter)->value('method') ?? '-';
				$analyst = $hasilDirectUdara->approved_atasan_by ?? $hasilDirectUdara->created_by;
				$catatan = $hasilDirectUdara->note ?? $hasilDirectUdara->notes_reject ?? '';
				$satuan = $hasilAnalisa['satuan'] ?? $hasilAnalisa['satuan_kecepatan'] ?? ($legacyWs->satuan ?? null);

				$row = [
					'id'                => $hasilDirectUdara->id,
					'no_sampel'         => $hasilDirectUdara->no_sampel,
					'id_parameter'      => $hasilDirectUdara->id_parameter,
					'parameter'         => $parameterHeader,
					'method'            => $method,
					'hasil1'            => $hasil1Str,
					'hasil2'            => $hasil2Str,
					'hasil3'            => $hasil3Str,
					'hasil_uji'         => $hasilUjiFormatted,
					'nab'               => $nab,
					'satuan'            => $satuan,
					'satuan_kecepatan'  => $hasilAnalisa['satuan_kecepatan'] ?? null,
					'satuan_percepatan' => $hasilAnalisa['satuan_percepatan'] ?? null,
					'analyst'           => $analyst,
					'created_by'        => $analyst,
					'catatan'           => $catatan,
					'lhps'              => (int) $hasilDirectUdara->lhps,
					'is_approved'       => (int) $hasilDirectUdara->is_approved,
					'ws_udara'          => [
						'id'       => $hasilDirectUdara->id,
						'hasil1'   => $hasil1Str,
						'hasil2'   => $hasil2Str,
						'hasil3'   => $hasil3Str,
						'nab'      => $nab,
						'satuan'   => $satuan,
						'tindakan' => $evaluasiTc['tindakan'] ?? ($legacyWs->tindakan ?? null),
					],
				];

				return Datatables::of(collect([$row]))->make(true);
			} else {
				return Datatables::of(collect())->make(true);
			}

			// // Ambil data utama dari WsValueUdara
			// $wsData = WsValueUdara::with([
			// 	'lapangan_getaran',  // Relasi ke DataLapanganGetaran
			// 	'lapangan_getaran_personal', // Relasi ke DataLapanganGetaranPersonal
			// 	'getaran', // Relasi ke GetaranHeader
			// 	'subkontrak' // Relasi ke Subkontrak
			// ])
			// 	->where('no_sampel', $request->no_sampel)
			// 	->get();

			// // Gunakan variable hasil query tadi untuk di-loop
			// foreach ($wsData as $item) {
			// 	// 1. Logic Fallback Durasi (Prioritas Reguler -> Personal)
			// 	$rawDurasi = null;
			// 	if (!empty($item->lapangan_getaran->durasi_paparan)) {
			// 		$rawDurasi = $item->lapangan_getaran->durasi_paparan;
			// 	} elseif (!empty($item->lapangan_getaran_personal->durasi_paparan)) {
			// 		$rawDurasi = $item->lapangan_getaran_personal->durasi_paparan;
			// 	}

			// 	$decodedDurasi = json_decode($rawDurasi);
			// 	$totalDurasi = is_array($decodedDurasi) ? array_sum(array_map('floatval', $decodedDurasi)) : floatval($decodedDurasi ?? 0);
			// 	$paparan = $this->convertHourToMinute($totalDurasi);

			// 	// 2. Logic Perhitungan NAB
			// 	$nab = 0;
			// 	if ($parameterArray[1] == 'Getaran (LK) TL') {
			// 		if ($paparan < 30) $nab = 20.0;
			// 		else if ($paparan < 120) $nab = 14.0;
			// 		else if ($paparan < 240) $nab = 7.0;
			// 		else if ($paparan < 360) $nab = 6.0;
			// 		else if ($paparan < 480) $nab = 5.0;
			// 	} else if ($parameterArray[1] == 'Getaran (LK) ST') {
			// 		if ($paparan < 60) $nab = 3.4644;
			// 		else if ($paparan < 120) $nab = 2.4497;
			// 		else if ($paparan < 240) $nab = 1.7322;
			// 		else if ($paparan < 480) $nab = 1.2249;
			// 		else $nab = 0.8661;
			// 	}

			// 	$hasilUji = null;
			// 	$parameterHeader = '';
			// 	$analyst = '';
			// 	$catatan = '';

			// 	if (isset($item->subkontrak) && isset($item->subkontrak->parameter)) {
			// 		$parameterHeader = $item->subkontrak->parameter;
			// 		$analyst = $item->subkontrak->approved_by;
			// 		$catatan = $item->subkontrak->note ?? '';
			// 	} else if (isset($item->getaran) && isset($item->getaran->parameter)) {
			// 		$parameterHeader = $item->getaran->parameter;
			// 		$analyst = $item->getaran->created_by;
			// 		$catatan = $item->getaran->notes_reject ?? '';
			// 	}

			// 	if (str_contains(strtolower($parameterHeader), 'hz')) {
			// 		if (!empty($item->hasil1)) {
			// 			$decoded = json_decode($item->hasil1, true);
			// 			$hasilUji = $decoded['Kecepatan'] ?? null;
			// 		} else {
			// 			$hasilUji = $item->f_koreksi_1 ?? null;
			// 		}
			// 	}

			// 	// Simpan NAB ke DB (karena NAB biasanya memang disimpan)
			// 	$item->nab = $nab;
			// 	$item->save();

			// 	// Inject ke Object Collection untuk dibawa ke frontend via Datatables
			// 	$item->hasil_uji = is_numeric($hasilUji) ? floatval($hasilUji) : null;
			// 	$item->parameter = $parameterHeader;
			// 	$item->analyst = $analyst;
			// 	$item->catatan = $catatan;
			// }

			// $wsData = $wsData->unique('parameter')->values();

			// // Kembalikan data ke Datatables
			// return Datatables::of($wsData)
			// 	->addColumn('hasil_uji', function ($row) {
			// 		return $row->hasil_uji;
			// 	})->addColumn('parameter', function ($row) {
			// 		return $row->parameter;
			// 	})->addColumn('analyst', function ($row) {
			// 		return $row->analyst;
			// 	})->addColumn('catatan', function ($row) {
			// 		return $row->catatan;
			// 	})
			// 	->make(true);
		} catch (\Throwable $th) {
			return response()->json([
				'message' => $th->getMessage(),
				'line' => $th->getLine()
			], 500);
		}
	}

	public function getDetailCfr(Request $request)
	{
		$data = OrderDetail::where('cfr', $request->cfr)
			->orderByDesc('id')
			->get()
			->where('status', 0)
			->map(function ($item) {
				$item->getAnyHeaderUdara();
				return $item;
			})
			->map(function ($item) {
				$item->getAnyDataLapanganUdara();
				return $item;
			})->values();

		return response()->json([
			'data' => $data,
			'message' => 'Data retrieved successfully',
		], 200);
	}

	public function detailLapangan(Request $request)
	{
		$parameterNames = [];
		if (is_array($request->parameter)) {
			foreach ($request->parameter as $param) {
				$paramParts = explode(";", $param);
				if (isset($paramParts[1])) {
					$parameterNames[] = trim($paramParts[1]);
				}
			}
		}

		if (in_array($request->kategori, $this->categoryGetaran)) {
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
				$model = (in_array("Getaran (LK) ST", $parameterNames) || in_array("Getaran (LK) TL", $parameterNames))
					? DataLapanganGetaranPersonal::class
					: DataLapanganGetaran::class;

				$data = $model::where('no_sampel', $request->no_sampel)->first();

				if (!$data)
					return response()->json(['message' => 'Data Lapangan Tidak Ditemukan'], 401);

				$urutan = $lapangan2->search($data->no_sampel);
				$urutanDisplay = $urutan + 1;
				$data['urutan'] = "{$urutanDisplay}/{$totLapangan}";
				$data['parameter'] = $parameterNames[0];
				// dd([
				// 	'no_order' => $noOrder,
				// 	'total_lapangan' => $totLapangan,
				// 	'lapangan' => $lapangan2,
				// 	'data' => $data,
				// ]);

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
				'status' => 422,
			], 422);
		}

		DB::beginTransaction();
		try {
			$direct = HasilDirectUdara::where('id', $request->id)
				->where('kelompok_hasil', 'GETARAN')
				->where('is_active', 1)
				->first();

			if (!$direct) {
				DB::rollBack();
				return response()->json([
					'message' => 'Data hasil direct tidak ditemukan.',
					'success' => false,
					'status' => 404,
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
				GetaranHeader::where('id', $direct->legacy_header_id)->update([
					'is_approve'   => 0,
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
				'status' => 200,
			], 200);
		} catch (\Throwable $ex) {
			DB::rollBack();
			return response()->json([
				'message' => 'Gagal mereject data: ' . $ex->getMessage(),
				'success' => false,
				'status' => 500,
			], 500);
		}
	}

	public function approveWSApi(Request $request)
	{
		if (!$request->filled('id')) {
			return response()->json([
				'message' => 'Gagal Approve — ID tidak ditemukan.',
				'success' => false,
				'status' => 401,
			], 401);
		}

		DB::beginTransaction();
		try {
			$direct = HasilDirectUdara::where('id', $request->id)
				->where('kelompok_hasil', 'GETARAN')
				->where('is_active', 1)
				->first();

			if (!$direct) {
				DB::rollBack();
				return response()->json([
					'message' => 'Data hasil direct tidak ditemukan.',
					'success' => false,
					'status' => 404,
				], 404);
			}

			if ($request->filled('no_sampel') && $direct->no_sampel !== $request->no_sampel) {
				DB::rollBack();
				return response()->json([
					'message' => 'Nomor sampel tidak sesuai dengan baris hasil direct.',
					'success' => false,
					'status' => 422,
				], 422);
			}

			if ($request->filled('parameter') && $direct->nama_parameter && $direct->nama_parameter !== $request->parameter) {
				DB::rollBack();
				return response()->json([
					'message' => 'Parameter tidak sesuai dengan baris hasil direct.',
					'success' => false,
					'status' => 422,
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
				GetaranHeader::where('id', $direct->legacy_header_id)
					->update(['lhps' => $cancelling ? 0 : 1]);
			}

			if (!$cancelling && $request->filled('nab') && $direct->legacy_ws_value_udara_id) {
				WsValueUdara::where('id', $direct->legacy_ws_value_udara_id)
					->update(['nab' => $request->nab]);
			}

			\App\Services\WsFinalApprovalService::approveDirectUdara($direct, $this->karyawan);

			DB::commit();

			if ($cancelling) {
				return response()->json([
					'message' => 'Data has ben Rejected',
					'success' => true,
					'status' => 201,
				], 201);
			}

			return response()->json([
				'message' => 'Data has ben Approved',
				'success' => true,
				'status' => 200,
			], 200);
		} catch (\Throwable $th) {
			DB::rollBack();
			return response()->json([
				'message' => 'Gagal Approve: ' . $th->getMessage(),
				'success' => false,
				'status' => 500,
			], 500);
		}
	}

	public function AddSubKontrak(Request $request)
	{
		DB::beginTransaction();
		try {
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
					'status' => 401,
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
					'status' => 404,
					'success' => false,
				], 404);
			}

			$now = Carbon::now()->format('Y-m-d H:i:s');

			$data->status = 1;
			$data->keterangan_1 = $request->keterangan_1;
			$data->save();

			HistoryAppReject::insert([
				'no_lhp' => $data->cfr,
				'no_sampel' => $data->no_sampel,
				'kategori_2' => $data->kategori_2,
				'kategori_3' => $data->kategori_3,
				'menu' => 'WS Final Udara',
				'status' => 'approve',
				'approved_at' => $now,
				'approved_by' => $this->karyawan
			]);

			$directs = HasilDirectUdara::where('is_active', 1)
				->where('kelompok_hasil', 'GETARAN')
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
					GetaranHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
				}

				\App\Services\WsFinalApprovalService::approveDirectUdaraBatch(
					$directs,
					$this->karyawan,
					collect([$data])
				);
			} else {
				GetaranHeader::where('no_sampel', $data->no_sampel)
					->where('is_active', 1)
					->update(['lhps' => 1]);

				\App\Services\WsFinalApprovalService::finalizeSample($data, true, $this->karyawan);
			}

			DB::commit();
			$this->resultx = 'Data hasbeen Approved.!';
			return response()->json([
				'message' => $this->resultx,
				'status' => 200,
				'success' => true,
			], 200);
		} catch (\Throwable $e) {
			DB::rollback();
			return response()->json([
				'message' => $e->getMessage()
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

			$direct = HasilDirectUdara::where('kelompok_hasil', 'GETARAN')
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
				'status' => 200
			]);
		} catch (\Throwable $e) {
			return response()->json([
				'message' => $e->getMessage(),
				'status' => 401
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

			$direct = HasilDirectUdara::where('kelompok_hasil', 'GETARAN')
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
				'status' => 200
			]);
		} catch (\Throwable $e) {
			return response()->json([
				'message' => $e->getMessage(),
				'status' => 401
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
				->where('kelompok_hasil', 'GETARAN')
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

				if ($direct->kode_menu === 'GETARAN') {
					$q = DataLapanganGetaran::where('no_sampel', $request->no_sampel);
					if (!empty($fdlIds)) {
						$q->whereIn('id', $fdlIds);
					}
					$updatedFdl = $q->update(['is_approve' => 0]) > 0 || $updatedFdl;
				} elseif ($direct->kode_menu === 'GETARAN_PERSONAL') {
					$q = DataLapanganGetaranPersonal::where('no_sampel', $request->no_sampel);
					if (!empty($fdlIds)) {
						$q->whereIn('id', $fdlIds);
					}
					$updatedFdl = $q->update(['is_approve' => 0]) > 0 || $updatedFdl;
				}

				\App\Services\WsFinalApprovalService::rejectDirectUdara($direct, $orderDetail);
			}

			if (!$updatedFdl) {
				$dataLapangan = DataLapanganGetaran::where('no_sampel', $request->no_sampel)->update([
					'is_approve' => 0,
				]);

				if (!$dataLapangan) {
					DataLapanganGetaranPersonal::where('no_sampel', $request->no_sampel)->update([
						'is_approve' => 0,
					]);
				}
			}

			$legacyHeaderIds = array_values(array_unique($legacyHeaderIds));
			if (!empty($legacyHeaderIds)) {
				GetaranHeader::whereIn('id', $legacyHeaderIds)->update([
					'is_approve'  => 0,
					'lhps'        => 0,
					'rejected_by' => $this->karyawan,
					'rejected_at' => $now,
				]);
			} else {
				GetaranHeader::where('no_sampel', $request->no_sampel)
					->where('is_active', 1)
					->update([
						'is_approve' => 0,
						'lhps'       => 0,
					]);
			}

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

	public function handleApproveAll(Request $request)
	{
		DB::beginTransaction();
		try {
			$now = Carbon::now()->format('Y-m-d H:i:s');
			$noSampelList = is_array($request->no_sampel_list) ? $request->no_sampel_list : [];

			$orderDetails = OrderDetail::whereIn('no_sampel', $noSampelList)
				->where('is_active', 1)
				->get();

			$orderDetailIds = $orderDetails->pluck('id')->all();

			OrderDetail::whereIn('id', $orderDetailIds)
				->update([
					'status' => 1,
				]);

			foreach ($orderDetails as $detail) {
				HistoryAppReject::insert([
					'no_lhp' => $detail->cfr,
					'no_sampel' => $detail->no_sampel,
					'kategori_2' => $detail->kategori_2,
					'kategori_3' => $detail->kategori_3,
					'menu' => 'WS Final Udara',
					'status' => 'approve',
					'approved_at' => $now,
					'approved_by' => $this->karyawan
				]);
			}

			$directs = HasilDirectUdara::where('is_active', 1)
				->where('kelompok_hasil', 'GETARAN')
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
				GetaranHeader::whereIn('id', $legacyHeaderIds)->update(['lhps' => 1]);
			}

			Subkontrak::whereIn('no_sampel', $noSampelList)
				->where('is_active', 1)
				->update([
					'lhps' => 1,
				]);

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
				GetaranHeader::whereIn('no_sampel', $legacyOnlyDetails->pluck('no_sampel')->all())
					->where('is_active', 1)
					->update(['lhps' => 1]);

				\App\Services\WsFinalApprovalService::finalizeSamples($legacyOnlyDetails, true, $this->karyawan);
			}

			DB::commit();
			return response()->json([
				'message' => 'Data berhasil diapprove.',
				'success' => true,
				'status' => 200,
			], 200);
		} catch (\Throwable $th) {
			DB::rollBack();
			return response()->json([
				'message' => 'Gagal mengapprove data: ' . $th->getMessage(),
				'success' => false,
				'status' => 500,
			], 500);
		}
	}
}