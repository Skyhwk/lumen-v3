@php
    $data = $detail->toArray();

    $hasTerkoreksi = collect($data)->contains(function ($item) {
        return !empty($item['terkoreksi']) && $item['terkoreksi'] !== '-';
    });

    $total = count($data);
@endphp

<div class="left">
    <table style="border-collapse: collapse; font-family: Arial, Helvetica, sans-serif; font-size: 10px;">
        <thead>
            <tr>
                <th width="25" rowspan="{{ $hasTerkoreksi ? 2 : 1 }}" class="pd-5-solid-top-center"
                    style="white-space: nowrap;">NO</th>
                <th width="250" rowspan="{{ $hasTerkoreksi ? 2 : 1 }}" class="pd-5-solid-top-center"
                    style="white-space: nowrap;">PARAMETER</th>

                @if ($hasTerkoreksi)
                    <th colspan="2" class="pd-5-solid-top-center" style="white-space: nowrap;">
                        {{ $header->header_table[0] ?? 'Hasil Uji' }}</th>
                @else
                    <th rowspan="1" class="pd-5-solid-top-center" style="white-space: nowrap;">
                        {{ $header->header_table[0] ?? 'Hasil Uji' }}</th>
                @endif

                <th width="75" rowspan="{{ $hasTerkoreksi ? 2 : 1 }}" class="pd-5-solid-top-center"
                    style="white-space: nowrap;">BAKU MUTU</th>
                <th rowspan="{{ $hasTerkoreksi ? 2 : 1 }}" class="pd-5-solid-top-center" style="white-space: nowrap;">
                    SATUAN</th>
                <th rowspan="{{ $hasTerkoreksi ? 2 : 1 }}" class="pd-5-solid-top-center" style="white-space: nowrap;">
                    SPESIFIKASI METODE</th>
            </tr>

            @if ($hasTerkoreksi)
                <tr>
                    <th class="pd-5-solid-top-center" style="white-space: nowrap;">TERUKUR</th>
                    <th class="pd-5-solid-top-center" style="white-space: nowrap;">TERKOREKSI</th>
                </tr>
            @endif
        </thead>
        <tbody>
            @foreach ($data as $kk => $yy)
                @continue(!$yy)
                @php
                    $p = $kk + 1;
                    $rowClass = $p == $total ? 'solid' : 'dot';
                    $akr = !empty($yy['akr']) ? $yy['akr'] : '&nbsp;&nbsp;';
                @endphp
                <tr>
                    <td class="pd-5-{{ $rowClass }}-center" style="white-space: nowrap;">{{ $p }}</td>
                    <td class="pd-5-{{ $rowClass }}-left" style="white-space: nowrap;">
                        {!! $akr !!}&nbsp;{{ htmlspecialchars($yy['parameter'] ?? '') }}
                    </td>

                    {{-- hasil ukur / terukur + attr --}}
                    @php
                        $attr = trim((string) ($yy['attr'] ?? ''));
                        $hasilTerukur = (string) ($yy['C'] ?? '');
                        $hasilTerkoreksi = trim((string) ($yy['terkoreksi'] ?? ''));
                        $rowHasTerkoreksi = $hasilTerkoreksi !== '' && $hasilTerkoreksi !== '-';
                        $attrSuffix = $attr !== '' ? ' ' . $attr : '';
                        $hasilDisplay = trim($hasilTerukur . ($rowHasTerkoreksi ? '' : $attrSuffix));
                        $terkoreksiDisplay = $rowHasTerkoreksi
                            ? trim($hasilTerkoreksi . $attrSuffix)
                            : $hasilTerkoreksi;
                    @endphp
                    <td class="pd-5-{{ $rowClass }}-center" style="white-space: nowrap;">{!! $hasilDisplay !!}
                    </td>

                    {{-- hasil terkoreksi (hanya jika ada koreksi) --}}
                    @if ($hasTerkoreksi)
                        <td class="pd-5-{{ $rowClass }}-center" style="white-space: nowrap;">
                            {!! $yy['terkoreksi'] . (!empty($attr) ? ' ' . $attr : '') ?? '' !!}</td>
                    @endif

                    <td class="pd-5-{{ $rowClass }}-center" style="white-space: nowrap;">
                        {{ htmlspecialchars(($yy['baku_mutu'] ?? '') !== '' ? $yy['baku_mutu'] : '-') }}
                    </td>
                    <td class="pd-5-{{ $rowClass }}-center" style="white-space: nowrap;">
                        {{ htmlspecialchars($yy['satuan'] ?? '') }}</td>
                    <td class="pd-5-{{ $rowClass }}-center" style="white-space: nowrap;">
                        {{ htmlspecialchars($yy['spesifikasi_metode'] ?? '') }}</td>
                </tr>
            @endforeach
        </tbody>

    </table>
</div>
