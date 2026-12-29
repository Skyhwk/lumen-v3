<?php

namespace App\Services;

/**
 * Pemetaan header/footer dokumen analisa (sumber: Analysthelper.getHeaderFooter).
 */
class InputAnalystHeaderFooterService
{
    /**
     * Map kategori_2 order (mis. 54-Air Sungai) ke grup dokumen 1/4/5 seperti Analysthelper.
     */
    public static function documentCategoryFromKategori2(string $kategori2): string
    {
        $parts = explode('-', $kategori2, 2);
        $label = strtolower(trim($parts[1] ?? ''));

        if (str_contains($label, 'emisi')) {
            return '5';
        }
        if (
            str_contains($label, 'udara')
            || str_contains($label, 'ambient')
            || str_contains($label, 'ulk')
            || str_contains($label, 'swab')
        ) {
            return '4';
        }
        if ($label === 'air' || strpos($label, 'air ') === 0) {
            return '1';
        }

        return trim((string) ($parts[0] ?? ''));
    }

    public static function resolve(string $category, string $headString): array
    {
        $head = trim($headString);
        $foot = '';

        if ($category === '1') {
            $foot = self::footerCategory1($head);
        } elseif ($category === '4') {
            $foot = self::footerCategory4($head);
        } elseif ($category === '5') {
            $foot = self::footerCategory5($head);
        }

        return [
            'header' => $head,
            'footer' => $foot,
        ];
    }

    private static function footerCategory1(string $head): string
    {
        if ($head === 'DHL') {
            return '7.5.1.3 DP - Data Analisa Conductivity (DHL)';
        }
        if ($head === 'Bau') {
            return '7.5.1.2 DP - Data Analisa Bau';
        }
        if ($head === 'Kekeruhan') {
            return '7.5.1.4 DP - Data Analisa Kekeruhan (Turbidity)';
        }
        if ($head === 'TSS') {
            return '7.5.1.10 DP - Data Analisa Total Residu Tersuspensi (TSS) (Colorimetri)';
        }
        if ($head === 'TDS') {
            return '7.5.1.29 DP - Data Analisa Total Residu Terlarut (TDS)';
        }
        if ($head === 'Warna') {
            return '7.5.1.32 DP - Data Analisa Warna';
        }
        if ($head === 'DO') {
            return '7.5.1.66 DP - Data Analisa Oksigen Terlarut (DO) (Titrimetri)';
        }
        if ($head === 'Salinitas') {
            return '7.5.1.74 DP - Data Analisa Salinitas';
        }
        if ($head === 'TH') {
            return '7.5.1.5 DP - Data Analisa Kesadahan Total (CaCO₃)';
        }
        if ($head === 'F') {
            return '7.5.1.6 DP - Data Analisa Fluorida (F)';
        }
        if ($head === 'NH3-N') {
            return '7.5.1.7 DP - Data Analisa Amoniak (NH₃-N)';
        }
        if ($head === 'Ca (Hardness)') {
            return '7.5.1.8 DP - Data Analisa Ca Hardness';
        }
        if ($head === 'Fenol') {
            return '7.5.1.9 DP - Data Analisa Fenol';
        }
        if ($head === 'Cr6+') {
            return '7.5.1.11 DP - Data Analisa Krom Heksavalen (Cr⁶⁺)';
        }
        if ($head === 'KMnO4') {
            return '7.5.1.13 DP - Data Analisa Kalium Permanganat (KMnO₄)';
        }
        if ($head === ' Cd Terlarut' || $head === 'Cd Total') {
            return '7.5.1.12 DP - Data Analisa Kadmium (Cd) Terlarut dan Total';
        }
        if ($head === 'Cl-') {
            return '7.5.1.14 DP - Data Analisa Klorida (Cl-)';
        }
        if ($head === 'Cr Total' || $head === 'Cr Terlarut') {
            return '7.5.1.15 DP - Data Analisa Krom (Cr) Total dan Terlarut';
        }
        if ($head === 'NO3-N') {
            return '7.5.1.16 DP - Data Analisa Nitrat (NO₃-N)';
        }
        if ($head === 'NO2-N') {
            return '7.5.1.17 DP - Data Analisa Nitrit (NO₂-N)';
        }
        if ($head === 'Zn Terlarut' || $head === 'Zn Total') {
            return '7.5.1.18 DP - Data Analisa Seng (Zn) Terlarut dan Total';
        }
        if ($head === 'Cu Terlarut' || $head === 'Cu Total') {
            return '7.5.1.19 DP - Data Analisa Tembaga (Cu) Terlarut dan Total';
        }
        if ($head === 'Pb Terlarut' || $head === 'Pb Total') {
            return '7.5.1.20 DP - Data Analisa Timbal (Pb) Terlarut dan Total';
        }
        if ($head === 'Co Terlarut' || $head === 'Co Total') {
            return '7.5.1.22 DP - Data Analisa Kobalt (Co) Terlarut dan Total';
        }
        if ($head === 'Mn Terlarut' || $head === 'Mn Total') {
            return '7.5.1.23 DP - Data Analisa Mangan (Mn) Terlarut dan Total';
        }
        if ($head === 'pH') {
            return '7.5.1.24 DP - Data Analisa pH';
        }
        if ($head === 'COD') {
            return '7.5.1.25 DP - Data Analisa Kebutuhan Oksigen Kimia (COD)';
        }
        if ($head === 'Fe Terlarut' || $head === 'Fe Total') {
            return '7.5.1.26 DP - Data Analisa Besi (Fe) Terlarut dan Total';
        }
        if ($head === 'Ni Terlarut' || $head === 'Ni Total') {
            return '7.5.1.27 DP - Data Analisa Nikel (Ni) Terlarut dan Total';
        }
        if ($head === 'MBAS') {
            return '7.5.1.28 DP - Data Analisa Surfaktan / Detergen (MBAS)';
        }
        if ($head === 'Kecerahan') {
            return '7.5.1.30 DP - Data Analisa Kecerahan';
        }
        if ($head === 'Na Terlarut' || $head === 'Na Total') {
            return '7.5.1.31 DP - Data Analisa Natrium (Na) terlarut dan Total';
        }
        if ($head === 'E.Coli' || $head === 'Fecal Coli') {
            return '7.5.1.33 DP - Data Analisa E. Coli dan Fecal Coli MPN (ENZIM)';
        }
        if ($head === 'H2S') {
            return '7.5.1.42 DP - Data Analisa Sulfida (H2S) Air dan Air Limbah (Colorimetri)';
        }
        if ($head === 'Alkalinitas') {
            return '7.5.1.52 DP - Data Analisa Alkalinitas';
        }
        if ($head === 'Asiditas') {
            return '7.5.1.53 DP - Data Analisa Asiditas';
        }
        if ($head === 'PO4-P') {
            return '7.5.1.54 DP - Data Analisa Orthophospate';
        }
        if ($head === 'NaCl') {
            return '7.5.1.55 DP - Data Analisa NaCl';
        }
        if ($head === 'OG') {
            return '7.5.1.56 DP - Data Analisa Minyak Lemak';
        }
        if ($head === 'Rasa') {
            return '7.5.1.57 DP - Data Analisa Rasa';
        }
        if ($head === 'CN') {
            return '7.5.1.59 DP - Data Analisa Sianida (CN)';
        }
        if ($head === 'Endotoksin') {
            return '7.5.1.71 DP - Data Analisa Endotoksin';
        }
        if ($head === 'Total Bakteri') {
            return '7.5.1.72 DP - Data Analisa Total bakteri Air (CFU)';
        }
        if ($head === 'BOD') {
            return '7.5.1.73 DP - Data Analisa BOD';
        }
        if ($head === 'Hg') {
            return '7.5.1.79 DP - Data Analisa Merkuri Air Laut';
        }
        if ($head === 'N-Total') {
            return '7.5.1.89 DP - Data Analisa N-Total';
        }
        if ($head === 'Sampah') {
            return '7.5.1.106 DP - Data Analisa Sampah';
        }
        if (strcasecmp($head, 'Legionella') === 0 || strcasecmp($head, 'LEGIONELLA') === 0) {
            return '7.5.1.104 DP - Data Analisa Legionella (Mikrobiologi)';
        }

        return self::mapLookup(self::category1AliasMap(), $head);
    }

