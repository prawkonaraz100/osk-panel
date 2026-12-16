<?php

namespace App\Support\Migrations\TriggerGuards;

final class GroupTrainingLedgerFinalStateGuards
{
    /**
     * @return list<array{
     *   name: string,
     *   body: string,
     *   triggers: list<array{
     *     table: string,
     *     timing: 'AFTER',
     *     events: list<'INSERT'|'UPDATE'|'DELETE'>,
     *     constraint: bool,
     *     deferrable: bool,
     *     initially_deferred: bool
     *   }>
     * }>
     */
    public static function definitions(): array
    {
        return [
            [
                'name' => 'group_training_ledger_final_state',
                'body' => <<<'PLPGSQL'
DECLARE
    v_owner_id uuid;
    v_org_id uuid;
    v_session group_training_sessions%ROWTYPE;
    v_entry_count integer;
    v_bad_count integer;
    v_participant record;
    v_credit_count integer;
    v_net_minutes bigint;
BEGIN
    IF TG_TABLE_NAME = 'training_hour_ledger_entries' THEN
        IF TG_OP = 'DELETE' THEN
            IF OLD.group_training_session_id IS NULL THEN
                RETURN NULL;
            END IF;
            v_owner_id := OLD.group_training_session_id;
            v_org_id := OLD.organization_id;
        ELSE
            IF TG_OP = 'UPDATE'
               AND (
                   OLD.group_training_session_id IS DISTINCT FROM NEW.group_training_session_id
                   OR OLD.organization_id IS DISTINCT FROM NEW.organization_id
               ) THEN
                RAISE EXCEPTION USING
                    ERRCODE = '23514',
                    MESSAGE = 'group training ledger owner identity is immutable';
            END IF;
            IF NEW.group_training_session_id IS NULL THEN
                RETURN NULL;
            END IF;
            v_owner_id := NEW.group_training_session_id;
            v_org_id := NEW.organization_id;
        END IF;
    ELSIF TG_TABLE_NAME = 'group_training_sessions' THEN
        IF TG_OP = 'DELETE' THEN
            v_owner_id := OLD.id;
            v_org_id := OLD.organization_id;
        ELSE
            v_owner_id := NEW.id;
            v_org_id := NEW.organization_id;
        END IF;
    ELSIF TG_TABLE_NAME = 'group_training_session_participants' THEN
        IF TG_OP = 'DELETE' THEN
            v_owner_id := OLD.group_training_session_id;
            v_org_id := OLD.organization_id;
        ELSE
            v_owner_id := NEW.group_training_session_id;
            v_org_id := NEW.organization_id;
        END IF;
    ELSE
        RAISE EXCEPTION USING
            ERRCODE = '23514',
            MESSAGE = 'unsupported group training ledger owner table';
    END IF;

    SELECT * INTO v_session
      FROM group_training_sessions
     WHERE id = v_owner_id
       AND organization_id = v_org_id;

    IF NOT FOUND THEN
        SELECT COUNT(*) INTO v_entry_count
          FROM training_hour_ledger_entries
         WHERE organization_id = v_org_id
           AND group_training_session_id = v_owner_id;

        IF v_entry_count <> 0 THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'missing group training session must have zero ledger entries';
        END IF;
        RETURN NULL;
    END IF;

    SELECT COUNT(*) INTO v_entry_count
      FROM training_hour_ledger_entries
     WHERE organization_id = v_session.organization_id
       AND group_training_session_id = v_session.id;

    IF v_session.status IN ('planned', 'cancelled') THEN
        IF v_entry_count <> 0 THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'planned or cancelled group session cannot have ledger entries';
        END IF;

        SELECT COUNT(*) INTO v_bad_count
          FROM group_training_session_participants
         WHERE organization_id = v_session.organization_id
           AND group_training_session_id = v_session.id
           AND credited_minutes <> 0;

        IF v_bad_count <> 0 THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'planned or cancelled group participant cannot have credited minutes';
        END IF;
        RETURN NULL;
    END IF;

    IF v_session.status <> 'completed' THEN
        RAISE EXCEPTION USING
            ERRCODE = '23514',
            MESSAGE = 'group ledger owner status is outside the closed catalog';
    END IF;

    SELECT COUNT(*) INTO v_bad_count
      FROM group_training_session_participants participant
     WHERE participant.organization_id = v_session.organization_id
       AND participant.group_training_session_id = v_session.id
       AND (
           participant.attendance_status = 'pending'
           OR (participant.attendance_status = 'present' AND participant.credited_minutes <> v_session.duration_minutes)
           OR (participant.attendance_status IN ('absent', 'excused') AND participant.credited_minutes <> 0)
       );

    IF v_bad_count <> 0 THEN
        RAISE EXCEPTION USING
            ERRCODE = '23514',
            MESSAGE = 'completed group participant credit projection does not match attendance';
    END IF;

    SELECT COUNT(*) INTO v_bad_count
      FROM training_hour_ledger_entries entry
     WHERE entry.organization_id = v_session.organization_id
       AND entry.group_training_session_id = v_session.id
       AND (
           entry.training_session_id IS NOT NULL
           OR entry.training_part <> 'theory'
           OR entry.entry_type NOT IN ('credit', 'correction', 'reversal')
           OR (entry.entry_type = 'credit' AND (entry.minutes <> v_session.duration_minutes OR entry.source_entry_id IS NOT NULL))
           OR (entry.entry_type IN ('correction', 'reversal') AND entry.source_entry_id IS NULL)
       );

    IF v_bad_count <> 0 THEN
        RAISE EXCEPTION USING
            ERRCODE = '23514',
            MESSAGE = 'group theory ledger entry does not match the canonical session shape';
    END IF;

    FOR v_participant IN
        SELECT course_enrollment_id, attendance_status, credited_minutes
          FROM group_training_session_participants
         WHERE organization_id = v_session.organization_id
           AND group_training_session_id = v_session.id
    LOOP
        SELECT COUNT(*) INTO v_credit_count
          FROM training_hour_ledger_entries
         WHERE organization_id = v_session.organization_id
           AND group_training_session_id = v_session.id
           AND course_enrollment_id = v_participant.course_enrollment_id
           AND entry_type = 'credit';

        SELECT COALESCE(SUM(minutes), 0) INTO v_net_minutes
          FROM training_hour_ledger_entries
         WHERE organization_id = v_session.organization_id
           AND group_training_session_id = v_session.id
           AND course_enrollment_id = v_participant.course_enrollment_id;

        IF v_net_minutes <> v_participant.credited_minutes THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'group participant credited minutes must equal append-only ledger net';
        END IF;

        IF v_participant.attendance_status = 'present' AND v_credit_count <> 1 THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'present group participant requires exactly one base ledger credit';
        END IF;

        IF v_credit_count > 1 THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'group participant cannot have duplicate base ledger credits';
        END IF;
    END LOOP;

    RETURN NULL;
END;
PLPGSQL,
                'triggers' => [
                    [
                        'table' => 'training_hour_ledger_entries',
                        'timing' => 'AFTER',
                        'events' => ['INSERT', 'UPDATE', 'DELETE'],
                        'constraint' => true,
                        'deferrable' => true,
                        'initially_deferred' => true,
                    ],
                    [
                        'table' => 'group_training_sessions',
                        'timing' => 'AFTER',
                        'events' => ['INSERT', 'UPDATE', 'DELETE'],
                        'constraint' => true,
                        'deferrable' => true,
                        'initially_deferred' => true,
                    ],
                    [
                        'table' => 'group_training_session_participants',
                        'timing' => 'AFTER',
                        'events' => ['INSERT', 'UPDATE', 'DELETE'],
                        'constraint' => true,
                        'deferrable' => true,
                        'initially_deferred' => true,
                    ],
                ],
            ],
        ];
    }
}
