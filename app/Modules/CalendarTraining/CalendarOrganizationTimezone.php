<?php

namespace App\Modules\CalendarTraining;

use App\Modules\ResourcesCore\ResourceDomainException;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Support\Facades\DB;

final class CalendarOrganizationTimezone
{
    public static function forOrganization(string $organizationId): string
    {
        $timezone = DB::table('organizations')->where('id', $organizationId)->value('timezone');
        if (! is_string($timezone) || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw ResourceDomainException::conflict('The organization must have a valid IANA timezone before calendar operations can continue.');
        }

        return $timezone;
    }

    public static function isUniqueLocalMinute(CarbonImmutable $instant, string $timezone): bool
    {
        $zone = new DateTimeZone($timezone);
        $local = $instant->setTimezone($zone)->format('Y-m-d H:i');
        $wallClock = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new DateTimeZone('UTC'));
        if ($wallClock === false) {
            return false;
        }

        $transitions = (array) $zone->getTransitions($wallClock->getTimestamp() - 86400, $wallClock->getTimestamp() + 86400);
        $offsets = $transitions === []
            ? [$zone->getOffset($instant->toDateTimeImmutable())]
            : array_unique(array_map(static fn (array $transition): int => (int) $transition['offset'], $transitions));
        $matches = 0;
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($wallClock->getTimestamp() - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i') === $local) {
                $matches++;
            }
        }

        return $matches === 1;
    }
}
