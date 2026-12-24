<?php

namespace Tests\Feature;

use App\Models\Enrollment;
use App\Models\Option;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuizSubmissionTest extends TestCase
{
    use RefreshDatabase;

    private User $student;
    private Quiz $quiz;

    protected function setUp(): void
    {
        parent::setUp();

        $this->student = User::factory()->student()->create();
        $this->quiz = Quiz::factory()->create();

        Enrollment::factory()->for($this->student, 'user')
            ->for($this->quiz->lesson->chapter->course)->create(['status' => 'active']);
    }

    public function test_all_correct_answers_produce_a_score_of_100(): void
    {
        $answers = $this->createQuestionsWithCorrectAnswers();

        $this->submitAndAssertScore(['answers' => $answers], 100);
    }

    public function test_unanswered_questions_are_scored_as_incorrect(): void
    {
        $answers = $this->createQuestionsWithCorrectAnswers();
        unset($answers[1]['option_id']);
        unset($answers[2]);

        $this->submitAndAssertScore(['answers' => $answers], 33);
    }

    public function test_all_unanswered_questions_produce_a_score_of_zero(): void
    {
        $answers = $this->createQuestionsWithCorrectAnswers();

        foreach ($answers as &$answer) {
            unset($answer['option_id']);
        }
        unset($answer);

        $this->submitAndAssertScore(['answers' => $answers], 0);
        $this->submitAndAssertScore([], 0);
    }

    public function test_quiz_with_no_questions_produces_a_score_of_zero(): void
    {
        $this->submitAndAssertScore([], 0);
    }

    private function createQuestionsWithCorrectAnswers(): array
    {
        $answers = [];
        $questions = Question::factory()->count(3)->for($this->quiz)->create();

        foreach ($questions as $question) {
            $option = Option::factory()->correct()->for($question)->create();
            Option::factory()->for($question)->create();
            $answers[] = [
                'question_id' => $question->id,
                'option_id' => $option->id,
            ];
        }

        return $answers;
    }

    private function submitAndAssertScore(array $payload, int $expectedScore): void
    {
        $course = $this->quiz->lesson->chapter->course;
        $submissionCount = $this->quiz->submissions()->count();

        $response = $this->actingAs($this->student)->post(
            route('courses.quizzes.submit', [$course, $this->quiz]),
            $payload
        );

        $response->assertStatus(302);
        $response->assertRedirect(route('courses.quizzes.result', [$course, $this->quiz]));

        $this->assertSame($submissionCount + 1, $this->quiz->submissions()->count());
        $submission = $this->quiz->submissions()->latest('id')->firstOrFail();
        $this->assertSame($this->student->id, $submission->user_id);
        $this->assertSame($expectedScore, $submission->score);
    }
}
