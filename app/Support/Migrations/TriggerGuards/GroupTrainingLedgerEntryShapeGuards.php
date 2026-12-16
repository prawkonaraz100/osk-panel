<?php

namespace App\Support\Migrations\TriggerGuards;

final class GroupTrainingLedgerEntryShapeGuards
{
    /**
     * @return list<array<string, mixed>>
     */
    public static function definitions(): array
    {
        $definitions = array_values(array_filter(
            TrainingTriggerGuards::definitions(),
            static fn (array $guard): bool => $guard['name'] === 'training_ledger_append_only_and_entry_shape',
        ));

        if (count($definitions) !== 1) {
            throw new \LogicException('A14 could not resolve the reviewed training ledger shape guard.');
        }

        $definition = $definitions[0];
        $body = $definition['body'];
        $body = self::replaceExactlyOnce(
            $body,
            'IF NEW.minutes <= 0 OR NEW.training_session_id IS NULL OR NEW.source_entry_id IS NOT NULL THEN',
            "IF NEW.minutes <= 0\n"
                ."           OR num_nonnulls(NEW.training_session_id, NEW.group_training_session_id) <> 1\n"
                ."           OR NEW.source_entry_id IS NOT NULL\n"
                ."           OR (NEW.group_training_session_id IS NOT NULL AND NEW.training_part <> 'theory') THEN",
            'credit shape',
        );
        $body = self::replaceExactlyOnce(
            $body,
            "IF NEW.minutes <= 0\n"
                ."           OR NEW.training_session_id IS NOT NULL\n"
                ."           OR NEW.source_entry_id IS NOT NULL\n"
                ."           OR NULLIF(BTRIM(COALESCE(NEW.reason, '')), '') IS NULL THEN",
            "IF NEW.minutes <= 0\n"
                ."           OR NEW.training_session_id IS NOT NULL\n"
                ."           OR NEW.group_training_session_id IS NOT NULL\n"
                ."           OR NEW.source_entry_id IS NOT NULL\n"
                ."           OR NULLIF(BTRIM(COALESCE(NEW.reason, '')), '') IS NULL THEN",
            'opening balance shape',
        );
        $body = self::replaceExactlyOnce(
            $body,
            "IF NEW.training_session_id IS NOT NULL THEN\n"
                ."                RAISE EXCEPTION USING\n"
                ."                    ERRCODE = '23514',\n"
                ."                    MESSAGE = 'unlinked correction cannot claim training session';",
            "IF NEW.training_session_id IS NOT NULL OR NEW.group_training_session_id IS NOT NULL THEN\n"
                ."                RAISE EXCEPTION USING\n"
                ."                    ERRCODE = '23514',\n"
                ."                    MESSAGE = 'unlinked correction cannot claim a training session';",
            'unlinked correction owner',
        );
        $body = self::replaceExactlyOnce(
            $body,
            "IF NOT FOUND\n"
                ."               OR v_source.entry_type = 'reversal'\n"
                .'               OR NEW.training_session_id IS DISTINCT FROM v_source.training_session_id THEN',
            "IF NOT FOUND\n"
                ."               OR v_source.entry_type = 'reversal'\n"
                ."               OR NEW.organization_id IS DISTINCT FROM v_source.organization_id\n"
                ."               OR NEW.course_enrollment_id IS DISTINCT FROM v_source.course_enrollment_id\n"
                ."               OR NEW.training_session_id IS DISTINCT FROM v_source.training_session_id\n"
                ."               OR NEW.group_training_session_id IS DISTINCT FROM v_source.group_training_session_id\n"
                .'               OR NEW.training_part IS DISTINCT FROM v_source.training_part THEN',
            'correction source lineage',
        );
        $body = self::replaceExactlyOnce(
            $body,
            "IF NOT FOUND\n"
                ."           OR v_source.entry_type = 'reversal'\n"
                ."           OR NEW.training_session_id IS DISTINCT FROM v_source.training_session_id\n"
                .'           OR NEW.minutes <> -v_source.minutes THEN',
            "IF NOT FOUND\n"
                ."           OR v_source.entry_type = 'reversal'\n"
                ."           OR NEW.organization_id IS DISTINCT FROM v_source.organization_id\n"
                ."           OR NEW.course_enrollment_id IS DISTINCT FROM v_source.course_enrollment_id\n"
                ."           OR NEW.training_session_id IS DISTINCT FROM v_source.training_session_id\n"
                ."           OR NEW.group_training_session_id IS DISTINCT FROM v_source.group_training_session_id\n"
                ."           OR NEW.training_part IS DISTINCT FROM v_source.training_part\n"
                .'           OR NEW.minutes <> -v_source.minutes THEN',
            'reversal source lineage',
        );

        $definition['body'] = $body;

        return [$definition];
    }

    private static function replaceExactlyOnce(string $body, string $search, string $replacement, string $label): string
    {
        if (substr_count($body, $search) !== 1) {
            throw new \LogicException("A14 could not extend the training ledger {$label} rule.");
        }

        return str_replace($search, $replacement, $body);
    }
}
