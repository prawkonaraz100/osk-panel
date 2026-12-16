<?php

namespace App\Support\Migrations\TriggerGuards;

final class GroupTrainingSessionFinalStateGuards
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
                'name' => 'group_training_session_claim_final_state',
                'body' => <<<'PLPGSQL'
DECLARE
    v_owner_id uuid;
    v_org_id uuid;
    v_session group_training_sessions%ROWTYPE;
    v_expected integer;
    v_actual integer;
    v_invalid integer;
BEGIN
    IF TG_TABLE_NAME = 'calendar_resource_claims' THEN
        IF TG_OP = 'DELETE' THEN
            IF OLD.claim_owner_kind <> 'group_training_session' THEN
                RETURN NULL;
            END IF;
            v_owner_id := OLD.claim_owner_id;
            v_org_id := OLD.organization_id;
        ELSE
            IF TG_OP = 'UPDATE'
               AND (
                   OLD.claim_owner_kind = 'group_training_session'
                   OR NEW.claim_owner_kind = 'group_training_session'
               )
               AND (
                   OLD.organization_id IS DISTINCT FROM NEW.organization_id
                   OR OLD.claim_owner_kind IS DISTINCT FROM NEW.claim_owner_kind
                   OR OLD.claim_owner_id IS DISTINCT FROM NEW.claim_owner_id
               ) THEN
                RAISE EXCEPTION USING
                    ERRCODE = '23514',
                    MESSAGE = 'group training session claim owner identity is immutable';
            END IF;
            IF NEW.claim_owner_kind <> 'group_training_session' THEN
                RETURN NULL;
            END IF;
            v_owner_id := NEW.claim_owner_id;
            v_org_id := NEW.organization_id;
        END IF;
    ELSIF TG_TABLE_NAME = 'group_training_sessions' THEN
        IF TG_OP = 'DELETE' THEN
            v_owner_id := OLD.id;
            v_org_id := OLD.organization_id;
        ELSE
            IF TG_OP = 'UPDATE' AND OLD.organization_id IS DISTINCT FROM NEW.organization_id THEN
                RAISE EXCEPTION USING
                    ERRCODE = '23514',
                    MESSAGE = 'group training session organization is immutable';
            END IF;
            v_owner_id := NEW.id;
            v_org_id := NEW.organization_id;
        END IF;
    ELSIF TG_TABLE_NAME = 'group_training_session_participants' THEN
        IF TG_OP = 'DELETE' THEN
            v_owner_id := OLD.group_training_session_id;
            v_org_id := OLD.organization_id;
        ELSE
            IF TG_OP = 'UPDATE'
               AND (
                   OLD.organization_id IS DISTINCT FROM NEW.organization_id
                   OR OLD.group_training_session_id IS DISTINCT FROM NEW.group_training_session_id
               ) THEN
                RAISE EXCEPTION USING
                    ERRCODE = '23514',
                    MESSAGE = 'group training participant session ownership is immutable';
            END IF;
            v_owner_id := NEW.group_training_session_id;
            v_org_id := NEW.organization_id;
        END IF;
    ELSE
        RAISE EXCEPTION USING
            ERRCODE = '23514',
            MESSAGE = 'unsupported group training session claim owner table';
    END IF;

    SELECT * INTO v_session
      FROM group_training_sessions
     WHERE id = v_owner_id
       AND organization_id = v_org_id;

    IF NOT FOUND THEN
        SELECT COUNT(*) INTO v_actual
          FROM calendar_resource_claims
         WHERE organization_id = v_org_id
           AND claim_owner_kind = 'group_training_session'
           AND claim_owner_id = v_owner_id;

        IF v_actual <> 0 THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'missing group training session must have zero resource claims';
        END IF;
        RETURN NULL;
    END IF;

    SELECT COUNT(*) INTO v_actual
      FROM calendar_resource_claims
     WHERE organization_id = v_session.organization_id
       AND claim_owner_kind = 'group_training_session'
       AND claim_owner_id = v_session.id;

    IF v_session.status <> 'planned' THEN
        IF v_actual <> 0 THEN
            RAISE EXCEPTION USING
                ERRCODE = '23514',
                MESSAGE = 'terminal group training session must have zero resource claims';
        END IF;
        RETURN NULL;
    END IF;

    SELECT COUNT(*) INTO v_expected
      FROM group_training_session_participants
     WHERE organization_id = v_session.organization_id
       AND group_training_session_id = v_session.id;

    IF v_expected < 1 THEN
        RAISE EXCEPTION USING
            ERRCODE = '23514',
            MESSAGE = 'planned group training session requires at least one participant';
    END IF;
    v_expected := v_expected + 1;

    SELECT COUNT(*) INTO v_invalid
      FROM calendar_resource_claims claim
     WHERE claim.organization_id = v_session.organization_id
       AND claim.claim_owner_kind = 'group_training_session'
       AND claim.claim_owner_id = v_session.id
       AND (
           claim.starts_at IS DISTINCT FROM v_session.starts_at
           OR claim.ends_at IS DISTINCT FROM v_session.ends_at
           OR NOT (
               (claim.instructor_id IS NOT NULL AND claim.instructor_id = v_session.instructor_id)
               OR (
                   claim.student_id IS NOT NULL
                   AND EXISTS (
                       SELECT 1
                         FROM group_training_session_participants participant
                         JOIN course_enrollments course
                           ON course.id = participant.course_enrollment_id
                          AND course.organization_id = participant.organization_id
                        WHERE participant.organization_id = v_session.organization_id
                          AND participant.group_training_session_id = v_session.id
                          AND course.student_id = claim.student_id
                   )
               )
           )
       );

    IF v_actual <> v_expected OR v_invalid <> 0 THEN
        RAISE EXCEPTION USING
            ERRCODE = '23514',
            MESSAGE = 'planned group training session requires exact final resource claim set';
    END IF;

    RETURN NULL;
END;
PLPGSQL,
                'triggers' => [
                    [
                        'table' => 'calendar_resource_claims',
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
