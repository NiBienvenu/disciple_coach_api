<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The disciple's answers to a lesson's questions, graded by the app.
 * At the pass mark or above the attempt is `approved` and the next lesson
 * opens; under it the attempt is `failed` and the disciple answers again.
 * The coach only approves at the end of a level (the level quiz).
 */
class LessonQuizAttempt extends Model
{
    public const APPROVED = 'approved';

    /** Under the pass mark: the disciple answers the questions again. */
    public const FAILED = 'failed';

    /** Same pass mark as the level quizzes. */
    public const PASS_PERCENT = Quiz::DEFAULT_PASS_PERCENT;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'user_id',
        'lesson_id',
        'coach_id',
        'relationship_id',
        'status',
        'score',
        'answers',
        'feedback',
        'submitted_at',
        'decided_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'score' => 'float',
            'answers' => 'array',
            'submitted_at' => 'datetime',
            'decided_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }

    public function isApproved(): bool
    {
        return $this->status === self::APPROVED;
    }

    /** True when [score] (0..1) reaches the pass mark. */
    public static function isPassing(float $score): bool
    {
        return round($score * 100, 2) >= self::PASS_PERCENT;
    }
}
