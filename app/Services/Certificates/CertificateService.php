<?php

namespace App\Services\Certificates;

use App\Enums\ContentStatus;
use App\Enums\LevelProgressStatus;
use App\Models\AppSetting;
use App\Models\Certificate;
use App\Models\CoachDiscipleRelationship;
use App\Models\Level;
use App\Models\LevelProgress;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\Cache\UserCacheService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Two certificates, both based on the last part of the curriculum
 * ("Faire des disciples", Niveau 1 to 5):
 *
 * - multiplier: "Formation de disciples multiplicateurs", once Niveau 4
 *   (Leadership) and every level before it are approved.
 * - trainer: "Formation des formateurs", once the last level (Niveau 5) and
 *   every level before it are approved. Says the person can coach others.
 */
class CertificateService
{
    public const MULTIPLIER = 'multiplier';

    public const TRAINER = 'trainer';

    /** Display order in the app. */
    public const TYPES = [self::MULTIPLIER, self::TRAINER];

    /** Admin settings: names printed under the two signatures. */
    public const NATIONAL_KEY = 'certificate.national_coordinator';

    public const DIGITAL_KEY = 'certificate.digital_coordinator';

    /** Bump when the drawing or the text changes, so old PDFs are redrawn. */
    private const DESIGN_VERSION = 5;

    /** @var Collection<int, Level>|null */
    private ?Collection $levelsCache = null;

    public function __construct(private readonly UserCacheService $userCache) {}

    /**
     * Called when a coach approves a level: issues any certificate the
     * disciple has just earned.
     */
    public function issueIfEligible(User $user, QuizAttempt $attempt, Level $level): void
    {
        if (! $attempt->advancement_approved) {
            return;
        }

        foreach (self::TYPES as $type) {
            if ((int) $this->targetLevel($type)?->id === (int) $level->id) {
                $this->issue($user, $type, $attempt);
            }
        }
    }

    /**
     * Certificates the user has earned, issuing any that are missing (for
     * people who finished a level before this rule existed).
     *
     * @return list<array<string, mixed>>
     */
    public function listForUser(User $user): array
    {
        /** @var list<array<string, mixed>> $list */
        $list = $this->userCache->remember(
            CacheKeyCertificate::meta($user->id),
            function () use ($user) {
                $out = [];
                foreach (self::TYPES as $type) {
                    if (! $this->isEligible($user, $type)) {
                        continue;
                    }
                    $certificate = $this->issue($user, $type, null);
                    $out[] = $this->meta($certificate);
                }

                return $out;
            },
            600,
        );

        return $list;
    }

    /** The earned certificate of [$type], or null when not earned yet. */
    public function findForUser(User $user, string $type): ?Certificate
    {
        if (! in_array($type, self::TYPES, true) || ! $this->isEligible($user, $type)) {
            return null;
        }

        return $this->issue($user, $type, null);
    }

    /** True when the target level of [$type] and every level before it are approved. */
    public function isEligible(User $user, string $type): bool
    {
        $target = $this->targetLevel($type);
        if ($target === null) {
            return false;
        }

        $levelIds = $this->publishedLevels()
            ->filter(fn (Level $l) => (int) $l->order <= (int) $target->order)
            ->pluck('id');

        $approved = LevelProgress::query()
            ->where('user_id', $user->id)
            ->whereIn('level_id', $levelIds)
            ->where('status', LevelProgressStatus::Approved)
            ->count();

        return $approved >= $levelIds->count();
    }

    /**
     * Path of the PDF for the current design, names and coach. When any of
     * them changes (admin edits a name), the PDF is drawn again.
     */
    public function absolutePdfPath(Certificate $certificate): string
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

    private function issue(User $user, string $type, ?QuizAttempt $attempt): Certificate
    {
        $existing = Certificate::query()->where('user_id', $user->id)->where('type', $type)->first();
        if ($existing !== null) {
            return $existing;
        }

        $target = $this->targetLevel($type);
        $attempt ??= QuizAttempt::query()
            ->where('user_id', $user->id)
            ->where('level_id', $target?->id)
            ->where('advancement_approved', true)
            ->latest('id')
            ->first();

        $prefix = $type === self::MULTIPLIER ? 'DM' : 'DF';
        $certificate = Certificate::query()->create([
            'user_id' => $user->id,
            'type' => $type,
            'code' => $prefix.'-'.strtoupper(Str::random(4)).'-'.$user->id.'-'.now()->format('Ymd'),
            'recipient_name' => $user->name ?: ($user->email ?? 'Disciple'),
            'issued_at' => now(),
            'level_id' => $target?->id,
            'quiz_attempt_id' => $attempt?->id,
        ]);

        $this->userCache->forget(CacheKeyCertificate::meta($user->id));

        return $certificate;
    }

    /**
     * @return array<string, mixed>
     */
    private function meta(Certificate $certificate): array
    {
        return [
            'id' => $certificate->id,
            'type' => $certificate->type,
            'title' => $this->title($certificate->type),
            'code' => $certificate->code,
            'recipient_name' => $certificate->recipient_name,
            'issued_at' => $certificate->issued_at?->toIso8601String(),
            'download_url' => '/api/v1/me/certificates/'.$certificate->type.'/download',
        ];
    }

    private function title(string $type): string
    {
        return $type === self::MULTIPLIER
            ? 'Formation de disciples multiplicateurs'
            : 'Formation des formateurs';
    }

