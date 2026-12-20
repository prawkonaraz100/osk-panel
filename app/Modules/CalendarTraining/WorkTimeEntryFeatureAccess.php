<?php

namespace App\Modules\CalendarTraining;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class WorkTimeEntryFeatureAccess
{
    public function globalEnabled(): bool
    {
        return config('calendar_worktime.enabled', false) === true;
    }

    /** @phpstan-impure */
    public function isEnabledForOrganization(string $organizationId): bool
    {
        if (! $this->globalEnabled() || ! Str::isUuid($organizationId)) {
            return false;
        }

        return DB::table('organization_settings')
            ->where('organization_id', $organizationId)
            ->whereRaw("COALESCE(preferences #>> '{calendar_worktime,enabled}', 'false') = 'true'")
            ->exists();
    }
}
