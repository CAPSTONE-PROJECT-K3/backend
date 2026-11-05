# Pemeriksaan integrasi backend — 6 November 2026

Branch: `feature/submission-ai-flow`. Acuan: service dan halaman dalam `frontend/src`, serta `ai/ai-scoring/app/main.py` dan `app/scoring/schema.py`. Perubahan hanya dalam backend; database operasional dan file `.env` tidak diubah.

## Diperbaiki

- Scoring sebelumnya memakai multipart dan Bearer token. FastAPI menerima JSON dengan `criteria`, `documents[].content_base64`, dan header `X-AI-Service-Secret`. Klien sekarang mengikuti kontrak tersebut dan membaca hasil bertingkat dalam `result`. Bentuk respons lama tetap diterima untuk kompatibilitas.
- Default `SCORING_AI_ENDPOINT` di `.env.example` sekarang memakai `/v1/score`.
- Ditambahkan `GET /api/contractor/dashboard`: `data.summary`, `data.documents`, dan `data.history` sesuai pembacaan frontend. Data dibatasi ke kontraktor yang login; admin, auditor, dan pengguna tanpa kontraktor ditolak. Dokumen berasal dari checklist pengajuan terbaru; riwayat menampilkan 10 pengajuan terakhir. `in_review` menghitung seluruh status selain DRAFT, APPROVED, dan REJECTED.
- Tes memeriksa JSON/header/base64 yang dikirim, respons asli AI, respons rusak, batas ukuran AI 20 MB, akses dashboard, data kosong, dan pemisahan data antar kontraktor.

## Konfigurasi menjalankan scoring

Atur `.env` backend, sesuaikan host dan port dengan proses AI yang digunakan:

```dotenv
SCORING_AI_ENDPOINT=http://127.0.0.1:8002/v1/score
SCORING_AI_TOKEN=<sama dengan AI_SERVICE_SECRET pada layanan AI>
```

Jangan mengganti auth backend menjadi secret AI. Secret ini hanya untuk komunikasi backend ke AI. Setelah perubahan konfigurasi pada deployment dengan config cache, jalankan `php artisan config:clear` atau bangun kembali config cache.

## Kesenjangan yang masih ada pada integrasi frontend

| Pemakaian frontend | Kondisi backend / tindak lanjut |
| --- | --- |
| `POST /ai/evaluate` | Kontrak yang tersedia dan ditetapkan panduan integrasi AI adalah `POST /submissions/{id}/evaluations/ai`. Fungsi frontend ini belum dipakai halaman; jangan menambahkan alias beserta format kartu mock yang belum menjadi kontrak. |
| `POST /submissions/{id}/ai-approval` | Gunakan `PUT /evaluations/{evaluation_id}/approve` dengan `{ "note": "..." }`. Halaman detail AI masih memakai pengajuan mock berbentuk nomor CSMS, bukan ID numerik dari database. Aksi penolakan AI belum mempunyai kontrak tersendiri; penilaian manual tersedia. |
| `POST /ai/plagiarism` | Backend menyediakan `POST /plagiarism-checks` berbasis versi dokumen. Layanan AI dalam folder yang diperiksa hanya menyediakan scoring; tidak ada implementasi route plagiarisme. Endpoint backend tidak dapat membuat deteksi nyata tanpa layanan tersebut. |
| `POST /forgot-password` | Belum ada endpoint pemulihan sandi. Membutuhkan alur token reset dan pengiriman email; frontend saat ini memberi respons simulasi saat gagal. |
| Halaman hasil AI | Masih membaca `mockAiEvaluationData` secara langsung. Backend menyediakan `GET /evaluations/{id}`; `?include_raw=1` memuat hasil mentah, termasuk temuan AI dalam `raw_response.raw_response.llm_output`. |
| Login, ganti sandi, persetujuan AI | Frontend memiliki fallback dummy/sukses simulasi saat API gagal. Keberhasilan tampilan tidak membuktikan perubahan tersimpan. |
| Progres dan persentase dashboard | Masih ditulis tetap di JSX. Endpoint dashboard melayani field dinamis yang sudah dibaca frontend; bagian statis tersebut memerlukan perubahan frontend. |

Endpoint lain pada service frontend untuk kontraktor, pengajuan, dokumen, master data, auditor, dan verifikasi memiliki route backend yang sesuai. Ini pemeriksaan kontrak source code, bukan bukti seluruh interaksi browser sudah berjalan.

## Batas verifikasi

Pengujian memakai database SQLite in-memory dan `Http::fake`; tidak memanggil LLM, Supabase/PostgreSQL, email, atau antrean produksi. Panggilan scoring masih sinkron. Lock per pengajuan menolak trigger bersamaan, tetapi retry ke layanan AI masih dapat mengulang komputasi. Timeout infrastruktur dan antarmuka perlu mencukupi durasi scoring. Template yang mencampur kriteria HUMAN dan AI masih meminta AI menilai seluruh kriteria template, mengikuti perilaku backend yang sudah ada.
