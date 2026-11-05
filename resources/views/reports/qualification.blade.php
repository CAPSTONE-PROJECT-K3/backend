<!DOCTYPE html>
<html lang="id"><head><meta charset="UTF-8"><title>Kualifikasi CSMS</title></head>
<body><h1>Sertifikat Kualifikasi CSMS</h1>
<p>ID Kualifikasi: {{ $qualification->qualification_id }}</p>
<h2>{{ $qualification->company_name }}</h2>
<p>Pengajuan: {{ $qualification->submission_no }}</p>
<p>Keputusan: {{ $qualification->decision }}</p>
<p>Tingkat: {{ $qualification->level }}</p>
<p>Skor: {{ $qualification->score }}</p>
<p>Berlaku: {{ $qualification->valid_from }} sampai {{ $qualification->valid_until }}</p>
<p>Dokumen ini dihasilkan dari keputusan kualifikasi yang tersimpan di CSMS.</p>
</body></html>
