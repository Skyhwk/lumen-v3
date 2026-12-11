@if (!empty($custom))
    <div class="left" style="page-break-before: always;">
        <table style="border-collapse: collapse; font-family: Arial, Helvetica, sans-serif;">
            <thead>
                <tr>
                    <th width="5%" rowspan="2" class="custom">NO</th>
                    <th width="40%" class="custom" rowspan="2" colspan="2">LOKASI / KETERANGAN SAMPEL</th>
                    <th width="10%" class="custom">HASIL UJI</th>
                    <th width="10%" class="custom" rowspan="2">NAB</th>
                    <th width="10%" class="custom" rowspan="2">SUMBER PENCAHAYAAN</th>
                    <th width="10%" class="custom" rowspan="2">JENIS PENGUKURAN</th>
                    <th width="15%" class="custom" rowspan="2">TANGGAL SAMPLING</th>
                </tr>
                <tr>
                    <th class="custom">Satuan = LUX</th>
                </tr>
            </thead>
            <tbody>
                @php
                    $totdat = count($custom);
                @endphp
                @foreach ($custom as $kk => $yy)
                    @php
                        $i = $kk + 1;
                        $nab = $yy['nab'] ?? '';
                        $attr = $yy['attr'] ?? '';
                        $hasilUji = $yy['hasil_uji'] ?? '';
                        $hasilDisplay = trim($hasilUji . (!empty($attr) ? ' ' . $attr : ''));
                        $nabDisplay = ($nab !== '' && $nab !== '-') ? $nab : ($nab !== '' ? $nab : '-');
                    @endphp
                    <tr>
                        <td class="{{ $i == $totdat ? 'pd-5-solid-center' : 'pd-5-dot-center' }}">{{ $i }}</td>
                        <td class="{{ $i == $totdat ? 'pd-3-solid' : 'pd-3-dot' }}" width="7%" style="text-align: right; border-right: none;"> 
                            <sup style="font-size: 5px; margin-top: -10px;">{{ $yy['no_sampel'] }}</sup> 
                        </td>
                        <td class="{{ $i == $totdat ? 'pd-3-solid' : 'pd-3-dot' }}" width="33%" style="border-left: none; text-align: left;"> 
                            {{ $yy['lokasi_keterangan'] }}
                        </td>
                        <td class="{{ $i == $totdat ? 'pd-5-solid-center' : 'pd-5-dot-center' }}">{{ $hasilDisplay }}</td>
                        <td class="{{ $i == $totdat ? 'pd-5-solid-center' : 'pd-5-dot-center' }}">{{ $nabDisplay }}</td>
                        <td class="{{ $i == $totdat ? 'pd-5-solid-center' : 'pd-5-dot-center' }}">{{ $yy['sumber_cahaya'] }}</td>
                        <td class="{{ $i == $totdat ? 'pd-5-solid-center' : 'pd-5-dot-center' }}">{{ $yy['jenis_pengukuran'] }}</td>
                        <td class="{{ $i == $totdat ? 'pd-5-solid-center' : 'pd-5-dot-center' }}">{{\App\Helpers\Helper::tanggal_indonesia($yy['tanggal_sampling'])}}</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
@endif
