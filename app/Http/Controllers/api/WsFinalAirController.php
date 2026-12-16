<?php

namespace App\Http\Controllers\api;

use App\Jobs\ApproveWsParameterJob;
use App\Models\OrderDetail;
use App\Models\Titrimetri;
use App\Models\Gravimetri;
use App\Models\Colorimetri;
use App\Models\MasterRegulasi;
use App\Models\WsValueAir;
use App\Models\HasilAnalisaAir;
use App\Models\Subkontrak;
use App\Models\HistoryWsValueAir;
use App\Models\HistoryAppReject;
use App\Models\CategorySample;
use App\Models\SampelDiantar;
use App\Models\Mdl;
use App\Http\Controllers\Controller;
use App\Services\WsFinalAirParameterService;
use App\Services\WsFinalResultEditLogService;
use App\Models\DataLimbah;
use App\Models\DataLapanganAir;
use App\Models\MasterBakumutu;
use App\Models\MasterKaryawan;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Style\Border;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use Yajra\Datatables\Datatables;
use Carbon\Carbon;

class WsFinalAirController extends Controller
{
	public function index(Request $request)
	{
		[$data, $lengkap] = $this->collectAirRows($request);

		$statusFilter = $request->get('uji_status');
		if ($statusFilter === 'lengkap' || $statusFilter === 'belum_lengkap') {
			$data = $data->filter(function ($item) use ($lengkap, $statusFilter) {
				$isLengkap = $lengkap[$item->id] ?? false;

				return $statusFilter === 'lengkap' ? $isLengkap : !$isLengkap;
			})->values();
		}

		return Datatables::of($data)->make(true);
	}

