<?php

namespace Tests\Feature;

use App\Modules\WorkTime\WorkTimeService;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class WorkTimeTrackingCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_work_time_schema_has_separate_breaks_and_append_only_correction_history(): void
    {
        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('work_time_entries', [
            'organization_id', 'staff_profile_id', 'membership_id', 'starts_at', 'ends_at', 'status', 'version',
        ]));
        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('work_time_breaks', [
            'organization_id', 'work_time_entry_id', 'starts_at', 'ends_at',
        ]));
        $this->assertTrue(DB::getSchemaBuilder()->hasColumns('work_time_correction_events', [
            'organization_id', 'work_time_entry_id', 'event_type', 'before_payload', 'after_payload', 'reason', 'request_id',
        ]));
        $trigger = DB::selectOne("SELECT 1 FROM pg_trigger WHERE tgname = 'work_time_correction_events_immutable' AND NOT tgisinternal");
        $this->assertNotNull($trigger);
    }

    public function test_work_time_permissions_are_not_automatically_granted_and_own_access_requires_staff_link(): void
    {
        $actor = FoundationSchema::actor();
        $this->assertFalse(DB::table('membership_permissions')->where('membership_id', $actor['membership_id'])
            ->whereIn('permission_code', ['worktime.view.own', 'worktime.view.organization', 'worktime.manage'])
            ->where('granted', true)->exists());

        FoundationSchema::grant($actor['membership_id'], 'worktime.view.own', ['own']);
        $this->expectException(AuthorizationException::class);
        app(WorkTimeService::class)->start($actor['session_id'], (string) \Illuminate\Support\Str::uuid7());
    }
}
