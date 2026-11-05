# Trigger auto-scoring

`POST /api/submissions/{id}/evaluations/ai`

Endpoint memanggil API LLM secara sinkron menggunakan Laravel HTTP Client,
menghitung skor berbobot di backend, lalu menyimpan evaluasi AI sebagai `DRAFT`.
Pemanggil harus terautentikasi menggunakan guard aplikasi dan merupakan auditor
yang memiliki penugasan `PENDING` atau `IN_PROGRESS` untuk pengajuan tersebut.
Pengajuan harus berada pada tahap `EVALUATION`.

## Konfigurasi backend

Isi `.env` dengan URL lengkap endpoint scoring dan token milik layanan LLM:

```dotenv
LLM_SCORING_URL=https://llm.example.com/score
LLM_API_TOKEN=token-layanan-llm
LLM_TIMEOUT=60
```

`LLM_TIMEOUT` menggunakan detik, antara 1–300. Setelah mengubah konfigurasi,
jalankan `php artisan config:clear` atau bangun ulang cache konfigurasi saat deploy.
Token dikirim backend ke LLM sebagai `Authorization: Bearer ...`; token ini
bukan token autentikasi pengguna endpoint CSMS.

## Request ke backend

Gunakan header `Accept: application/json` dan `Content-Type: application/json`.

```json
{
  "template_id": 1,
  "documents": [
    {
      "name": "Kebijakan K3",
      "content": "Pelatihan keselamatan dilakukan setiap bulan."
    }
  ]
}
```

Template harus aktif, sesuai jenis pekerjaan pengajuan, dan memiliki kriteria
dengan total bobot 100. Maksimal 10 dokumen, nama 255 karakter, isi 100.000
karakter per dokumen. Saat ini isi berupa teks dari auditor; ekstraksi PDF atau
pengambilan dokumen tersimpan belum tersedia. Field `score`, `details`, dan
`status` tidak boleh dikirim oleh pemanggil.

## Kontrak API LLM

Backend mengirim `POST` JSON ke `LLM_SCORING_URL`, dengan payload berikut
(metadata dan kriteria diambil dari database):

```json
{
  "submission": {
    "submission_id": 1,
    "submission_no": "AI-1",
    "job_type_id": 1,
    "project_name": "Project A",
    "project_location": null
  },
  "template": {
    "template_id": 1,
    "name": "Scoring template",
    "version": 1,
    "criteria": [
      {"criterion_id": 1, "name": "Kebijakan K3", "description": "Nilai bukti K3", "weight": 100}
    ]
  },
  "documents": [
    {"name": "Kebijakan K3", "content": "Pelatihan keselamatan dilakukan setiap bulan."}
  ]
}
```

LLM harus mengembalikan HTTP `200` dengan JSON berikut:

```json
{
  "submission_id": 1,
  "template_id": 1,
  "model_name": "csms-scorer",
  "model_version": "1",
  "confidence": 0.9,
  "recommendation": "Verifikasi bukti pelatihan.",
  "details": [
    {"criterion_id": 1, "score": 80, "note": "Bukti tersedia.", "risk_flag": "LOW"}
  ]
}
```

ID pengajuan/template harus cocok dengan request. `details` wajib memuat tepat
satu hasil untuk setiap kriteria template. ID harus berupa integer JSON dan
skor berupa angka JSON 0–100, bukan string. `model_name` dan `model_version`
wajib diisi (maksimal 255 karakter). `confidence` opsional/null, berupa angka
0–1; `recommendation`, `note`, dan `risk_flag` opsional/null. `risk_flag`
maksimal 20 karakter.

## Hasil backend

Respons sukses HTTP `200`:

```json
{
  "success": true,
  "message": "Hasil auto-scoring berhasil disimpan sebagai draft",
  "data": {
    "evaluation_id": 1,
    "submission_id": 1,
    "type": "AI",
    "status": "DRAFT",
    "score": 80,
    "confidence": 0.9
  }
}
```

Skor dihitung sebagai `sum(score × weight) / 100`. Respons mentah dan metadata
model disimpan bersama detail serta audit log. Pemanggilan ulang mengganti draft
yang ada; jika LLM gagal, draft sebelumnya tetap tersimpan. Request bersamaan
untuk pengajuan yang sama ditolak selama proses scoring. Pada deployment dengan
beberapa server, gunakan cache bersama yang mendukung atomic lock.

Auditor menyetujui draft melalui `PUT /api/evaluations/{evaluation_id}/approve`.
Evaluasi AI yang sudah `COMPLETED` tidak dapat di-scoring ulang.

| HTTP | Kondisi |
| --- | --- |
| 401 | Belum terautentikasi |
| 403 | Bukan auditor yang ditugaskan |
| 404 | Pengajuan tidak ditemukan |
| 409 | Tahap/penugasan berubah, scoring sedang berjalan, atau evaluasi sudah disetujui |
| 422 | Input atau template tidak valid |
| 502 | HTTP gagal atau respons LLM tidak sesuai kontrak |
| 503 | Konfigurasi LLM tidak valid |
| 504 | Koneksi ke LLM gagal atau timeout |
