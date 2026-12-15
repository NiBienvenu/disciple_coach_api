<?php

namespace App\Services\Certificates;

use App\Models\AppSetting;
use App\Models\Certificate;
use App\Models\CoachDiscipleRelationship;
use App\Models\Level;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\Cache\UserCacheService;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CertificateService
{
    public function __construct(private readonly UserCacheService $userCache) {}

    /**
     * Issue end-of-journey certificate when level order=5 is advancement-approved.
     * PDF generated once and stored; subsequent calls return the existing row.
     */
    public function issueIfEligible(User $user, QuizAttempt $attempt, Level $level): ?Certificate
    {
        if ((int) $level->order !== 5) {
            return null;
        }

        if (! $attempt->advancement_approved) {
            return null;
        }

        $existing = Certificate::query()->where('user_id', $user->id)->first();
        if ($existing !== null) {
            return $existing;
        }

        $code = 'DC-'.strtoupper(Str::random(4)).'-'.$user->id.'-'.now()->format('Ymd');
        $name = $user->name ?: ($user->email ?? 'Disciple');

        $certificate = Certificate::query()->create([
            'user_id' => $user->id,
            'code' => $code,
            'recipient_name' => $name,
            'issued_at' => now(),
            'level_id' => $level->id,
            'quiz_attempt_id' => $attempt->id,
        ]);

        $pdfPath = $this->generatePdf($certificate);
        $certificate->update(['pdf_path' => $pdfPath]);

        $this->userCache->forget(CacheKeyCertificate::meta($user->id));

        return $certificate->fresh();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getMetaForUser(User $user): ?array
    {
        /** @var array{present: bool, data?: array<string, mixed>} $cached */
        $cached = $this->userCache->remember(
            CacheKeyCertificate::meta($user->id),
            function () use ($user) {
                $certificate = Certificate::query()->where('user_id', $user->id)->first();
                if ($certificate === null) {
                    return ['present' => false];
                }

                return [
                    'present' => true,
                    'data' => [
                        'id' => $certificate->id,
                        'code' => $certificate->code,
                        'recipient_name' => $certificate->recipient_name,
                        'issued_at' => $certificate->issued_at?->toIso8601String(),
                        'download_url' => '/api/v1/me/certificate/download',
                        'has_pdf' => $certificate->pdf_path !== null
                            && Storage::disk('public')->exists($certificate->pdf_path),
                    ],
                ];
            },
            3600,
        );

        return ($cached['present'] ?? false) ? ($cached['data'] ?? null) : null;
    }

    /** Admin settings: names printed under the two signatures. */
    public const NATIONAL_KEY = 'certificate.national_coordinator';

    public const DIGITAL_KEY = 'certificate.digital_coordinator';

    /** Bump when the drawing changes, so old PDFs are redrawn. */
    private const DESIGN_VERSION = 3;

    /**
     * Path of the PDF for the current design, names and coach. When any of
     * them changes (admin edits a name), the PDF is drawn again.
     */
    public function absolutePdfPath(Certificate $certificate): ?string
    {
        $data = $this->pdfData($certificate);
        $relative = $this->pdfRelativePath($certificate, $data);

        if ($certificate->pdf_path !== $relative || ! Storage::disk('public')->exists($relative)) {
            $old = $certificate->pdf_path;
            $this->writePdf($relative, $data);
            $certificate->update(['pdf_path' => $relative]);
            if ($old !== null && $old !== $relative) {
                Storage::disk('public')->delete($old);
            }
        }

        return Storage::disk('public')->path($relative);
    }

    private function generatePdf(Certificate $certificate): string
    {
        $data = $this->pdfData($certificate);
        $relative = $this->pdfRelativePath($certificate, $data);
        $this->writePdf($relative, $data);

        return $relative;
    }

    /**
     * @return array{recipient: string, coach: ?string, date: string, code: string, national: ?string, digital: ?string}
     */
    private function pdfData(Certificate $certificate): array
    {
        $issued = ($certificate->issued_at ?? now())->copy()->locale('fr');

        return [
            'recipient' => (string) $certificate->recipient_name,
            'coach' => $this->coachName($certificate),
            'date' => $issued->translatedFormat('j F Y'),
            'code' => (string) $certificate->code,
            'national' => AppSetting::get(self::NATIONAL_KEY),
            'digital' => AppSetting::get(self::DIGITAL_KEY),
        ];
    }

    /** The coach who approved the final level, or the disciple's coach. */
    private function coachName(Certificate $certificate): ?string
    {
        $name = $certificate->quizAttempt?->coach?->name;
        if ($name) {
            return $name;
        }

        return CoachDiscipleRelationship::query()
            ->where('disciple_id', $certificate->user_id)
            ->latest('started_at')
            ->with('coach')
            ->first()?->coach?->name;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function pdfRelativePath(Certificate $certificate, array $data): string
    {
        $hash = substr(md5(self::DESIGN_VERSION.'|'.json_encode($data)), 0, 8);

        return 'certificates/'.$certificate->user_id.'/'.$certificate->code.'-'.$hash.'.pdf';
    }

    /**
     * @param  array{recipient: string, coach: ?string, date: string, code: string, national: ?string, digital: ?string}  $data
     */
    private function writePdf(string $relative, array $data): void
    {
        try {
            $jpeg = (new CertificateRenderer)->render($data);
            $pdf = SimplePdf::imagePageA4($jpeg, CertificateRenderer::WIDTH, CertificateRenderer::HEIGHT);
        } catch (\Throwable $e) {
            // GD or FreeType missing on the server: never block the download,
            // fall back to a plain text certificate and log why.
            report($e);
            $pdf = $this->plainPdf($data);
        }
        Storage::disk('public')->put($relative, $pdf);
    }

    /**
     * @param  array{recipient: string, coach: ?string, date: string, code: string, national: ?string, digital: ?string}  $data
     */
    private function plainPdf(array $data): string
    {
        $lines = [
            ['text' => 'Campus pour Christ au Burundi - DiscipleCoach', 'x' => 250, 'y' => 520, 'size' => 12],
            ['text' => "Certificat d'accomplissement", 'x' => 270, 'y' => 470, 'size' => 22],
            ['text' => 'Ce certificat est decerne a', 'x' => 335, 'y' => 420, 'size' => 12],
            ['text' => $data['recipient'], 'x' => 290, 'y' => 380, 'size' => 22],
            ['text' => 'pour avoir acheve les cinq niveaux du parcours DiscipleCoach', 'x' => 220, 'y' => 320, 'size' => 12],
        ];
        if ($data['coach']) {
            $lines[] = ['text' => 'accompagne(e) par son coach '.$data['coach'], 'x' => 260, 'y' => 300, 'size' => 12];
        }
        $lines[] = ['text' => 'Delivre le '.$data['date'].'  -  N. '.$data['code'], 'x' => 260, 'y' => 240, 'size' => 11];
        $lines[] = ['text' => ($data['digital'] ?? '').'  Coordinateur de la Strategie Digitale', 'x' => 60, 'y' => 120, 'size' => 10];
        $lines[] = ['text' => ($data['national'] ?? '').'  Directeur National', 'x' => 520, 'y' => 120, 'size' => 10];

        return SimplePdf::landscapeA4($lines);
    }
}

final class CacheKeyCertificate
{
    public static function meta(int|string $userId): string
    {
        return 'user:v1:'.$userId.':certificate';
    }
}
