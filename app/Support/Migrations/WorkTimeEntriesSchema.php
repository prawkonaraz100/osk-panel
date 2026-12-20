<?php

namespace App\Support\Migrations;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

final class WorkTimeEntriesSchema
{
    private const NODE = 'S5CAL-WORKTIME-ENTRIES';

    public static function preflight(): void
    {
        self::assertContext('preflight');

        if (Schema::hasTable('work_time_entries')) {
            throw new LogicException('work_time_entries already exists before the controlled expansion.');
        }

        foreach (['organizations', 'organization_memberships', 'staff_profiles'] as $table) {
            if (! Schema::hasTable($table)) {
                throw new LogicException("Work-time prerequisite table {$table} is missing.");
            }
        }

        if (! DB::table('pg_extension')->where('extname', 'btree_gist')->exists()) {
            throw new LogicException('The existing btree_gist extension is required for work-time overlap enforcement.');
        }
    }

    public static function expand(): void
    {
        self::assertContext('expand');

        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS organization_memberships_org_id_worktime_uidx ON organization_memberships (organization_id, id)');
        DB::statement('CREATE UNIQUE INDEX IF NOT EXISTS staff_profiles_org_id_worktime_uidx ON staff_profiles (organization_id, id)');

        DB::statement(<<<'SQL'
            CREATE TABLE work_time_entries (
                id uuid PRIMARY KEY,
                organization_id uuid NOT NULL REFERENCES organizations(id) ON DELETE RESTRICT,
                staff_profile_id uuid NOT NULL,
                starts_at timestamptz NOT NULL,
                ends_at timestamptz NOT NULL,
                break_minutes integer NOT NULL DEFAULT 0,
                status varchar(12) NOT NULL DEFAULT 'recorded'
                    CHECK (status IN ('recorded', 'voided')),
                version integer NOT NULL DEFAULT 1 CHECK (version > 0),
                created_by_membership_id uuid NOT NULL,
                updated_by_membership_id uuid NOT NULL,
                voided_by_membership_id uuid,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                voided_at timestamptz,
                CONSTRAINT work_time_entries_org_id_unique UNIQUE (organization_id, id),
                CONSTRAINT work_time_entries_interval_check CHECK (
                    ends_at > starts_at
                    AND ends_at <= starts_at + interval '24 hours'
                ),
                CONSTRAINT work_time_entries_break_check CHECK (
                    break_minutes >= 0
                    AND break_minutes <= floor(extract(epoch FROM (ends_at - starts_at)) / 60)
                ),
                CONSTRAINT work_time_entries_status_shape_check CHECK (
                    (status = 'recorded' AND voided_at IS NULL AND voided_by_membership_id IS NULL)
                    OR
                    (status = 'voided' AND voided_at IS NOT NULL AND voided_by_membership_id IS NOT NULL)
                ),
                CONSTRAINT work_time_entries_org_staff_fk
                    FOREIGN KEY (organization_id, staff_profile_id)
                    REFERENCES staff_profiles (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT work_time_entries_org_created_by_fk
                    FOREIGN KEY (organization_id, created_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT work_time_entries_org_updated_by_fk
                    FOREIGN KEY (organization_id, updated_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT work_time_entries_org_voided_by_fk
                    FOREIGN KEY (organization_id, voided_by_membership_id)
                    REFERENCES organization_memberships (organization_id, id) ON DELETE RESTRICT,
                CONSTRAINT work_time_entries_no_overlap
                    EXCLUDE USING gist (
                        organization_id WITH =,
                        staff_profile_id WITH =,
                        tstzrange(starts_at, ends_at, '[)') WITH &&
                    ) WHERE (status = 'recorded')
            )
        SQL);

        DB::statement('CREATE INDEX work_time_entries_org_staff_starts_idx ON work_time_entries (organization_id, staff_profile_id, starts_at DESC)');
        DB::statement('CREATE INDEX work_time_entries_org_starts_idx ON work_time_entries (organization_id, starts_at DESC)');
    }

    public static function validate(): void
    {
        self::assertContext('validate');

        if (! Schema::hasTable('work_time_entries')) {
            throw new LogicException('Controlled work-time expansion did not create work_time_entries.');
        }

        foreach ([
            'id', 'organization_id', 'staff_profile_id', 'starts_at', 'ends_at',
            'break_minutes', 'status', 'version', 'created_by_membership_id',
            'updated_by_membership_id', 'voided_by_membership_id', 'created_at',
            'updated_at', 'voided_at',
        ] as $column) {
            if (! Schema::hasColumn('work_time_entries', $column)) {
                throw new LogicException("Controlled work-time schema is missing {$column}.");
            }
        }

        $constraints = DB::table('pg_constraint')
            ->whereRaw("conrelid = 'work_time_entries'::regclass")
            ->pluck('conname')
            ->map(static fn ($name): string => (string) $name)
            ->all();
        foreach ([
            'work_time_entries_org_staff_fk',
            'work_time_entries_org_created_by_fk',
            'work_time_entries_org_updated_by_fk',
            'work_time_entries_org_voided_by_fk',
            'work_time_entries_interval_check',
            'work_time_entries_break_check',
            'work_time_entries_status_shape_check',
            'work_time_entries_no_overlap',
        ] as $constraint) {
            if (! in_array($constraint, $constraints, true)) {
                throw new LogicException("Controlled work-time schema is missing constraint {$constraint}.");
            }
        }

        foreach (['work_time_entries_org_staff_starts_idx', 'work_time_entries_org_starts_idx'] as $index) {
            if (DB::selectOne('SELECT 1 FROM pg_indexes WHERE schemaname = current_schema() AND indexname = ?', [$index]) === null) {
                throw new LogicException("Controlled work-time schema is missing index {$index}.");
            }
        }
    }

    private static function assertContext(string $phase): void
    {
        ControlledMigrationContext::assertActive($phase, self::NODE);
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1
            || ! Schema::hasTable('organizations') || ! Schema::hasTable('organization_memberships')) {
            throw new LogicException('Calendar worktime migration requires PostgreSQL transaction and tenant identity tables.');
        }
    }
}
