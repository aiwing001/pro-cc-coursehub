<?php

namespace Tests\Feature;

use App\Models\Chapter;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\LessonProgress;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseProgressTest extends TestCase
{
    use RefreshDatabase;

    public function test_progress_is_100_when_all_published_lessons_are_completed(): void
    {
        $student = User::factory()->student()->create();
        $course = Course::factory()->create();
        $chapters = Chapter::factory()->count(2)->for($course)->create();

        foreach ($chapters as $chapter) {
            $lessons = Lesson::factory()->count(5)->for($chapter)->create();

            foreach ($lessons as $lesson) {
                LessonProgress::factory()->create([
                    'user_id' => $student->id,
                    'lesson_id' => $lesson->id,
                ]);
            }
        }

        Lesson::factory()->unpublished()->for($chapters->first())->create();

        $this->assertSame(100, $course->getProgressRate($student->id));
    }

    public function test_progress_counts_only_completed_published_lessons_for_the_student(): void
    {
        $student = User::factory()->student()->create();
        $otherStudent = User::factory()->student()->create();
        $course = Course::factory()->create();
        $chapter = Chapter::factory()->for($course)->create();
        $lessons = Lesson::factory()->count(3)->for($chapter)->create();
        $unpublishedLesson = Lesson::factory()->unpublished()->for($chapter)->create();

        LessonProgress::factory()->create([
            'user_id' => $student->id,
            'lesson_id' => $lessons[0]->id,
        ]);
        LessonProgress::factory()->inProgress()->create([
            'user_id' => $student->id,
            'lesson_id' => $lessons[1]->id,
        ]);
        LessonProgress::factory()->create([
            'user_id' => $student->id,
            'lesson_id' => $unpublishedLesson->id,
        ]);
        LessonProgress::factory()->create([
            'user_id' => $otherStudent->id,
            'lesson_id' => $lessons[2]->id,
        ]);

        $this->assertSame(33, $course->getProgressRate($student->id));
    }

    public function test_progress_is_zero_when_the_course_has_no_lessons(): void
    {
        $student = User::factory()->student()->create();
        $course = Course::factory()->create();
        Chapter::factory()->for($course)->create();

        $this->assertSame(0, $course->getProgressRate($student->id));
    }
}
