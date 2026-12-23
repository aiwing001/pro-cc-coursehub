<?php

namespace App\Http\Controllers;

use App\Models\Course;
use App\Models\Option;
use App\Models\Quiz;
use App\Models\Submission;
use Illuminate\Http\Request;

class QuizController extends Controller
{
    public function show(Course $course, Quiz $quiz)
    {
        $this->authorize('view', $course);

        abort_unless($quiz->lesson()->whereHas('chapter', function ($query) use ($course) {
            $query->where('course_id', $course->id);
        })->exists(), 404);

        $user = auth()->user();

        if ($user->role === 'student' && $quiz->submissions()
            ->where('user_id', $user->id)
            ->where('score', '>=', $quiz->passing_score)
            ->exists()) {
            return redirect()->route('courses.quizzes.result', [$course, $quiz]);
        }

        $quiz->load('questions.options');

        return view('quizzes.show', compact('course', 'quiz'));
    }

    public function submit(Request $request, Course $course, Quiz $quiz)
    {
        $this->authorize('submit', [Submission::class, $quiz, $course]);

        $answers = $request->input('answers', []);

        $correctCount = 0;
        foreach ($quiz->questions as $question) {
            $userAnswer = collect($answers)->firstWhere('question_id', $question->id);
            $selectedOption = Option::find($userAnswer['option_id'] ?? null);
            if ($selectedOption && $selectedOption->is_correct) {
                $correctCount++;
            }
        }

        $questionCount = $quiz->questions->count();
        $score = $questionCount > 0 ? (int) round($correctCount / $questionCount * 100) : 0;

        $submission = Submission::create([
            'user_id' => auth()->id(),
            'quiz_id' => $quiz->id,
            'score' => $score,
            'answers' => $answers,
            'submitted_at' => now(),
        ]);

        return redirect()->route('courses.quizzes.result', [$course, $quiz]);
    }

    public function result(Course $course, Quiz $quiz)
    {
        $this->authorize('view', $course);

        abort_unless($quiz->lesson()->whereHas('chapter', function ($query) use ($course) {
            $query->where('course_id', $course->id);
        })->exists(), 404);

        $submissions = $quiz->submissions()
            ->where('user_id', auth()->id())
            ->orderByDesc('submitted_at')
            ->orderByDesc('id')
            ->get();

        $submission = $submissions->first();

        abort_if($submission === null, 404);

        $hasPassed = $submissions->contains(function ($submission) use ($quiz) {
            return $submission->score >= $quiz->passing_score;
        });

        $quiz->load('questions.options');

        return view('quizzes.result', compact('course', 'quiz', 'submission', 'submissions', 'hasPassed'));
    }
}
