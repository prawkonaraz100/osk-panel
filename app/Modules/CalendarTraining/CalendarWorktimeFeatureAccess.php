<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Support\Facades\DB;

final class CalendarWorktimeFeatureAccess
{
    public function isEnabledForOrganization(string $organizationId): bool
    {
        if ($organizationId === '' || config('calendar_worktime.enabled', false) !== true) {
            return false;
        }

        $preferences = DB::table('organization_settings')->where('organization_id', $organizationId)->value('preferences');
        if (! is_string($preferences) || $preferences === '') {
            return false;
        }

        $decoded = json_decode($preferences, true);

        return is_array($decoded) && ($decoded['calendar_worktime']['enabled'] ?? false) === true;
    }
}
