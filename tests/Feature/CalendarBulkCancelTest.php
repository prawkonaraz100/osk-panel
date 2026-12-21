<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarDrivingLessonService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarBulkCancelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_bulk_cancel_releases_claims_and_persists_reason_for_every_lesson(): void
    {
        $f = $this->fixture();
        $a = $this->lesson($f, '2027-01-15T10:00:00+01:00');
        $b = $this->lesson($f, '2027-01-15T12:00:00+01:00');
        $body = $this->payload([$a, $b], 'Zmiana organizacyjna');
        $response = $this->withSession(['auth_session_id' => $f['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-cancel', $body);
        $response->assertOk()->assertJsonPath('count', 2)->assertJsonCount(2, 'cancelled');
        $ids = [$a['id'], $b['id']];
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', $ids)->where('status', 'cancelled')->count());
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', $ids)->where('cancellation_reason', 'Zmiana organizacyjna')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->whereIn('claim_owner_id', $ids)->count());
    }

    public function test_bulk_cancel_is_atomic_when_a_lesson_version_is_stale(): void
    {
        $f = $this->fixture();
        $a = $this->lesson($f, '2027-01-15T10:00:00+01:00');
        $b = $this->lesson($f, '2027-01-15T12:00:00+01:00');
        DB::table('training_sessions')->where('id', $b['id'])->increment('version');
        $response = $this->withSession(['auth_session_id' => $f['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson('/api/v1/calendar/driving-lessons/bulk-cancel', $this->payload([$a, $b], 'Odwołanie dnia'));
        $response->assertStatus(409);
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$a['id'], $b['id']])->where('status', 'planned')->count());
        $this->assertSame(4, DB::table('calendar_resource_claims')->whereIn('claim_owner_id', [$a['id'], $b['id']])->count());
    }

    public function test_bulk_cancel_replay_is_idempotent(): void
    {
        $f = $this->fixture();
        $a = $this->lesson($f, '2027-01-15T10:00:00+01:00');
        $b = $this->lesson($f, '2027-01-15T12:00:00+01:00');
        $key = (string) Str::uuid7();
        $body = $this->payload([$a, $b], 'Zmiana organizacyjna');
        $first = $this->withSession(['auth_session_id' => $f['actor']['session_id']])->withHeader('Idempotency-Key', $key)->postJson('/api/v1/calendar/driving-lessons/bulk-cancel', $body);
        $first->assertOk();
        $again = $this->withSession(['auth_session_id' => $f['actor']['session_id']])->withHeader('Idempotency-Key', $key)->postJson('/api/v1/calendar/driving-lessons/bulk-cancel', $body);
        $again->assertOk()->assertExactJson($first->json());
        $this->assertSame(2, DB::table('training_sessions')->whereIn('id', [$a['id'], $b['id']])->where('version', 2)->count());
    }

    private function fixture(): array
    {
        $actor = FoundationSchema::actor();
        foreach (['calendar.view', 'calendar.manage.organization', 'students.view', 'students.create', 'courses.view', 'courses.create', 'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'bulk.cancel.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Anna', 'last_name' => 'Instruktorka', 'staff_type_codes' => ['Instructor'], 'category_ids' => [], 'location_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Marek', 'last_name' => 'Kursant', 'birth_date' => '1999-05-17', 'no_pesel' => true,
        ], (string) Str::uuid7());
        $course = app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic', 'driving_category_code' => 'B', 'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-09-11T08:00:00+02:00', 'declared_theory_minutes' => 0, 'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0, 'recognized_external_practical_minutes' => 0, 'lead_instructor_id' => $instructor['id'], 'location_id' => null,
        ], (string) Str::uuid7());

        return compact('actor', 'instructor', 'student', 'course');
    }

    private function lesson(array $f, string $start): array
    {
        $end = date('Y-m-d\\TH:i:sP', strtotime($start) + 3600);

        return app(CalendarDrivingLessonService::class)->create($f['actor']['session_id'], [
            'course_enrollment_id' => $f['course']['id'], 'starts_at' => $start, 'ends_at' => $end, 'instructor_id' => $f['instructor']['id'],
        ], (string) Str::uuid7());
    }

    private function payload(array $lessons, string $reason): array
    {
        return ['reason' => $reason, 'updates' => array_map(static fn (array $lesson): array => [
            'training_session_id' => $lesson['id'], 'version' => $lesson['version'],
        ], $lessons)];
    }
}
