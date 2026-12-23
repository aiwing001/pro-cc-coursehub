<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Chapter;
use App\Models\Course;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class CoachCourseStoreTest extends TestCase
{
    use RefreshDatabase;

    private const ERROR_MESSAGE = 'コースの作成中にエラーが発生しました。もう一度お試しください。';

    private User $coach;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->coach = User::factory()->coach()->create();
        $this->category = Category::factory()->create();
        Storage::fake('public');
    }

    public function test_draft_saves_course_fields_and_authenticated_owner_and_redirects_with_success(): void
    {
        $otherUser = User::factory()->coach()->create();
        $payload = $this->payload([
            'user_id' => $otherUser->id,
            'slug' => 'ignored-slug',
            'published_at' => '2000-01-01 00:00:00',
        ]);

        $this->submit($payload)
            ->assertRedirect(route('coach.courses.index'))
            ->assertSessionHas('success', 'コースを作成しました。')
            ->assertSessionHasNoErrors();

        $this->assertDatabaseCount('courses', 1);
        $this->assertDatabaseHas('courses', [
            'user_id' => $this->coach->id,
            'category_id' => $this->category->id,
            'title' => $payload['title'],
            'description' => $payload['description'],
            'difficulty' => 'intermediate',
            'status' => 'draft',
            'slug' => 'laravel-basics',
            'image_path' => null,
            'published_at' => null,
        ]);
        $this->assertDatabaseCount('course_tag', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_published_course_gets_publication_time_after_initial_chapter_is_created(): void
    {
        $this->travelTo(now()->startOfSecond());
        $observedCreation = false;
        Event::listen('eloquent.creating: '.Chapter::class, function (Chapter $chapter) use (&$observedCreation) {
            $observedCreation = true;
            $this->assertNull(Course::findOrFail($chapter->course_id)->published_at);
        });

        $this->submit($this->payload(['status' => 'published']))->assertSessionHasNoErrors();

        $this->assertTrue($observedCreation);
        $course = Course::sole();
        $this->assertSame('published', $course->status);
        $this->assertTrue($course->published_at->equalTo(now()));
    }

    public function test_initial_chapter_is_created_with_default_title_and_order(): void
    {
        $this->submit($this->payload())->assertSessionHasNoErrors();

        $this->assertDatabaseCount('chapters', 1);
        $this->assertDatabaseHas('chapters', [
            'course_id' => Course::sole()->id,
            'title' => 'はじめに',
            'order' => 1,
        ]);
    }

    public function test_image_is_saved_on_public_disk_with_current_filename_format(): void
    {
        $image = UploadedFile::fake()->image('cover.jpeg');
        $before = time();

        $this->submit($this->payload(['image' => $image]))->assertSessionHasNoErrors();

        $after = time();
        $path = Course::sole()->image_path;
        $this->assertMatchesRegularExpression('/^courses\/(\d+)_[a-zA-Z0-9]{10}\.jpeg$/', $path);
        $timestamp = (int) explode('_', basename($path))[0];
        $this->assertGreaterThanOrEqual($before, $timestamp);
        $this->assertLessThanOrEqual($after, $timestamp);
        Storage::disk('public')->assertExists($path);
        $this->assertSame(file_get_contents($image->getRealPath()), Storage::disk('public')->get($path));
    }

    public function test_existing_tags_are_attached(): void
    {
        $tags = Tag::factory()->count(2)->create();

        $this->submit($this->payload(['tags' => $tags->modelKeys()]))->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing($tags->modelKeys(), Course::sole()->tags()->pluck('tags.id')->all());
        $this->assertDatabaseCount('tags', 2);
        $this->assertDatabaseCount('course_tag', 2);
    }

    #[DataProvider('invalidInputProvider')]
    public function test_validation_failure_returns_generic_error_restores_input_and_logs(array $invalid): void
    {
        Log::spy();
        $payload = $this->payload($invalid);

        $response = $this->submit($payload);

        $this->assertGenericFailure($response);
        $response->assertSessionHasInput('description', fn ($value) => $value === $payload['description']);
        $this->assertSame(['error'], session('errors')->getBag('default')->keys());
        $this->assertLoggedFailure($payload);
        $this->assertNoCreationSideEffects();
    }

    public static function invalidInputProvider(): array
    {
        return [
            'required title' => [['title' => null]],
            'title type' => [['title' => ['invalid']]],
            'title length' => [['title' => str_repeat('a', 256)]],
            'required category' => [['category_id' => null]],
            'unknown category' => [['category_id' => 999999]],
            'required description' => [['description' => null]],
            'description type' => [['description' => ['invalid']]],
            'required difficulty' => [['difficulty' => null]],
            'unknown difficulty' => [['difficulty' => 'expert']],
            'required status' => [['status' => null]],
            'archived status' => [['status' => 'archived']],
            'tags type' => [['tags' => 'invalid']],
            'unknown tag' => [['tags' => [999999]]],
            'new tags type' => [['new_tags' => ['invalid']]],
        ];
    }

    public function test_json_validation_failure_still_redirects_with_generic_session_error_and_logs(): void
    {
        Log::spy();
        $payload = $this->payload(['title' => null]);

        $response = $this->actingAs($this->coach)
            ->from(route('coach.courses.create'))
            ->postJson(route('coach.courses.store'), $payload);

        $this->assertGenericFailure($response);
        $response->assertSessionHasInput('description', $payload['description']);
        $this->assertSame(['error'], session('errors')->getBag('default')->keys());
        $this->assertLoggedFailure($payload);
        $this->assertNoCreationSideEffects();
    }

    public function test_invalid_image_is_rejected_before_upload(): void
    {
        Log::spy();
        $payload = $this->payload(['image' => UploadedFile::fake()->create('cover.txt', 10, 'text/plain')]);

        $this->assertGenericFailure($this->submit($payload));

        $this->assertLoggedFailure($payload);
        $this->assertNoCreationSideEffects();
    }

    public function test_image_larger_than_two_megabytes_is_rejected(): void
    {
        $payload = $this->payload(['image' => UploadedFile::fake()->image('cover.png')->size(2049)]);

        $this->assertGenericFailure($this->submit($payload));

        $this->assertNoCreationSideEffects();
    }

    public function test_maximum_title_and_image_size_and_nullable_tags_are_accepted(): void
    {
        $payload = $this->payload([
            'title' => str_repeat('a', 255),
            'image' => UploadedFile::fake()->image('cover.png')->size(2048),
            'tags' => null,
            'new_tags' => null,
        ]);

        $this->submit($payload)->assertSessionHasNoErrors();

        $course = Course::sole();
        $this->assertSame($payload['title'], $course->title);
        Storage::disk('public')->assertExists($course->image_path);
        $this->assertDatabaseCount('course_tag', 0);
    }

    public function test_same_coach_duplicate_title_returns_title_error_before_upload(): void
    {
        Course::factory()->draft()->create([
            'user_id' => $this->coach->id,
            'category_id' => $this->category->id,
            'title' => 'Laravel Basics',
        ]);
        Log::spy();

        $this->submit($this->payload(['image' => UploadedFile::fake()->image('cover.jpg')]))
            ->assertRedirect(route('coach.courses.create'))
            ->assertSessionHasErrors(['title' => '同じタイトルのコースが既に存在します。'])
            ->assertSessionHasInput('title', 'Laravel Basics');

        Log::shouldNotHaveReceived('error');
        $this->assertDatabaseCount('courses', 1);
        $this->assertDatabaseCount('chapters', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_other_coach_same_title_is_allowed_and_slug_collisions_are_skipped_globally(): void
    {
        $otherCoach = User::factory()->coach()->create();
        foreach (['laravel-basics', 'laravel-basics-1'] as $slug) {
            Course::factory()->draft()->create([
                'user_id' => $otherCoach->id,
                'category_id' => $this->category->id,
                'title' => 'Laravel Basics',
                'slug' => $slug,
            ]);
        }

        $this->submit($this->payload())->assertSessionHasNoErrors();

        $this->assertDatabaseCount('courses', 3);
        $this->assertDatabaseHas('courses', ['user_id' => $this->coach->id, 'slug' => 'laravel-basics-2']);
    }

    public function test_empty_slug_falls_back_to_course_and_real_timestamp(): void
    {
        $before = time();

        $this->submit($this->payload(['title' => '!!!']))->assertSessionHasNoErrors();

        $after = time();
        $slug = Course::sole()->slug;
        $this->assertMatchesRegularExpression('/^course-\d+$/', $slug);
        $timestamp = (int) substr($slug, strlen('course-'));
        $this->assertGreaterThanOrEqual($before, $timestamp);
        $this->assertLessThanOrEqual($after, $timestamp);
    }

    #[DataProvider('uploadFailureProvider')]
    public function test_upload_false_and_exception_keep_distinct_errors(bool $throws): void
    {
        $fakeDisk = Storage::disk('public');
        $disk = Mockery::mock(FilesystemAdapter::class);
        $expectation = $disk->shouldReceive('putFileAs')->once();
        if ($throws) {
            $expectation->andThrow(new RuntimeException('upload failed'));
        } else {
            $expectation->andReturn(false);
        }
        Storage::set('public', $disk);
        Log::spy();
        $payload = $this->payload(['image' => UploadedFile::fake()->image('cover.jpg')]);

        $response = $this->submit($payload);

        if ($throws) {
            $this->assertGenericFailure($response);
            $this->assertLoggedFailure($payload, 'upload failed');
        } else {
            $response->assertRedirect(route('coach.courses.create'))
                ->assertSessionHasErrors(['image' => '画像のアップロードに失敗しました。']);
            Log::shouldNotHaveReceived('error');
        }
        $response->assertSessionHasInput('title', $payload['title']);
        $this->assertDatabaseCount('courses', 0);
        $this->assertDatabaseCount('chapters', 0);
        $this->assertDatabaseCount('tags', 0);
        $this->assertDatabaseCount('course_tag', 0);
        $this->assertSame([], $fakeDisk->allFiles());
    }

    public static function uploadFailureProvider(): array
    {
        return ['false result' => [false], 'exception' => [true]];
    }

    public function test_existing_and_new_tags_are_merged_by_slug_without_duplicates_or_empty_or_zero_names(): void
    {
        $existing = Tag::factory()->create(['name' => 'Laravel', 'slug' => 'laravel']);
        $payload = $this->payload([
            'tags' => [(string) $existing->id, (string) $existing->id],
            'new_tags' => ' Laravel, laravel, PHP, PHP, , 0, ',
        ]);

        $this->submit($payload)->assertSessionHasNoErrors();

        $php = Tag::where('slug', 'php')->sole();
        $this->assertDatabaseCount('tags', 2);
        $this->assertDatabaseCount('course_tag', 2);
        $this->assertSame('Laravel', $existing->fresh()->name);
        $this->assertEqualsCanonicalizing(
            [$existing->id, $php->id],
            Course::sole()->tags()->pluck('tags.id')->all()
        );
    }

    public function test_zero_only_new_tags_is_ignored(): void
    {
        $this->submit($this->payload(['new_tags' => '0']))->assertSessionHasNoErrors();

        $this->assertDatabaseCount('tags', 0);
        $this->assertDatabaseCount('course_tag', 0);
    }

    #[DataProvider('partialFailureProvider')]
    public function test_later_failure_keeps_previously_saved_image_and_records(string $stage): void
    {
        // Fail on the second tag so the first firstOrCreate() has completed its savepoint.
        $event = match ($stage) {
            'tag' => 'eloquent.creating: '.Tag::class,
            'chapter' => 'eloquent.creating: '.Chapter::class,
            'publication' => 'eloquent.updating: '.Course::class,
        };
        Event::listen($event, function ($model) use ($stage) {
            if ($stage === 'tag' && $model->name !== 'Laravel') {
                return;
            }

            throw new RuntimeException($stage.' failed');
        });
        Log::spy();
        $payload = $this->payload([
            'status' => 'published',
            'image' => UploadedFile::fake()->image('cover.jpg'),
            'new_tags' => $stage === 'tag' ? 'PHP, Laravel' : 'PHP',
        ]);

        $response = $this->submit($payload);

        $this->assertGenericFailure($response);
        $response->assertSessionHasInput('title', $payload['title']);
        $this->assertLoggedFailure($payload, $stage.' failed');
        $this->assertDatabaseCount('courses', 1);
        $course = Course::sole();
        $this->assertSame('published', $course->status);
        $this->assertNull($course->published_at);
        Storage::disk('public')->assertExists($course->image_path);
        $this->assertDatabaseHas('tags', ['name' => 'PHP', 'slug' => 'php']);
        $this->assertDatabaseMissing('tags', ['slug' => 'laravel']);
        $this->assertDatabaseCount('course_tag', $stage === 'tag' ? 0 : 1);
        $this->assertDatabaseCount('chapters', $stage === 'publication' ? 1 : 0);
    }

    public static function partialFailureProvider(): array
    {
        return ['tag creation' => ['tag'], 'chapter creation' => ['chapter'], 'publication update' => ['publication']];
    }

    #[DataProvider('unauthorizedRoleProvider')]
    public function test_unauthorized_post_is_rejected_without_side_effects(?string $role): void
    {
        Log::spy();
        if ($role !== null) {
            $this->actingAs(User::factory()->create(['role' => $role]));
        }

        $response = $this->post(route('coach.courses.store'), $this->payload([
            'image' => UploadedFile::fake()->image('cover.jpg'),
            'new_tags' => 'PHP',
        ]));

        if ($role === null) {
            $response->assertRedirect(route('login'));
        } else {
            $response->assertForbidden();
        }
        Log::shouldNotHaveReceived('error');
        $this->assertNoCreationSideEffects();
    }

    public static function unauthorizedRoleProvider(): array
    {
        return ['guest' => [null], 'student' => ['student'], 'admin' => ['admin']];
    }

    private function payload(array $overrides = []): array
    {
        return array_replace([
            'title' => 'Laravel Basics',
            'category_id' => $this->category->id,
            'description' => 'コース作成の動作を固定する説明文です。',
            'difficulty' => 'intermediate',
            'status' => 'draft',
        ], $overrides);
    }

    private function submit(array $payload): TestResponse
    {
        return $this->actingAs($this->coach)
            ->from(route('coach.courses.create'))
            ->post(route('coach.courses.store'), $payload);
    }

    private function assertGenericFailure(TestResponse $response): void
    {
        $response->assertRedirect(route('coach.courses.create'))
            ->assertSessionHasErrors(['error' => self::ERROR_MESSAGE]);
    }

    private function assertLoggedFailure(array $payload, ?string $exceptionMessage = null): void
    {
        unset($payload['image']);
        Log::shouldHaveReceived('error')->once()->withArgs(function ($message, $context) use ($payload, $exceptionMessage) {
            return str_starts_with($message, 'コース作成エラー: ')
                && ($exceptionMessage === null || $message === 'コース作成エラー: '.$exceptionMessage)
                && $context['user_id'] === $this->coach->id
                && $context['request_data'] === $payload
                && is_string($context['trace'])
                && $context['trace'] !== '';
        });
    }

    private function assertNoCreationSideEffects(): void
    {
        $this->assertDatabaseCount('courses', 0);
        $this->assertDatabaseCount('chapters', 0);
        $this->assertDatabaseCount('tags', 0);
        $this->assertDatabaseCount('course_tag', 0);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }
}
