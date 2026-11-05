# API pengajuan dan dokumen setelah integrasi

Semua endpoint memakai prefix `/api` dan JWT `auth:api`. Alur dokumen menggunakan `SubmissionDocumentController` dan `SubmissionDocumentService`, dengan `submission_document_id` serta `version_id`.

| Method | Path | Fungsi |
| --- | --- | --- |
| GET / POST | `/submissions` | Daftar / buat draft |
| GET / PUT | `/submissions/{id}` | Detail / ubah draft atau revisi |
| GET | `/submissions/{id}/document-checklist` | Persyaratan dan dokumen terunggah |
| POST | `/submissions/{id}/documents` | Unggah PDF multipart: `document_type_id`, `file`, tanggal berlaku bila diperlukan |
| POST / GET | `/submission-documents/{id}/versions` | Unggah / daftar versi |
| GET | `/document-versions/{id}/download` | Unduh berkas privat berdasarkan ID versi |
| POST | `/submissions/{id}/submit` | Kirim pengajuan |
| GET | `/submissions/{id}/status` | Status, empat tahap tracking, dan riwayat |
| GET | `/submissions/{id}/status-history` | Riwayat status saja |
| PUT | `/submission-documents/{id}/review` | Tinjau dokumen oleh petugas berwenang |
| PUT | `/submissions/{id}/request-revision` | Minta revisi dengan catatan |
| POST / GET | `/submissions/{id}/decision` | Simpan / baca keputusan akhir |

Route upload, versi, dan checklist lama melalui `SubmissionController` telah dihapus. Tidak ada `PUT /submissions/{id}/submit`, `PUT /submissions/{id}/status`, atau endpoint download berdasarkan pasangan pengajuan/dokumen. Gunakan alur review dan keputusan khusus agar validasi, audit, dan notifikasi tetap berjalan.

Tracking memakai `UPLOAD`, `VERIFICATION`, `EVALUATION`, dan `DECISION`. Status akhir adalah `APPROVED` atau `REJECTED`. Gunakan ID database numerik untuk navigasi dan `submission_document_id` dari respons upload pertama untuk upload versi berikutnya. Frontend perlu mengganti submit menjadi POST dan mengunduh menggunakan `version_id`.
