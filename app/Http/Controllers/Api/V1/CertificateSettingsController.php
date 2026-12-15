<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\AppSetting;
use App\Services\Certificates\CertificateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Admin: names printed under the two signatures of the certificate.
 * Empty name = blank signature line. Certificates are redrawn on the next
 * download (see CertificateService::absolutePdfPath).
 */
class CertificateSettingsController extends Controller
{
    public function show(): JsonResponse
    {
        return ApiResponse::success($this->payload());
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'national_coordinator' => ['nullable', 'string', 'max:120'],
            'digital_coordinator' => ['nullable', 'string', 'max:120'],
        ]);

        AppSetting::put(CertificateService::NATIONAL_KEY, $this->clean($data['national_coordinator'] ?? null));
        AppSetting::put(CertificateService::DIGITAL_KEY, $this->clean($data['digital_coordinator'] ?? null));

        return ApiResponse::success($this->payload());
    }

    /**
     * @return array{national_coordinator: ?string, digital_coordinator: ?string}
     */
    private function payload(): array
    {
        return [
            'national_coordinator' => AppSetting::get(CertificateService::NATIONAL_KEY),
            'digital_coordinator' => AppSetting::get(CertificateService::DIGITAL_KEY),
        ];
    }

    private function clean(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
