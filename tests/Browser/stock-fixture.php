<?php

declare(strict_types=1);

use App\Modules\InternalExams\ExamStationCredentialService;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Standalone CLI only; same isolated runtime boundary as bootstrap.php.
if (PHP_SAPI !== 'cli'
    || getenv('OSK_BROWSER_E2E') !== '1'
    || $app->environment('local') !== true
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true
    || Schema::hasTable('migrations') === false) {
    throw new RuntimeException('Stock fixture requires the isolated browser test runtime.');
}

$mode = $argv[1] ?? '';
$action = $argv[2] ?? '';
$names = ['license' => 'license-lifecycle', 'exam' => 'exam-lifecycle', 'initial-license' => 'student-initial-license'];
if (isset($names[$mode]) === false || in_array($action, ['seed', 'inspect'], true) === false) {
    throw new RuntimeException('Unsupported browser fixture operation.');
}

$name = $names[$mode];
$memberships = DB::table('organization_memberships as m')
    ->join('organizations as o', 'o.id', '=', 'm.organization_id')
    ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
    ->where('o.name', 'OSK '.$name)
    ->where('i.identifier_normalized', 'browser-'.$name.'@example.test')
    ->whereNull('i.revoked_at')
    ->where('m.is_owner', true)
    ->where('m.status', 'active')
    ->select(['m.organization_id', 'm.user_id'])
    ->get();
if ($memberships->count() !== 1) {
    throw new RuntimeException('Expected exactly one registered synthetic owner.');
}
$owner = $memberships->first();
$org = (string) $owner->organization_id;
$user = (string) $owner->user_id;

if ($action === 'inspect') {
    $data = $mode !== 'exam'
        ? [
            'assignments' => DB::table('license_assignments')->where('organization_id', $org)->get(['id', 'status'])->all(),
            'activations' => DB::table('license_activations')->where('organization_id', $org)->count(),
        ]
        : [
            'attempts' => DB::table('internal_exam_attempts')->where('organization_id', $org)->pluck('id')->all(),
            'accesses' => DB::table('internal_exam_accesses')->where('organization_id', $org)->pluck('id')->all(),
            'ledger' => DB::table('internal_exam_inventory_ledger_entries')
                ->where('organization_id', $org)
                ->orderBy('event_sequence')
                ->get(['internal_exam_inventory_entry_id', 'internal_exam_attempt_id', 'event_type', 'available_delta'])
                ->all(),
        ];
    echo json_encode($data, JSON_THROW_ON_ERROR)."\n";

    exit;
}

// Explicit stderr and nonzero exit on setup failure (Laravel's CLI exception handler can render text).
if ($mode === 'exam' && strlen((string) config('internal_exams.station_verifier_key_v1')) < 32) {
    fwrite(STDERR, "Browser fixture is missing its ephemeral station verifier key.\n");

    exit(1);
}

