<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\AvailabilitySlotService;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\ResourcesCore\VehicleService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarResourceUtilizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_resource_utilization_clips_osk_local_dst_day_and_keeps_instructor_and_vehicle_denominators_separate(): void
    {
        $actor = FoundationSchema::actor();
        foreach (['calendar.view', 'calendar.manage.organization', 'calendar.resource_utilization.view', 'calendar.publish_student_slots', 'calendar.book_for_student', 'students.view', 'students.create', 'courses.view', 'courses.create', 'training_sessions.create'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'America/Los_Angeles']);

        $instructor = app(StaffService::class)->create($actor['session_id'], [
            'email' => 'utilization.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'first_name' => 'Jan',
            'last_name' => 'Obłożenie',
            'staff_type_codes' => ['Instructor'],
            'category_ids' => [],
            'location_ids' => [],
        ], (string) Str::uuid7());
        $vehicle = app(VehicleService::class)->create($actor['session_id'], [
            'registration_number' => 'UTL 1001',
            'make' => 'Toyota',
            'model' => 'Yaris',
            'category_ids' => [],
        ], (string) Str::uuid7());
        $student = app(StudentService::class)->create($actor['session_id'], [
            'first_name' => 'Anna',
            'last_name' => 'Testowa',
            'pesel' => '02070803628',
            'no_pesel' => false,
        ], (string) Str::uuid7());
        app(CourseEnrollmentService::class)->create($actor['session_id'], $student['id'], [
            'training_type' => 'basic',
            'driving_category_code' => 'B',
            'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
            'started_at' => '2026-03-01T08:00:00-08:00',
            'declared_theory_minutes' => 0,
            'declared_practical_minutes' => 0,
            'recognized_external_theory_minutes' => 0,
            'recognized_external_practical_minutes' => 0,
            'lead_instructor_id' => $instructor['id'],
            'location_id' => null,
        ], (string) Str::uuid7());
        $slots = app(AvailabilitySlotService::class);

        $crossMidnight = $slots->create($actor['session_id'], [
            'instructor_id' => $instructor['id'],
            'vehicle_id' => null,
            'starts_at' => '2026-03-07T23:30:00-08:00',
            'ends_at' => '2026-03-08T00:30:00-08:00',
        ], (string) Str::uuid7());
        $springForward = $slots->create($actor['session_id'], [
            'instructor_id' => $instructor['id'],
            'vehicle_id' => $vehicle['id'],
            'starts_at' => '2026-03-08T01:30:00-08:00',
            'ends_at' => '2026-03-08T03:30:00-07:00',
        ], (string) Str::uuid7());
        $booked = $slots->create($actor['session_id'], [
            'instructor_id' => $instructor['id'],
            'vehicle_id' => $vehicle['id'],
            'starts_at' => '2026-03-08T10:00:00-07:00',
            'ends_at' => '2026-03-08T11:30:00-07:00',
        ], (string) Str::uuid7());
        $slots->book($actor['session_id'], $booked['id'], $student['id'], (string) Str::uuid7(), '"v1"');
        $cancelled = $slots->create($actor['session_id'], [
            'instructor_id' => $instructor['id'],
            'vehicle_id' => $vehicle['id'],
            'starts_at' => '2026-03-08T12:00:00-07:00',
            'ends_at' => '2026-03-08T13:00:00-07:00',
        ], (string) Str::uuid7());
        $slots->cancel($actor['session_id'], $cancelled['id'], 'operator_error', (string) Str::uuid7(), '"v1"');

        $response = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-03-08&to=2026-03-08');

        $response->assertOk()
            ->assertJsonPath('timezone', 'America/Los_Angeles')
            ->assertJsonPath('period.inclusive_days', 1)
            ->assertJsonPath('totals.instructors.booked_minutes', 90)
            ->assertJsonPath('totals.instructors.available_minutes', 90)
            ->assertJsonPath('totals.instructors.eligible_minutes', 180)
            ->assertJsonPath('totals.instructors.occupancy_percent', 50)
            ->assertJsonPath('totals.instructors.booked_slots', 1)
            ->assertJsonPath('totals.instructors.available_slots', 2)
            ->assertJsonPath('totals.vehicles.booked_minutes', 90)
            ->assertJsonPath('totals.vehicles.available_minutes', 60)
            ->assertJsonPath('totals.vehicles.eligible_minutes', 150)
            ->assertJsonPath('totals.vehicles.occupancy_percent', 60)
            ->assertJsonPath('resources.vehicles.0.label', 'Toyota Yaris · UTL1001')
            ->assertJsonPath('resources.instructors.0.days.0.date', '2026-03-08')
            ->assertJsonPath('resources.instructors.0.days.0.available_minutes', 90);

        $payload = $response->getContent();
        $this->assertIsString($payload);
        $this->assertStringNotContainsString($student['id'], $payload);
        $this->assertStringNotContainsString('Anna', $payload);
        $this->assertStringNotContainsString($springForward['id'], $payload);
        $this->assertStringNotContainsString($crossMidnight['id'], $payload);
        $this->assertStringNotContainsString($cancelled['id'], $payload);

        $otherTenant = FoundationSchema::actor();
        FoundationSchema::grant($otherTenant['membership_id'], 'calendar.view', ['organization']);
        FoundationSchema::grant($otherTenant['membership_id'], 'calendar.resource_utilization.view', ['organization']);
        $this->withSession(['auth_session_id' => $otherTenant['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-03-08&to=2026-03-08')
            ->assertOk()
            ->assertJsonPath('totals.instructors.state', 'no_comparison_basis')
            ->assertJsonPath('totals.vehicles.state', 'no_comparison_basis')
            ->assertJsonCount(0, 'resources.instructors')
            ->assertJsonCount(0, 'resources.vehicles');
    }

    public function test_resource_utilization_is_tenant_scoped_and_requires_existing_calendar_visibility(): void
    {
        $actor = FoundationSchema::actor();
        FoundationSchema::grant($actor['membership_id'], 'calendar.view', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'calendar.resource_utilization.view', ['organization']);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization/access')
            ->assertOk()
            ->assertJsonPath('can_view', true);
        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-09-14&to=2026-09-20')
            ->assertOk()
            ->assertJsonPath('totals.instructors.state', 'no_comparison_basis')
            ->assertJsonPath('totals.vehicles.state', 'no_comparison_basis');

        $withoutGrant = FoundationSchema::actor();
        FoundationSchema::grant($withoutGrant['membership_id'], 'calendar.view', ['organization']);
        $this->withSession(['auth_session_id' => $withoutGrant['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization/access')
            ->assertOk()
            ->assertJsonPath('can_view', false);
        $this->withSession(['auth_session_id' => $withoutGrant['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-09-14&to=2026-09-20')
            ->assertForbidden();

        $withoutCalendar = FoundationSchema::actor();
        FoundationSchema::grant($withoutCalendar['membership_id'], 'calendar.resource_utilization.view', ['organization']);
        $this->withSession(['auth_session_id' => $withoutCalendar['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization/access')
            ->assertForbidden();

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-02-15&to=2026-03-17')
            ->assertOk()
            ->assertJsonPath('period.inclusive_days', 31);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-02-31&to=2026-03-01')
            ->assertUnprocessable();

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-09-14&to=2026-10-15')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-09-20&to=2026-09-14')
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['to']);
    }

    public function test_location_and_resource_type_filters_are_applied_without_exposing_booking_identity(): void
    {
        $actor = FoundationSchema::actor();
        FoundationSchema::grant($actor['membership_id'], 'calendar.view', ['organization']);
        FoundationSchema::grant($actor['membership_id'], 'calendar.resource_utilization.view', ['organization']);
        $response = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-09-14&to=2026-09-20&resource_type=vehicle&location_id='.Str::uuid());
        $response->assertOk()
            ->assertJsonCount(0, 'resources.instructors')
            ->assertJsonCount(0, 'resources.vehicles')
            ->assertJsonPath('totals.vehicles.state', 'no_comparison_basis');

        $this->withSession(['auth_session_id' => $actor['session_id']])
            ->getJson('/api/v1/calendar/resource-utilization?from=2026-09-14&to=2026-09-20&unknown=true')
            ->assertUnprocessable();
    }
}