	public function tabCounts(Request $request)
	{
		try {
			[$data, $lengkap] = $this->collectAirRows($request);
			$data = $this->filterByColumnSearch($data, $request);
			$tested = 0;
			$notTested = 0;
			foreach ($data as $item) {
				if ($lengkap[$item->id] ?? false) {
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

	/**
	 * Ambil baris WS Final Air beserta progress uji.
	 * Return [Collection $data, array $lengkap] — $lengkap[id_order_detail] = true jika semua parameter sudah diuji.
	 */
	private function collectAirRows(Request $request)
	{
		$data = OrderDetail::with('dataLapanganAir')
		->where('is_active', $request->is_active)
		->where('kategori_2', '1-Air')
		->where('status', 0)
		->whereNotNull('tanggal_terima');

		if ($request->filled('year')) {
			$data->whereYear('tanggal_sampling', (int) $request->year);
		} elseif ($request->has(['from', 'to'])) {
			$from = $request->from . '-01';
			$to = date("Y-m-t", strtotime($request->to . '-01'));

			$data->whereBetween('tanggal_sampling', [$from, $to]);
		}

		$data = $data->get();

		$noOrders = $data->pluck('no_order')->unique()->toArray();

		if (!empty($noOrders)) {
			$data->each(function ($item) {
				$header = WsFinalAirParameterService::findSampelDiantarHeaderForSample(
					(string) $item->no_order,
					(string) $item->no_sampel,
					$item->periode ?? null
				);

				$item->setRelation('sampelDiantar', $header);
			});
		}

		$noSampel = $data->pluck('no_sampel')->unique()->values()->all();
		$labParamsBySampel = $this->mapApprovedLabParametersBySample($noSampel);

		$lengkap = [];
		$data->each(function ($item) use ($labParamsBySampel, &$lengkap) {
			$paramAll = WsFinalAirParameterService::parseOrderParameters($item->parameter);
			$labParams = $labParamsBySampel->get($item->no_sampel, []);
			$parametersDiUji = WsFinalAirParameterService::buildParametersDiUji($labParams, $item);
			$summary = WsFinalAirParameterService::summarize($paramAll, $parametersDiUji);

			$item->progress = $summary['tested'] . ' / ' . $summary['total'];
			$lengkap[$item->id] = $summary['belum_diuji']->isEmpty();
		});

		return [$data, $lengkap];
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

	public function detail(Request $request)
	{
		$noSampel = $request->no_sampel;
		$regulasiId = $request->regulasi;

		// Subkontrak sementara tidak ditampilkan — hanya hasil_analisa_air (lab).
		$data = $this->buildWsFinalRowsFromHasilAnalisa($noSampel, $regulasiId);

		return Datatables::of($data)
			->editColumn('hasil_json', function ($item) {
				if (isset($item->hasil_json)) {
					$hasil = json_decode($item->hasil_json ?? '{}', true);

					return $hasil ?? [];
				}

				$raw = $item->hasil_analisa ?? $item->hasil ?? '';
				if (is_string($raw) && $raw !== '' && $raw[0] === '[') {
					$decoded = json_decode($raw, true);

					return is_array($decoded) ? $decoded : [];
				}

				return [];
			})
			->addColumn('hasil_uji', function ($item) {
				$hasilUji = $item->faktor_koreksi ?: ($item->hasil_analisa ?? $item->hasil);

				$parameter = null;
				if (!empty($item->nama_parameter)) {
					$parameter = $item->nama_parameter;
				} elseif (!empty($item->parameter)) {
					$parameter = $item->parameter;
				}

				$mdl = Mdl::where('parameter_nama', $parameter)->where('category_id', 1)->where('is_active', 1)->first();

				if (
					$mdl &&
					is_numeric($hasilUji) &&
					(float) $hasilUji < (float) $mdl->value
				) {
					return '<' . $mdl->value;
				}

				return $hasilUji;
			})
			->make(true);
	}

	public function rejectAnalys(Request $request)
	{
		if ($request->type === 'hasil_analisa_air') {
			DB::beginTransaction();
			try {
				$data = HasilAnalisaAir::find($request->id);

				if (!$data) {
					return response()->json(['message' => 'Data tidak ditemukan', 'success' => false], 404);
				}

				$data->is_active = false;
				if (Schema::hasColumn('hasil_analisa_air', 'notes_reject')) {
					$data->notes_reject = $request->note;
				}
				if (Schema::hasColumn('hasil_analisa_air', 'rejected_by')) {
					$data->rejected_by = $this->karyawan;
				}
				if (Schema::hasColumn('hasil_analisa_air', 'rejected_at')) {
					$data->rejected_at = Carbon::now()->format('Y-m-d H:i:s');
				}
				$data->save();

				DB::commit();

				return response()->json([
					'message' => 'Berhasil, Silahkan Cek di Analys!',
					'success' => true,
					'status' => 200,
				], 200);
			} catch (\Exception $ex) {
				DB::rollBack();
				throw $ex;
			}
		}

		if ($request->type == 'titrimetri') {
			try {
				$data = Titrimetri::where('id', $request->id)->update([
					'is_approved' => 0,
					'notes_reject' => $request->note,
					'rejected_by' => $this->karyawan,
					'rejected_at' => date('Y-m-d H:i:s')
				]);

				if ($data) {
					return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
				} else {
					return response()->json(['message' => 'Gagal']);
				}
			} catch (\Exception $ex) {
				dd($ex);
			}
		} else if ($request->type == 'gravimetri') {
			try {
				$data = Gravimetri::where('id', $request->id)->update([
					'is_approved' => 0,
					'notes_reject' => $request->note,
					'rejected_by' => $this->karyawan,
					'rejected_at' => date('Y-m-d H:i:s')
				]);

				if ($data) {
					return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
				} else {
					return response()->json(['message' => 'Gagal']);
				}
			} catch (\Exception $ex) {
				dd($ex);
			}
		} else if ($request->type == 'colorimetri') {
			try {
				$data = Colorimetri::where('id', $request->id)->update([
					'is_approved' => 0,
					'notes_reject' => $request->note,
					'rejected_by' => $this->karyawan,
					'rejected_at' => date('Y-m-d H:i:s')
				]);

				if ($data) {
					return response()->json(['message' => 'Berhasil, Silahkan Cek di Analys!', 'success' => true, 'status' => 200]);
				} else {
					return response()->json(['message' => 'Gagal']);
				}
			} catch (\Exception $ex) {
				dd($ex);
			}
		} else if ($request->type == 'subkontrak') {
			return response()->json([
				'message' => 'Subkontrak sementara tidak didukung di WS Final Air',
				'success' => false,
				'status' => 400,
			], 400);
		}
	}

	public function approveWSApi(Request $request)
	{
		$user = $request->attributes->get('user');
		$karyawan = ($user && isset($user->karyawan) && $user->karyawan)
			? $user->karyawan->nama_lengkap
			: $request->header('token');
		DB::beginTransaction();
		try {
			$hasilAnalisa = HasilAnalisaAir::find($request->id);

			if ($hasilAnalisa) {
				if ($hasilAnalisa->approved_tc_at) {
					$hasilAnalisa->approved_tc_at = null;
					$hasilAnalisa->approved_tc_by = null;
					$hasilAnalisa->updated_by = $karyawan;
					$hasilAnalisa->updated_at = Carbon::now()->format('Y-m-d H:i:s');
					$hasilAnalisa->save();
					DB::commit();

					dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

					return response()->json([
						'message' => 'Data has ben Rejected',
						'success' => true,
						'status' => 201,
					], 201);
				}

				$hasilAnalisa->approved_tc_at = Carbon::now()->format('Y-m-d H:i:s');
				$hasilAnalisa->approved_tc_by = $karyawan;
				$hasilAnalisa->updated_by = $karyawan;
				$hasilAnalisa->updated_at = Carbon::now()->format('Y-m-d H:i:s');
				$hasilAnalisa->save();
				DB::commit();

				dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

				return response()->json([
					'message' => 'Data has ben Approved',
					'success' => true,
					'status' => 200,
				], 200);
			}

			if ($request->template_stp == 4) {
				if ($request->id) {
					$data = Titrimetri::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->where('is_active', 1)->first();
					if ($data) {
						$cek = Titrimetri::where('id', $data->id)->first();
						$cek->lhps = 0;
						$cek->save();
						DB::commit();

						dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

						return response()->json([
							'message' => 'Data has ben Rejected',
							'success' => true,
	
						], 201);
					} else {
						$dat = Titrimetri::where('id', $request->id)->first();
						$dat->lhps = 1;
						$dat->save();
						DB::commit();

						dispatch(new ApproveWsParameterJob($request->all(), $karyawan));
						
						return response()->json([
							'message' => 'Data has ben Approved',
							'success' => true,
							'id' => $dat->no_sampel,
						], 200);
					}
				} else {
					return response()->json([
						'message' => 'Gagal Approve'
					], 401);
				}
			} else if ($request->template_stp == 3) {
				if ($request->id) {
					$data = Gravimetri::where('parameter', $request->parameter)->where('lhps', 1)->where('no_sampel', $request->no_sampel)->where('is_active', 1)->first();
					if ($data) {
						$cek = Gravimetri::where('id', $data->id)->first();
						$cek->lhps = 0;
						$cek->save();
						DB::commit();

						dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

						return response()->json([
							'message' => 'Data has ben Rejected',
							'success' => true,
	
						], 201);
					} else {
						$dat = Gravimetri::where('id', $request->id)->first();
						$dat->lhps = 1;
						$dat->save();
						DB::commit();

						dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

						return response()->json([
							'message' => 'Data has ben Approved',
							'success' => true,
							'id' => $dat->no_sampel,
						], 200);
					}
				} else {
					return response()->json([
						'message' => 'Gagal Approve'
					], 401);
				}
			} else if ($request->template_stp == 7 || $request->template_stp == 2 || $request->template_stp == 5 || $request->template_stp == 6 || $request->template_stp == 8 || $request->template_stp == 76 || $request->template_stp == 34) {
				if ($request->id) {
					$data = Colorimetri::where('parameter', $request->parameter)->where('lhps', 1)->where('template_stp', empty($request->template_stp) ? null : $request->template_stp)->where('is_active', 1)->where('no_sampel', $request->no_sampel)->first();
					if ($data) {
						$cek = Colorimetri::where('id', $data->id)->first();
						$cek->lhps = 0;
						$cek->save();
						DB::commit();

						dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

						return response()->json([
							'message' => 'Data has ben Rejected',
							'success' => true,
							'status' => 201
						], 201);
					} else {
						$dat = Colorimetri::where('id', $request->id)->first();
						$dat->lhps = 1;
						$dat->save();
						DB::commit();

						dispatch(new ApproveWsParameterJob($request->all(), $karyawan));

						return response()->json([
							'message' => 'Data has ben Approved',
							'success' => true,
							'status' => 200
						], 200);
					}
				} else {
					return response()->json([
						'message' => 'Gagal Approve',
						'success' => false,
						'status' => 401
					], 401);
				}
			} else {
				DB::rollBack();

				return response()->json([
					'message' => 'Gagal Approve — pastikan id baris hasil_analisa_air valid',
					'success' => false,
					'status' => 401,
				], 401);
			}
		} catch (\Throwable $th) {
			DB::rollBack();
			return response()->json([
				'message' => 'Gagal Approve because ' . $th->getMessage(),
				'success' => false,
				'status' => 401
			], 401);
		}
	}

	public function KalkulasiKoreksi(Request $request)
	{
		try {

			$type_koreksi = $request->type;
			$id = $request->id;
			$no_sample = $request->no_sample;
			$parameter = $request->parameter;

			$faktor_koreksi = (float) $request->faktor_koreksi;
			$hasilPengujian = html_entity_decode($request->hasil_pengujian);


			$hasil = $this->hitungKoreksi($request, $type_koreksi, $id, $no_sample, $faktor_koreksi, $parameter, $hasilPengujian);
			
			$history = new HistoryWsValueAir();
			$history->id_ws_value_air = $id;
			$history->no_sampel = $no_sample;
			$history->parameter = $parameter;
			$history->hasil = $hasilPengujian;
			$history->created_by = $this->karyawan;
			$history->created_at = Carbon::now()->format('Y-m-d H:i:s');
			$history->save();

			if (is_numeric($hasil)) {
				$hasil = number_format((float) $hasil, 4, '.', '');
			}

			return response()->json(['hasil' => $hasil]);
		} catch (\Exception $e) {
			dd($e);
			\Log::error('Error dalam KalkulasiKoreksi: ' . $e->getMessage());
			return response()->json(['error' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
		}
	}

	private function hitungKoreksi($request, $type_koreksi, $id, $no_sample, $faktor_koreksi, $parameter, $hasilPengujian)
	{
		try {
			$hasil = 0;
			$hasil = $this->rumusAir($request, $faktor_koreksi, $parameter, $hasilPengujian, null);
			return $hasil;
		} catch (\Exception $e) {
			dd($e);
			\Log::error('Error dalam hitungKoreksi: ' . $e->getMessage());
			throw $e;
		}
	}

	public function rumusAir($request, $faktor_koreksi, $parameter, $hasilPengujian, $air)
	{
		try {
			$hasil = 0;
			switch ($parameter) {
				case 'BOD':
					if (str_contains($hasilPengujian, '<')) {
						$mdl = (float) str_replace('<', '', $hasilPengujian);
						$hasil = $mdl / 0.5;
						$hasil = ($hasil * ($faktor_koreksi / 100)) + $hasil;
						$hasil = $hasil < 1 ? '<1' : $hasil;
					} else {
						if ($faktor_koreksi >= 65 && $faktor_koreksi <= 85) {
							$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
							$hasil = $hasil < 1 ? '<1' : $hasil;
						} elseif ($faktor_koreksi >= 120 && $faktor_koreksi <= 190) {
							$hasil = ((float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100)) + (float) str_replace('<', '', $hasilPengujian);
							$hasil = $hasil < 1 ? '<1' : $hasil;
						}
					}
					break;

				case 'COD':
					if (str_contains($hasilPengujian, '<')) {
						$mdl = (float) str_replace('<', '', $hasilPengujian);
						$hasil = $mdl / 0.8;
						$hasil = ($hasil * ($faktor_koreksi / 100)) + $hasil;
						$hasil = $hasil < 1.31 ? '<1.31' : $hasil;
					} else {
						if ($faktor_koreksi >= 65 && $faktor_koreksi <= 80) {
							$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
							$hasil = $hasil < 1.31 ? '<1.31' : $hasil;
						} elseif ($faktor_koreksi >= 120 && $faktor_koreksi <= 190) {
							$hasil = ((float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100)) + (float) str_replace('<', '', $hasilPengujian);
							$hasil = $hasil < 1.31 ? '<1.31' : $hasil;
						}
					}
					break;

				case 'NH3':
					if (str_contains($hasilPengujian, '<')) {
						$mdl = (float) str_replace('<', '', $hasilPengujian);
						$hasil = $mdl / 0.08;
						$hasil = ($hasil * ($faktor_koreksi / 100)) + $hasil;
						$hasil = $hasil < 0.0038 ? '<0.0038' : $hasil;
					} else {
						if ($faktor_koreksi >= 20 && $faktor_koreksi <= 80) {
							$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
							$hasil = $hasil < 0.0038 ? '<0.0038' : $hasil;
						} elseif ($faktor_koreksi >= 120 && $faktor_koreksi <= 190) {
							$hasil = ((float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100)) + (float) str_replace('<', '', $hasilPengujian);
							$hasil = $hasil < 0.0038 ? '<0.0038' : $hasil;
						}
					}
					break;

				case 'NH3-N':
					if (str_contains($hasilPengujian, '<')) {
						$mdl = (float) str_replace('<', '', $hasilPengujian);
						$hasil = $mdl / 0.08;
						$hasil = ($hasil * ($faktor_koreksi / 100)) + $hasil;
						$hasil = $hasil < 0.0031 ? '<0.0031' : $hasil;
					} else {
						if ($faktor_koreksi >= 20 && $faktor_koreksi <= 80) {
							$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
							$hasil = $hasil < 0.0031 ? '<0.0031' : $hasil;
						} elseif ($faktor_koreksi >= 120 && $faktor_koreksi <= 190) {
							$hasil = ((float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100)) + (float) str_replace('<', '', $hasilPengujian);
							$hasil = $hasil < 0.0031 ? '<0.0031' : $hasil;
						}
					}
					break;
				case 'KMnO4':
					if (str_contains($hasilPengujian, '<')) {
						$mdl = (float) str_replace('<', '', $hasilPengujian);
						$hasil = $mdl / 0.5;
						$hasil = ($hasil * ($faktor_koreksi / 100)) + $hasil;
						$hasil = $hasil < 0.3 ? '<0.3' : $hasil;
					} else {
						if ($faktor_koreksi >= 65 && $faktor_koreksi <= 85) {
							$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
							// dd($hasil);
							$hasil = $hasil < 0.3 ? '<0.3' : $hasil;
						} elseif ($faktor_koreksi >= 120 && $faktor_koreksi <= 190) {
							$hasil = ((float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100)) + (float) str_replace('<', '', $hasilPengujian);
							$hasil = $hasil < 0.3 ? '<0.3' : $hasil;
						}
					}
					break;
				case 'Cr6+':
					if ($faktor_koreksi >= 10 && $faktor_koreksi <= 95) {
						$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
						$hasil = $hasil < 0.0056 ? '<0.0056' : $hasil;
					}
					break;
				case 'Total Coliform':
				case 'F. coli':
					if ($faktor_koreksi ) {
						$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
					}
					break;
				case 'NO3':
					if ($faktor_koreksi == 4.4268) {
						$hasil = (float) $hasilPengujian / 4.4268;
						$hasil = number_format($hasil, 10, '.', '');
						$hasil = substr($hasil, 0, strpos($hasil, '.') + 5);
						if ($hasil < 0.4427) {
							$hasil = '<0.4427';
						} else {
							$hasil;
						}
					}
					break;

				case 'NO2':
					// dd($faktor_koreksi);
					if ($faktor_koreksi == 3.2845) {
						$hasil = (float) $hasilPengujian / 3.2845;
						$hasil = number_format($hasil, 10, '.', '');
						$hasil = substr($hasil, 0, strpos($hasil, '.') + 5);

						if ($hasil < 0.0030) {
							$hasil = '<0.0030';
						}
					}
					break;
				default:
					$hasil = ''; // or handle unexpected parameter
					break;
			}
			$paramIcp = ["Ag","Ag Terlarut","Ag Total","Al","Al Terlarut","Al Total","As","As Terlarut","As Total","B","B Terlarut","B Total","Ba","Ba Terlarut","Ba Total","Br","Ca","Ca (Hardness)","Ca Terlarut","Ca Total","Cd","Cd Terlarut","Cd Total","Co","Co Terlarut","Co Total","Cr","Cr Terlarut","Cr Total","Cu","Cu Terlarut","Cu Total","Fe","Fe Terlarut","Fe Total","Hg","Hg Terlarut","Hg Total","Mg","Mg Total","Mn","Mn Terlarut","Mn Total","Mo","Mo Terlarut","Mo Total","Na","Ni","Ni Terlarut","Ni Total","Pb","Pb Terlarut","Pb Total","Potasium","Sb Terlarut","Sb Total","Se","Se Terlarut","Se Total","Sn","Sn Terlarut","Sn Total","Strontium","Ti","Ti Terlarut","Ti Total","Tl","Tl Terlarut","Tl Total","V","V Terlarut","V Total","Zn","Zn Terlarut","Zn Total","Br Total","Mg Terlarut","Alkyl Hg Total","Ag Terlarut (NA)","Al Terlarut (NA)","As Terlarut (NA)","As Total (NA)","B Terlarut (NA)","B Total (NA)","Ba Terlarut (NA)","Ba Total (NA)","Ca Terlarut (NA)","Ca Total (NA)","Cd Terlarut (NA)","Cd Total (NA)","Co Terlarut (NA)","Co Total (NA)","Cr Terlarut (NA)","Cr Total (NA)","Cu Terlarut (NA)","Cu Total (NA)","K Terlarut","K Terlarut (NA)","K Total","K Total (NA)","Merkuri (Hg) Terlarut ","Mg Terlarut (NA)","Mg Total (NA)","Mn Terlarut (NA)","Mn Total (NA)","Na Terlarut","Na Terlarut (NA)","Na Total","Na Total (NA)","Ni Terlarut (NA)","Ni Total (NA)","Pb Terlarut (NA)","Pb Total (NA)","Sb Terlarut (NA)","Sb Total (NA)","Se Terlarut (NA)","Se Total (NA)","Sn Terlarut (NA)","Sn Total (NA)","Ti Terlarut (NA)","Ti Total (NA)","Zn Terlarut (NA)","Zn Total (NA)","Fe Terlarut (NA)"];
			if (in_array($parameter, $paramIcp)) {
				if ($faktor_koreksi ) {
					$hasil = (float) str_replace('<', '', $hasilPengujian) * ($faktor_koreksi / 100);
				}
			}
			return $hasil;
		} catch (\Exception $e) {
			dd($e);
			return response()->json(['error' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
		}
	}

	public function saveData(Request $request)
	{
		$type_koreksi = $request->type;

		$id = $request->id;
		$no_sampel = $request->no_sampel;
		$parameter = $request->parameter;

		$faktor_koreksi = (float) $request->faktor_koreksi;
		$hasilPengujian = $request->hasil_pengujian;

		if ($type_koreksi) {
			switch ($type_koreksi) {
				//AIR
				case 'titrimetri':
					$hasilRow = $this->findHasilAnalisaById($id);
					return $this->handleTitrimetri($request, $faktor_koreksi, $no_sampel, $parameter, $hasilPengujian, $hasilRow);
				case 'gravimetri':
					$hasilRow = $this->findHasilAnalisaById($id);
					return $this->handleGravimetri($request, $faktor_koreksi, $no_sampel, $parameter, $hasilPengujian, $hasilRow);
				case 'colorimetri':
					$hasilRow = $this->findHasilAnalisaById($id);
					return $this->handleColorimetri($request, $faktor_koreksi, $no_sampel, $parameter, $hasilPengujian, $hasilRow);
				case 'subkontrak':
					return response()->json([
						'message' => 'Subkontrak sementara tidak didukung di WS Final Air',
						'success' => false,
					], 400);

				default:
					return response()->json(['message' => 'Type koreksi tidak valid.'], 400);
			}
		} else {
			return response()->json(['message' => 'Type koreksi harus diisi.'], 400);
		}
	}

	private function handleTitrimetri($request, $faktor_koreksi, $no_sampel, $parameter, $hasilPengujian, $hasilRow)
	{
		return $this->applyKoreksiToHasilAnalisa($request, $faktor_koreksi, $no_sampel, $parameter, $hasilRow);
	}

	private function handleGravimetri($request, $faktor_koreksi, $no_sampel, $parameter, $hasilPengujian, $hasilRow)
	{
		return $this->applyKoreksiToHasilAnalisa($request, $faktor_koreksi, $no_sampel, $parameter, $hasilRow);
	}

	private function handleColorimetri($request, $faktor_koreksi, $no_sampel, $parameter, $hasilPengujian, $hasilRow)
	{
		return $this->applyKoreksiToHasilAnalisa($request, $faktor_koreksi, $no_sampel, $parameter, $hasilRow);
	}

	private function applyKoreksiToHasilAnalisa($request, $faktor_koreksi, $no_sampel, $parameter, $hasilRow)
	{
		DB::beginTransaction();
		try {
			if (!$hasilRow) {
				$hasilRow = $this->findHasilAnalisaById($request->id);
			}
			if (!$hasilRow) {
				$hasilRow = $this->findActiveHasilAnalisaByParameter($no_sampel, $parameter);
			}
			if (!$hasilRow) {
				return response()->json(['message' => 'Data hasil analisa tidak ditemukan.'], 404);
			}

			if (!$this->canIncrementKoreksiKe($hasilRow)) {
				return response()->json(['message' => 'Koreksi tidak bisa dilakukan lagi.'], 400);
			}

			$hasil = $request->hasil_koreksi;
			if (!str_contains((string) $hasil, '<')) {
				$hasil = number_format((float) $hasil, 4, '.', '');
			}

			$this->persistHasilAnalisaKoreksi($hasilRow, $hasil, $faktor_koreksi, true);

			DB::commit();

			return response()->json(['message' => 'Data berhasil diupdate.', 'status' => 200, 'success' => true], 200);
		} catch (\Exception $e) {
			DB::rollBack();

			return response()->json(['message' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
		}
	}

	private function handleSubkontrak($request, $faktor_koreksi, $no_sampel, $parameter, $hasilPengujian, $air)
	{
		DB::beginTransaction();
		try {
			$po = OrderDetail::where('no_sampel', $no_sampel)
				->where('is_active', 1)
				->where('param', 'like', '%' . $parameter . '%') // Menambahkan kondisi where dengan like
				->first();
			if ($po) {
				// Ambil seluruh data dari model Subkontrak
				$subkon = Subkontrak::where('no_sampel', $request->no_sampel)
					->where('param', $request->parameter)
					->where('is_active', 1)
					->first();

				if ($subkon != null) {
					$valuews = Valuews::where('no_sampel', $request->no_sampel)
						->where('id_subkontrak', $subkon->id)
						->where('is_active', 1)
						->first(); // Ganti dengan query yang sesuai untuk mendapatkan data yang diupdate

					if ($subkon->tipe_koreksi == null) {
						$nomor = 1;
					} else {
						if ($subkon->tipe_koreksi < 5) {
							$nomor = $subkon->tipe_koreksi + 1;
						} else {
							return response()->json(['message' => 'Koreksi tidak bisa dilakukan lagi.'], 400);
						}
					}

					$subkon->tipe_koreksi = $nomor;
					$subkon->save();

					// $hasil = $this->rumusAir($request,$faktor_koreksi,$parameter,$hasilPengujian, $air);
					$hasil = $request->hasil_koreksi;

					if (!str_contains((string) $hasil, '<')) {
						$hasil = number_format((float) $hasil, 4, '.', ''); // Mengatur format angka menjadi 4 desimal
					}
					// Simpan hasil koreksi pada field faktor_koreksi di model Valuews
					if ($valuews) {
						$valuews->faktor_koreksi = $hasil;
						$valuews->save();
					} else {
						return response()->json(['message' => 'Data Valuews tidak ditemukan.'], 404);
					}

					DB::commit(); // Commit transaksi jika semua berhasil
					return response()->json(['message' => 'Data berhasil diupdate.'], 200);
				} else {
					return response()->json(['message' => 'Data Subkontrak tidak ditemukan.'], 404);
				}
			} else {
				return response()->json(['message' => 'Data tidak ditemukan di kategori AIR.'], 404);
			}
		} catch (\Exception $e) {
			DB::rollback(); // Rollback transaksi jika ada kesalahan
			return response()->json(['message' => 'Terjadi kesalahan: ' . $e->getMessage()], 500);
		}
	}

	public function validasiApproveWSApi(Request $request)
	{
		$result = \App\Services\WsFinalApprovalService::validateAndApprove($request->all(), $this->karyawan);

		if ($result['success'] && $request->data_limbah) {
			try {
				$data = OrderDetail::where('id', $request->id)->first();
				if ($data) {
					DataLimbah::create([
						'no_sampel' => $data->no_sampel,
						'status_limbah' => $request->status_limbah == '1' ? 'Memenuhi Baku Mutu' : 'Tidak Memenuhi Baku Mutu',
						'created_by' => $this->karyawan,
						'created_at' => Carbon::now()
					]);
				}
			} catch (\Throwable $th) {
				\Log::error('[WsFinalAirController] Gagal simpan DataLimbah: ' . $th->getMessage());
			}
		}

		return response()->json([
			'message' => $result['message'],
			'status' => $result['status'],
			'success' => $result['success'] ?? false,
		], $result['status']);
	}

	public function AddSubKontrak(Request $request)
	{
		return response()->json([
			'message' => 'Subkontrak sementara tidak didukung di WS Final Air',
			'status' => 400,
			'success' => false,
		], 400);
	}

	public function getRegulasi(Request $request)
	{
		$data = MasterRegulasi::where('id_kategori', $request->id_kategori)
			->where('is_active', '1')->get();

		return response()->json([
			'data' => $data
		]);
	}

	/**
	 * Daftar parameter belum diuji — logika sama ModalEvaluation (lab + lapangan/SD).
	 */
	public function getEvaluasiParameter(Request $request)
	{
		if (!$request->no_sampel) {
			return response()->json(['message' => 'no_sampel wajib diisi'], 422);
		}

		$orderDetail = OrderDetail::with('dataLapanganAir')
			->where('no_sampel', $request->no_sampel)
			->first();

		if (!$orderDetail) {
			return response()->json(['message' => 'Order detail tidak ditemukan'], 404);
		}

		$labParams = [];
		if ($request->filled('lab_parameters')) {
			$decoded = json_decode($request->lab_parameters, true);
			if (is_array($decoded)) {
				$labParams = array_values(array_filter($decoded, fn ($p) => $p !== null && $p !== ''));
			}
		}

		// Selalu resolve dari DB (scan semua header SD) — jangan andalkan sd_internal dari frontend.
		$sdParsed = WsFinalAirParameterService::resolveSdParsedInternalData($orderDetail);

		$paramAll = WsFinalAirParameterService::parseOrderParameters($orderDetail->parameter);
		$parametersDiUji = WsFinalAirParameterService::buildParametersDiUji($labParams, $orderDetail, $sdParsed);
		$summary = WsFinalAirParameterService::summarize($paramAll, $parametersDiUji);

		$mapRow = fn ($row) => [
			'id' => $row['id'],
			'value' => $row['value'],
			'select_id' => $row['id'] . ',' . $row['value'],
		];

		return response()->json([
			'parameter_semua' => $paramAll->map($mapRow)->values(),
			'parameter_belum_diuji' => $summary['belum_diuji']->map($mapRow)->values(),
			'parameters_di_uji' => $parametersDiUji,
			'progress' => $summary['tested'] . ' / ' . $summary['total'],
		]);
	}

	public function ubahRegulasi(Request $request)
	{
		DB::beginTransaction();
		try {
			$regulasi = MasterRegulasi::where('id', $request->regulasi)->first();
			$new_regulasi = [$request->regulasi . '-' . $regulasi->peraturan];
			$data = OrderDetail::where('id', $request->id)->first();
			$data->regulasi = $new_regulasi;
			$data->save();
			DB::commit();
			return response()->json([
				'success' => true,
				'message' => 'Regulasi berhasil diubah!'
			], 200);
		} catch (\Throwable $th) {
			DB::rollback();
			throw $th;
		}

	}

	public function updateNilaiUji(Request $request)
	{
		DB::beginTransaction();
		try {
			if (!$request->filled('nilai_uji') || !trim((string) $request->catatan)) {
				return response()->json([
					'success' => false,
					'message' => 'Nilai uji dan catatan wajib diisi',
				], 422);
			}

			$hasilRow = HasilAnalisaAir::find($request->id);

			if (!$hasilRow) {
				return response()->json([
					'success' => false,
					'message' => 'Data tidak ditemukan',
				], 404);
			}

			$childParam = $hasilRow->nama_parameter;
			if ($childParam && $request->parameter && $childParam !== $request->parameter) {
				return response()->json([
					'success' => false,
					'message' => 'Parameter tidak sesuai',
				], 422);
			}

			$hasilLama = $request->hasil_lama;
			if ($hasilLama === null || $hasilLama === '') {
				$input = is_array($hasilRow->input_analis) ? $hasilRow->input_analis : [];
				$hasilLama = $input['faktor_koreksi'] ?? $hasilRow->hasil_analisa;
			}

			$hasilBaru = trim($request->nilai_uji);
			$this->persistHasilAnalisaKoreksi($hasilRow, $hasilBaru, null);

			WsFinalResultEditLogService::record($request, $this->karyawan, $hasilLama);

			DB::commit();
			return response()->json([
				'success' => true,
				'message' => 'Hasil berhasil diperbarui',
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

	/**
	 * Parameter lab yang sudah punya hasil (hasil_analisa_air) per no_sampel.
	 *
	 * @param  string[]  $noSampel
	 */
	private function mapApprovedLabParametersBySample(array $noSampel)
	{
		if ($noSampel === []) {
			return collect();
		}

		$hasilQuery = HasilAnalisaAir::query()
			->whereIn('no_sampel', $noSampel)
			->where('is_active', true)
			->whereNotNull('approved_atasan_at');

		if (Schema::hasColumn('hasil_analisa_air', 'is_total')) {
			$hasilQuery->where(function ($q) {
				$q->where('is_total', 0)->orWhereNull('is_total');
			});
		}

		$hasilQuery->where(function ($q) {
			$q->whereNull('percobaan_ke')
				->orWhere('jenis_pengujian', 'sample')
				->orWhere('jenis_pengujian', '');
		});

		$fromHasil = $hasilQuery
			->get(['no_sampel', 'nama_parameter'])
			->groupBy('no_sampel')
			->map(fn ($items) => $items->pluck('nama_parameter')->filter()->unique()->values()->all());

		return collect($noSampel)->mapWithKeys(function ($no) use ($fromHasil) {
			return [$no => $fromHasil->get($no, [])];
		});
	}

	private function buildWsFinalRowsFromHasilAnalisa(string $noSampel, $regulasiId)
	{
		$query = HasilAnalisaAir::query()
			->where('no_sampel', $noSampel)
			->where('is_active', true)
			->whereNotNull('approved_atasan_at');

		if (Schema::hasColumn('hasil_analisa_air', 'is_total')) {
			$query->where(function ($q) {
				$q->where('is_total', 0)->orWhereNull('is_total');
			});
		}

		$query->where(function ($q) {
			$q->whereNull('percobaan_ke')
				->orWhere('jenis_pengujian', 'sample')
				->orWhere('jenis_pengujian', '');
		});

		$lapangan = DataLapanganAir::where('no_sampel', $noSampel)->first();

		return $query->get()->map(function (HasilAnalisaAir $hasil) use ($regulasiId, $lapangan) {
			$input = is_array($hasil->input_analis) ? $hasil->input_analis : [];

			$hasil->setAttribute('hasil', $hasil->hasil_analisa);
			$hasil->setAttribute('status', 0);
			$hasil->setAttribute('parameter', $hasil->nama_parameter);
			$hasil->setAttribute('template_stp', $hasil->id_stp);
			$hasil->setAttribute('lhps', $hasil->approved_tc_at ? 1 : 0);
			$hasil->setAttribute('note', $input['note'] ?? $input['keterangan'] ?? null);

			if (!empty($input['faktor_koreksi'])) {
				$hasil->setAttribute('faktor_koreksi', $input['faktor_koreksi']);
			}
			if (!empty($input['input_koreksi'])) {
				$hasil->setAttribute('input_koreksi', $input['input_koreksi']);
			}

			if ($regulasiId) {
				$baku = MasterBakumutu::where('parameter', $hasil->nama_parameter)
					->where('id_regulasi', $regulasiId)
					->where('is_active', true)
					->first();
				if ($baku) {
					$hasil->setAttribute('baku_mutu', ['baku_mutu' => $baku->baku_mutu]);
				}
			}

			if ($hasil->created_by) {
				$hasil->setAttribute(
					'created_by_karyawan',
					MasterKaryawan::where('nama_lengkap', $hasil->created_by)->first()
				);
			}

			$hasil->setRelation('dataLapanganAir', $lapangan);

			return $hasil;
		})->values();
	}

	private function findHasilAnalisaById($id): ?HasilAnalisaAir
	{
		if (!$id) {
			return null;
		}

		return HasilAnalisaAir::find($id);
	}

	private function findActiveHasilAnalisaByParameter(string $noSampel, string $parameter): ?HasilAnalisaAir
	{
		return HasilAnalisaAir::where('no_sampel', $noSampel)
			->where('nama_parameter', $parameter)
			->where('is_active', true)
			->where(function ($q) {
				$q->whereNull('percobaan_ke')
					->orWhere('jenis_pengujian', 'sample')
					->orWhere('jenis_pengujian', '');
			})
			->orderByDesc('id')
			->first();
	}

	private const MAX_KOREKSI_KE = 5;

	private function canIncrementKoreksiKe(HasilAnalisaAir $hasilRow): bool
	{
		if (!Schema::hasColumn('hasil_analisa_air', 'koreksi_ke')) {
			return true;
		}

		return (int) ($hasilRow->koreksi_ke ?? 0) < self::MAX_KOREKSI_KE;
	}

	private function persistHasilAnalisaKoreksi(
		HasilAnalisaAir $hasilRow,
		string $hasilKoreksi,
		$inputKoreksi = null,
		bool $incrementKoreksiKe = false
	): void {
		$input = is_array($hasilRow->input_analis) ? $hasilRow->input_analis : [];
		$input['faktor_koreksi'] = $hasilKoreksi;
		if ($inputKoreksi !== null && $inputKoreksi !== '') {
			$input['input_koreksi'] = $inputKoreksi;
		}

		$hasilRow->input_analis = $input;

		if ($incrementKoreksiKe && Schema::hasColumn('hasil_analisa_air', 'koreksi_ke')) {
			$hasilRow->koreksi_ke = (int) ($hasilRow->koreksi_ke ?? 0) + 1;
		}

		$hasilRow->updated_by = $this->karyawan;
		$hasilRow->updated_at = Carbon::now()->format('Y-m-d H:i:s');
		$hasilRow->save();
	}


}