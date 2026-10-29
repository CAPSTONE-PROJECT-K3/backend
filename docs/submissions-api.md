# API Pengajuan Sprint 2

Semua endpoint memakai prefix `/api` dan autentikasi guard Laravel yang sudah ada. Kontraktor harus memiliki `contractor_id`. Admin dapat membaca semua pengajuan, auditor hanya penugasannya, kontraktor hanya perusahaannya. Integrasi login/token belum disediakan oleh modul ini.

| Method | Path | Fungsi |
|---|---|---|
| GET | /submissions | Daftar; filter status, page, limit (maksimum 100) |
| POST | /submissions | Buat draft |
| GET | /submissions/{id} | Detail dan metadata berkas |
| PUT | /submissions/{id} | Ubah metadata saat draft/revisi |
| POST | /submissions/{id}/documents | Unggah multipart: document_type dan file |
| GET | /submissions/{id}/documents/{documentId}/download | Unduh privat |
| POST | /submissions/{id}/submit | Kirim dengan minimal satu berkas |
| GET | /submissions/{id}/status | Status, empat tahap tracking, history |
| PUT | /submissions/{id}/status | Verifikasi atau keputusan |

Body buat/ubah: `{"job_type_id":1,"project_name":"Proyek A","project_location":"Makassar"}`. Jenis pekerjaan harus aktif. Identitas perusahaan diambil dari pengguna, bukan body.

Berkas PDF/JPG/PNG maksimal 10 MB disimpan di disk `local`, default `storage/app/private/submissions/{id}`. Nama penyimpanan dibuat server. Metadata tidak mengungkap path internal. Tidak memerlukan `storage:link`. Konfigurasi PHP/web server harus mengizinkan request unggah 10 MB beserta overhead multipart.

Alur: DRAFT (UPLOAD) → SUBMITTED (VERIFICATION) → penugasan auditor melalui API assignments yang sudah ada menghasilkan DOCUMENT_REVIEW → EVALUATION → penyelesaian evaluasi manual menghasilkan FINAL_REVIEW (DECISION) → APPROVED/REJECTED.

PUT status menerima `status` dan `note`. Admin/auditor aktif dapat mengubah DOCUMENT_REVIEW ke REVISION atau EVALUATION. Hanya admin dapat mengubah FINAL_REVIEW ke APPROVED/REJECTED. Catatan wajib untuk REVISION/REJECTED. Kontraktor dapat unggah kembali saat REVISION lalu submit; jika penugasan masih aktif, pengajuan kembali ke DOCUMENT_REVIEW.

Tracking menggunakan UPLOAD, VERIFICATION, EVALUATION, DECISION dengan status PENDING, IN_PROGRESS, COMPLETED. Keputusan akhir tetap dibedakan oleh status APPROVED/REJECTED. Riwayat lama tanpa stage dinormalisasi saat dibaca.

Jalankan `php artisan migrate` untuk menambahkan tabel submission_documents. Pengujian: `php artisan test --compact` (SQLite in-memory dan fake storage).
