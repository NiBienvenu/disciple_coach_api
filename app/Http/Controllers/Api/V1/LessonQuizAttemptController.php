<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\PreferredLanguage;
use App\Http\Controllers\Controller;
use App\Http\Responses\ApiResponse;
use App\Models\Lesson;
use App\Models\LessonPage;
use App\Models\LessonQuizAttempt;
use App\Models\User;
use App\Policies\QuizAttemptPolicy;
use App\Services\Progress\LessonQuizService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Answers to the end-of-lesson questions, graded right away (pass mark 80 %). */
class LessonQuizAttemptController extends Controller
{
    public function __construct(
        private readonly LessonQuizService $quizzes,
        private readonly QuizAttemptPolicy $policy,
    ) {}

    public function store(Request $request, Lesson $lesson): JsonResponse
    {
        $data = $request->validate([
            'answers' => ['required', 'array', 'min:1'],
            'answers.*.page_id' => ['required', 'integer'],
            'answers.*.selected_index' => ['required', 'integer', 'min:0'],
        ]);
        $user = $request->user();
        $attempt = $this->quizzes->submit($user, $lesson, $data['answers']);

        // Graded right away: nothing for the coach to approve per lesson.
        return ApiResponse::success($this->payload($request, $attempt), status: 201);
    }

    public function mine(Request $request): JsonResponse
    {
        return ApiResponse::success($this->quizzes->attemptsFor($request->user(), $this->language($request)));
    }

    public function forDisciple(Request $request, User $user): JsonResponse
    {
        if (! $this->policy->viewDisciple($request->user(), $user)) {
            throw new AuthorizationException('You can only view answers of your assigned disciples.');
        }

        return ApiResponse::success($this->quizzes->attemptsFor($user, $this->language($request), forCoach: true));
    }

    /** @return array<string, mixed> */
    private function payload(Request $request, LessonQuizAttempt $attempt): array
    {
        $attempt->loadMissing('lesson:id,level_id,code,order');
        $pages = LessonPage::query()
            ->where('lesson_id', $attempt->lesson_id)
            ->where('kind', LessonPage::KIND_QUESTION)
            ->with('translations')
            ->get()
            ->keyBy('id');

        return $this->quizzes->payload($attempt, $pages, $this->language($request));
    }

    private function language(Request $request): string
    {
        return PreferredLanguage::resolve($request->query('lang'))->value;
    }
}
