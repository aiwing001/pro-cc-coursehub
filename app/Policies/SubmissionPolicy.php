<?php

namespace App\Policies;

use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Quiz;
use App\Models\User;

class SubmissionPolicy
{
    public function submit(User $user, Quiz $quiz, Course $course): bool
    {
        if ($user->role !== 'student' || $course->status !== 'published') {
            return false;
        }

        if (! $quiz->lesson()->whereHas('chapter', function ($query) use ($course) {
            $query->where('course_id', $course->id);
        })->exists()) {
            return false;
        }

        if (! Enrollment::where('user_id', $user->id)
            ->where('course_id', $course->id)
            ->where('status', 'active')
            ->exists()) {
            return false;
        }

        return ! $quiz->submissions()
            ->where('user_id', $user->id)
            ->where('score', '>=', $quiz->passing_score)
            ->exists();
    }
}