    private static function category1AliasMap(): array
    {
        return [
            'legionella' => '7.5.1.104 DP - Data Analisa Legionella (Mikrobiologi)',
        ];
    }

    private static function mapLookup(array $map, string $head): string
    {
        if (isset($map[$head])) {
            return $map[$head];
        }

        $lower = strtolower($head);
        if (isset($map[$lower])) {
            return $map[$lower];
        }

        foreach ($map as $key => $value) {
            if (strcasecmp((string) $key, $head) === 0) {
                return $value;
            }
        }

        return '';
    }

    private static function footerCategory4(string $head): string
    {
        $map = [
            'CO' => '7.5.1.34 DP - Data Analisa CO Ambient',
            'NH3' => '7.5.1.37 DP - Data Analisa Amonia (NH3) Ambient',
            'Kebisingan' => '7.5.1.38 DP - Data Analisa Kebisingan ULK',
            'Kebisingan (8 Jam)' => '7.5.1.38 DP - Data Analisa Kebisingan ULK',
            'NO2 (24 Jam)' => '7.5.1.40 DP - Data Analisa NO2 ULK',
            'NO2 (6 Jam)' => '7.5.1.40 DP - Data Analisa NO2 ULK',
            'NO2 (8 Jam)' => '7.5.1.40 DP - Data Analisa NO2 ULK',
            'Pb (24 Jam)' => '7.5.1.41 DP - Data Analisa Logam Pb Udara Lingkungan kerja',
            'Pb (6 Jam)' => '7.5.1.41 DP - Data Analisa Logam Pb Udara Lingkungan kerja',
            'Pb (8 Jam)' => '7.5.1.41 DP - Data Analisa Logam Pb Udara Lingkungan kerja',
            'SO2 (24 Jam)' => '7.5.1.43 DP - Data Analisa SO2 ULK',
            'SO2 (6 Jam)' => '7.5.1.43 DP - Data Analisa SO2 ULK',
            'SO2 (8 Jam)' => '7.5.1.43 DP - Data Analisa SO2 ULK',
            'TSP (24 Jam)' => '7.5.1.44 DP - Data Analisa TSP 24 Jam',
            'TSP' => '7.5.1.45 DP - Data Analisa TSP ULK',
            'TSP (6 Jam)' => '7.5.1.45 DP - Data Analisa TSP ULK',
            'TSP (8 Jam)' => '7.5.1.45 DP - Data Analisa TSP ULK',
            'NH3 (24 Jam)' => '7.5.1.46 DP - Data Analisa NH3 ULK',
            'NH3 (8 Jam)' => '7.5.1.46 DP - Data Analisa NH3 ULK',
            'O3 (8 Jam)' => '7.5.1.47 DP - Data Analisa OKSIDAN (O3) Udara Lingkungan Kerja',
            'Kebisingan (24 Jam)' => '7.5.1.51 DP - Data Analisa Kebisingan 24 Jam',
            'Kebisingan (P8J)' => '7.5.1.60 DP - Data Analisa Kebisingan Personal',
            'Medan Magnit Statis' => '7.5.1.62 DP - Data Analisa Medan Magnet',
            'NO2' => '7.5.1.75 DP - Data Analisa NO2 Ambient',
            'SO2' => '7.5.1.76 DP - Data Analisa SO2 Udara Ambient',
            'O3' => '7.5.1.77 DP - Data Analisa O3 Udara Ambient',
            'Pb' => '7.5.1.78 DP - Data Analisa Pb udara ambient',
            'ISBB' => '7.5.1.81 DP - Data Analisa Pengukuran dan Evaluasi Iklim Kerja',
            'CO2 (24 Jam)' => '7.5.1.82 DP - Data Analisa CO2 Di Udara Lingkungan Kerja',
            'CO2 (8 Jam)' => '7.5.1.82 DP - Data Analisa CO2 Di Udara Lingkungan Kerja',
            'H2CO' => '7.5.1.83 DP - Data Analisa H2CO ULK',
            'PM 2.5' => '7.5.1.84 DP - Data Analisa PM2,5 Ambien',
            'Pencahayaan' => '7.5.1.85 DP - Data Analisa Pencahayaan',
            'PM 10' => '7.5.1.86 DP - Data Analisa PM10 Ambien',
            'PM 10 - 24 Jam' => '7.5.1.90 DP - Data Analisa PM 10 ULK',
            'PM 10 - 8 Jam' => '7.5.1.90 DP - Data Analisa PM 10 ULK',
            'Kebauan VOC (8 Jam)' => '7.5.1.92 DP - Data Analisa VOC ULK',
            'T. Jamur (KUDR - 8 Jam)' => '7.5.1.93 DP - Data Analisa Total jamur udara',
            'Suhu' => '7.5.1.95 DP - Data Analisa Suhu ULK',
            'Kelembaban' => '7.5.1.96 DP - Data Analisa Kelembaban ULK',
            'Laju Ventilasi' => '7.5.1.97 DP - Data Analisa Laju Ventilasi ULK',
            'Power Density' => '7.5.1.98 DP - Data Analisa Power density',
            'E.Coli (Swab Test)' => '7.5.1.100 DP - Data Analisa Swab E.coli',
            'Total Bakteri' => '7.5.1.99 DP - Data Analisa Swab total bakteri',
            'Sinar UV' => '7.5.1.102 DP - Data Analisa Sinar UV',
            'Total Kuman (Swab Test)' => '7.5.1.109 DP - Data Analisa Angka kuman udara',
            'Getaran (LK) TL' => '7.5.1.114 DP - Data Analisa Getaran lengan dan tangan',
            'Getaran (LK) ST' => '7.5.1.115 DP - Data Analisa Getaran Seluruh tubuh',
        ];

        return self::mapLookup($map, $head);
    }

    private static function footerCategory5(string $head): string
    {
        $map = [
            'HF' => '7.5.1.35 DP - Data Analisa Hidrogen Fluorida (HF) Emisi',
            'HCl' => '7.5.1.36 DP - Data Analisa Hidrogen Chlorida (HCl) Emisi',
            'NH3' => '7.5.1.39 DP - Data Analisa NH3 Emisi',
            'NOx' => '7.5.1.48 DP - Data Analisa NOx Emisi',
            'SO2' => '7.5.1.49 DP - Data Analisa SO2 Emisi',
            'C O' => '7.5.1.67 DP - Data Analisa Karbon monoksida (CO) ESB',
            'Opasitas' => '7.5.1.69 DP - Data Analisa Opasitas',
            'Cd' => '7.5.1.117 DP - Data Analisa Cadmium emisi sumber tidak bergerak',
            'Zn' => '7.5.1.118 DP - Data Analisa Seng (Zn) Emisi sumber tidak bergerak',
            'Pb' => '7.5.1.119 DP - Data Analisa Timah hitam (Pb) emisi sumber tidak bergerak',
        ];

        return self::mapLookup($map, $head);
    }
}