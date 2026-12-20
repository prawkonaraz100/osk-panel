<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumns('organization_feature_access', [
            'organization_id',
            'feature_code',
            'enabled',
            'version',
            'created_at',
            'updated_at',
        ])) {
            throw new \LogicException('Organization feature access table is missing required columns.');
        }

        $nonNullableTimestamps = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('table_name', 'organization_feature_access')
            ->whereIn('column_name', ['created_at', 'updated_at'])
            ->where('is_nullable', 'NO')
            ->count();
        if ($nonNullableTimestamps !== 2) {
            throw new \LogicException('Organization feature access timestamps must be non-null.');
        }

        $constraints = DB::select(<<<'SQL'
SELECT contype, pg_get_constraintdef(oid) AS definition
FROM pg_constraint
WHERE conrelid = 'organization_feature_access'::regclass
SQL);
        $hasPrimaryKey = false;
        $hasTenantForeignKey = false;
        $hasFeatureCodeCheck = false;
        $hasVersionCheck = false;
        foreach ($constraints as $constraint) {
            $type = (string) $constraint->contype;
            $definition = (string) $constraint->definition;
            if ($type === 'p') {
                $hasPrimaryKey = true;
            }
            if ($type === 'f') {
                $hasTenantForeignKey = true;
            }
            if ($type === 'c' && str_contains($definition, 'feature_code')
                && str_contains($definition, 'sales_crm')) {
                $hasFeatureCodeCheck = true;
            }
            if ($type === 'c' && str_contains($definition, 'version')
                && str_contains($definition, '1')) {
                $hasVersionCheck = true;
            }
        }

        if (! $hasPrimaryKey || ! $hasTenantForeignKey || ! $hasFeatureCodeCheck || ! $hasVersionCheck) {
            throw new \LogicException('Organization feature access is missing a primary key, tenant foreign key, or feature/version check constraint.');
        }
        if (DB::table('organization_feature_access')->where('feature_code', '<>', 'sales_crm')->exists()) {
            throw new \LogicException('Unexpected organization feature code exists in the CRM access table.');
        }
    }
};
