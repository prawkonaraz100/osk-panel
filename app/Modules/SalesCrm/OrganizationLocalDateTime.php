<?php

namespace App\Modules\SalesCrm;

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
        if (preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(?::\d{2})?\z/D', $value) !== 1) {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:sP');
        }

        $wallTime = strlen($value) === 16 ? $value.':00' : $value;
        $utc = new DateTimeZone('UTC');
        $wall = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:s', $wallTime, $utc);
        if ($wall === false || $wall->format('Y-m-d\TH:i:s') !== $wallTime) {
            throw ValidationException::withMessages(['datetime' => ['Podana data lub godzina jest nieprawidłowa.']]);
        }

        $zone = new DateTimeZone($timezone);
        $transitions = $zone->getTransitions($wall->getTimestamp() - 172800, $wall->getTimestamp() + 172800);
        if ($transitions === false) {
            throw ValidationException::withMessages(['datetime' => ['Strefa czasowa OSK jest nieprawidłowa.']]);
        }

        $offsets = array_unique(array_column($transitions, 'offset'));
        $matches = [];
        foreach ($offsets as $offset) {
            $timestamp = $wall->getTimestamp() - (int) $offset;
            $candidate = (new DateTimeImmutable('@'.$timestamp))->setTimezone($zone);
            if ($candidate->format('Y-m-d\TH:i:s') === $wallTime) {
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
}
