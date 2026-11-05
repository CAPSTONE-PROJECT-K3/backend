# Trigger auto-scoring (Sprint 3)

Endpoint tunggal: `POST /api/submissions/{id}/evaluations/ai`.

Backend membaca PDF dari storage lokal, mengirim JSON/base64 ke layanan AI di `/v1/score` menggunakan `X-AI-Service-Secret`, lalu menyimpan hasil dan audit log `AI_SCORING`. Layanan AI yang memanggil provider LLM. Hasil tetap `DRAFT` sampai disetujui auditor.

Implementasi lama Sprint 3 (`AiEvaluationController`, `LlmScoringService`, `LLM_*`, dan input teks dari klien) telah digabungkan ke alur dokumen tersimpan. Gunakan konfigurasi `SCORING_AI_*` berikut, bukan `LLM_*`.

## Konfigurasi

```dotenv
SCORING_AI_ENDPOINT=http://127.0.0.1:8002/v1/score
SCORING_AI_TOKEN=<sama dengan AI_SERVICE_SECRET layanan AI>
AI_CONNECT_TIMEOUT_SECONDS=5
AI_REQUEST_TIMEOUT_SECONDS=120
AI_RETRY_ATTEMPTS=3
AI_RETRY_SLEEP_MILLISECONDS=500
```

Sesuaikan port dengan proses AI yang dijalankan. Sesudah mengubah `.env`, jalankan `php artisan config:clear` atau bangun ulang config cache deployment. Secret AI tidak dikirim oleh frontend. Cache backend harus mendukung atomic lock dan dibagikan antar instance jika menjalankan beberapa instance backend.

## Prasyarat

- Bearer JWT backend milik auditor yang mempunyai penugasan aktif (`PENDING` / `IN_PROGRESS`), atau admin.
- Pengajuan berstatus `EVALUATION`.
- Template aktif sesuai jenis pekerjaan, dengan kriteria berbobot total 100. Tanpa `template_id`, backend memilih versi aktif terbaru.
- Seluruh dokumen wajib berstatus `VALID`, dengan versi PDF terbaru tersedia di storage lokal. Batas layanan AI adalah 20 MB per PDF.

## Contoh request

```bash
curl --request POST 'http://localhost:8000/api/submissions/1/evaluations/ai' \
  --header 'Authorization: Bearer <JWT_BACKEND>' \
  --header 'Accept: application/json' \
  --header 'Content-Type: application/json' \
  --data '{}'
```

Opsional: body `{ "template_id": 1 }`. Field `documents`, `score`, `details`, dan `status` dilarang: dokumen dan kriteria berasal dari backend, skor berasal dari AI.

Respons berhasil adalah HTTP **201**, dengan `success: true` dan objek `data` berisi `evaluation_id`, `submission_id`, `template_id`, `type: "AI"`, `status: "DRAFT"`, `score`, `confidence` (0–1), `recommendation`, metadata model/durasi, dan `details[]`.

- Lihat hasil: `GET /api/evaluations/{evaluation_id}`. Tambahkan `?include_raw=1` untuk hasil mentah.
- Setujui: `PUT /api/evaluations/{evaluation_id}/approve`, body opsional `{ "note": "Sudah diverifikasi" }`, oleh auditor terkait.
- Trigger ulang mengganti draft yang ada. Evaluasi `COMPLETED` tidak boleh dibuat ulang.

## Kegagalan

| HTTP | Makna |
| --- | --- |
| 401 | JWT tidak ada atau tidak valid |
| 403 | Peran atau penugasan tidak diizinkan |
| 404 | Pengajuan tidak ditemukan |
| 409 | Status pengajuan tidak sesuai, hasil sudah selesai, proses lain sedang berjalan, atau penugasan berubah selama inferensi |
| 422 | Input/template/dokumen belum memenuhi prasyarat |
| 502 | AI tidak dapat dihubungi, konfigurasi/berkas tidak tersedia, atau respons AI tidak valid |

Proses ganda ditolak selama lock aktif; lock dilepas ketika selesai maupun gagal. Status pengajuan dan penugasan diperiksa kembali sebelum hasil disimpan. Kegagalan inferensi tidak menimpa draft sebelumnya. Redirect layanan AI ditolak.

## Verifikasi

```bash
php artisan test --compact --filter=AiScoringApiTest
php artisan test --compact
```

Tes menggunakan `Http::fake` dan SQLite in-memory. Untuk uji nyata, jalankan layanan AI dan siapkan pengajuan sesuai prasyarat, lalu jalankan request di atas. Pastikan `evaluation_id` tersimpan, detail dapat dibaca, dan persetujuan mengubah status menjadi `COMPLETED`. Timeout PHP/proxy harus mencukupi waktu inferensi beserta retry; endpoint ini masih sinkron.
