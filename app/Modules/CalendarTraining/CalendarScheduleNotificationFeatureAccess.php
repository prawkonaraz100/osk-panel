<?php

namespace App\Modules\CalendarTraining;

final class CalendarScheduleNotificationFeatureAccess
{
    public function isEnabledForOrganization(string $organizationId): bool
    {
        return $organizationId !== ''
            && config('calendar_schedule_notifications.enabled', false) === true;
    }
}
