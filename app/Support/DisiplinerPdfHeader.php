<?php

namespace App\Support;

/**
 * Header PDF modul disipliner: judul + nomor di titik lipatan kedua kertas.
 *
 * Kertas dilipat sekali -> garis tengah (50%). Dilipat sekali lagi -> garis di 75%
 * untuk sisi kanan; titik itulah pusat judul. Logo mengisi separuh kiri.
 */
class DisiplinerPdfHeader
{
    /** Lebar isi halaman A4 dengan margin kiri/kanan 14mm (210 - 28). */
    private const CONTENT_WIDTH_MM = 182;

    /** Hasil lipatan pertama: separuh kertas. */
    private const HALF_WIDTH_MM = self::CONTENT_WIDTH_MM / 2;

    public static function resolveLogoPath(): string
    {
        return is_file(public_path('isl_logo.png'))
            ? public_path('isl_logo.png')
            : public_path('img/isl_logo.png');
    }

    public static function build(
        string $logoPath,
        string $headerTitle,
        string $headerRef,
        bool $withBottomRule = true,
        array $options = []
    ): string {
        $headerTitleEsc = htmlspecialchars($headerTitle, ENT_QUOTES, 'UTF-8');
        $headerRefEsc = htmlspecialchars($headerRef, ENT_QUOTES, 'UTF-8');
        $logoEsc = htmlspecialchars($logoPath, ENT_QUOTES, 'UTF-8');
        $refColor = trim((string) ($options['refColor'] ?? '#4b4b4b')) ?: '#4b4b4b';

        $halfW = self::HALF_WIDTH_MM . 'mm';

        $titleBlock =
            '<div style="font-size:19pt; font-weight:bold; color:#4b4b4b; line-height:1.05; letter-spacing:0.2pt;">'
            . $headerTitleEsc
            . '</div>'
            . '<div style="font-size:10.5pt; font-weight:bold; color:' . htmlspecialchars($refColor, ENT_QUOTES, 'UTF-8')
            . '; margin-top:0.6mm; line-height:1.15;">'
            . $headerRefEsc
            . '</div>';

        $html =
            '<table width="' . self::CONTENT_WIDTH_MM . 'mm" style="font-family:calibri,sans-serif; border-collapse:collapse; table-layout:fixed;">'
            . '<tr><td colspan="2" style="text-align:right; font-size:8pt; color:#666; padding:0 0 0.4mm;">Page {PAGENO} of {nbpg}</td></tr>'
            . '<tr>'
            . '<td style="width:' . $halfW . '; max-width:' . $halfW . '; vertical-align:bottom; padding:0 0 3.2mm;">'
            . '<img src="' . $logoEsc . '" style="width:56mm; max-width:100%;">'
            . '</td>'
            . '<td style="width:' . $halfW . '; max-width:' . $halfW . '; vertical-align:bottom; text-align:center; padding:0 0 0.35mm;">'
            . $titleBlock
            . '</td>'
            . '</tr>';

        if ($withBottomRule) {
            $html .= '<tr><td colspan="2" style="border-bottom:0.6px solid #7a7a7a; padding:0; line-height:0; font-size:1pt;">&nbsp;</td></tr>';
        }

        $html .= '</table>';

        return $html;
    }
}