    /**
     * Level that earns [$type]: in the last part, the second-to-last level
     * (Leadership) for "multiplier" and the last one for "trainer".
     */
    private function targetLevel(string $type): ?Level
    {
        $levels = $this->publishedLevels();
        $lastPart = $levels->max('part');
        $partLevels = $levels->where('part', $lastPart)->values();
        $count = $partLevels->count();

        return match ($type) {
            self::TRAINER => $partLevels->last(),
            self::MULTIPLIER => $count >= 2 ? $partLevels->get($count - 2) : null,
            default => null,
        };
    }

    /**
     * Short names of the last part's levels up to [$target]:
     * "Niveau 3 : Avancée" -> "Avancée".
     *
     * @return list<string>
     */
    private function levelNames(Level $target): array
    {
        $names = [];
        foreach ($this->publishedLevels()->where('part', $target->part) as $level) {
            if ((int) $level->order > (int) $target->order) {
                break;
            }
            $title = (string) ($level->translationFor('fr')?->title ?? '');
            $name = preg_replace('/^\s*Niveau\s*\d+\s*:\s*/iu', '', $title) ?? $title;
            $name = trim(preg_replace('/\s*\([^)]*\)\s*$/u', '', $name) ?? $name);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }

    /**
     * @return Collection<int, Level>
     */
    private function publishedLevels(): Collection
    {
        return $this->levelsCache ??= Level::query()
            ->where('status', ContentStatus::Published)
            ->orderBy('order')
            ->with('translations')
            ->get();
    }

    /**
     * @return array{eyebrow: string, title: string, brief: string, recipient: string, coach: ?string, date: string, code: string, national: ?string, digital: ?string}
     */
    private function pdfData(Certificate $certificate): array
    {
        $issued = ($certificate->issued_at ?? now())->copy()->locale('fr');
        $coach = $this->coachName($certificate);
        $by = $coach ? ', accompagné(e) par son coach '.$coach : '';

        if ($certificate->type === self::MULTIPLIER) {
            $target = $this->targetLevel(self::MULTIPLIER);
            $names = $target ? $this->levelNames($target) : [];
            if ($names === []) {
                $names = ['Fondation', 'Intermédiaire', 'Avancée', 'Leadership'];
            }
            $brief = 'pour avoir suivi avec succès la formation de disciples multiplicateurs DiscipleCoach'.$by
                .', à travers les niveaux '.self::joinFr($names)
                .'. Il/elle est équipé(e) pour vivre en disciple de Jésus-Christ et pour faire d\'autres disciples.';
        } else {
            $brief = 'pour avoir terminé avec succès la Formation des formateurs DiscipleCoach'.$by
                .'. Il/elle est désormais apte à accompagner d\'autres disciples en tant que coach.';
        }

        return [
            'eyebrow' => 'CERTIFICAT DE FORMATION',
            'title' => $certificate->type === self::MULTIPLIER ? 'Disciple multiplicateur' : 'Formation des formateurs',
            'brief' => $brief,
            'recipient' => (string) $certificate->recipient_name,
            'coach' => $coach,
            'date' => $issued->translatedFormat('j F Y'),
            'code' => (string) $certificate->code,
            'national' => AppSetting::get(self::NATIONAL_KEY),
            'digital' => AppSetting::get(self::DIGITAL_KEY),
        ];
    }

    /** The coach who approved the level, or the disciple's coach. */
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
     * @param  array{eyebrow: string, title: string, brief: string, recipient: string, coach: ?string, date: string, code: string, national: ?string, digital: ?string}  $data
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
     * @param  array{eyebrow: string, title: string, brief: string, recipient: string, coach: ?string, date: string, code: string, national: ?string, digital: ?string}  $data
     */
    private function plainPdf(array $data): string
    {
        $lines = [
            ['text' => 'Campus pour Christ au Burundi - DiscipleCoach', 'x' => 250, 'y' => 520, 'size' => 12],
            ['text' => $data['title'], 'x' => 270, 'y' => 470, 'size' => 22],
            ['text' => 'Ce certificat est decerne a', 'x' => 335, 'y' => 420, 'size' => 12],
            ['text' => $data['recipient'], 'x' => 290, 'y' => 380, 'size' => 22],
        ];
        // Simple word wrap of the brief, about 95 characters a line.
        $y = 330;
        foreach (explode("\n", wordwrap($data['brief'], 95)) as $line) {
            $lines[] = ['text' => $line, 'x' => 90, 'y' => $y, 'size' => 11];
            $y -= 18;
        }
        $lines[] = ['text' => 'Delivre le '.$data['date'].'  -  N. '.$data['code'], 'x' => 260, 'y' => 200, 'size' => 11];
        $lines[] = ['text' => ($data['digital'] ?? '').'  Coordinateur de la Strategie Digitale', 'x' => 60, 'y' => 110, 'size' => 10];
        $lines[] = ['text' => ($data['national'] ?? '').'  Directeur National', 'x' => 520, 'y' => 110, 'size' => 10];

        return SimplePdf::landscapeA4($lines);
    }

    /** "a, b et c" */
    private static function joinFr(array $items): string
    {
        $items = array_values($items);
        if (count($items) <= 1) {
            return $items[0] ?? '';
        }
        $last = array_pop($items);

        return implode(', ', $items).' et '.$last;
    }
}

final class CacheKeyCertificate
{
    public static function meta(int|string $userId): string
    {
        return 'user:v2:'.$userId.':certificates';
    }
}
