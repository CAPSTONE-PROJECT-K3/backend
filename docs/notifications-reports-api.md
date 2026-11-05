# Kedaluwarsa dokumen, notifikasi, dan ekspor rekap

Jalankan `php artisan migrate` untuk memasang indeks kedaluwarsa dan membuat tabel
`submission_documents` bila belum tersedia. Strukturnya mengikuti tabel Supabase.
Migrasi ini tidak menghapus atau mengganti tabel yang sudah ada.

Command manual: `php artisan documents:expire`. Jadwal otomatis: setiap hari
00:05 mengikuti `config('app.timezone')` (saat ini UTC). Pasang entri ini melalui
`crontab -e` pada server, sesuaikan lokasi aplikasi dan PHP:

```cron
* * * * * cd /home/masdi/Public/CSMS/backend && /usr/bin/php artisan schedule:run >> storage/logs/scheduler.log 2>&1
```

Dokumen dengan `valid_until < hari ini` diubah dari PENDING/VALID/REVISION_REQUIRED
menjadi INVALID. Dokumen tanpa tanggal atau berlaku sampai hari ini tetap berlaku.
Catatan reviewer dipertahankan. Status INVALID yang sudah ada tidak diproses ulang.
Notifikasi IN_APP dikirim ke akun kontraktor aktif dan auditor aktif dengan tugas
PENDING/IN_PROGRESS. Transaksi dan pemeriksaan ulang status mencegah pesan ganda.
Command ini tidak mengirim email dan tidak mengganti status pengajuan.

Semua endpoint berikut memakai `Authorization: Bearer <token>`:

| Method | Endpoint | Keterangan |
| --- | --- | --- |
| GET | `/api/notifications` | Kotak masuk pengguna aktif |
| PUT | `/api/notifications/{id}/read` | Tandai satu pesan dibaca |
| PUT | `/api/notifications/read-all` | Tandai semua pesan dibaca |
| GET | `/api/reports/evaluations/export?format=pdf` | Unduh rekap PDF |
| GET | `/api/reports/evaluations/export?format=docx` | Unduh rekap Word |

Filter notifikasi: `category`, `is_read=true/false`, `page`, `limit` (1–100).
Respons memakai envelope `success`, `data`, `meta` yang sudah digunakan backend.
Setiap pesan memiliki `notification_id`, `submission_id`, `category`, `title`,
`message`, `is_read`, `created_at` (ISO 8601 UTC). `meta` berisi pagination,
`unread_count`, dan `category_counts`; kedua count mencakup seluruh kotak masuk,
bukan hanya hasil filter. Pesan EMAIL/PENDING/FAILED tidak ditampilkan.

Untuk halaman kontraktor, petakan `notification_id → id`, `category → kategori`,
`title → judul`, `message → pesan`, `is_read → dibaca`, `created_at → waktu`.
Untuk HSE, petakan `message → content`, `created_at → time`, `!is_read → unread`.
Ikon, format waktu, dan navigasi detail tetap ditentukan frontend. Kategori null
pada notifikasi penugasan lama ditampilkan sebagai Pengajuan. Halaman frontend
masih menggunakan data contoh; perubahan ini hanya menyediakan backend.

Filter ekspor: `search` (nama kontraktor/nomor pengajuan), `status` (status
pengajuan), `date_from`, `date_to` (YYYY-MM-DD, inklusif, tanggal evaluasi terakhir
UTC). Admin dapat mengekspor semua pengajuan; auditor hanya pengajuan yang pernah
ditugaskan kepadanya dengan status tugas selain CANCELLED. Kontraktor tidak mendapat akses rekap HSE. Hanya evaluasi
COMPLETED masuk laporan; skor akhir memakai `FinalScoreCalculator` yang sudah ada.
Status kelulusan mengikuti status pengajuan, bukan tebakan berdasarkan skor.
Ekspor dibatasi 1000 pengajuan dan 6 permintaan/menit. Gunakan filter lebih sempit
jika melebihi batas; data tidak dipotong diam-diam.

Server ekspor memerlukan **LibreOffice Writer** dengan executable `libreoffice`
di PATH pengguna PHP dan direktori temporary yang dapat ditulis. Kedua format
menggunakan konversi headless dengan profil terpisah, timeout 60 detik, dan
pembersihan file sementara. Kegagalan konversi menghasilkan JSON HTTP 503.
Frontend harus meminta `responseType: 'blob'`; nama unduhan tersedia di header
`Content-Disposition` yang diekspos melalui CORS. Periksa respons error sebelum
menyimpan blob.

Pengujian fitur:

```sh
php artisan test --compact tests/Feature/NotificationApiTest.php tests/Feature/DocumentExpiryTest.php tests/Feature/ReportExportTest.php
RUN_REPORT_CONVERSION_TESTS=1 php artisan test --compact tests/Feature/ReportConverterIntegrationTest.php
```

Tes integrasi terakhir menjalankan LibreOffice sungguhan dan memeriksa struktur
PDF/DOCX; diperlukan lingkungan yang mengizinkan proses LibreOffice berjalan.

Kategori notifikasi diselaraskan dengan filter API: pengajuan/penugasan/revisi memakai `Pengajuan`, persetujuan evaluasi AI memakai `Penilaian`, keputusan akhir memakai `Keputusan`. Notifikasi kedaluwarsa tetap memakai `Dokumen` untuk kontraktor dan `Evaluasi` untuk auditor. Data lama `SUBMISSION_STATUS` dibaca sebagai `Pengajuan`, `EVALUATION_RESULT` sebagai `Penilaian`, dan kategori null sebagai `Pengajuan`; normalisasi berlaku pada respons, filter, dan `category_counts` tanpa mengubah isi database.

## Transisi skema dokumen setelah merge

Migration `2026_11_02_020000_align_submission_document_schema` berjalan sebelum indeks kedaluwarsa: mengganti nama primary key lama menjadi `submission_document_id`, menambahkan kolom review/tanggal berlaku yang belum ada, dan membuat metadata file lama nullable agar upload baru dapat memakai `document_versions`. ID dan metadata lama dipertahankan. Struktur modern yang sudah memiliki data review tidak direset.

Migration `2026_11_07_000000_copy_legacy_document_versions` menyalin metadata seluruh versi lama ke `document_versions`, mempertahankan ID dokumen, nomor versi, path, dan waktu unggah. ID versi tujuan dibuat oleh tabel baru. Tabel versi lama dan berkas fisik tidak dihapus. Keduanya dapat dijalankan ulang; benturan path untuk nomor versi yang sama atau disk lama selain `local` menghentikan penyalinan agar data tidak ditimpa atau berkas menjadi tidak dapat diakses. Dokumen lama yang nama jenisnya ambigu tetap memerlukan pemetaan jenis dokumen secara manual, mengikuti perilaku migration lama.

Jalankan `php artisan migrate` pada deployment yang sesuai setelah verifikasi. Perubahan ini diuji di SQLite in-memory; migrasi PostgreSQL/Supabase operasional belum dijalankan.
