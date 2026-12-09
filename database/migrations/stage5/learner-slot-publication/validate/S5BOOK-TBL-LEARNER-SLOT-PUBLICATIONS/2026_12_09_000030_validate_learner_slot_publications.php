<?php

use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('validate', 'S5BOOK-TBL-LEARNER-SLOT-PUBLICATIONS');

        if (DB::connection()->getDriverName() !== 'pgsql' || ! Schema::hasTable('learner_slot_publications')) {
            throw new LogicException('Learner publication table is missing during validation.');
        }

        if (Schema::getColumnListing('learner_slot_publications') !== [
            'id', 'organization_id', 'availability_slot_id', 'slot_version', 'driving_category_id',
            'published_by_membership_id', 'published_at', 'withdrawn_by_membership_id', 'withdrawn_at',
        ]) {
            throw new LogicException('Learner publication column shape mismatch.');
        }

        $expected = [
            'learner_slot_publications_category_fk',
            'learner_slot_publications_pkey',
            'learner_slot_publications_publisher_fk',
            'learner_slot_publications_slot_fk',
            'learner_slot_publications_version_check',
            'learner_slot_publications_withdrawal_check',
            'learner_slot_publications_withdrawer_fk',
        ];
        $constraints = DB::table('pg_constraint as c')
            ->join('pg_class as t', 't.oid', '=', 'c.conrelid')
            ->join('pg_namespace as ns', 'ns.oid', '=', 't.relnamespace')
            ->whereRaw('ns.nspname = current_schema()')
            ->where('t.relname', 'learner_slot_publications')
            ->where('c.convalidated', true)
            ->orderBy('c.conname')
            ->pluck('c.conname')
            ->all();
        if ($constraints !== $expected) {
            throw new LogicException('Learner publication validated constraint set mismatch.');
        }

        $index = DB::selectOne(<<<'SQL'
SELECT 1
FROM pg_index i
JOIN pg_class idx ON idx.oid = i.indexrelid
JOIN pg_class tbl ON tbl.oid = i.indrelid
JOIN pg_namespace ns ON ns.oid = tbl.relnamespace
WHERE ns.nspname = current_schema()
  AND tbl.relname = 'learner_slot_publications'
  AND idx.relname = 'learner_slot_publications_one_current'
  AND i.indisunique AND i.indisvalid
  AND pg_get_indexdef(i.indexrelid, 1, true) = 'organization_id'
  AND pg_get_indexdef(i.indexrelid, 2, true) = 'availability_slot_id'
  AND i.indnatts = 2
  AND pg_get_expr(i.indpred, i.indrelid) = '(withdrawn_at IS NULL)'
SQL);
        $trigger = DB::selectOne(<<<'SQL'
SELECT 1
FROM pg_trigger tr
JOIN pg_class tbl ON tbl.oid = tr.tgrelid
JOIN pg_namespace ns ON ns.oid = tbl.relnamespace
JOIN pg_proc p ON p.oid = tr.tgfoid
WHERE ns.nspname = current_schema()
  AND tbl.relname = 'learner_slot_publications'
  AND tr.tgname = 'learner_slot_publication_history_guard'
  AND NOT tr.tgisinternal
  AND tr.tgenabled = 'O'
  AND tr.tgtype = 31
  AND p.proname = 'learner_slot_publication_history_guard'
SQL);
        if ($index === null || $trigger === null || DB::table('learner_slot_publications')->exists()) {
            throw new LogicException('Learner publication requires exact unique current index, history guard and zero legacy publications.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for learner slot publication.');
    }
};
