<?php

namespace App\Services\Progress;

use App\Models\Lesson;
use App\Models\LessonPage;
use App\Models\LessonQuizAttempt;
use App\Models\User;
use App\Services\Cache\UserCacheService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Answers to the questions at the end of a lesson, graded right away.
 * At the pass mark (80 %) the lesson is completed and the next one opens.
 * Under it the disciple answers again, without being shown the right
 * answers. The coach does not approve lessons: only the level quiz.
 */
class LessonQuizService
{
    public function __construct(
        private readonly LevelProgressionService $progression,
        private readonly UserCacheService $userCache,
    ) {}

    /**
     * @param  array<int, array{page_id: int, selected_index: int}>  $answers
     */
    public function submit(User $user, Lesson $lesson, array $answers): LessonQuizAttempt
    {
        $lesson->loadMissing('level');
        if (! $this->progression->isLevelAccessible($user, $lesson->level)) {
            throw new AuthorizationException('This level is locked.');
        }
        $this->progression->assertLessonOpen($user, $lesson);

        $questions = $this->questions($lesson);
        if ($questions->isEmpty()) {
            throw ValidationException::withMessages(['answers' => ['This lesson has no questions.']]);
        }

        $chosen = [];
        foreach ($answers as $row) {
            $chosen[(int) $row['page_id']] = (int) $row['selected_index'];
        }
        if (array_diff($questions->keys()->all(), array_keys($chosen)) !== []) {
            throw ValidationException::withMessages(['answers' => ['Answer every question of the lesson.']]);
        }

        $existing = LessonQuizAttempt::query()
            ->where('user_id', $user->id)
            ->where('lesson_id', $lesson->id)
            ->first();
        if ($existing?->isApproved()) {
            // Already approved: nothing to send again.
            return $existing;
        }

        $graded = [];
        foreach ($questions as $page) {
            $selected = $chosen[$page->id];
            $graded[] = [
                'page_id' => $page->id,
                'selected_index' => $selected,
                'correct_index' => (int) $page->correct_index,
                'is_correct' => $selected === (int) $page->correct_index,
            ];
        }
        $correct = count(array_filter($graded, fn ($g) => $g['is_correct']));
        $score = round($correct / count($graded), 4);
        $passed = LessonQuizAttempt::isPassing($score);
        $relationship = $this->progression->activeRelationshipForDisciple($user);

        $attempt = DB::transaction(function () use ($user, $lesson, $graded, $score, $passed, $relationship) {
            $attempt = LessonQuizAttempt::query()->updateOrCreate(
                ['user_id' => $user->id, 'lesson_id' => $lesson->id],
                [
                    'coach_id' => $relationship?->coach_id,
                    'relationship_id' => $relationship?->id,
                    'status' => $passed ? LessonQuizAttempt::APPROVED : LessonQuizAttempt::FAILED,
                    'score' => $score,
                    'answers' => $graded,
                    'feedback' => null,
                    'submitted_at' => now(),
                    'decided_at' => now(),
                ],
            );
            if ($passed) {
                $this->progression->completeLesson($user, $lesson);
            } else {
                $this->userCache->forgetProgressRelated($user->id);
            }

            return $attempt;
        });

        return $attempt->fresh();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function attemptsFor(User $disciple, string $language, bool $forCoach = false): array
    {
        $attempts = LessonQuizAttempt::query()
            ->where('user_id', $disciple->id)
            ->with('lesson:id,level_id,code,order')
            ->orderByDesc('submitted_at')
            ->get();

        $pages = LessonPage::query()
            ->whereIn('lesson_id', $attempts->pluck('lesson_id'))
            ->where('kind', LessonPage::KIND_QUESTION)
            ->with('translations')
            ->get()
            ->keyBy('id');

        return $attempts->map(fn (LessonQuizAttempt $a) => $this->payload($a, $pages, $language, $forCoach))->all();
    }

    /**
     * The disciple never gets the right answers or which answers were wrong,
     * so a retake is a real try. The coach sees everything.
     *
     * @param  Collection<int, LessonPage>  $pages
     * @return array<string, mixed>
     */
    public function payload(LessonQuizAttempt $attempt, Collection $pages, string $language, bool $forCoach = false): array
    {
        return [
            'id' => $attempt->id,
            'lesson_id' => $attempt->lesson_id,
            'level_id' => $attempt->lesson?->level_id,
            'status' => $attempt->status,
            'score' => $attempt->score,
            'feedback' => $attempt->feedback,
            'submitted_at' => $attempt->submitted_at?->toIso8601String(),
            'decided_at' => $attempt->decided_at?->toIso8601String(),
            'pass_percent' => LessonQuizAttempt::PASS_PERCENT,
            'correct_count' => count(array_filter($attempt->answers ?? [], fn ($a) => $a['is_correct'] ?? false)),
            'total' => count($attempt->answers ?? []),
            'answers' => array_map(function (array $answer) use ($pages, $language, $forCoach) {
                $t = $pages->get($answer['page_id'])?->translationFor($language);
                $row = $forCoach
                    ? $answer
                    : ['page_id' => $answer['page_id'], 'selected_index' => $answer['selected_index']];

                return [
                    ...$row,
                    'prompt' => $t?->title,
                    'choices' => $t?->choices ?? [],
                ];
            }, $attempt->answers ?? []),
        ];
    }

    /** @return Collection<int, LessonPage> question pages keyed by id */
    private function questions(Lesson $lesson): Collection
    {
        return LessonPage::query()
            ->where('lesson_id', $lesson->id)
            ->where('kind', LessonPage::KIND_QUESTION)
            ->orderBy('order')
            ->get()
            ->keyBy('id');
    }
}
