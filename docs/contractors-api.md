# API Data Kontraktor

Semua endpoint memerlukan pengguna terautentikasi dengan role `admin`, mengikuti mekanisme autentikasi aplikasi yang sudah ada.

| Method | URL | Fungsi |
| --- | --- | --- |
| GET | `/api/contractors` | Daftar dengan pagination |
| POST | `/api/contractors` | Tambah kontraktor |
| GET | `/api/contractors/{id}` | Detail kontraktor |
| PUT/PATCH | `/api/contractors/{id}` | Ubah field yang dikirim |
| DELETE | `/api/contractors/{id}` | Hapus kontraktor |
| GET | `/api/contractor-categories` | Daftar kategori untuk dropdown kontraktor |

Daftar kategori diurutkan berdasarkan nama, tanpa pagination, dengan respons `{"success":true,"data":[{"category_id":1,"name":"Konstruksi"}]}`. Jika tabel kategori kosong, `data` berupa `[]`. Endpoint ini hanya membaca kategori yang sudah tersedia pada tabel `contractor_categories`; tidak menambahkan kategori bawaan.

Contoh body POST:

```json
{
  "company_name": "PT Kontraktor Sejahtera",
  "category_id": null,
  "npwp": "1234567890123456",
  "pic_name": "Budi",
  "email": "kontak@example.com",
  "phone": "081234567890",
  "address": "Jl. Merdeka No. 1",
  "region": "Makassar"
}
```

`company_name` wajib saat POST dan tidak boleh kosong saat diubah. Field lain opsional dan boleh `null`. `category_id` harus merujuk kategori yang tersedia. NPWP harus unik; email harus valid. Field string selain alamat dibatasi 255 karakter.

Daftar menerima `search` (nama perusahaan, NPWP, atau PIC), `category_id`, `page`, dan `limit` (default 10, maksimum 50). Respons daftar berupa `{"success":true,"data":[...],"meta":{"page":1,"limit":10,"total":0,"total_pages":1}}`.

POST mengembalikan HTTP 201, operasi lain HTTP 200. Respons detail/mutasi berisi objek kontraktor dalam `data`; penghapusan berisi `data: null`. Kesalahan menggunakan format `success`, `message`, dan `errors` aplikasi: 401 tanpa autentikasi, 403 selain admin, 404 ID tidak ditemukan, 422 validasi gagal (termasuk NPWP duplikat), dan 409 jika penghapusan terhalang relasi data. Akun serta pengajuan terkait tidak ikut dihapus.

API ini mengelola data perusahaan pada tabel `contractors`; pembuatan akun login tidak termasuk endpoint ini.
