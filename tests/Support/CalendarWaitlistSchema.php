<?php

namespace Tests\Support;

use App\Support\Migrations\Stage5CalendarInternalWaitlistMigrationPlan;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class CalendarWaitlistSchema
{
    public static function ensureMigrated(): void
    {
        $plan = app(Stage5CalendarInternalWaitlistMigrationPlan::class);
        $plan->validate();
        $applied = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        foreach (['preflight', 'expand', 'validate'] as $phase) {
            $steps = $plan->phaseSteps($phase);
            $missing = array_filter(
                $steps,
                static fn (array $step): bool => in_array($step['migration_name'], $applied, true) === false,
            );
            if ($missing === []) {
                continue;
            }

            $exit = Artisan::call('migration:stage5:calendar-waitlist:controlled', [
                '--plan' => $plan->identity(),
                '--execution' => $plan->executionIdentity(),
                '--phase' => $phase,
                '--force' => true,
            ]);
            if ($exit !== 0) {
                throw new LogicException('Stage-5 calendar waitlist controlled migration failed: '.Artisan::output());
            }
            $applied = DB::table('migrations')->pluck('migration')->all();
        }
    }
}
