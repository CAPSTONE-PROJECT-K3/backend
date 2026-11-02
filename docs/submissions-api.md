# API Pengajuan Sprint 2

Semua endpoint memakai prefix `/api` dan autentikasi guard Laravel yang sudah ada. Kontraktor harus memiliki `contractor_id`. Admin dapat membaca semua pengajuan, auditor hanya penugasannya, kontraktor hanya perusahaannya. Integrasi login/token belum disediakan oleh modul ini.

| Method | Path | Fungsi |
|---|---|---|
| GET | /submissions | Daftar; filter status, page, limit (maksimum 100) |
| POST | /submissions | Buat draft |
| GET | /submissions/{id} | Detail dan metadata berkas |
| PUT | /submissions/{id} | Ubah metadata saat draft/revisi |
| POST | /submissions/{id}/documents | Unggah multipart: document_type_id dan file |
| GET | /submissions/{id}/documents/{documentId}/download | Unduh privat |
| POST | /submissions/{id}/submit | Kirim setelah dokumen wajib lengkap (minimal satu berkas) |
| GET | /submissions/{id}/status | Status, empat tahap tracking, history |
| PUT | /submissions/{id}/status | Verifikasi atau keputusan |

Body buat/ubah: `{"job_type_id":1,"project_name":"Proyek A","project_location":"Makassar"}`. Jenis pekerjaan harus aktif. Identitas perusahaan diambil dari pengguna, bukan body.

Berkas PDF/JPG/PNG maksimal 10 MB disimpan di disk `local`, default `storage/app/private/submissions/{id}`. Nama penyimpanan dibuat server. Metadata tidak mengungkap path internal. Tidak memerlukan `storage:link`. Konfigurasi PHP/web server harus mengizinkan request unggah 10 MB beserta overhead multipart.

Alur: DRAFT (UPLOAD) → SUBMITTED (VERIFICATION) → penugasan auditor melalui API assignments yang sudah ada menghasilkan DOCUMENT_REVIEW → EVALUATION → penyelesaian evaluasi manual menghasilkan FINAL_REVIEW (DECISION) → APPROVED/REJECTED.

PUT status menerima `status` dan `note`. Admin/auditor aktif dapat mengubah DOCUMENT_REVIEW ke REVISION atau EVALUATION. Hanya admin dapat mengubah FINAL_REVIEW ke APPROVED/REJECTED. Catatan wajib untuk REVISION/REJECTED. Kontraktor dapat unggah kembali saat REVISION lalu submit; jika penugasan masih aktif, pengajuan kembali ke DOCUMENT_REVIEW.

Tracking menggunakan UPLOAD, VERIFICATION, EVALUATION, DECISION dengan status PENDING, IN_PROGRESS, COMPLETED. Keputusan akhir tetap dibedakan oleh status APPROVED/REJECTED. Riwayat lama tanpa stage dinormalisasi saat dibaca.

Jalankan `php artisan migrate` untuk menambahkan tabel submission_documents. Pengujian: `php artisan test --compact` (SQLite in-memory dan fake storage).

## Kontrak dokumen dan checklist

Upload baru wajib mengirim multipart `document_type_id` (integer) dan `file`. Field string `document_type` tidak lagi diterima sebagai pengganti ID. Jenis dokumen harus aktif dan terdaftar pada persyaratan jenis pekerjaan pengajuan. Upload kedua untuk jenis dokumen yang sama ditolak 409; gunakan endpoint versi dengan ID dokumen yang sudah ada.

- `GET /submissions/{id}/document-checklist`: `data.submission_id` dan `data.items`, masing-masing berisi `document_type_id`, `name`, `is_required`, dan `submission_document` (null bila belum diunggah). Dokumen yang ada memiliki `document_id` serta `latest_version`.
- `POST /submission-documents/{documentId}/versions`: multipart `file`; hanya kontraktor pemilik saat DRAFT/REVISION. Mengembalikan metadata dokumen dan `latest_version` dengan nomor versi bertambah. File versi lama tetap disimpan.
- `GET /submission-documents/{documentId}/versions`: daftar versi terbaru dahulu. Setiap versi berisi `version_id`, `document_id`, `version_no`, `file_name`, `mime_type`, `size`, `uploaded_by`, dan `uploaded_at`. Path/disk internal tidak ditampilkan.
- `GET /submissions/{id}/documents/{documentId}/download?version=1`: unduh versi tertentu; tanpa parameter mengunduh versi terbaru. Hak baca sama seperti pengajuan.

Submit tetap `POST /submissions/{id}/submit`: minimal satu berkas dan seluruh `is_required=true` harus tersedia; dokumen opsional tidak menghalangi. Riwayat pada `GET /submissions/{id}/status` mempertahankan `changed_by` sebagai ID dan menambahkan `changed_by_name`.

Migrasi `2026_11_02_010000_add_submission_document_versions` mempertahankan file dan metadata lama sebagai versi 1. Nama jenis dokumen lama hanya dipetakan jika cocok persis dengan satu master. Dokumen yang belum dapat dipetakan tetap dapat diunduh, tetapi tidak memenuhi checklist wajib. Kolom nama lama dipertahankan. Migrasi ini forward-only untuk menjaga riwayat; jalankan setelah backup database. Migrasi tidak dijalankan otomatis pada database aplikasi oleh perubahan kode ini.

Frontend masih perlu menyesuaikan metode submit, URL/pembacaan tracking, ID numerik navigasi, `changed_by_name`, `document_id` (termasuk menyimpan ID hasil upload pertama), serta status `APPROVED`. Tidak ada alias endpoint PUT submit atau status-history.
