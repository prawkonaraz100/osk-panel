<?php

namespace Tests\Unit;

use App\Modules\SalesCrm\SalesOfficeSegmentCriteria;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class SalesOfficeSegmentCriteriaTest extends TestCase
{
    public function test_student_criteria_accept_typed_status_course_and_deadline_filters(): void
    {
        $criteria = new SalesOfficeSegmentCriteria;
        $courseId = '123e4567-e89b-42d3-a456-426614174000';

        $validated = $criteria->validate('student', [
            'status' => ['active', 'completed'],
            'stage' => 'practice',
            'course_id' => $courseId,
            'category' => 'B',
            'overdue' => true,
            'no_progress' => false,
            'next_due_before' => '2027-01-15T12:00:00+01:00',
        ]);

        self::assertSame(['active', 'completed'], $validated['status']);
        self::assertSame('practice', $validated['stage']);
        self::assertSame($courseId, $validated['course_id']);
        self::assertSame('B', $validated['category']);
        self::assertSame('2027-01-15T11:00:00+00:00', $validated['next_due_before']);
    }

    public function test_student_criteria_reject_unknown_or_untyped_values(): void
    {
        $criteria = new SalesOfficeSegmentCriteria;

        foreach ([
            ['raw_sql' => '1=1'],
            ['status' => ['active', 'made_up']],
            ['stage' => 'made_up'],
            ['status' => 'theory'],
            ['course_id' => 'not-a-uuid'],
            ['overdue' => 'yes'],
        ] as $filters) {
            try {
                $criteria->validate('student', $filters);
                self::fail('Invalid office segment criteria must be rejected.');
            } catch (ValidationException) {
                self::assertTrue(true);
            }
        }
    }

    public function test_lead_criteria_remain_limited_to_supported_lead_dimensions(): void
    {
        $criteria = new SalesOfficeSegmentCriteria;

        self::assertSame(
            ['status' => ['new', 'qualified'], 'category' => '123e4567-e89b-42d3-a456-426614174000', 'overdue' => false],
            $criteria->validate('lead', ['status' => ['new', 'qualified'], 'category' => '123e4567-e89b-42d3-a456-426614174000', 'overdue' => false]),
        );

        $this->expectException(ValidationException::class);
        $criteria->validate('lead', ['course_id' => '123e4567-e89b-42d3-a456-426614174000']);
    }
}
