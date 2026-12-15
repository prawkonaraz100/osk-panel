<?php

namespace App\\Modules\\CommerceDashboard;

use App\\Modules\\FormalDocuments\\FormalTrainingDocumentService;
use App\\Modules\\IdentityTenant\\TenantAuthorizer;
use App\\Modules\\StudentsCourses\\StudentCourseScopeAuthorizer;
use Carbon\\CarbonImmutable;
use DateTimeZone;
use Illuminate\\Auth\\Access\\AuthorizationException;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;
use Throwable;

final class FormalDocumentFreshnessProjection
{
    private const DOCUMENT_TYPES = ['training_record_card', 'theory_delivery_journal'];

    private const SOURCE_TABLES = [
        'course_enrollments',
        'students',
        'driving_categories',
        'staff_profiles',
        'training_requirement_profiles',
        'training_hour_ledger_entries',
        'training_sessions',
        'recognized_external_training',
        'formal_training_documents',
    ];

    public function __construct(
        private readonly TenantAuthorizer $tenantAuthorizer,
        private readonly StudentCourseScopeAuthorizer $studentScope,
        private readonly FormalTrainingDocumentService $documents,
    ) {}

    /** @return array<string,mixed>|null Null means the domain is not authorized. */
    public function get(string $sessionId, string $organizationId, CarbonImmutable $asOf): ?array
    {
        $membership = $this->tenantAuthorizer->activeMembershipForSession($sessionId);
        if (! hash_equals($organizationId, $membership['organization_id'])) {
            throw new AuthorizationException('Dashboard organization context changed.');
        }

        try {
            $visibility = $this->studentScope->visibility($sessionId, 'formal_documents.view');
        } catch (AuthorizationException) {
            return null;
        }

        if (! hash_equals($organizationId, $visibility['membership']['organization_id'])
            || ! hash_equals($membership['id'], $visibility['membership']['id'])) {
            throw new AuthorizationException('Dashboard organization context changed.');
        }

        $timezone = DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $timezone = is_string($timezone) ? trim($timezone) : '';
        $unavailable = $this->unavailablePayload($asOf, $timezone);

        if ($timezone === '') {
            return $unavailable;
        }

        try {
            new DateTimeZone($timezone);
            foreach (self::SOURCE_TABLES as $table) {
                if (! Schema::hasTable($table)) {
                    return $unavailable;
                }
            }

            $courses = DB::table('course_enrollments as c')
                ->join('students as s', function ($join): void {
                    $join->on('s.id', '=', 'c.student_id')
                        ->on('s.organization_id', '=', 'c.organization_id');
                })
                ->where('c.organization_id', $organizationId)
                ->whereNull('s.archived_at')
                ->whereNull('c.cancelled_at')
                ->whereNull('c.completed_at')
                ->whereNull('c.interrupted_at');

            if (! $visibility['unrestricted']) {
                $courses->whereIn('c.student_id', $visibility['student_ids']);
            }

            $documentCounts = [];
            foreach (self::DOCUMENT_TYPES as $documentType) {
                $documentCounts[$documentType] = [
                    'fresh' => 0,
                    'missing' => 0,
                    'regeneration_required' => 0,
                    'unavailable' => 0,
                ];
            }

            $populationCount = 0;
            $requiringRegeneration = 0;
            $bothFresh = 0;
            $courseUnavailable = 0;

            foreach ($courses->select('c.*')->orderBy('c.id')->cursor() as $course) {
                $populationCount++;
                $states = $this->documents->dashboardFreshnessForCourse($organizationId, $course);
                $hasRegeneration = false;
                $hasUnavailable = false;
                $allFresh = true;

                foreach (self::DOCUMENT_TYPES as $documentType) {
                    $state = $states[$documentType] ?? 'unavailable';
                    if (! isset($documentCounts[$documentType][$state])) {
                        $state = 'unavailable';
                    }
                    $documentCounts[$documentType][$state]++;

                    $hasRegeneration = $hasRegeneration || in_array($state, ['missing', 'regeneration_required'], true);
                    $hasUnavailable = $hasUnavailable || $state === 'unavailable';
                    $allFresh = $allFresh && $state === 'fresh';
                }

                if ($hasRegeneration) {
                    $requiringRegeneration++;
                }
                if ($hasUnavailable) {
                    $courseUnavailable++;
                }
                if ($allFresh) {
                    $bothFresh++;
                }
            }

            return [
                'available' => true,
                'as_of' => $asOf->toIso8601String(),
                'timezone' => $timezone,
                'counts_are_non_additive' => true,
                'population_count' => $populationCount,
                'document_types' => $documentCounts,
                'courses_requiring_regeneration' => $requiringRegeneration,
                'courses_both_fresh' => $bothFresh,
                'courses_freshness_unavailable' => $courseUnavailable,
            ];
        } catch (Throwable) {
            return $unavailable;
        }
    }

    /** @return array<string,mixed> */
    private function unavailablePayload(CarbonImmutable $asOf, string $timezone): array
    {
        $documentTypes = [];
        foreach (self::DOCUMENT_TYPES as $documentType) {
            $documentTypes[$documentType] = [
                'fresh' => null,
                'missing' => null,
                'regeneration_required' => null,
                'unavailable' => null,
            ];
        }

        return [
            'available' => false,
            'as_of' => $asOf->toIso8601String(),
            'timezone' => $timezone,
            'counts_are_non_additive' => true,
            'population_count' => null,
            'document_types' => $documentTypes,
            'courses_requiring_regeneration' => null,
            'courses_both_fresh' => null,
            'courses_freshness_unavailable' => null,
        ];
    }
}
