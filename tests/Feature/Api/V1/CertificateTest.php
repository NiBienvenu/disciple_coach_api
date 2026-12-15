<?php

namespace Tests\Feature\Api\V1;

use App\Enums\ContentStatus;
use App\Models\Certificate;
use App\Enums\LevelProgressStatus;
use App\Models\Level;
use App\Models\LevelProgress;
use App\Models\Quiz;
use App\Models\QuizAttempt;
use App\Models\User;
use App\Services\Certificates\CertificateService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class CertificateTest extends TestCase
{
    use RefreshDatabase;

    /** Part 3 with 5 levels (orders 3..7), like the real curriculum. */
    private function makeLevels(): array
    {
        Level::query()->create(['slug' => 'track_connect', 'order' => 1, 'part' => 1, 'status' => ContentStatus::Published]);
        Level::query()->create(['slug' => 'track_build', 'order' => 2, 'part' => 2, 'status' => ContentStatus::Published]);
        $levels = [];
        for ($i = 1; $i <= 5; $i++) {
            $levels[$i] = Level::query()->create(['slug' => 'track_'.$i, 'order' => $i + 2, 'part' => 3, 'status' => ContentStatus::Published]);
        }

        return $levels;
    }

    private function approve(User $user, Level $level): QuizAttempt
    {
        LevelProgress::query()->updateOrCreate(
            ['user_id' => $user->id, 'level_id' => $level->id],
            ['status' => LevelProgressStatus::Approved],
        );
        $quiz = Quiz::query()->firstOrCreate(['level_id' => $level->id], ['status' => ContentStatus::Published]);

        return QuizAttempt::query()->create([
            'user_id' => $user->id,
            'level_id' => $level->id,
            'quiz_id' => $quiz->id,
            'score' => 1,
            'status' => 'approved',
            'mentor_status' => 'approved',
            'advancement_approved' => true,
            'advancement_approved_at' => now(),
            'submitted_at' => now(),
        ]);
    }

    public function test_multiplier_after_leadership_and_trainer_after_last_level(): void
    {
        $levels = $this->makeLevels();
        $disciple = User::factory()->create();
        $service = app(CertificateService::class);

        foreach (Level::query()->orderBy('order')->get() as $level) {
            if ((int) $level->order >= 6) {
                break;
            }
            $service->issueIfEligible($disciple, $this->approve($disciple, $level), $level);
        }
        // Up to "Niveau 3": no certificate yet.
        $this->assertSame(0, Certificate::query()->count());

        // Niveau 4 (Leadership): multiplier certificate.
        $service->issueIfEligible($disciple, $this->approve($disciple, $levels[4]), $levels[4]);
        $this->assertTrue(Certificate::query()->where('type', 'multiplier')->exists());
        $this->assertFalse(Certificate::query()->where('type', 'trainer')->exists());

        Sanctum::actingAs($disciple);
        $this->getJson('/api/v1/me/certificates')->assertOk()->assertJsonCount(1, 'data');
        $this->get('/api/v1/me/certificates/trainer/download')->assertNotFound();
        $this->get('/api/v1/me/certificates/multiplier/download')->assertOk();

        // Niveau 5: trainer certificate too.
        $service->issueIfEligible($disciple, $this->approve($disciple, $levels[5]), $levels[5]);
        $this->getJson('/api/v1/me/certificates')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.1.type', 'trainer');

        // Admin sets the signers: the next download draws a new PDF.
        $trainer = Certificate::query()->where('type', 'trainer')->firstOrFail();
        $this->get('/api/v1/me/certificates/trainer/download')->assertOk();
        $before = $trainer->fresh()->pdf_path;
        Role::findOrCreate('admin');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        Sanctum::actingAs($admin);
        $this->putJson('/api/v1/admin/certificate-settings', [
            'national_coordinator' => '  Jean National ',
            'digital_coordinator' => '',
        ])->assertOk()
            ->assertJsonPath('data.national_coordinator', 'Jean National')
            ->assertJsonPath('data.digital_coordinator', null);

        Sanctum::actingAs($disciple);
        $response = $this->get('/api/v1/me/certificates/trainer/download')->assertOk();
        $this->assertStringStartsWith('%PDF', file_get_contents($response->baseResponse->getFile()->getPathname()));
        $this->assertNotSame($before, $trainer->fresh()->pdf_path);
    }

    public function test_skipped_level_blocks_certificate(): void
    {
        $levels = $this->makeLevels();
        $disciple = User::factory()->create();
        // Only Leadership approved, earlier levels not: nothing issued.
        app(CertificateService::class)->issueIfEligible($disciple, $this->approve($disciple, $levels[4]), $levels[4]);
        $this->assertSame(0, Certificate::query()->count());
    }

    public function test_only_admin_can_edit_certificate_settings(): void
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);
        $this->putJson('/api/v1/admin/certificate-settings', ['national_coordinator' => 'X'])
            ->assertForbidden();
    }
}
