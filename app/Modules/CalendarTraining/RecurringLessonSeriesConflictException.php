<?php

namespace App\Modules\CalendarTraining;

use RuntimeException;

final class RecurringLessonSeriesConflictException extends RuntimeException
{
    /** @param list<array<string,mixed>> $results */
    public function __construct(public readonly array $results, string $message)
    {
        parent::__construct($message);
    }
}
