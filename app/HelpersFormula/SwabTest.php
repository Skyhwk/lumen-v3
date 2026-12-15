<?php

namespace App\HelpersFormula;
use Carbon\Carbon;
class SwabTest
{
    public function index($data, $id_parameter, $mdl){
        try {
			// Cek apakah id_param sesuai dan rumus kurang dari 1
			// if ($id_parameter == 227 || $id_parameter == 337) {
				// if ($rumus < 1) {
					// 	$rumus = '<1';
				// } else {
					// // Format hasil perhitungan ke 2 desimal
					// $rumus = number_format($rumus, 2, '.', '');
				// }
			// }
			if(in_array($id_parameter, [320, 2257])){ // Salmonella Swab
				$hasil5 = $data->hp;
				$satuan = '/cm2';
				$processed = [
					// 'luas' => $data->luas,
					// 'jumlah_mikroba' => $data->jumlah_mikroba,
					// 'cairan_pengencer' => $data->jumlah_pengencer,
					// 'volume' => $data->volume,
					'satuan' => $satuan,
					'hasil5' => $hasil5,
				];
			} else { // Swab lainnya
				$n = floatval($data->jumlah_mikroba);
				$f = floatval($data->jumlah_pengencer);
				$d = floatval($data->volume);
				$a = floatval($data->luas);
				$fp = isset($data->fp) && !empty($data->fp) ? floatval($data->fp) : 1;
				// Lakukan perhitungan terlebih dahulu
				$rumus = ((($n * $f) / $a) * $d) * $fp;
	
				$hasil2 = ((($n * $f) / ($a / 100)) * $d) * $fp;
	
				$hasil3 = ((($n * $f) / ($a / 25)) * $d) * $fp;
	
				$hasil4 = ((($n * $f) / ($a / 10000)) * $d) * $fp;
				$rumus = $this->formatHasilSwab($rumus, $mdl);
				$hasil2 = $this->formatHasilSwab($hasil2, $mdl);
				$hasil3 = $this->formatHasilSwab($hasil3, $mdl);
				$hasil4 = $this->formatHasilSwab($hasil4, $mdl);

				$satuan = 'CFU/cm2';
				$processed = [
					'satuan' => $satuan,
					'hasil' => $rumus,
					'hasil2' => $hasil2,
					'hasil3' => $hasil3,
					'hasil4' => $hasil4,
				];
			}

			return $processed;
		} catch (\Exception $e) {
			return response()->json([
				'message' => 'Error : ' . $e->getMessage(),
			], 401);
		}
    }

	/**
	 * Di bawah MDL → "<mdl>"; di atas/sama MDL → ceil, bilangan bulat tanpa koma/desimal.
	 */
	private function formatHasilSwab($value, $mdl)
	{
		$mdlNumeric = $this->normalizeNumber($mdl);

		if ($mdl !== null && $mdl !== '' && is_numeric($value) && $mdlNumeric !== null) {
			if ((float) $value < $mdlNumeric) {
				return '<' . $this->formatMdlLabel($mdl);
			}
		}

		return number_format((float) ceil((float) $value), 0, '.', '');
	}

	private function normalizeNumber($value): ?float
	{
		if ($value === null || $value === '') {
			return null;
		}

		$normalized = str_replace(',', '.', trim((string) $value));

		return is_numeric($normalized) ? (float) $normalized : null;
	}

	private function formatMdlLabel($mdl): string
	{
		$numeric = $this->normalizeNumber($mdl);
		if ($numeric === null) {
			return str_replace(',', '.', trim((string) $mdl));
		}

		if ($numeric == (int) $numeric) {
			return (string) (int) $numeric;
		}

		return rtrim(rtrim(number_format($numeric, 10, '.', ''), '0'), '.');
	}
}
