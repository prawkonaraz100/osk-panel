<?php

namespace Tests\Feature;

use App\Modules\StudentsCourses\StudentCaseTimeline;
use App\Modules\StudentsCourses\StudentService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class StudentCaseTimelineTimezoneTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_case_timeline_returns_the_active_organizations_iana_timezone_without_cross_tenant_leakage(): void
    {
        $first = $this->actorWithTimezone('America/Los_Angeles');
        $second = $this->actorWithTimezone('Pacific/Auckland');

        $firstTimeline = app(StudentCaseTimeline::class)->read($first['session_id'], $first['student_id'], null);
        $secondTimeline = app(StudentCaseTimeline::class)->read($second['session_id'], $second['student_id'], null);

        self::assertSame('America/Los_Angeles', $firstTimeline['organization_timezone']);
        self::assertSame('Pacific/Auckland', $secondTimeline['organization_timezone']);
    }

    /** @return array{session_id:string,student_id:string} */
    private function actorWithTimezone(string $timezone): array
    {
        $actor = FoundationSchema::actor();
        foreach (['students.create', 'students.view', 'courses.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => $timezone]);

        $student = app(StudentService::class)->create(
            $actor['session_id'],
            [
                'first_name' => 'Alicja',
                'last_name' => 'Testowa',
                'pesel' => null,
                'no_pesel' => true,
                'birth_date' => '1990-05-17',
            ],
            (string) Str::uuid7(),
        );

        return ['session_id' => $actor['session_id'], 'student_id' => $student['id']];
    }
}
