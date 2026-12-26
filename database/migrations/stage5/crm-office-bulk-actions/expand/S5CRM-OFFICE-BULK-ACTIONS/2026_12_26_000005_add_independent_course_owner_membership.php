<?php

use App\\Support\\Migrations\\ControlledMigrationContext;
use Illuminate\\Database\\Migrations\\Migration;
use Illuminate\\Database\\Schema\\Blueprint;
use Illuminate\\Support\\Facades\\DB;
use Illuminate\\Support\\Facades\\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5CRM-OFFICE-BULK-ACTIONS');
        if (DB::connection()->getDriverName() !== 'pgsql' || DB::transactionLevel() < 1) {
            throw new LogicException('Course owner expansion requires a controlled PostgreSQL transaction.');
        }
        Schema::table('course_enrollments', function (Blueprint $table): void {
            $table->uuid('owner_membership_id')->nullable();
            $table->foreign(['organization_id', 'owner_membership_id'], 'course_enrollments_owner_membership_fk')
                ->references(['organization_id', 'id'])->on('organization_memberships')
                ->restrictOnUpdate()->restrictOnDelete();
        });
        DB::statement('CREATE INDEX course_enrollments_owner_membership_idx ON course_enrollments (organization_id, owner_membership_id) WHERE owner_membership_id IS NOT NULL');
    }

    public function down(): void
    {
        throw new LogicException('Course owner migration requires an explicit reviewed recovery plan; automatic down is forbidden.');
    }
};
