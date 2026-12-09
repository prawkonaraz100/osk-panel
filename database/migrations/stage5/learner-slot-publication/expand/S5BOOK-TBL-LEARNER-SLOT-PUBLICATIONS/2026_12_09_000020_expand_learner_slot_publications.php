<?php

use App\Support\Migrations\CandidateKeyWriteFence;
use App\Support\Migrations\ControlledMigrationContext;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        ControlledMigrationContext::assertActive('expand', 'S5BOOK-TBL-LEARNER-SLOT-PUBLICATIONS');

        if (DB::connection()->getDriverName() !== 'pgsql' || Schema::hasTable('learner_slot_publications')) {
            throw new LogicException('Learner publication expand requires PostgreSQL and an absent target table.');
        }

        CandidateKeyWriteFence::install('S5BOOK-TBL-LEARNER-SLOT-PUBLICATIONS', [
            [
                'name' => 'availability_slot_candidate_key_org_id',
                'table' => 'availability_slots',
                'columns' => ['organization_id', 'id'],
            ],
            [
                'name' => 'organization_membership_candidate_key_org_id',
                'table' => 'organization_memberships',
                'columns' => ['organization_id', 'id'],
            ],
        ]);

        DB::statement(<<<'SQL'
CREATE TABLE learner_slot_publications (
    id uuid NOT NULL,
    organization_id uuid NOT NULL,
    availability_slot_id uuid NOT NULL,
    slot_version bigint NOT NULL,
    driving_category_id uuid NOT NULL,
    published_by_membership_id uuid NOT NULL,
    published_at timestamptz NOT NULL,
    withdrawn_by_membership_id uuid NULL,
    withdrawn_at timestamptz NULL,
    CONSTRAINT learner_slot_publications_pkey PRIMARY KEY (id),
    CONSTRAINT learner_slot_publications_slot_fk
        FOREIGN KEY (organization_id, availability_slot_id)
        REFERENCES availability_slots (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_slot_publications_publisher_fk
        FOREIGN KEY (organization_id, published_by_membership_id)
        REFERENCES organization_memberships (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_slot_publications_withdrawer_fk
        FOREIGN KEY (organization_id, withdrawn_by_membership_id)
        REFERENCES organization_memberships (organization_id, id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_slot_publications_category_fk
        FOREIGN KEY (driving_category_id)
        REFERENCES driving_categories (id) ON UPDATE RESTRICT ON DELETE RESTRICT,
    CONSTRAINT learner_slot_publications_version_check CHECK (slot_version >= 1),
    CONSTRAINT learner_slot_publications_withdrawal_check CHECK (
        (withdrawn_at IS NULL AND withdrawn_by_membership_id IS NULL)
        OR (withdrawn_at IS NOT NULL AND withdrawn_by_membership_id IS NOT NULL AND withdrawn_at >= published_at)
    )
)
SQL);
        DB::statement('CREATE UNIQUE INDEX learner_slot_publications_one_current ON learner_slot_publications (organization_id, availability_slot_id) WHERE withdrawn_at IS NULL');

        DB::unprepared(<<<'SQL'
CREATE FUNCTION learner_slot_publication_history_guard() RETURNS trigger
LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'DELETE' THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'learner publication history cannot be deleted';
    END IF;
    IF TG_OP = 'INSERT' THEN
        IF NEW.withdrawn_at IS NOT NULL OR NEW.withdrawn_by_membership_id IS NOT NULL THEN
            RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'new learner publication must be unwithdrawn';
        END IF;
        RETURN NEW;
    END IF;
    IF OLD.withdrawn_at IS NOT NULL
       OR NEW.withdrawn_at IS NULL
       OR ROW(NEW.id, NEW.organization_id, NEW.availability_slot_id, NEW.slot_version,
              NEW.driving_category_id, NEW.published_by_membership_id, NEW.published_at)
          IS DISTINCT FROM
          ROW(OLD.id, OLD.organization_id, OLD.availability_slot_id, OLD.slot_version,
              OLD.driving_category_id, OLD.published_by_membership_id, OLD.published_at) THEN
        RAISE EXCEPTION USING ERRCODE = '23514', MESSAGE = 'learner publication history is immutable except terminal withdrawal';
    END IF;
    RETURN NEW;
END;
$$;
CREATE TRIGGER learner_slot_publication_history_guard
BEFORE INSERT OR UPDATE OR DELETE ON learner_slot_publications
FOR EACH ROW EXECUTE FUNCTION learner_slot_publication_history_guard()
SQL);

        if (! Schema::hasTable('learner_slot_publications')) {
            throw new LogicException('Learner publication expand postcondition failed.');
        }
    }

    public function down(): void
    {
        throw new LogicException('Automatic destructive down is forbidden for learner slot publication.');
    }
};
