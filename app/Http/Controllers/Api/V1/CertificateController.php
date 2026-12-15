<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Certificate;
use App\Models\User;
use App\Services\Certificates\CertificateService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class CertificateController extends Controller
{
    public function __construct(private readonly CertificateService $certificates) {}

    /** Every certificate the user has earned (0, 1 or 2). */
    public function index(Request $request): JsonResponse
    {
        return ApiResponse::success($this->certificates->listForUser($request->user()));
    }

    public function downloadType(Request $request, string $type): BinaryFileResponse|JsonResponse
    {
        $certificate = $this->certificates->findForUser($request->user(), $type);

        return $this->send($certificate);
    }

    /** Old app versions: the most advanced certificate earned. */
    public function show(Request $request): JsonResponse
    {
        $list = $this->certificates->listForUser($request->user());
        if ($list === []) {
            return ApiResponse::error('Certificate not available yet.', [], 404);
        }

        return ApiResponse::success(end($list));
    }

    /** Old app versions: download the most advanced certificate earned. */
    public function download(Request $request): BinaryFileResponse|JsonResponse
    {
        return $this->send($this->latest($request->user()));
    }

    private function latest(User $user): ?Certificate
    {
        foreach (array_reverse(CertificateService::TYPES) as $type) {
            $certificate = $this->certificates->findForUser($user, $type);
            if ($certificate !== null) {
                return $certificate;
            }
        }

        return null;
    }

    private function send(?Certificate $certificate): BinaryFileResponse|JsonResponse
    {
        if ($certificate === null) {
            return ApiResponse::error('Certificate not available yet.', [], 404);
        }

        $path = $this->certificates->absolutePdfPath($certificate);
        if (! is_file($path)) {
            return ApiResponse::error('Certificate PDF not found.', [], 404);
        }

        return response()->download(
            $path,
            'disciplecoach-'.$certificate->type.'-'.$certificate->code.'.pdf',
            ['Content-Type' => 'application/pdf'],
        );
    }
}
