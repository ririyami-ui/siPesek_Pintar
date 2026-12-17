<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <title>Rekap Absensi {{ $class->rombel }} - {{ $period }}</title>
    <style>
        @page { margin: 8mm 6mm; }
        body { font-family: 'Helvetica', sans-serif; font-size: 8pt; color: #333; margin: 0; }
        .header { margin-bottom: 8px; }
        .header h1 { font-size: 12pt; margin: 0; text-transform: uppercase; }
        .header p { margin: 1px 0; font-size: 9pt; }
        .meta-table { border: none; width: 100%; margin: 0; }
        .meta-table td { border: none; padding: 0 12px 2px 0; font-size: 8.5pt; vertical-align: top; }
        .section-title { font-size: 9.5pt; font-weight: bold; margin: 12px 0 4px; text-transform: uppercase; }
        .section-sub { font-size: 8pt; margin: 0 0 4px; color: #444; }
        table.data { width: 100%; border-collapse: collapse; margin-top: 4px; table-layout: fixed; }
        table.data th, table.data td { border: 1px solid #000; padding: 2px 1px; text-align: center; }
        table.data th { background: #eaeaea; font-weight: bold; }
        table.data thead { display: table-header-group; }
        table.data tr { page-break-inside: avoid; }
        .text-left { text-align: left; }
        .bg-gray { background: #f7f7f7; }
        .summary-table td { padding: 4px 3px; }
        .summary-table .label { font-size: 7pt; background: #f2f2f2; }
        .summary-table .value { font-size: 11pt; font-weight: bold; }
        .day-col { font-size: 6.5pt; }
        .month-block { page-break-before: always; }
        .signature { width: 100%; margin-top: 24px; page-break-inside: avoid; }
        .signature td { border: none; vertical-align: top; padding-top: 6px; }
        .signature td.left { text-align: left; }
        .signature td.right { text-align: right; }
        .signature .name { font-weight: bold; text-decoration: underline; margin-top: 46px; }
        .total-row td { font-weight: bold; background: #f2f2f2; }
    </style>
</head>
<body>
    <div class="header">
        <h1>Rekapitulasi Daftar Hadir Siswa</h1>
        <p>{{ $schoolName }}</p>
        <table class="meta-table">
            <tr>
                <td>Kelas: <strong>{{ $class->rombel }}</strong></td>
                <td>Tahun Pelajaran: <strong>{{ $academicYear }}</strong></td>
            </tr>
            <tr>
                <td>Periode: <strong>{{ $period }}</strong></td>
                <td>Semester: <strong>{{ $semester }}</strong></td>
            </tr>
            <tr>
                <td>Wali Kelas: <strong>{{ $waliName }}</strong></td>
                <td>Jumlah Siswa: <strong>{{ $totalStudents }}</strong></td>
            </tr>
        </table>
    </div>

    <div class="section-title">Ringkasan Keseluruhan</div>
    <table class="data summary-table">
        <tr>
            <td class="label">Hari KBM Tercatat</td>
            <td class="label">Jumlah Siswa</td>
            <td class="label">Hadir</td>
            <td class="label">Sakit</td>
            <td class="label">Izin</td>
            <td class="label">Alpha</td>
            <td class="label">% Kehadiran</td>
        </tr>
        <tr>
            <td class="value">{{ $overall['effectiveDays'] }}</td>
            <td class="value">{{ $totalStudents }}</td>
            <td class="value">{{ $overall['totals']['H'] }}</td>
            <td class="value">{{ $overall['totals']['S'] }}</td>
            <td class="value">{{ $overall['totals']['I'] }}</td>
            <td class="value">{{ $overall['totals']['A'] }}</td>
            <td class="value">{{ $overall['attendancePercentage'] }}%</td>
        </tr>
    </table>

    <div class="section-title">Rekap Ringkas per Bulan</div>
    <p class="section-sub">Angka di bawah adalah rekap status harian (bukan jumlah sesi/jam).</p>
    <table class="data">
        <thead>
            <tr>
                <th style="width: 42mm;">Bulan</th>
                <th style="width: 18mm;">Hari KBM</th>
                <th style="width: 18mm;">Hadir</th>
                <th style="width: 18mm;">Sakit</th>
                <th style="width: 18mm;">Izin</th>
                <th style="width: 18mm;">Alpha</th>
                <th>% Kehadiran</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($monthRecaps as $month)
                <tr>
                    <td class="text-left">{{ $month['label'] }}</td>
                    <td>{{ $month['effectiveDays'] }}</td>
                    <td>{{ $month['totals']['H'] }}</td>
                    <td>{{ $month['totals']['S'] }}</td>
                    <td>{{ $month['totals']['I'] }}</td>
                    <td>{{ $month['totals']['A'] }}</td>
                    <td>{{ $month['attendancePercentage'] }}%</td>
                </tr>
            @empty
                <tr>
                    <td colspan="7">Belum ada catatan kehadiran pada periode ini.</td>
                </tr>
            @endforelse
            @if (count($monthRecaps) > 1)
                <tr class="total-row">
                    <td class="text-left">Total</td>
                    <td>{{ $overall['effectiveDays'] }}</td>
                    <td>{{ $overall['totals']['H'] }}</td>
                    <td>{{ $overall['totals']['S'] }}</td>
                    <td>{{ $overall['totals']['I'] }}</td>
                    <td>{{ $overall['totals']['A'] }}</td>
                    <td>{{ $overall['attendancePercentage'] }}%</td>
                </tr>
            @endif
        </tbody>
    </table>

    @foreach ($monthlyBlocks as $block)
        @php
            $dates = $block['dates'];
            $dateCount = max(1, $dates->count());
            $contentWidth = 285;
            $fixedWidth = 8 + 18 + (4 * 6); // No + NISN + (H,S,I,A)
            $dateWidth = min(8, max(4.6, (187 / $dateCount)));
            $nameWidth = max(40, $contentWidth - $fixedWidth - ($dateWidth * $dateCount));
        @endphp

        <div class="month-block">
            <div class="section-title">Matriks Kehadiran Harian — {{ $block['label'] }}</div>
            <table class="data summary-table" style="margin-bottom: 4px;">
                <tr>
                    <td class="label">Hari KBM</td>
                    <td class="label">Hadir</td>
                    <td class="label">Sakit</td>
                    <td class="label">Izin</td>
                    <td class="label">Alpha</td>
                    <td class="label">% Kehadiran</td>
                </tr>
                <tr>
                    <td class="value">{{ $block['effectiveDays'] }}</td>
                    <td class="value">{{ $block['totals']['H'] }}</td>
                    <td class="value">{{ $block['totals']['S'] }}</td>
                    <td class="value">{{ $block['totals']['I'] }}</td>
                    <td class="value">{{ $block['totals']['A'] }}</td>
                    <td class="value">{{ $block['attendancePercentage'] }}%</td>
                </tr>
            </table>
            <p class="section-sub">Keterangan: &bull; = Hadir, S = Sakit, I = Izin, A = Alpha. Satu simbol mewakili status harian siswa.</p>

            <table class="data">
                <thead>
                    <tr>
                        <th style="width: 8mm;">No</th>
                        <th style="width: 18mm;">NISN</th>
                        <th style="width: {{ number_format($nameWidth, 2, '.', '') }}mm;">Nama Siswa</th>
                        @foreach($dates as $date)
                            <th class="day-col" style="width: {{ number_format($dateWidth, 2, '.', '') }}mm;">
                                {{ $date->copy()->locale('id')->translatedFormat('D') }}<br>{{ $date->format('d') }}
                            </th>
                        @endforeach
                        <th style="width: 6mm;">H</th>
                        <th style="width: 6mm;">S</th>
                        <th style="width: 6mm;">I</th>
                        <th style="width: 6mm;">A</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($students as $index => $student)
                        <tr>
                            <td>{{ $student->absen ?? ($index + 1) }}</td>
                            <td>{{ $student->nisn ?? $student->nis ?? '-' }}</td>
                            <td class="text-left">{{ $student->name }}</td>
                            @foreach($dates as $date)
                                @php
                                    $code = $attMap[$student->id][$date->toDateString()] ?? '';
                                @endphp
                                <td>{{ $code === 'H' ? '•' : $code }}</td>
                            @endforeach
                            @php
                                $summary = $block['summaryMap'][$student->id] ?? [];
                            @endphp
                            <td class="bg-gray">{{ $summary['H'] ?? 0 }}</td>
                            <td class="bg-gray">{{ $summary['S'] ?? 0 }}</td>
                            <td class="bg-gray">{{ $summary['I'] ?? 0 }}</td>
                            <td class="bg-gray">{{ $summary['A'] ?? 0 }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endforeach

    <table class="signature">
        <tr>
            <td class="left" style="width: 50%;">
                <div>Mengetahui,</div>
                <div>Kepala Sekolah</div>
                <div class="name">{{ $principalName ?: '.................................' }}</div>
                <div>{{ $principalNip ? 'NIP. ' . $principalNip : 'NIP. ............................' }}</div>
            </td>
            <td class="right" style="width: 50%;">
                <div>{{ $city }}, {{ \Carbon\Carbon::now()->locale('id')->translatedFormat('d F Y') }}</div>
                <div>Wali Kelas {{ $class->rombel }}</div>
                <div class="name">{{ $waliName }}</div>
                <div>{{ $class->wali?->nip ? 'NIP. ' . $class->wali->nip : 'NIP. ............................' }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
