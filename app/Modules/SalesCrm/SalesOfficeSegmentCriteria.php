<?php

namespace App\Modules\SalesCrm;

use Carbon\CarbonImmutable;
use Illuminate\Validation\ValidationException;

final class SalesOfficeSegmentCriteria
{
    private const LEAD_STATUSES = ['new', 'contacted', 'qualified', 'offer_sent', 'enrolled', 'lost', 'withdrawn'];

    private const COURSE_STATUSES = ['active', 'completed', 'interrupted', 'cancelled'];

    private const COURSE_STAGES = ['unassigned', 'theory', 'practice', 'documentation', 'word_exam', 'supplementary_training', 'training_completed'];

    /**
     * @param  array<string,mixed>  $filters
     * @return array<string,mixed>
     */
    public function validate(string $subjectType, array $filters): array
    {
        $allowed = $subjectType === 'lead'
            ? ['status', 'category', 'overdue']
            : ['status', 'stage', 'course_id', 'category', 'overdue', 'no_progress', 'next_due_before'];

        if (! in_array($subjectType, ['lead', 'student'], true)
            || array_diff(array_keys($filters), $allowed) !== []) {
            throw ValidationException::withMessages(['filters' => ['Nieznane kryterium segmentu.']]);
        }

        if (isset($filters['status'])) {
            if (! is_array($filters['status']) || ! array_is_list($filters['status'])) {
                throw ValidationException::withMessages(['filters.status' => ['Statusy muszą być listą.']]);
            }
            $statuses = array_values(array_unique($filters['status']));
            $valid = $subjectType === 'lead' ? self::LEAD_STATUSES : self::COURSE_STATUSES;
            if ($statuses === [] || array_filter($statuses, static fn ($status): bool => ! is_string($status)) !== [] || array_diff($statuses, $valid) !== []) {
                throw ValidationException::withMessages(['filters.status' => ['Nieobsługiwany status.']]);
            }
            $filters['status'] = $statuses;
        }

        if (isset($filters['stage']) && ! in_array($filters['stage'], self::COURSE_STAGES, true)) {
            throw ValidationException::withMessages(['filters.stage' => ['Nieobsługiwany etap kursu.']]);
        }

        if (isset($filters['course_id'])
            && (! is_string($filters['course_id']) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $filters['course_id']))) {
            throw ValidationException::withMessages(['filters.course_id' => ['Nieprawidłowy identyfikator kursu.']]);
        }

        if (isset($filters['category']) && $subjectType === 'lead'
            && (! is_string($filters['category']) || ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/i', $filters['category']))) {
            throw ValidationException::withMessages(['filters.category' => ['Nieprawidłowy identyfikator kategorii.']]);
        }
        if (isset($filters['category']) && $subjectType === 'student'
            && (! is_string($filters['category']) || ! preg_match('/^[A-Z0-9_-]{1,16}$/i', $filters['category']))) {
            throw ValidationException::withMessages(['filters.category' => ['Nieprawidłowa kategoria.']]);
        }

        foreach (['overdue', 'no_progress'] as $flag) {
            if (isset($filters[$flag]) && ! is_bool($filters[$flag])) {
                throw ValidationException::withMessages(['filters.'.$flag => ['Wartość musi być logiczna.']]);
            }
        }

        if (isset($filters['next_due_before'])) {
            if (! is_string($filters['next_due_before'])) {
                throw ValidationException::withMessages(['filters.next_due_before' => ['Nieprawidłowy termin.']]);
            }
            try {
                $date = CarbonImmutable::parse($filters['next_due_before']);
            } catch (\Throwable) {
                throw ValidationException::withMessages(['filters.next_due_before' => ['Nieprawidłowy termin.']]);
            }
            $filters['next_due_before'] = $date->utc()->toIso8601String();
        }

        return $filters;
    }
}
