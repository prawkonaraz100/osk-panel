<?php

namespace Tests\Feature;

use App\Modules\CalendarTraining\CalendarEventService;
use App\Modules\CalendarTraining\CalendarIcsExporter;
use App\Modules\CalendarTraining\CalendarSubscriptionFeedController;
use App\Modules\CalendarTraining\GroupTrainingSessionService;
use App\Modules\CalendarTraining\TrainingSessionService;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\LocationService;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\StaffService;
use App\Modules\StudentsCourses\CourseEnrollmentService;
use App\Modules\StudentsCourses\StudentService;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\FoundationSchema;
use Tests\TestCase;

final class CalendarEventCoreTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FoundationSchema::reset();
    }

    public function test_calendar_context_returns_only_the_active_organizations_validated_timezone(): void
    {
        $fixture = $this->fixture();
        $organizationId = $fixture['actor']['organization_id'];
        DB::table('organizations')->where('id', $organizationId)->update(['timezone' => 'America/Los_Angeles']);

        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->getJson('/api/v1/calendar/context')
            ->assertOk()
            ->assertJsonPath('timezone', 'America/Los_Angeles')
            ->assertJsonStructure(['timezone', 'as_of']);

        $withoutCalendarAccess = FoundationSchema::actor();
        $this->withSession(['auth_session_id' => $withoutCalendarAccess['session_id']])
            ->getJson('/api/v1/calendar/context')
            ->assertForbidden();

        $otherOrganization = FoundationSchema::actor();
        FoundationSchema::grant($otherOrganization['membership_id'], 'calendar.view', ['organization']);
        $this->withSession(['auth_session_id' => $otherOrganization['session_id']])
            ->getJson('/api/v1/calendar/context')
            ->assertOk()
            ->assertJsonPath('timezone', 'Europe/Warsaw');
    }

    public function test_organization_timezone_rejects_unknown_iana_zone_and_calendar_context_tracks_valid_changes(): void
    {
        $fixture = $this->fixture();
        $sessionId = $fixture['actor']['session_id'];
        $organizationId = $fixture['actor']['organization_id'];
        // Updating the organization timezone is guarded by organization.edit;
        // the calendar fixture intentionally grants calendar permissions only.
        FoundationSchema::grant($fixture['actor']['membership_id'], 'organization.edit', ['organization']);

        // Organization settings projection requires a primary e-mail login
        // identifier; keep the synthetic actor complete like a real account.
        DB::table('auth_login_identifiers')->insert([
            'id' => (string) Str::uuid7(),
            'user_id' => $fixture['actor']['user_id'],
            'identifier_type' => 'email',
            'identifier_normalized' => 'calendar-owner-'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
            'is_primary_for_type' => true,
            'verified_at' => now(),
            'created_at' => now(),
            'revoked_at' => null,
        ]);

        $settings = $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/organization/settings')
            ->assertOk();
        $version = (int) $settings->json('version');

        $invalid = $this->withSession(['auth_session_id' => $sessionId])
            ->withHeaders([
                'If-Match' => '"v'.$version.'"',
                'Idempotency-Key' => (string) Str::uuid7(),
            ])
            ->patchJson('/api/v1/organization', ['timezone' => 'Mars/Olympus']);

        $invalid->assertUnprocessable();
        $this->assertSame(
            'Europe/Warsaw',
            DB::table('organizations')->where('id', $organizationId)->value('timezone'),
        );

        $valid = $this->withSession(['auth_session_id' => $sessionId])
            ->withHeaders([
                'If-Match' => '"v'.$version.'"',
                'Idempotency-Key' => (string) Str::uuid7(),
            ])
            ->patchJson('/api/v1/organization', ['timezone' => 'America/Los_Angeles']);

        $valid->assertOk()->assertJsonPath('timezone', 'America/Los_Angeles');
        $this->withSession(['auth_session_id' => $sessionId])
            ->getJson('/api/v1/calendar/context')
            ->assertOk()
            ->assertJsonPath('timezone', 'America/Los_Angeles');
        $this->assertSame(
            'America/Los_Angeles',
            DB::table('organizations')->where('id', $organizationId)->value('timezone'),
        );
    }

    public function test_daily_plan_pdf_uses_organization_local_day_scope_and_performs_no_writes(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'America/Los_Angeles']);

        $this->calendar()->create(
            $actor['session_id'],
            [...$this->payload($fixture['instructor']['id'], '2026-09-03T06:30:00Z', '2026-09-03T07:30:00Z'), 'name' => 'Granica lokalnego dnia'],
            (string) Str::uuid7(),
        );
        $this->calendar()->create(
            $actor['session_id'],
            [...$this->payload($fixture['instructor']['id'], '2026-09-03T05:00:00Z', '2026-09-03T05:30:00Z'), 'name' => 'Poza wybranym dniem'],
            (string) Str::uuid7(),
        );

        $before = [
            'audit' => DB::table('audit_logs')->count(),
            'events' => DB::table('domain_events')->count(),
            'outbox' => DB::table('outbox_messages')->count(),
        ];

        $response = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get('/api/v1/calendar/day-plan.pdf?date=2026-09-03')
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Calendar-Timezone', 'America/Los_Angeles')
            ->assertHeader('X-Calendar-Row-Count', '1');

        $pdf = $response->streamedContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringContainsString(bin2hex('Granica lokalnego dnia'), $pdf);
        $this->assertStringNotContainsString(bin2hex('Poza wybranym dniem'), $pdf);

        $this->assertSame($before, [
            'audit' => DB::table('audit_logs')->count(),
            'events' => DB::table('domain_events')->count(),
            'outbox' => DB::table('outbox_messages')->count(),
        ]);

        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'calendar.view', ['organization']);
        $foreignPdf = $this->withSession(['auth_session_id' => $foreign['session_id']])
            ->get('/api/v1/calendar/day-plan.pdf?date=2026-09-03')
            ->assertOk()
            ->assertHeader('X-Calendar-Row-Count', '0');
        $this->assertStringNotContainsString(bin2hex('Granica lokalnego dnia'), $foreignPdf->streamedContent());

        $this->get('/api/v1/calendar/day-plan.pdf?date=2026-02-30')->assertUnprocessable();
        $this->get('/api/v1/calendar/day-plan.pdf?date=2026-09-03&timezone=UTC')->assertUnprocessable();
    }

    public function test_daily_plan_pdf_uses_23_and_25_hour_organization_local_days(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'America/Los_Angeles']);

        foreach ([
            ['2026-11-02T07:30:00Z', '2026-11-02T08:00:00Z', '25h boundary included'],
            ['2026-11-02T08:00:00Z', '2026-11-02T08:30:00Z', '25h boundary excluded'],
            ['2026-03-09T06:30:00Z', '2026-03-09T07:00:00Z', '23h boundary included'],
            ['2026-03-09T07:00:00Z', '2026-03-09T07:30:00Z', '23h boundary excluded'],
        ] as [$start, $end, $name]) {
            $this->calendar()->create(
                $actor['session_id'],
                [...$this->payload($fixture['instructor']['id'], $start, $end), 'name' => $name],
                (string) Str::uuid7(),
            );
        }

        $this->withSession(['auth_session_id' => $actor['session_id']]);
        $longDay = $this->get('/api/v1/calendar/day-plan.pdf?date=2026-11-01')
            ->assertOk()
            ->assertHeader('X-Calendar-Row-Count', '1');
        $this->assertStringContainsString(bin2hex('25h boundary included'), $longDay->streamedContent());
        $this->assertStringNotContainsString(bin2hex('25h boundary excluded'), (string) $longDay->getContent());

        $shortDay = $this->get('/api/v1/calendar/day-plan.pdf?date=2026-03-08')
            ->assertOk()
            ->assertHeader('X-Calendar-Row-Count', '1');
        $this->assertStringContainsString(bin2hex('23h boundary included'), $shortDay->streamedContent());
        $this->assertStringNotContainsString(bin2hex('23h boundary excluded'), (string) $shortDay->getContent());
    }

    public function test_subscription_credentials_are_opt_in_rotatable_and_never_returned_by_status(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        $id = $fixture['instructor']['id'];
        $path = '/api/v1/calendar/instructors/'.$id.'/subscription';
        $this->withSession(['auth_session_id' => $actor['session_id']]);
        $this->getJson($path)->assertOk()->assertExactJson(['enabled' => false]);
        $first = $this->putJson($path, ['enabled' => true])->assertOk();
        $token = (string) $first->json('token');
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/D', $token);
        $stored = (string) DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->value('preferences');
        $this->assertStringNotContainsString($token, $stored);
        $this->assertStringContainsString(hash('sha256', $token), $stored);
        $this->getJson($path)->assertOk()->assertExactJson(['enabled' => true]);
        $next = (string) $this->putJson($path, ['enabled' => true])->assertOk()->json('token');
        $this->assertNotSame($token, $next);
        $stored = (string) DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->value('preferences');
        $this->assertStringNotContainsString(hash('sha256', $token), $stored);
        $this->assertStringContainsString(hash('sha256', $next), $stored);
        $foreign = FoundationSchema::actor();
        foreach (['calendar.view', 'calendar.manage.organization'] as $permission) {
            FoundationSchema::grant($foreign['membership_id'], $permission, ['organization']);
        }
        $this->withSession(['auth_session_id' => $foreign['session_id']])->getJson($path)->assertNotFound();
        $this->putJson($path, ['enabled' => false])->assertNotFound();
        $this->withSession(['auth_session_id' => $actor['session_id']])->putJson($path, ['enabled' => false])->assertOk()->assertExactJson(['enabled' => false]);
        $this->getJson($path)->assertOk()->assertExactJson(['enabled' => false]);
        $this->assertStringNotContainsString(hash('sha256', $next), (string) DB::table('organization_settings')->where('organization_id', $actor['organization_id'])->value('preferences'));
    }

    public function test_private_ics_feed_uses_the_organizations_local_day_window(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        $instructorId = $fixture['instructor']['id'];
        DB::table('organizations')->where('id', $actor['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        CarbonImmutable::setTestNow('2026-09-10T12:00:00Z');
        try {
            $this->calendar()->create(
                $actor['session_id'],
                $this->payload($instructorId, '2026-09-03T02:00:00Z', '2026-09-03T03:00:00Z'),
                (string) Str::uuid7(),
            );
            $this->calendar()->create(
                $actor['session_id'],
                $this->payload($instructorId, '2026-09-03T08:00:00Z', '2026-09-03T09:00:00Z'),
                (string) Str::uuid7(),
            );

            $manage = '/api/v1/calendar/instructors/'.$instructorId.'/subscription';
            $feed = '/calendar/subscriptions/'.$actor['organization_id'].'/'.$instructorId.'.ics?token=';
            $this->withSession(['auth_session_id' => $actor['session_id']]);
            $token = (string) $this->putJson($manage, ['enabled' => true])->assertOk()->json('token');
            $this->flushSession();

            $body = (string) $this->get($feed.$token)->assertOk()->getContent();
            $this->assertSame(1, substr_count($body, 'BEGIN:VEVENT'));
            $this->assertStringContainsString('DTSTART:20260903T080000Z', $body);
            $this->assertStringNotContainsString('DTSTART:20260903T020000Z', $body);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_subscription_feed_is_scoped_and_revocable(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        $id = $fixture['instructor']['id'];
        $other = $this->instructor($actor);
        $start = now()->addDay()->startOfHour();
        $end = $start->copy()->addHour();
        $this->calendar()->create($actor['session_id'], [...$this->payload($id, $start->toIso8601String(), $end->toIso8601String()), 'name' => 'Private name'], (string) Str::uuid7());
        $this->calendar()->create($actor['session_id'], $this->payload($other['id'], $start->toIso8601String(), $end->toIso8601String()), (string) Str::uuid7());
        $manage = '/api/v1/calendar/instructors/'.$id.'/subscription';
        $feed = '/calendar/subscriptions/'.$actor['organization_id'].'/'.$id.'.ics?token=';
        $this->get($feed.str_repeat('a', 64))->assertNotFound();
        $this->withSession(['auth_session_id' => $actor['session_id']]);
        $token = (string) $this->putJson($manage, ['enabled' => true])->assertOk()->json('token');
        $this->flushSession();
        $body = (string) $this->get($feed.$token)->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')->getContent();
        $this->assertSame(1, substr_count($body, 'BEGIN:VEVENT'));
        $this->assertStringNotContainsString('Private name', $body);
        $this->withSession(['auth_session_id' => $actor['session_id']]);
        $next = (string) $this->putJson($manage, ['enabled' => true])->assertOk()->json('token');
        $this->get($feed.$token)->assertNotFound();
        $this->get($feed.$next)->assertOk();
        $this->putJson($manage, ['enabled' => false])->assertOk();
        $this->get($feed.$next)->assertNotFound();
    }

    public function test_subscription_feed_denies_stale_authorization_archived_staff_and_foreign_tenant(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        $id = $fixture['instructor']['id'];
        $manage = '/api/v1/calendar/instructors/'.$id.'/subscription';
        $feed = '/calendar/subscriptions/'.$actor['organization_id'].'/'.$id.'.ics?token=';
        $this->withSession(['auth_session_id' => $actor['session_id']]);
        $token = (string) $this->putJson($manage, ['enabled' => true])->assertOk()->json('token');
        $this->get($feed.$token)->assertOk()->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $foreign = FoundationSchema::actor();
        $this->get('/calendar/subscriptions/'.$foreign['organization_id'].'/'.$id.'.ics?token='.$token)->assertNotFound();
        $this->get($feed.'invalid')->assertNotFound();

        DB::table('organization_memberships')->where('id', $actor['membership_id'])->increment('authorization_version');
        $this->get($feed.$token)->assertNotFound();

        $next = (string) $this->putJson($manage, ['enabled' => true])->assertOk()->json('token');
        $this->get($feed.$next)->assertOk();
        DB::table('staff_profiles')->where('id', $id)->update(['archived_at' => now()]);
        $this->get($feed.$next)->assertNotFound();
    }

    public function test_subscription_controller_removes_credentials_from_request_before_processing(): void
    {
        $fixture = $this->fixture();
        $organization = $fixture['actor']['organization_id'];
        $instructor = $fixture['instructor']['id'];
        $path = '/calendar/subscriptions/'.$organization.'/'.$instructor.'.ics';
        $token = str_repeat('a', 64);
        $request = Request::create($path.'?token='.$token);
        $response = app(CalendarSubscriptionFeedController::class)(
            $request, $organization, $instructor,
            app(TenantAuthorizer::class),
            app(CalendarIcsExporter::class),
        );
        $this->assertSame(404, $response->getStatusCode());
        $this->assertNull($request->query('token'));
        $this->assertSame('', $request->server->get('QUERY_STRING'));
        $this->assertSame($path, $request->server->get('REQUEST_URI'));
    }

    public function test_ics_export_is_scoped_redacted_and_bounded(): void
    {
        $fixture = $this->fixture();
        $event = $this->calendar()->create(
            $fixture['actor']['session_id'],
            [...$this->payload($fixture['instructor']['id']), 'name' => 'Private student name', 'custom_meeting_place' => 'Private address'],
            (string) Str::uuid7(),
        );
        $path = '/api/v1/calendar/export.ics?from=2026-09-11&to=2026-09-11';
        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])->get($path);
        $response->assertOk()->assertHeader('Content-Type', 'text/calendar; charset=UTF-8');
        $body = (string) $response->getContent();
        $this->assertStringContainsString("BEGIN:VCALENDAR\r\n", $body);
        $this->assertStringContainsString('SUMMARY:Wydarzenie OSK', $body);
        $this->assertStringNotContainsString('Private student name', $body);
        $this->assertStringNotContainsString('Private address', $body);
        $this->assertStringNotContainsString((string) $event['id'], $body);
        $this->assertSame(1, substr_count($body, 'BEGIN:VEVENT'));
        $foreign = FoundationSchema::actor();
        FoundationSchema::grant($foreign['membership_id'], 'calendar.view', ['organization']);
        $empty = $this->withSession(['auth_session_id' => $foreign['session_id']])->get($path)->assertOk();
        $this->assertStringNotContainsString('BEGIN:VEVENT', (string) $empty->getContent());
        $this->getJson('/api/v1/calendar/export.ics?from=2026-01-01&to=2026-12-31')->assertStatus(422);
    }

    public function test_ics_export_uses_exact_23_and_25_hour_local_day_windows_and_preserves_repeated_fall_hour_instants(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        $instructorId = $fixture['instructor']['id'];
        DB::table('organizations')->where('id', $actor['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);

        $events = [
            ['2026-03-08T07:59:00Z', '2026-03-08T07:59:30Z', 'spring-before'],
            ['2026-03-08T08:00:00Z', '2026-03-08T08:30:00Z', 'spring-start'],
            ['2026-03-09T06:30:00Z', '2026-03-09T06:59:00Z', 'spring-last-hour'],
            ['2026-03-09T07:00:00Z', '2026-03-09T07:30:00Z', 'spring-after'],
            ['2026-11-01T06:59:00Z', '2026-11-01T06:59:30Z', 'fall-before'],
            ['2026-11-01T07:00:00Z', '2026-11-01T07:30:00Z', 'fall-start'],
            ['2026-11-01T08:30:00Z', '2026-11-01T08:45:00Z', 'fall-first-0130'],
            ['2026-11-01T09:30:00Z', '2026-11-01T09:45:00Z', 'fall-second-0130'],
            ['2026-11-02T07:30:00Z', '2026-11-02T07:59:00Z', 'fall-last-hour'],
            ['2026-11-02T08:00:00Z', '2026-11-02T08:30:00Z', 'fall-after'],
        ];

        foreach ($events as [$startsAt, $endsAt, $name]) {
            $this->calendar()->create(
                $actor['session_id'],
                [...$this->payload($instructorId, $startsAt, $endsAt), 'name' => $name],
                (string) Str::uuid7(),
            );
        }

        $spring = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get('/api/v1/calendar/export.ics?from=2026-03-08&to=2026-03-08')
            ->assertOk();
        $springBody = (string) $spring->getContent();
        $this->assertSame(2, substr_count($springBody, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('DTSTART:20260308T080000Z', $springBody);
        $this->assertStringContainsString('DTSTART:20260309T063000Z', $springBody);
        $this->assertStringNotContainsString('DTSTART:20260308T075900Z', $springBody);
        $this->assertStringNotContainsString('DTSTART:20260309T070000Z', $springBody);

        $fall = $this->withSession(['auth_session_id' => $actor['session_id']])
            ->get('/api/v1/calendar/export.ics?from=2026-11-01&to=2026-11-01')
            ->assertOk();
        $fallBody = (string) $fall->getContent();
        $this->assertSame(4, substr_count($fallBody, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('DTSTART:20261101T070000Z', $fallBody);
        $this->assertStringContainsString('DTSTART:20261101T083000Z', $fallBody);
        $this->assertStringContainsString('DTSTART:20261101T093000Z', $fallBody);
        $this->assertStringContainsString('DTSTART:20261102T073000Z', $fallBody);
        $this->assertStringNotContainsString('DTSTART:20261101T065900Z', $fallBody);
        $this->assertStringNotContainsString('DTSTART:20261102T080000Z', $fallBody);
    }

    public function test_private_ics_feed_keeps_both_instants_of_the_repeated_organization_local_hour(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        $instructorId = $fixture['instructor']['id'];
        DB::table('organizations')->where('id', $actor['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        CarbonImmutable::setTestNow('2026-11-01T12:00:00Z');

        try {
            foreach ([
                ['2026-11-01T08:30:00Z', '2026-11-01T08:45:00Z'],
                ['2026-11-01T09:30:00Z', '2026-11-01T09:45:00Z'],
            ] as [$startsAt, $endsAt]) {
                $this->calendar()->create(
                    $actor['session_id'],
                    $this->payload($instructorId, $startsAt, $endsAt),
                    (string) Str::uuid7(),
                );
            }

            $subscriptionPath = '/api/v1/calendar/instructors/'.$instructorId.'/subscription';
            $feedPath = '/calendar/subscriptions/'.$actor['organization_id'].'/'.$instructorId.'.ics?token=';
            $this->withSession(['auth_session_id' => $actor['session_id']]);
            $token = (string) $this->putJson($subscriptionPath, ['enabled' => true])->assertOk()->json('token');
            $this->flushSession();

            $body = (string) $this->get($feedPath.$token)
                ->assertOk()
                ->assertHeader('Content-Type', 'text/calendar; charset=UTF-8')
                ->getContent();

            $this->assertSame(2, substr_count($body, 'BEGIN:VEVENT'));
            $this->assertStringContainsString('DTSTART:20261101T083000Z', $body);
            $this->assertStringContainsString('DTSTART:20261101T093000Z', $body);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_ics_export_uses_the_active_organizations_local_day_boundaries(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update([
            'timezone' => 'America/Los_Angeles',
        ]);
        $event = $this->calendar()->create(
            $fixture['actor']['session_id'],
            [...$this->payload(
                $fixture['instructor']['id'],
                '2026-09-10T16:00:00-07:00',
                '2026-09-10T17:00:00-07:00',
            ), 'name' => 'Local boundary event'],
            (string) Str::uuid7(),
        );

        $localDay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->get('/api/v1/calendar/export.ics?from=2026-09-10&to=2026-09-10')
            ->assertOk();
        $this->assertStringContainsString('DTSTART:20260910T230000Z', (string) $localDay->getContent());

        $nextLocalDay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->get('/api/v1/calendar/export.ics?from=2026-09-11&to=2026-09-11')
            ->assertOk();
        $this->assertStringNotContainsString('DTSTART:20260910T230000Z', (string) $nextLocalDay->getContent());
        $this->assertSame((string) $event['id'], (string) DB::table('calendar_events')->where('id', $event['id'])->value('id'));
    }

    public function test_general_event_uses_shared_claim_boundary_and_formal_driving_lesson_row_is_rejected(): void
    {
        $fixture = $this->fixture(true);
        $training = app(TrainingSessionService::class)->create(
            $fixture['actor']['session_id'],
            $fixture['course']['id'],
            [
                'session_type' => 'practical',
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:00:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'vehicle_id' => null,
                'location_id' => null,
            ],
            (string) Str::uuid7(),
        );

        $conflict = $this->captureDomainException(fn () => $this->calendar()->create(
            $fixture['actor']['session_id'],
            $this->payload($fixture['instructor']['id'], '2026-09-11T10:30:00+02:00', '2026-09-11T10:45:00+02:00'),
            (string) Str::uuid7(),
        ));
        $this->assertSame('CALENDAR_RESOURCE_CONFLICT', $conflict->machineCode);
        $this->assertSame(0, DB::table('calendar_events')->count());
        $this->assertSame(2, DB::table('calendar_resource_claims')->where('claim_owner_id', $training['id'])->count());

        $event = $this->calendar()->create(
            $fixture['actor']['session_id'],
            $this->payload($fixture['instructor']['id'], '2026-09-11T11:00:00+02:00', '2026-09-11T12:00:00+02:00'),
            (string) Str::uuid7(),
        );
        $this->assertSame('general_event', $event['event_type']);
        $this->assertSame(1, DB::table('calendar_event_lifecycle_events')->where('calendar_event_id', $event['id'])->where('event_type', 'created')->count());
        $this->assertSame(1, DB::table('calendar_resource_claims')->where('claim_owner_kind', 'calendar_event')->where('claim_owner_id', $event['id'])->count());

        $formalCopy = $this->payload($fixture['instructor']['id'], '2026-09-12T10:00:00+02:00', '2026-09-12T11:00:00+02:00');
        $formalCopy['event_type'] = 'driving_lesson';
        $rejected = $this->captureDomainException(fn () => $this->calendar()->create(
            $fixture['actor']['session_id'],
            $formalCopy,
            (string) Str::uuid7(),
        ));
        $this->assertSame('VALIDATION_FAILED', $rejected->machineCode);
    }

    public function test_material_patch_is_versioned_noop_is_not_and_meeting_place_sources_are_exclusive(): void
    {
        $fixture = $this->fixture();
        $event = $this->calendar()->create(
            $fixture['actor']['session_id'],
            $this->payload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );

        $noop = $this->calendar()->update(
            $fixture['actor']['session_id'],
            $event['id'],
            ['name' => 'Spotkanie'],
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->assertSame(1, $noop['version']);
        $this->assertSame(1, DB::table('calendar_event_lifecycle_events')->where('calendar_event_id', $event['id'])->count());

        $updated = $this->calendar()->update(
            $fixture['actor']['session_id'],
            $event['id'],
            ['name' => 'Nowa nazwa', 'custom_meeting_place' => '  Plac testowy  '],
            (string) Str::uuid7(),
            '"v1"',
        );
        $this->assertSame(2, $updated['version']);
        $this->assertSame('Plac testowy', $updated['custom_meeting_place']);
        $this->assertSame(1, DB::table('calendar_event_lifecycle_events')->where('calendar_event_id', $event['id'])->where('event_type', 'updated')->count());

        $stale = $this->captureDomainException(fn () => $this->calendar()->update(
            $fixture['actor']['session_id'],
            $event['id'],
            ['name' => 'Stale'],
            (string) Str::uuid7(),
            '"v1"',
        ));
        $this->assertSame('RESOURCE_VERSION_CONFLICT', $stale->machineCode);

        $location = app(LocationService::class)->create(
            $fixture['actor']['session_id'],
            [
                'type_code' => 'branch',
                'name' => 'Filia',
                'street_and_number' => 'Testowa 1',
                'postal_code' => '00-001',
                'city_reference' => 'Warszawa',
            ],
            (string) Str::uuid7(),
        );
        $locationId = (string) $location['id'];
        $exclusive = $this->captureDomainException(fn () => $this->calendar()->update(
            $fixture['actor']['session_id'],
            $event['id'],
            ['location_id' => $locationId],
            (string) Str::uuid7(),
            '"v2"',
        ));
        $this->assertSame('VALIDATION_FAILED', $exclusive->machineCode);
    }

    public function test_terminal_commands_require_if_match_are_idempotent_and_never_credit_training_hours(): void
    {
        $fixture = $this->fixture();
        $key = (string) Str::uuid7();
        $created = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', $key)
            ->postJson('/api/v1/calendar/events', $this->payload($fixture['instructor']['id']));
        $created->assertCreated()->assertHeader('ETag', '"v1"');
        $eventId = (string) $created->json('id');

        $missing = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeader('Idempotency-Key', (string) Str::uuid7())
            ->postJson("/api/v1/calendar/events/{$eventId}/complete");
        $missing->assertStatus(428)->assertJsonPath('error.code', 'PRECONDITION_REQUIRED');

        $completeKey = (string) Str::uuid7();
        $first = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeaders(['Idempotency-Key' => $completeKey, 'If-Match' => '"v1"'])
            ->postJson("/api/v1/calendar/events/{$eventId}/complete");
        $first->assertOk()->assertHeader('ETag', '"v2"')->assertJsonPath('status', 'completed');

        $replay = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->withHeaders(['Idempotency-Key' => $completeKey, 'If-Match' => '"v1"'])
            ->postJson("/api/v1/calendar/events/{$eventId}/complete");
        $replay->assertOk()->assertHeader('ETag', '"v2"');
        $this->assertSame(1, DB::table('calendar_event_lifecycle_events')->where('calendar_event_id', $eventId)->where('event_type', 'completed')->count());
        $this->assertSame(0, DB::table('calendar_resource_claims')->where('claim_owner_id', $eventId)->count());
        $this->assertSame(0, DB::table('training_hour_ledger_entries')->count());
    }

    public function test_calendar_manage_own_is_canonical_instructor_ownership_and_cannot_transfer(): void
    {
        $fixture = $this->fixture();
        app(StaffService::class)->createPanelAccount($fixture['actor']['session_id'], $fixture['instructor']['id'], (string) Str::uuid7());
        $link = DB::table('staff_membership_links')->where('staff_profile_id', $fixture['instructor']['id'])->whereNull('unlinked_at')->firstOrFail();
        DB::table('organization_memberships')->where('id', $link->organization_membership_id)->update(['status' => 'active']);
        FoundationSchema::grant((string) $link->organization_membership_id, 'calendar.view', ['own']);
        FoundationSchema::grant((string) $link->organization_membership_id, 'calendar.manage.own', ['own']);

        $ownSessionId = (string) Str::uuid7();
        DB::table('auth_sessions')->insert([
            'id' => $ownSessionId,
            'user_id' => DB::table('organization_memberships')->where('id', $link->organization_membership_id)->value('user_id'),
            'organization_membership_id' => $link->organization_membership_id,
            'token_or_framework_session_hash' => hash('sha256', $ownSessionId),
            'created_at' => now(),
        ]);

        $event = $this->calendar()->create(
            $ownSessionId,
            $this->payload($fixture['instructor']['id']),
            (string) Str::uuid7(),
        );
        $this->assertSame($event['id'], $this->calendar()->get($ownSessionId, $event['id'])['id']);

        $other = $this->instructor($fixture['actor']);
        $denied = $this->captureDomainException(fn () => $this->calendar()->update(
            $ownSessionId,
            $event['id'],
            ['instructor_id' => $other['id']],
            (string) Str::uuid7(),
            '"v1"',
        ));
        $this->assertSame('RESOURCE_NOT_FOUND', $denied->machineCode);
        $this->assertSame($fixture['instructor']['id'], DB::table('calendar_events')->where('id', $event['id'])->value('instructor_id'));
    }

    private function calendar(): CalendarEventService
    {
        return app(CalendarEventService::class);
    }

    /**
     * @return array{
     *   actor:array{organization_id:string,user_id:string,membership_id:string,session_id:string},
     *   instructor:array<string,mixed>,
     *   student:array<string,mixed>,
     *   course?:array<string,mixed>
     * }
     */
    public function test_calendar_list_requires_paired_dates_and_caps_requested_window_at_93_days(): void
    {
        $fixture = $this->fixture();
        $path = '/api/v1/calendar/events';
        $this->withSession(['auth_session_id' => $fixture['actor']['session_id']]);

        $this->getJson($path.'?from=2026-09-01T00:00:00Z')->assertUnprocessable();
        $this->getJson($path.'?from=2026-09-01T00:00:00Z&to=2026-08-31T00:00:00Z')->assertUnprocessable();
        $this->getJson($path.'?from=2026-01-01T00:00:00Z&to=2026-12-31T00:00:00Z')->assertUnprocessable();
        $this->getJson($path.'?from=2026-09-01T00:00:00Z&to=2026-12-03T00:00:00Z')->assertOk();
        $this->getJson($path.'?from=2026-09-01T00:00:00Z&to=2026-12-04T00:00:00Z')->assertUnprocessable();
        $this->getJson($path.'?from=2026-09-01T00:00:00Z&to=2026-09-02T00:00:00Z')->assertOk();
    }

    public function test_group_theory_calendar_projection_uses_organization_local_day_boundaries(): void
    {
        DB::beginTransaction();
        try {
            FoundationSchema::ensureGroupTheoryMigrated();
            $fixture = $this->fixture(true);
            $actor = $fixture['actor'];
            DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
            FoundationSchema::grant($actor['membership_id'], 'group_training_sessions.view', ['organization']);
            FoundationSchema::grant($actor['membership_id'], 'group_training_sessions.create', ['organization']);

            $group = app(GroupTrainingSessionService::class)->create($actor['session_id'], [
                'starts_at' => '2026-09-15T10:00:00-07:00',
                'ends_at' => '2026-09-15T11:00:00-07:00',
                'instructor_id' => $fixture['instructor']['id'],
                'course_enrollment_ids' => [$fixture['course']['id']],
            ]);
            app(GroupTrainingSessionService::class)->create($actor['session_id'], [
                'starts_at' => '2026-09-16T00:00:00-07:00',
                'ends_at' => '2026-09-16T01:00:00-07:00',
                'instructor_id' => $fixture['instructor']['id'],
                'course_enrollment_ids' => [$fixture['course']['id']],
            ]);

            $this->withSession(['auth_session_id' => $actor['session_id']])
                ->getJson('/api/v1/calendar/events?from=2026-09-15T07:00:00Z&to=2026-09-16T07:00:00Z&event_type[]=group_theory_session')
                ->assertOk()
                ->assertJsonCount(1)
                ->assertJsonPath('0.id', $group['id'])
                ->assertJsonPath('0.starts_at', '2026-09-15T17:00:00+00:00')
                ->assertJsonPath('0.ends_at', '2026-09-15T18:00:00+00:00');
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    public function test_calendar_projects_group_theory_sessions_with_existing_group_and_calendar_authorization(): void
    {
        DB::beginTransaction();
        try {
            FoundationSchema::ensureGroupTheoryMigrated();
            $fixture = $this->fixture(true);
            $actor = $fixture['actor'];
            FoundationSchema::grant($actor['membership_id'], 'group_training_sessions.view', ['organization']);
            FoundationSchema::grant($actor['membership_id'], 'group_training_sessions.create', ['organization']);

            $group = app(GroupTrainingSessionService::class)->create($actor['session_id'], [
                'starts_at' => '2026-09-11T10:00:00+02:00',
                'ends_at' => '2026-09-11T11:30:00+02:00',
                'instructor_id' => $fixture['instructor']['id'],
                'course_enrollment_ids' => [$fixture['course']['id']],
            ]);

            $this->withSession(['auth_session_id' => $actor['session_id']])
                ->getJson('/api/v1/calendar/events?from=2026-09-11T07:00:00Z&to=2026-09-11T12:00:00Z&event_type[]=group_theory_session')
                ->assertOk()
                ->assertJsonCount(1)
                ->assertJsonPath('0.id', $group['id'])
                ->assertJsonPath('0.source_kind', 'group_training_session')
                ->assertJsonPath('0.source_id', $group['id'])
                ->assertJsonPath('0.event_type', 'group_theory_session')
                ->assertJsonPath('0.name', 'Sesja teorii grupowej')
                ->assertJsonPath('0.instructor_id', $fixture['instructor']['id'])
                ->assertJsonPath('0.student_id', null)
                ->assertJsonPath('0.vehicle_id', null)
                ->assertJsonPath('0.status', 'planned');

            $this->getJson('/api/v1/calendar/events?from=2026-09-11T07:00:00Z&to=2026-09-11T12:00:00Z&student_id='.$fixture['student']['id'])
                ->assertOk()
                ->assertJsonCount(1)
                ->assertJsonPath('0.source_id', $group['id']);

            $this->getJson('/api/v1/calendar/events?from=2026-09-11T07:00:00Z&to=2026-09-11T12:00:00Z&vehicle_id='.Str::uuid7())
                ->assertOk()
                ->assertJsonCount(0);

            $this->get('/api/v1/calendar/export.ics?from=2026-09-11&to=2026-09-11')
                ->assertOk()
                ->assertSee('SUMMARY:Teoria grupowa');
        } finally {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
        }
    }

    private function fixture(bool $withCourse = false): array
    {
        $actor = FoundationSchema::actor();
        foreach ([
            'calendar.view', 'calendar.manage.organization',
            'locations.create',
            'students.view', 'students.create', 'courses.view', 'courses.create',
            'training_sessions.view', 'training_sessions.create', 'training_sessions.edit', 'training_sessions.cancel',
        ] as $permission) {
            FoundationSchema::grant($actor['membership_id'], $permission, ['organization']);
        }

        $instructor = $this->instructor($actor);
        $student = app(StudentService::class)->create(
            $actor['session_id'],
            ['first_name' => 'Anna', 'last_name' => 'Nowak', 'pesel' => '02070803628', 'no_pesel' => false],
            (string) Str::uuid7(),
        );
        $result = compact('actor', 'instructor', 'student');

        if ($withCourse) {
            $result['course'] = app(CourseEnrollmentService::class)->create(
                $actor['session_id'],
                $student['id'],
                [
                    'training_type' => 'basic',
                    'driving_category_code' => 'B',
                    'pkk_number' => 'PKK-'.str_replace('-', '', (string) Str::uuid7()),
                    'started_at' => '2026-09-11T08:00:00+02:00',
                    'declared_theory_minutes' => 0,
                    'declared_practical_minutes' => 0,
                    'recognized_external_theory_minutes' => 0,
                    'recognized_external_practical_minutes' => 0,
                    'lead_instructor_id' => $instructor['id'],
                    'location_id' => null,
                ],
                (string) Str::uuid7(),
            );
        }

        return $result;
    }

    /**
     * @param  array{organization_id:string,user_id:string,membership_id:string,session_id:string}  $actor
     * @return array<string,mixed>
     */
    private function instructor(array $actor): array
    {
        return app(StaffService::class)->create(
            $actor['session_id'],
            [
                'email' => 'calendar.'.str_replace('-', '', (string) Str::uuid7()).'@example.test',
                'first_name' => 'Jan',
                'last_name' => 'Instruktor',
                'staff_type_codes' => ['Instructor'],
                'category_ids' => [],
                'location_ids' => [],
            ],
            (string) Str::uuid7(),
        );
    }

    /** @return array<string,mixed> */
    private function payload(
        string $instructorId,
        string $startsAt = '2026-09-11T10:00:00+02:00',
        string $endsAt = '2026-09-11T11:00:00+02:00',
    ): array {
        return [
            'event_type' => 'general_event',
            'name' => 'Spotkanie',
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'student_id' => null,
            'instructor_id' => $instructorId,
            'vehicle_id' => null,
            'location_id' => null,
            'custom_meeting_place' => null,
        ];
    }

    /** @param callable():mixed $callback */
    private function captureDomainException(callable $callback): ResourceDomainException
    {
        try {
            $callback();
        } catch (ResourceDomainException $exception) {
            return $exception;
        }

        $this->fail('Expected ResourceDomainException.');
    }

    public function test_private_subscription_feed_uses_organization_local_retention_day(): void
    {
        CarbonImmutable::setTestNow('2026-09-11T02:00:00+00:00');
        try {
            $fixture = $this->fixture();
            $actor = $fixture['actor'];
            $instructorId = $fixture['instructor']['id'];
            DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'America/Los_Angeles']);
            $this->calendar()->create($actor['session_id'], $this->payload($instructorId, '2026-09-03T03:00:00Z', '2026-09-03T04:00:00Z'), (string) Str::uuid7());
            $this->calendar()->create($actor['session_id'], $this->payload($instructorId, '2026-09-03T07:00:00Z', '2026-09-03T08:00:00Z'), (string) Str::uuid7());
            $this->withSession(['auth_session_id' => $actor['session_id']]);
            $token = (string) $this->putJson('/api/v1/calendar/instructors/'.$instructorId.'/subscription', ['enabled' => true])->assertOk()->json('token');
            $this->flushSession();
            $feed = '/calendar/subscriptions/'.$actor['organization_id'].'/'.$instructorId.'.ics?token='.$token;
            $body = (string) $this->get($feed)->assertOk()->getContent();
            $this->assertSame(1, substr_count($body, 'BEGIN:VEVENT'));
            $this->assertStringContainsString('DTSTART:20260903T070000Z', $body);
            $this->assertStringNotContainsString('DTSTART:20260903T030000Z', $body);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_calendar_manual_events_and_ics_export_use_organization_timezone_and_reject_dst_folds(): void
    {
        $fixture = $this->fixture();
        DB::table('organizations')->where('id', $fixture['actor']['organization_id'])->update(['timezone' => 'America/Los_Angeles']);

        $previousLocalDay = $this->calendar()->create(
            $fixture['actor']['session_id'],
            $this->payload($fixture['instructor']['id'], '2026-09-11T00:30:00Z', '2026-09-11T01:00:00Z'),
            (string) Str::uuid7(),
        );
        $localDay = $this->calendar()->create(
            $fixture['actor']['session_id'],
            $this->payload($fixture['instructor']['id'], '2026-09-11T10:00', '2026-09-11T11:00'),
            (string) Str::uuid7(),
        );
        $this->assertSame('2026-09-11T17:00:00+00:00', CarbonImmutable::parse($localDay['starts_at'])->utc()->toIso8601String());

        $response = $this->withSession(['auth_session_id' => $fixture['actor']['session_id']])
            ->get('/api/v1/calendar/export.ics?from=2026-09-11&to=2026-09-11')->assertOk();
        $body = (string) $response->getContent();
        $this->assertSame(1, substr_count($body, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('DTSTART:20260911T170000Z', $body);
        $this->assertStringNotContainsString('DTSTART:20260911T003000Z', $body);

        $invalid = $this->captureDomainException(fn () => $this->calendar()->create(
            $fixture['actor']['session_id'],
            $this->payload($fixture['instructor']['id'], '2026-11-01T01:30', '2026-11-01T02:30'),
            (string) Str::uuid7(),
        ));
        $this->assertSame('VALIDATION_FAILED', $invalid->machineCode);
        $this->assertSame(2, DB::table('calendar_events')->where('organization_id', $fixture['actor']['organization_id'])->count());
        $this->assertNotSame($previousLocalDay['id'], $localDay['id']);
    }

    public function test_ics_export_uses_half_open_organization_local_days_across_dst_changes(): void
    {
        $fixture = $this->fixture();
        $actor = $fixture['actor'];
        $instructorId = $fixture['instructor']['id'];
        DB::table('organizations')->where('id', $actor['organization_id'])->update(['timezone' => 'Europe/Warsaw']);

        $events = [
            ['2026-03-28T22:30:00Z', '2026-03-28T22:45:00Z'],
            ['2026-03-28T23:00:00Z', '2026-03-28T23:15:00Z'],
            ['2026-03-29T01:30:00Z', '2026-03-29T01:45:00Z'],
            ['2026-03-29T22:00:00Z', '2026-03-29T22:15:00Z'],
            ['2026-10-24T21:30:00Z', '2026-10-24T21:45:00Z'],
            ['2026-10-24T22:00:00Z', '2026-10-24T22:15:00Z'],
            ['2026-10-25T00:30:00Z', '2026-10-25T00:45:00Z'],
            ['2026-10-25T01:30:00Z', '2026-10-25T01:45:00Z'],
            ['2026-10-25T23:00:00Z', '2026-10-25T23:15:00Z'],
        ];

        foreach ($events as [$startsAt, $endsAt]) {
            $this->calendar()->create(
                $actor['session_id'],
                $this->payload($instructorId, $startsAt, $endsAt),
                (string) Str::uuid7(),
            );
        }

        $this->withSession(['auth_session_id' => $actor['session_id']]);

        $spring = (string) $this->get('/api/v1/calendar/export.ics?from=2026-03-29&to=2026-03-29')
            ->assertOk()
            ->getContent();
        $this->assertSame(2, substr_count($spring, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('DTSTART:20260328T230000Z', $spring);
        $this->assertStringContainsString('DTSTART:20260329T013000Z', $spring);
        $this->assertStringNotContainsString('DTSTART:20260328T223000Z', $spring);
        $this->assertStringNotContainsString('DTSTART:20260329T220000Z', $spring);

        $fall = (string) $this->get('/api/v1/calendar/export.ics?from=2026-10-25&to=2026-10-25')
            ->assertOk()
            ->getContent();
        $this->assertSame(3, substr_count($fall, 'BEGIN:VEVENT'));
        $this->assertStringContainsString('DTSTART:20261024T220000Z', $fall);
        $this->assertStringContainsString('DTSTART:20261025T003000Z', $fall);
        $this->assertStringContainsString('DTSTART:20261025T013000Z', $fall);
        $this->assertStringNotContainsString('DTSTART:20261024T213000Z', $fall);
        $this->assertStringNotContainsString('DTSTART:20261025T230000Z', $fall);
    }
}
