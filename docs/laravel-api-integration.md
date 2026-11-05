# Laravel API untuk frontend K3

Salin bagian berikut ke repo Laravel. Frontend memanggil `GET /api/contractor/dashboard` dan `POST /api/submissions/{submission}/documents`.

## `routes/api.php`

```php
<?php

use App\Http\Controllers\Api\ContractorDashboardController;
use App\Http\Controllers\Api\SubmissionDocumentController;
use Illuminate\Support\Facades\Route;

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/contractor/dashboard', ContractorDashboardController::class);
    Route::post('/submissions/{submission}/documents', [SubmissionDocumentController::class, 'store']);
});
```

## `app/Http/Controllers/Api/ContractorDashboardController.php`

```php
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ContractorDashboardController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $submissions = Submission::query()
            ->where('contractor_id', $request->user()->contractor_id)
            ->latest()
            ->get();

        return response()->json([
            'data' => [
                'summary' => [
                    'total_submissions' => $submissions->count(),
                    'in_review' => $submissions->where('status', 'in_review')->count(),
                    'approved' => $submissions->where('status', 'approved')->count(),
                    'rejected' => $submissions->where('status', 'rejected')->count(),
                ],
                'documents' => $submissions->first()?->documents
                    ->map(fn ($document) => [
                        'label' => $document->document_type,
                        'status' => $document->verification_status,
                    ])->values() ?? [],
                'history' => $submissions->take(10)->map(fn ($submission, $index) => [
                    'id' => $submission->id,
                    'no' => $index + 1,
                    'number' => $submission->number,
                    'submitted_at' => $submission->created_at->format('d M Y'),
                    'status' => $submission->status_label,
                    'final_score' => $submission->final_score,
                ])->values(),
            ],
        ]);
    }
}
```

## `app/Http/Controllers/Api/SubmissionDocumentController.php`

```php
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Submission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class SubmissionDocumentController extends Controller
{
    public function store(Request $request, Submission $submission): JsonResponse
    {
        abort_unless(
            $submission->contractor_id === $request->user()->contractor_id,
            403,
        );

        $validated = $request->validate([
            'document_type' => ['required', 'string', 'max:100'],
            'file' => ['required', 'file', 'mimes:pdf', 'max:10240'],
        ]);

        $path = $validated['file']->store("submissions/{$submission->id}", 'public');

        $document = $submission->documents()->updateOrCreate(
            ['document_type' => $validated['document_type']],
            [
                'file_path' => $path,
                'file_name' => $validated['file']->getClientOriginalName(),
                'file_size' => $validated['file']->getSize(),
                'verification_status' => 'pending',
            ],
        );

        return response()->json([
            'message' => 'Dokumen berhasil diunggah.',
            'data' => [
                'id' => $document->id,
                'file_name' => $document->file_name,
                'file_size' => $document->file_size . ' bytes',
                'status' => $document->verification_status,
            ],
        ], 201);
    }
}
```

## Sanctum dan CORS

Untuk SPA berbasis cookie Sanctum, tambahkan frontend Vite ke `SANCTUM_STATEFUL_DOMAINS` pada `.env` Laravel:

```env
SANCTUM_STATEFUL_DOMAINS=localhost:5173
SESSION_DOMAIN=localhost
```

Di `config/cors.php`, izinkan asal frontend dan credentials:

```php
'paths' => ['api/*', 'sanctum/csrf-cookie'],
'allowed_methods' => ['*'],
'allowed_origins' => ['http://localhost:5173'],
'allowed_headers' => ['*'],
'supports_credentials' => true,
```

Untuk Bearer token, simpan token setelah login pada `localStorage` dengan key `access_token`. Interceptor pada `src/services/api.js` akan memasangnya sebagai header `Authorization`.
