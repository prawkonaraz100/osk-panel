<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use LogicException;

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
            throw new LogicException('Organization feature access table is missing required columns.');
        }

        $nonNullableTimestamps = DB::table('information_schema.columns')
            ->where('table_schema', 'public')
            ->where('table_name', 'organization_feature_access')
            ->whereIn('column_name', ['created_at', 'updated_at'])
            ->where('is_nullable', 'NO')
            ->count();
        if ($nonNullableTimestamps !== 2) {
            throw new LogicException('Organization feature access timestamps must be non-null.');
        }

        $constraints = DB::table('pg_constraint as con')
            ->join('pg_class as relation', 'relation.oid', '=', 'con.conrelid')
            ->where('relation.relname', 'organization_feature_access')
            ->whereIn('con.conname', [
                'organization_feature_access_pk',
                'organization_feature_access_org_fk',
                'organization_feature_access_feature_code_check',
                'organization_feature_access_version_check',
            ])
            ->pluck('con.conname')
            ->all();
        $required = [
            'organization_feature_access_pk',
            'organization_feature_access_org_fk',
            'organization_feature_access_feature_code_check',
            'organization_feature_access_version_check',
        ];
        sort($required, SORT_STRING);
        sort($constraints, SORT_STRING);
        if ($constraints !== $required) {
            throw new LogicException('Organization feature access constraints are missing or unexpected.');
        }
        if (DB::table('organization_feature_access')->where('feature_code', '<>', 'sales_crm')->exists()) {
            throw new LogicException('Unexpected organization feature code exists in the CRM access table.');
        }
    }
};
