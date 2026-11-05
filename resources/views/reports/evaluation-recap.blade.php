<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="utf-8">
    <title>Rekap Evaluasi CSMS</title>
    <style>
        @page { size: A4 landscape; margin: 15mm; }
        body { font-family: Arial, sans-serif; font-size: 10pt; }
        table { width: 100%; border-collapse: collapse; }
        th, td { border: 1px solid #999; padding: 5px; text-align: left; }
        th { background: #eee; }
        thead { display: table-header-group; }
        tr { page-break-inside: avoid; }
    </style>
</head>
<body>
    <h1>Rekap Evaluasi CSMS</h1>
    <p>Dicetak: {{ now('UTC')->format('Y-m-d H:i') }} UTC | Jumlah pengajuan: {{ $rows->count() }}</p>
    <p>Periode evaluasi (UTC): {{ $filters['date_from'] ?? 'Semua' }} s.d. {{ $filters['date_to'] ?? 'Semua' }}
        | Status: {{ $filters['status'] ?? 'Semua' }} | Pencarian: {{ $filters['search'] ?? '-' }}</p>
    <table>
        <thead><tr>
            <th>No</th><th>Nama Kontraktor</th><th>Nomor Pengajuan</th><th>Tanggal Evaluasi (UTC)</th>
            <th>Skor AI</th><th>Skor Manual</th><th>Skor Akhir</th><th>Status/Hasil</th>
        </tr></thead>
        <tbody>
        @forelse ($rows as $row)
            <tr>
                <td>{{ $loop->iteration }}</td><td>{{ $row->company_name }}</td><td>{{ $row->submission_no }}</td>
                <td>{{ $row->evaluated_at ?? '-' }}</td>
                <td>{{ $row->ai_score === null ? '-' : number_format($row->ai_score, 2) }}</td>
                <td>{{ $row->manual_score === null ? '-' : number_format($row->manual_score, 2) }}</td>
                <td>{{ $row->final_score === null ? '-' : number_format($row->final_score, 2) }}</td>
                <td>{{ ['APPROVED' => 'Lulus', 'REJECTED' => 'Tidak Lulus', 'FINAL_REVIEW' => 'Menunggu Keputusan'][$row->status] ?? $row->status }}</td>
            </tr>
        @empty
            <tr><td colspan="8">Tidak ada evaluasi selesai yang sesuai filter.</td></tr>
        @endforelse
        </tbody>
    </table>
    <p>Skor akhir: 40% AI + 60% manual. Jika hanya satu penilaian selesai, skor tersebut digunakan sesuai perhitungan sistem. Status mengikuti keputusan pengajuan.</p>
</body>
</html>
