<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarWorktimeSettingsService;
use App\Modules\CalendarTraining\WorkTimeEntryFeatureAccess;
use App\Modules\CalendarTraining\WorkTimeEntryService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarWorktimeCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
        FoundationSchema::ensureCalendarWorktimeMigrated();
        config(['calendar_worktime.enabled' => true]);
    }

    public function test_weekly_worktime_is_tenant_scoped_and_summarizes_elapsed_break_and_net_minutes(): void
    {
        $actor = $this->worktimeActor();
        $service = app(WorkTimeEntryService::class);
        $start = now()->subHours(4)->startOfMinute();
        $end = now()->subHours(2)->startOfMinute();
        $entry = $service->create($actor['session_id'], [
            'staff_profile_id' => $actor['staff_id'],
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
            'break_minutes' => 20,
        ], (string) Str::uuid7());

        $this->assertSame(120, $entry['elapsed_minutes']);
        $this->assertSame(20, $entry['break_minutes']);
        $this->assertSame(100, $entry['net_minutes']);

        $result = $service->index($actor['session_id'], date('Y-m-d', strtotime('-2 days')), date('Y-m-d', strtotime('+1 day')));
        $this->assertSame(100, $result['summary']['net_minutes']);
        $this->assertSame(1, count(array_filter($result['data'], static fn (array $row): bool => $row['status'] === 'recorded')));
        $this->assertSame($actor['staff_id'], $result['data'][0]['staff_profile_id']);
    }

    public function test_correction_requires_expected_version_and_void_is_terminal_with_append_only_audit_history(): void
    {
        $actor = $this->worktimeActor();
        $service = app(WorkTimeEntryService::class);
        $entry = $service->create($actor['session_id'], [
            'staff_profile_id' => $actor['staff_id'],
            'starts_at' => now()->subHours(3)->startOfMinute()->toIso8601String(),
            'ends_at' => now()->subHours(1)->startOfMinute()->toIso8601String(),
            'break_minutes' => 10,
        ], (string) Str::uuid7());

        $corrected = $service->update($actor['session_id'], $entry['id'], 1, [
            'starts_at' => now()->subHours(4)->startOfMinute()->toIso8601String(),
            'ends_at' => now()->subHours(2)->startOfMinute()->toIso8601String(),
            'break_minutes' => 15,
        ], (string) Str::uuid7(), 'source_document');
        $this->assertSame(2, $corrected['version']);

        try {
            $service->update($actor['session_id'], $entry['id'], 1, [
                'starts_at' => now()->subHours(4)->toIso8601String(),
                'ends_at' => now()->subHours(2)->toIso8601String(),
                'break_minutes' => 15,
            ], (string) Str::uuid7(), 'operator_error');
            $this->fail('Stale versions must conflict.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }

        $voided = $service->void($actor['session_id'], $entry['id'], 2, (string) Str::uuid7(), 'entered_in_error');
        $this->assertSame('voided', $voided['status']);
        $this->assertSame(3, $voided['version']);
        $history = $service->history($actor['session_id'], $entry['id']);
        $this->assertSame(['worktime.entry.created', 'worktime.entry.updated', 'worktime.entry.voided'], array_column($history['history'], 'action'));

        $this->expectException(ResourceDomainException::class);
        $service->update($actor['session_id'], $entry['id'], 3, [
            'starts_at' => now()->subHours(4)->toIso8601String(),
            'ends_at' => now()->subHours(2)->toIso8601String(),
            'break_minutes' => 15,
        ], (string) Str::uuid7(), 'operator_error');
    }

    public function test_database_rejects_overlapping_recorded_intervals_for_the_same_staff_profile(): void
    {
        $actor = $this->worktimeActor();
        $service = app(WorkTimeEntryService::class);
        $start = now()->subHours(4)->startOfMinute();
        $end = now()->subHours(2)->startOfMinute();
        $service->create($actor['session_id'], [
            'staff_profile_id' => $actor['staff_id'],
            'starts_at' => $start->toIso8601String(),
            'ends_at' => $end->toIso8601String(),
            'break_minutes' => 0,
        ], (string) Str::uuid7());

        try {
            $service->create($actor['session_id'], [
                'staff_profile_id' => $actor['staff_id'],
                'starts_at' => $start->addHour()->toIso8601String(),
                'ends_at' => $end->addHour()->toIso8601String(),
                'break_minutes' => 0,
            ], (string) Str::uuid7());
            $this->fail('Overlapping work-time intervals must conflict.');
        } catch (ResourceDomainException $exception) {
            $this->assertSame(409, $exception->httpStatus);
        }
    }

    public function test_worktime_access_exposes_the_authoritative_organization_timezone(): void
    {
        $actor = $this->worktimeActor();
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Pacific/Auckland']);

        $access = app(WorkTimeEntryService::class)->access($actor['session_id']);

        $this->assertSame('Pacific/Auckland', $access['timezone']);
        $this->assertTrue($access['can_view']);
    }

    public function test_per_organization_switch_is_default_off_and_requires_explicit_settings_permission(): void
    {
        $actor = FoundationSchema::actor();
        $this->assertFalse(app(WorkTimeEntryFeatureAccess::class)
            ->isEnabledForOrganization($actor['organization_id']));
        FoundationSchema::grant($actor['membership_id'], 'organization.settings.manage', ['organization']);
        $settings = app(CalendarWorktimeSettingsService::class);
        $current = $settings->get($actor['session_id']);
        $updated = $settings->update($actor['session_id'], true, $current['version'], (string) Str::uuid7());
        $this->assertTrue($updated['enabled']);
        $this->assertTrue($updated['effective_enabled']);
    }

    /** @return array{organization_id:string,user_id:string,membership_id:string,session_id:string,staff_id:string} */
    private function worktimeActor(): array
    {
        $actor = FoundationSchema::actor();
        foreach (['worktime.manage', 'worktime.view.organization', 'organization.view'] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }
        $staff = app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'worktime.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Instruktor',
                'last_name' => 'Testowy',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
        DB::table('organization_settings')->where('organization_id', $actor['organization_id'])
            ->update(['preferences' => json_encode(['calendar_worktime' => ['enabled' => true]], JSON_THROW_ON_ERROR)]);

        return [...$actor, 'staff_id' => $staff['id']];
    }
}
