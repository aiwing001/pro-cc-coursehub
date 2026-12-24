<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CourseAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_view_courses_with_any_status(): void
    {
        $admin = User::factory()->admin()->create();
        $category = Category::factory()->create(['slug' => 'authorization-test']);

        foreach (['published', 'draft', 'archived'] as $status) {
            $course = Course::factory()->create([
                'category_id' => $category->id,
                'status' => $status,
            ]);

            $response = $this->actingAs($admin)->get("/courses/{$course->id}");

            $response->assertStatus(200);
        }
    }

    public function test_coach_can_view_own_courses_with_any_status(): void
    {
        $coach = User::factory()->coach()->create();
        $category = Category::factory()->create(['slug' => 'authorization-test']);

        foreach (['published', 'draft', 'archived'] as $status) {
            $course = Course::factory()->create([
                'user_id' => $coach->id,
                'category_id' => $category->id,
                'status' => $status,
            ]);

            $response = $this->actingAs($coach)->get("/courses/{$course->id}");

            $response->assertStatus(200);
        }
    }

    public function test_student_can_view_another_users_published_course(): void
    {
        $student = User::factory()->student()->create();
        $course = Course::factory()->published()->create();

        $response = $this->actingAs($student)->get("/courses/{$course->id}");

        $response->assertStatus(200);
    }

    public function test_student_cannot_view_another_users_draft_course(): void
    {
        $student = User::factory()->student()->create();
        $course = Course::factory()->draft()->create();

        $response = $this->actingAs($student)->get("/courses/{$course->id}");

        $response->assertStatus(403);
    }

    public function test_student_cannot_view_another_users_archived_course(): void
    {
        $student = User::factory()->student()->create();
        $course = Course::factory()->archived()->create();

        $response = $this->actingAs($student)->get("/courses/{$course->id}");

        $response->assertStatus(403);
    }
}