try {
    $data = DB::transaction(function () use ($mode, $org, $user): array {
        $now = now()->subMinute();
        $ids = [];
        if ($mode !== 'exam') {
            if (DB::table('license_inventory_entries')->where('organization_id', $org)->exists()) {
                throw new RuntimeException('Synthetic license stock is not empty.');
            }
            $productId = DB::table('license_products')->where('code', 'SAMPLE-LICENSE-1M')->value('id');
            if (is_string($productId) === false) {
                throw new RuntimeException('Missing sample license product.');
            }
            for ($index = 0; $index < 2; $index++) {
                $id = (string) Str::uuid7();
                DB::table('license_inventory_entries')->insert([
                    'id' => $id,
                    'organization_id' => $org,
                    'license_product_id' => $productId,
                    'source_order_item_id' => null,
                    'source_order_item_grant_ordinal' => null,
                    'status' => 'available',
                    'granted_at' => $now,
                    'created_at' => $now,
                ]);
                $ids[] = $id;
            }

            return ['ids' => $ids, 'product_id' => $productId];
        }

        if (DB::table('internal_exam_inventory_entries')->where('organization_id', $org)->exists()
            || DB::table('exam_stations')->where('organization_id', $org)->exists()) {
            throw new RuntimeException('Synthetic exam stock or station is not empty.');
        }

        // Same synthetic capability/definition shape as InternalExamCoreTest.
        $categoryId = DB::table('driving_categories')->where('code', 'B')->value('id');
        if (is_string($categoryId) === false || DB::table('internal_exam_capabilities')
            ->where('driving_category_id', $categoryId)->where('exam_part', 'theory')
            ->where('language_code', 'pl')->whereNull('disabled_at')->exists()) {
            throw new RuntimeException('Unexpected exam capability in isolated fixture runtime.');
        }
        $capabilityId = (string) Str::uuid7();
        $definitionId = (string) Str::uuid7();
        DB::table('internal_exam_capabilities')->insert([
            'id' => $capabilityId,
            'driving_category_id' => $categoryId,
            'exam_part' => 'theory',
            'language_code' => 'pl',
            'enabled_at' => $now,
            'disabled_at' => null,
            'source_reference' => 'test-fixture',
            'created_at' => $now,
        ]);

        $composition = [
            'questions' => [
                [
                    'group' => 'basic',
                    'source_question_identifier' => 'fixture-q1',
                    'source_question_revision_identifier' => 'v1',
                    'question_snapshot_schema_version' => 1,
                    'question_snapshot' => [
                        'text' => 'Fixture question one',
                        'answer_type' => 'single',
                        'ordered_answer_options' => ['A', 'B'],
                        'correct_answer' => 'A',
                        'category_context' => 'B',
                    ],
                    'max_points' => 3,
                ],
                [
                    'group' => 'specialized',
                    'source_question_identifier' => 'fixture-q2',
                    'source_question_revision_identifier' => 'v1',
                    'question_snapshot_schema_version' => 1,
                    'question_snapshot' => [
                        'text' => 'Fixture question two',
                        'answer_type' => 'boolean',
                        'ordered_answer_options' => [true, false],
                        'correct_answer' => true,
                        'category_context' => 'B',
                    ],
                    'max_points' => 2,
                ],
            ],
        ];
        $scoring = [
            'question_scoring' => 'all_or_nothing',
            'pass_rule' => 'minimum_score',
            'pass_threshold' => 4,
        ];
        DB::table('internal_exam_definitions')->insert([
            'id' => $definitionId,
            'driving_category_id' => $categoryId,
            'exam_part' => 'theory',
            'language_code' => 'pl',
            'engine_kind' => 'question_test',
            'definition_version' => 'fixture-v1',
            'definition_schema_version' => 1,
            'composition_snapshot' => json_encode($composition, JSON_THROW_ON_ERROR),
            'scoring_policy_snapshot' => json_encode($scoring, JSON_THROW_ON_ERROR),
            'definition_content_hash' => hash('sha256', json_encode([$composition, $scoring], JSON_THROW_ON_ERROR)),
            'published_at' => $now,
            'retired_at' => null,
            'created_at' => $now,
        ]);

        for ($index = 0; $index < 2; $index++) {
            $inventoryId = (string) Str::uuid7();
            DB::table('internal_exam_inventory_entries')->insert([
                'id' => $inventoryId,
                'organization_id' => $org,
                'source_type' => 'free',
                'source_order_item_id' => null,
                'source_adjustment_id' => null,
                'current_state' => 'available',
                'created_at' => $now,
            ]);
            DB::table('internal_exam_inventory_ledger_entries')->insert([
                'id' => (string) Str::uuid7(),
                'organization_id' => $org,
                'internal_exam_inventory_entry_id' => $inventoryId,
                'internal_exam_reservation_id' => null,
                'internal_exam_attempt_id' => null,
                'internal_exam_inventory_adjustment_id' => null,
                'event_sequence' => 1,
                'event_type' => 'unit_granted',
                'available_delta' => 1,
                'actor_user_id' => null,
                'reason' => null,
                'occurred_at' => $now,
                'created_at' => $now,
            ]);

            $ids[] = $inventoryId;
        }
        $stationId = (string) Str::uuid7();
        DB::table('exam_stations')->insert([
            'id' => $stationId,
            'organization_id' => $org,
            'administrative_status' => 'enabled',
            'last_authenticated_heartbeat_at' => null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $issued = app(ExamStationCredentialService::class)->issue($org, $stationId, $user);

        return ['ids' => $ids, 'station_id' => $stationId, 'credential' => $issued['raw_credential']];
    });
} catch (Throwable $exception) {
    // SQL and credential values must not enter Playwright reports.
    fwrite(STDERR, 'Stock fixture failed: '.get_class($exception)."\n");

    exit(1);
}

echo json_encode($data, JSON_THROW_ON_ERROR)."\n";
