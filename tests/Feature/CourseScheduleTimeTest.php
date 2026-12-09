<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Course;
use App\Models\User;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Jam mulai (schedule_time) dan jam selesai (schedule_end_time) kursus harus utuh
 * saat disimpan dan saat formulir edit disimpan kembali.
 */
class CourseScheduleTimeTest extends TestCase
{
    private User $admin;

    private Category $category;

    private User $instructor;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::where('role', 'admin')->first();
        $this->category = Category::first();
        $this->instructor = User::where('role', 'instructor')->first() ?: $this->admin;
        $this->actingAs($this->admin);
    }

    private function payload(array $extra = []): array
    {
        return array_merge([
            'title' => 'Kursus Jadwal '.Str::random(6),
            'category_id' => $this->category->id,
            'instructor_id' => $this->instructor->id,
            'level' => 'Menengah',
            'course_type' => 'in-class',
            'target_audience_type' => 'umum',
            'price' => 0,
            'duration_hours' => 8,
        ], $extra);
    }

    private function makeCourse(array $extra = []): Course
    {
        $payload = $this->payload($extra);
        $this->post('/admin/courses', $payload)->assertSessionHasNoErrors();

        return Course::where('title', $payload['title'])->firstOrFail();
    }

    public function test_range_is_saved_on_create_and_update(): void
    {
        $course = $this->makeCourse(['schedule_time' => '08:30', 'schedule_end_time' => '15:30']);
        $this->assertSame('08:30', $course->schedule_time);
        $this->assertSame('15:30', $course->schedule_end_time);

        $this->post("/admin/courses/{$course->id}", $this->payload([
            'title' => $course->title,
            'schedule_time' => '09:00',
            'schedule_end_time' => '16:00',
        ]))->assertSessionHasNoErrors();

        $course->refresh();
        $this->assertSame('09:00', $course->schedule_time);
        $this->assertSame('16:00', $course->schedule_end_time);
    }

    public function test_one_hour_schedule_and_start_only_schedule_still_work(): void
    {
        $oneHour = $this->makeCourse(['schedule_time' => '09:00', 'schedule_end_time' => '10:00']);
        $this->assertSame(['09:00', '10:00'], [$oneHour->schedule_time, $oneHour->schedule_end_time]);

        $startOnly = $this->makeCourse(['schedule_time' => '13:15']);
        $this->assertSame('13:15', $startOnly->schedule_time);
        $this->assertNull($startOnly->schedule_end_time);

        $none = $this->makeCourse();
        $this->assertNull($none->schedule_time);
        $this->assertNull($none->schedule_end_time);
    }

    public function test_edit_form_shows_both_times_and_resaving_keeps_them_intact(): void
    {
        $course = $this->makeCourse(['schedule_time' => '08:30', 'schedule_end_time' => '15:30']);

        $html = $this->get("/admin/courses/{$course->id}/edit")->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/name="schedule_time"\s+value="08:30"/', $html);
        $this->assertMatchesRegularExpression('/name="schedule_end_time"\s+value="15:30"/', $html);

        // Simulasikan penyimpanan ulang formulir dengan nilai persis seperti yang ditampilkan.
        preg_match('/name="schedule_time"\s+value="([^"]*)"/', $html, $s);
        preg_match('/name="schedule_end_time"\s+value="([^"]*)"/', $html, $e);
        $this->post("/admin/courses/{$course->id}", $this->payload([
            'title' => $course->title,
            'schedule_time' => $s[1],
            'schedule_end_time' => $e[1],
        ]))->assertSessionHasNoErrors();

        $course->refresh();
        $this->assertSame(['08:30', '15:30'], [$course->schedule_time, $course->schedule_end_time]);
    }

    public function test_invalid_ranges_are_rejected_without_changing_data(): void
    {
        $course = $this->makeCourse(['schedule_time' => '08:30', 'schedule_end_time' => '15:30']);

        $this->post("/admin/courses/{$course->id}", $this->payload([
            'title' => $course->title,
            'schedule_time' => '15:30',
            'schedule_end_time' => '08:30',
        ]))->assertSessionHasErrors('schedule_end_time');

        $this->post("/admin/courses/{$course->id}", $this->payload([
            'title' => $course->title,
            'schedule_time' => '',
            'schedule_end_time' => '10:00',
        ]))->assertSessionHasErrors('schedule_time');

        $course->refresh();
        $this->assertSame(['08:30', '15:30'], [$course->schedule_time, $course->schedule_end_time]);
    }
}
