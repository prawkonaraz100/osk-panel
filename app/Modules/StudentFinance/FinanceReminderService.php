<?php

namespace App\Modules\StudentFinance;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class FinanceReminderService
{
    public const TYPES = ['finance.payment_due', 'finance.payment_overdue'];

    public function run(): int
    {
        $created = 0;
        $organizations = DB::table('organizations')
            ->where('status', 'active')
            ->orderBy('id')
            ->cursor(['id', 'timezone']);

        foreach ($organizations as $organization) {
            $organizationId = (string) $organization->id;
            $timezone = (string) $organization->timezone;
            $asOfUtc = Carbon\CarbonImmutable::now('UTC');
            $localNow = $asOfUtc->setTimezone($timezone);
            $today = $localNow->toDateString();
            $until = $localNow->addDays(3)->toDateString();
            $candidates = DB::table('student_charges')
                ->where('organization_id', $organizationId)
                ->whereNull('cancelled_at')
                ->whereNotNull('due_at')
                ->where('due_at', '<=', $until)
                ->where('amount_minor', '>', 0)
                ->select(['id', 'organization_id'])
                ->orderBy('id')
                ->cursor();

            foreach ($candidates as $candidate) {
                $created += DB::transaction(function () use ($candidate, $today, $until): int {
                    $organizationId = (string) $candidate->organization_id;
                    $organization = DB::table('organizations')->where('id', $organizationId)
                        ->where('status', 'active')->lockForUpdate()->first();
                    if ($organization === null) {
                        return 0;
                    }
                    $preferences = json_decode((string) DB::table('organization_settings')
                        ->where('organization_id', $organizationId)->value('preferences'), true);
                    if (! is_array($preferences) || ($preferences['finance_reminders']['enabled'] ?? false) !== true) {
                        return 0;
                    }
    
                    $charge = DB::table('student_charges')->where('organization_id', $organizationId)
                        ->where('id', $candidate->id)->whereNull('cancelled_at')
                        ->whereNotNull('due_at')->where('due_at', '<=', $until)->lockForUpdate()->first();
                    if ($charge === null) {
                        return 0;
                    }
                    $paid = (int) DB::table('student_payments')->where('organization_id', $organizationId)
                        ->where('charge_id', $charge->id)->whereNull('reversed_at')->sum('amount_minor');
                    if ((int) $charge->amount_minor <= $paid) {
                        return 0;
                    }
    
                    $type = (string) $charge->due_at < $today ? 'finance.payment_overdue' : 'finance.payment_due';
                    $recipients = DB::table('organization_memberships as m')
                        ->join('users as u', 'u.id', '=', 'm.user_id')
                        ->join('membership_permissions as p', 'p.membership_id', '=', 'm.id')
                        ->join('membership_permission_scopes as s', function ($join): void {
                            $join->on('s.membership_id', '=', 'm.id')->on('s.permission_code', '=', 'p.permission_code');
                        })
                        ->join('permission_scope_options as o', function ($join): void {
                            $join->on('o.permission_code', '=', 's.permission_code')->on('o.scope_code', '=', 's.scope_code');
                        })
                        ->where('m.organization_id', $organizationId)->where('m.status', 'active')
                        ->where('u.status', 'active')->where('p.permission_code', 'student_finance.view')
                        ->where('p.granted', true)->where('s.scope_code', 'organization')
                        ->where('o.resolver_code', 'tenant_resource')->distinct()->get(['m.id', 'm.user_id']);
                    if ($recipients->isEmpty()) {
                        return 0;
                    }
    
                    $event = DB::table('domain_events')->where('organization_id', $organizationId)
                        ->where('event_scope', 'organization')->where('aggregate_type', 'student_charge')
                        ->where('aggregate_id', $charge->id)->where('event_type', $type)->first(['id']);
                    $eventId = $event === null ? (string) Str::uuid7() : (string) $event->id;
                    if ($event === null) {
                        DB::table('domain_events')->insert([
                            'id' => $eventId,
                            'event_scope' => 'organization',
                            'organization_id' => $organizationId,
                            'event_type' => $type,
                            'aggregate_reference_mode' => 'snapshot_only',
                            'aggregate_type' => 'student_charge',
                            'aggregate_id' => $charge->id,
                            'request_id' => (string) Str::uuid7(),
                            'causation_event_id' => null,
                            'required_audit_log_id' => null,
                            'occurred_at' => now(),
                            'created_at' => now(),
                        ]);
                    }
    
                    $count = 0;
                    foreach ($recipients as $recipient) {
                        if (DB::table('notifications')->where('organization_id', $organizationId)
                            ->where('source_event_id', $eventId)->where('organization_membership_id', $recipient->id)->exists()) {
                            continue;
                        }
                        DB::table('notifications')->insert([
                            'id' => (string) Str::uuid7(),
                            'organization_id' => $organizationId,
                            'source_event_id' => $eventId,
                            'organization_membership_id' => $recipient->id,
                            'user_id' => $recipient->user_id,
                            'audience_kind' => 'direct_membership',
                            'type' => $type,
                            'payload' => json_encode([
                                'message' => $type === 'finance.payment_overdue'
                                    ? 'Należność po terminie płatności. Sprawdź aktualne rozliczenia.'
                                    : 'Zbliża się termin płatności. Sprawdź aktualne rozliczenia.',
                            ], JSON_THROW_ON_ERROR),
                            'read_at' => null,
                            'created_at' => now(),
                        ]);
                        $count++;
                    }
    
                    return $count;
                    });
            }
        }

        return $created;
    }
}
