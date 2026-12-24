<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Course;
use App\Models\Enrollment;
use App\Models\Lesson;
use App\Models\Option;
use App\Models\Question;
use App\Models\Quiz;
use App\Models\Submission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class QuizRetakeTest extends TestCase
{
    use RefreshDatabase;

    private User $student;
    private Course $course;
    private Quiz $quiz;
    private Enrollment $enrollment;
    private array $correctAnswers;
    private array $incorrectAnswers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->student = User::factory()->student()->create();
        $this->course = Course::factory()->published()->create();
        $chapter = Chapter::factory()->for($this->course)->create();
        $lesson = Lesson::factory()->for($chapter)->create();
        $this->quiz = Quiz::factory()->for($lesson)->create(['passing_score' => 50]);
        $this->enrollment = Enrollment::factory()->for($this->student, 'user')
            ->for($this->course)->create();

        $this->correctAnswers = [];
        $this->incorrectAnswers = [];

        foreach ([1, 2] as $order) {
            $question = Question::factory()->for($this->quiz)->create(['order' => $order]);
            $correctOption = Option::factory()->correct()->for($question)->create();
            $incorrectOption = Option::factory()->for($question)->create(['is_correct' => false]);

            $this->correctAnswers[] = ['question_id' => $question->id, 'option_id' => $correctOption->id];
            $this->incorrectAnswers[] = ['question_id' => $question->id, 'option_id' => $incorrectOption->id];
        }

        $this->actingAs($this->student);
    }

    public function test_first_attempt_saves_submission(): void
    {
        $this->get(route('courses.quizzes.show', [$this->course, $this->quiz]))->assertOk();

        $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
            'answers' => $this->correctAnswers,
        ])->assertRedirect(route('courses.quizzes.result', [$this->course, $this->quiz]));

        $this->assertDatabaseCount('submissions', 1);
        $this->assertDatabaseHas('submissions', [
            'user_id' => $this->student->id,
            'quiz_id' => $this->quiz->id,
            'score' => 100,
        ]);
        $submission = $this->quiz->submissions()->sole();
        $normalizeAnswers = function (array $answers): array {
            return array_map(function (array $answer): array {
                ksort($answer);

                return $answer;
            }, $answers);
        };
        $this->assertSame(
            $normalizeAnswers($this->correctAnswers),
            $normalizeAnswers($submission->answers)
        );
        $this->assertNotNull($submission->submitted_at);
    }

    public function test_active_student_cannot_submit_to_draft_course(): void
    {
        $this->course->update(['status' => 'draft']);

        $response = $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
            'answers' => $this->correctAnswers,
        ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('submissions', 0);
    }

    public function test_active_student_cannot_submit_to_archived_course(): void
    {
        $this->course->update(['status' => 'archived']);

        $response = $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
            'answers' => $this->correctAnswers,
        ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('submissions', 0);
    }

    public function test_failed_student_can_retake_multiple_times(): void
    {
        foreach ([1, 2, 3] as $attemptCount) {
            $this->get(route('courses.quizzes.show', [$this->course, $this->quiz]))->assertOk();
            $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
                'answers' => $this->incorrectAnswers,
            ])->assertRedirect(route('courses.quizzes.result', [$this->course, $this->quiz]));

            $this->assertDatabaseCount('submissions', $attemptCount);
        }

        $this->assertSame([0, 0, 0], $this->quiz->submissions()->orderBy('id')->pluck('score')->all());
    }

    public function test_passed_student_is_redirected_to_result(): void
    {
        $this->createSubmission(['score' => 100]);

        $this->get(route('courses.quizzes.show', [$this->course, $this->quiz]))
            ->assertRedirect(route('courses.quizzes.result', [$this->course, $this->quiz]));
    }

    public function test_direct_post_after_passing_is_forbidden_without_new_submission(): void
    {
        $this->createSubmission(['score' => 100]);
        // 最新結果が不合格でも、過去に合格していれば提出不可。
        $this->createSubmission(['score' => 0, 'submitted_at' => '2026-11-21 12:00:00']);

        $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
            'answers' => $this->correctAnswers,
        ])->assertForbidden();

        $this->assertDatabaseCount('submissions', 2);
    }

    public function test_history_is_displayed_by_submission_time_then_id_descending(): void
    {
        $older = $this->createSubmission(['score' => 10, 'submitted_at' => '2026-11-19 12:00:00']);
        $sameTimeLowerId = $this->createSubmission(['score' => 20]);
        $sameTimeHigherId = $this->createSubmission(['score' => 30]);
        // ID最大の古い履歴を作り、日時がIDより優先されることを確認。
        $oldest = $this->createSubmission(['score' => 40, 'submitted_at' => '2026-11-18 12:00:00']);

        $this->get(route('courses.quizzes.result', [$this->course, $this->quiz]))
            ->assertOk()
            ->assertViewHas('submissions', function ($submissions) use ($sameTimeHigherId, $sameTimeLowerId, $older, $oldest) {
                return $submissions->modelKeys() === [
                    $sameTimeHigherId->id, $sameTimeLowerId->id, $older->id, $oldest->id,
                ];
            })
            ->assertViewHas('submission', fn ($submission) => $submission->is($sameTimeHigherId))
            ->assertSeeInOrder(['受験履歴', '30%', '20%', '10%', '40%'])
            ->assertSee('2026/11/20 12:00:00')
            ->assertSee('2026/11/19 12:00:00');
    }

    public function test_retake_button_is_hidden_when_any_attempt_has_passed(): void
    {
        $this->createSubmission(['score' => 100]);
        $this->createSubmission(['score' => 0, 'submitted_at' => '2026-11-21 12:00:00']);

        $this->get(route('courses.quizzes.result', [$this->course, $this->quiz]))
            ->assertOk()
            ->assertViewHas('hasPassed', true)
            ->assertDontSee('再受験する')
            ->assertSee('この小テストは合格済みのため、再受験できません。')
            ->assertSeeInOrder(['受験履歴', '0%', '不合格', '100%', '合格']);
    }

    public function test_retake_button_is_visible_when_all_attempts_have_failed(): void
    {
        $this->createSubmission(['score' => 0]);
        $this->createSubmission(['score' => 40]);

        $this->get(route('courses.quizzes.result', [$this->course, $this->quiz]))
            ->assertOk()
            ->assertViewHas('hasPassed', false)
            ->assertSee('再受験する')
            ->assertSee(route('courses.quizzes.show', [$this->course, $this->quiz]), false)
            ->assertDontSee('この小テストは合格済みのため、再受験できません。');
    }

    public function test_score_equal_to_passing_score_is_treated_as_passed(): void
    {
        $answers = [$this->correctAnswers[0], $this->incorrectAnswers[1]];
        $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
            'answers' => $answers,
        ])->assertRedirect(route('courses.quizzes.result', [$this->course, $this->quiz]));

        $this->assertDatabaseHas('submissions', ['quiz_id' => $this->quiz->id, 'score' => 50]);
        $this->get(route('courses.quizzes.result', [$this->course, $this->quiz]))
            ->assertOk()->assertViewHas('hasPassed', true)->assertDontSee('再受験する');
        $this->get(route('courses.quizzes.show', [$this->course, $this->quiz]))
            ->assertRedirect(route('courses.quizzes.result', [$this->course, $this->quiz]));
        $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
            'answers' => $this->correctAnswers,
        ])->assertForbidden();
        $this->assertDatabaseCount('submissions', 1);
    }

    public function test_other_users_and_other_quizzes_history_is_excluded(): void
    {
        $ownSubmission = $this->createSubmission(['score' => 10]);
        $this->createSubmission([
            'user_id' => User::factory()->student()->create()->id,
            'score' => 99,
            'submitted_at' => '2026-11-22 12:00:00',
        ]);
        $this->createSubmission([
            'quiz_id' => Quiz::factory()->create()->id,
            'score' => 88,
            'submitted_at' => '2026-11-23 12:00:00',
        ]);

        $this->get(route('courses.quizzes.result', [$this->course, $this->quiz]))
            ->assertOk()
            ->assertViewHas('submissions', fn ($submissions) => $submissions->modelKeys() === [$ownSubmission->id])
            ->assertViewHas('submission', fn ($submission) => $submission->is($ownSubmission))
            ->assertViewHas('hasPassed', false)
            ->assertDontSee('99%')->assertDontSee('88%')
            ->assertDontSee('2026/11/22 12:00:00')->assertDontSee('2026/11/23 12:00:00');

        $this->get(route('courses.quizzes.show', [$this->course, $this->quiz]))->assertOk();
        $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
            'answers' => $this->incorrectAnswers,
        ])->assertRedirect(route('courses.quizzes.result', [$this->course, $this->quiz]));
        $this->assertDatabaseCount('submissions', 4);
    }

    public function test_quiz_from_another_course_returns_404_for_get_and_403_for_post(): void
    {
        $otherCourse = Course::factory()->published()->create();
        Enrollment::factory()->for($this->student, 'user')->for($otherCourse)->create();
        $this->createSubmission();

        $this->get(route('courses.quizzes.show', [$otherCourse, $this->quiz]))->assertNotFound();
        $this->get(route('courses.quizzes.result', [$otherCourse, $this->quiz]))->assertNotFound();
        $this->post(route('courses.quizzes.submit', [$otherCourse, $this->quiz]), [
            'answers' => $this->correctAnswers,
        ])->assertForbidden();
        $this->assertDatabaseCount('submissions', 1);
    }

    public function test_unenrolled_student_cannot_submit(): void
    {
        $this->actingAs(User::factory()->student()->create())
            ->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
                'answers' => $this->correctAnswers,
            ])->assertForbidden();

        $this->assertDatabaseCount('submissions', 0);
    }

    public function test_student_with_inactive_enrollment_cannot_submit(): void
    {
        foreach (['completed', 'cancelled'] as $status) {
            $this->enrollment->update(['status' => $status]);
            $this->post(route('courses.quizzes.submit', [$this->course, $this->quiz]), [
                'answers' => $this->correctAnswers,
            ])->assertForbidden();
            $this->assertDatabaseCount('submissions', 0);
        }
    }

    public function test_result_without_history_returns_404(): void
    {
        $this->get(route('courses.quizzes.result', [$this->course, $this->quiz]))->assertNotFound();
    }

    private function createSubmission(array $attributes = []): Submission
    {
        return Submission::factory()->for($this->student, 'user')->for($this->quiz)->create(array_merge([
            'score' => 0,
            'submitted_at' => '2026-11-20 12:00:00',
            'answers' => $this->incorrectAnswers,
        ], $attributes));
    }
}
