<?php

namespace App\\Modules\\SalesCrm;

final class OrganizationLocalDateTime
{
    public static function toUtc(?string $value, string $timezone): ?string
    {
        return \\App\\Support\\OrganizationLocalDateTime::toUtc($value, $timezone);
    }
}
