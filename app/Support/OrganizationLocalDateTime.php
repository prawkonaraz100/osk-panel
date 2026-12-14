<?php

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Validation\ValidationException;

final class OrganizationLocalDateTime
{
    public static function toUtc(?string $value, string $timezone): ?string
    {
        if ($value === null || trim($value) === '') {
            return null;
        }

        $value = trim($value);
        if (preg_match('/\A\d{4}-\d{2}-\d{2}\z/D', $value) === 1) {
            $value .= 'T00:00:00';
        } elseif (preg_match('/\A\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}(?::\d{2})?\z/D', $value) === 1) {
            $value = str_replace(' ', 'T', $value);
            if (strlen($value) === 16) {
                $value .= ':00';
            }
        } else {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
        }

        $utc = new DateTimeZone('UTC');
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $value, $utc);
        if ($wall === false || $wall->format('Y-m-d\TH:i:s') !== $value) {
            throw ValidationException::withMessages(['datetime' => ['Podana data lub godzina jest nieprawidłowa.']]);
        }

        $zone = new DateTimeZone($timezone);
        $transitions = (array) $zone->getTransitions($wall->getTimestamp() - 172800, $wall->getTimestamp() + 172800);
        $offsets = $transitions === []
            ? [$zone->getOffset($wall)]
            : array_unique(array_column($transitions, 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $timestamp = $wall->getTimestamp() - (int) $offset;
            $candidate = (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone);
            if ($candidate->format('Y-m-d\TH:i:s') === $value) {
                $matches[] = $timestamp;
            }
        }

        if (count($matches) !== 1) {
            $message = $matches === []
                ? 'Ta godzina nie istnieje w strefie czasowej OSK z powodu zmiany czasu.'
                : 'Ta godzina występuje dwukrotnie w strefie czasowej OSK. Wybierz inną godzinę.';
            throw ValidationException::withMessages(['datetime' => [$message]]);
        }

        return (new DateTimeImmutable('@'.$matches[0]))->setTimezone($utc)->format('Y-m-d\TH:i:sP');
    }

    public static function isUniqueLocalMinute(DateTimeImmutable $instant, string $timezone): bool
    {
        $zone = new DateTimeZone($timezone);
        $local = $instant->setTimezone($zone)->format('Y-m-d H:i');
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $local, new DateTimeZone('UTC'));
        if ($wall === false) {
            return false;
        }

        $transitions = (array) $zone->getTransitions($wall->getTimestamp() - 86400, $wall->getTimestamp() + 86400);
        $offsets = $transitions === []
            ? [$zone->getOffset($wall)]
            : array_unique(array_map(static fn (array $transition): int => (int) $transition['offset'], $transitions));
        $matches = 0;
        foreach ($offsets as $offset) {
            $candidate = (new DateTimeImmutable('@'.($wall->getTimestamp() - $offset)))->setTimezone($zone);
            if ($candidate->format('Y-m-d H:i') === $local) {
                $matches++;
            }
        }

        return $matches === 1;
    }
}
