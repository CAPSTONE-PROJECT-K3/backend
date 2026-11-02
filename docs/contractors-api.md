# API Data Kontraktor

Semua endpoint memerlukan pengguna terautentikasi dengan role `admin`, mengikuti mekanisme autentikasi aplikasi yang sudah ada.

| Method | URL | Fungsi |
| --- | --- | --- |
| GET | `/api/contractors` | Daftar dengan pagination |
| POST | `/api/contractors` | Tambah kontraktor |
| GET | `/api/contractors/{id}` | Detail kontraktor |
| PUT/PATCH | `/api/contractors/{id}` | Ubah field yang dikirim |
| PUT | `/api/contractors/{id}/status` | Aktifkan/nonaktifkan kontraktor |
| DELETE | `/api/contractors/{id}` | Hapus kontraktor |
| GET | `/api/contractor-categories` | Daftar kategori untuk dropdown kontraktor |

Daftar kategori diurutkan berdasarkan nama, tanpa pagination, dengan respons `{"success":true,"data":[{"category_id":1,"name":"Konstruksi"}]}`. Jika tabel kategori kosong, `data` berupa `[]`. Endpoint ini hanya membaca kategori yang sudah tersedia pada tabel `contractor_categories`; tidak menambahkan kategori bawaan.

Contoh body POST:

```json
{
  "company_name": "PT Kontraktor Sejahtera",
  "category_id": 1,
  "npwp": "1234567890123456",
  "pic_name": "Budi",
  "email": "kontak@example.com",
  "phone": "081234567890",
  "address": "Jl. Merdeka No. 1",
  "region": "Makassar"
}
```

`company_name`, `category_id`, `npwp`, `pic_name`, `email`, dan `phone` wajib saat POST. Saat PUT/PATCH, field yang tidak dikirim tetap dipertahankan; keenam field tersebut tidak boleh kosong atau `null` jika dikirim. Email harus valid dan tidak harus unik.

`category_id` harus merujuk kategori yang tersedia. NPWP disimpan sebagai string dan harus unik. Setelah dibuat, NPWP tidak boleh diubah; mengirim ulang NPWP yang sama saat PUT/PATCH diperbolehkan, sedangkan perubahan ditolak dengan HTTP 422. Alamat dan wilayah opsional dan boleh `null`. Field string selain alamat dibatasi 255 karakter.

Daftar menerima `search` (nama perusahaan, NPWP, atau PIC), `category_id`, `page`, dan `limit` (default 10, maksimum 50). Respons daftar berupa `{"success":true,"data":[...],"meta":{"page":1,"limit":10,"total":0,"total_pages":1}}`.

POST mengembalikan HTTP 201, operasi lain HTTP 200. Respons detail/mutasi berisi objek kontraktor dalam `data`; penghapusan berisi `data: null`. Kesalahan menggunakan format `success`, `message`, dan `errors` aplikasi: 401 tanpa autentikasi, 403 selain admin, 404 ID tidak ditemukan, 422 validasi gagal (termasuk NPWP duplikat), dan 409 jika penghapusan terhalang relasi data. Akun serta pengajuan terkait tidak ikut dihapus.

API ini mengelola data perusahaan pada tabel `contractors`; pembuatan akun login tidak termasuk endpoint ini.

## Status, kategori, dan kualifikasi

Kontraktor baru memiliki `is_active: true`. Untuk mengubah status, kirim `{"is_active":false}` atau `{"is_active":true}` ke `PUT /api/contractors/{id}/status`. Field ini wajib dan harus boolean; endpoint hanya mengubah status perusahaan. Akun login dan pengajuan terkait tidak diubah. Pembatasan admin dan format kesalahan sama dengan CRUD lainnya.

Respons daftar, detail, tambah, ubah, dan ubah status menyertakan `is_active` sebagai boolean, `category_name` (nama kategori atau `null`), dan `current_qualification` (objek kualifikasi atau `null`). Field kategori dan kualifikasi ini hanya dibaca, bukan diisi melalui CRUD kontraktor.

`current_qualification` diambil melalui pengajuan dan keputusan terbaru milik kontraktor, diurutkan berdasarkan `decided_at`, lalu `decision_id`. Keputusan harus `QUALIFIED` atau `CONDITIONAL`, memiliki kualifikasi, dan masa berlakunya sudah dimulai serta belum berakhir. Batas tanggal yang `null` dianggap tidak dibatasi. Keputusan terbaru yang ditolak, tanpa kualifikasi, atau di luar masa berlaku menghasilkan `null`; sistem tidak kembali memakai kualifikasi lama.

Contoh field tambahan:

```json
{
  "is_active": true,
  "category_name": "Konstruksi",
  "current_qualification": {
    "qualification_id": 1,
    "decision_id": 1,
    "level": "A",
    "score": "90.00",
    "valid_from": "2026-10-01 00:00:00",
    "valid_until": "2027-10-01 00:00:00",
    "created_at": "2026-10-01 00:00:00"
  }
}
```

Jalankan `php artisan migrate` sebelum menggunakan perubahan ini. Migration tambahan melengkapi kolom status dan tabel keputusan/kualifikasi pada database baru, serta mempertahankan tabel yang sudah tersedia di Supabase.
