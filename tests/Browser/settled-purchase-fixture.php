<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

// Test-only facts for the deferred settlement/fulfillment runtime; no HTTP entry point.
if (PHP_SAPI !== 'cli'
    || getenv('OSK_BROWSER_E2E') !== '1'
    || $app->environment('local') !== true
    || config('database.default') !== 'pgsql'
    || config('database.connections.pgsql.host') !== '127.0.0.1'
    || config('database.connections.pgsql.database') !== 'osk_panel'
    || config('sample_data.enabled') !== true
    || Schema::hasTable('migrations') === false) {
    throw new RuntimeException('Settled purchase fixture requires the isolated browser test runtime.');
}

$action = $argv[1] ?? '';
$licenseOrderId = $argv[2] ?? '';
$examOrderId = $argv[3] ?? '';
if (count($argv) !== 4
    || in_array($action, ['settle', 'fulfill', 'inspect'], true) === false
    || Str::isUuid($licenseOrderId) === false
    || Str::isUuid($examOrderId) === false
    || $licenseOrderId === $examOrderId) {
    throw new RuntimeException('Unsupported synthetic purchase fixture command.');
}

try {
    $data = DB::transaction(function () use ($action, $licenseOrderId, $examOrderId): array {
        $owners = DB::table('organization_memberships as m')
            ->join('organizations as o', 'o.id', '=', 'm.organization_id')
            ->join('auth_login_identifiers as i', 'i.user_id', '=', 'm.user_id')
            ->where('o.name', 'OSK settled-projection')
            ->where('i.identifier_normalized', 'browser-settled-projection@example.test')
            ->whereNull('i.revoked_at')
            ->where('m.is_owner', true)
            ->where('m.status', 'active')
            ->select(['m.organization_id', 'm.user_id'])
            ->get();

        if ($owners->count() !== 1) {
            throw new RuntimeException('Expected exactly one registered synthetic purchase owner.');
        }

        $owner = $owners->first();
        $org = (string) $owner->organization_id;
        $user = (string) $owner->user_id;
        DB::table('organizations')->where('id', $org)->lockForUpdate()->firstOrFail();
        $orderIds = [$licenseOrderId, $examOrderId];

        if (DB::table('orders')->where('organization_id', $org)->count() !== 2) {
            throw new RuntimeException('Unexpected synthetic purchase order set.');
        }

        $orders = DB::table('orders')->where('organization_id', $org)
            ->where('created_by_user_id', $user)->whereIn('id', $orderIds)
            ->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        if ($orders->count() !== 2) {
            throw new RuntimeException('Both exact UI-created orders are required.');
        }

        $items = DB::table('order_items as i')
            ->join('commerce_catalog_items as c', 'c.id', '=', 'i.commerce_catalog_item_id')
            ->where('i.organization_id', $org)->whereIn('i.order_id', $orderIds)
            ->select(['i.*', 'c.code as catalog_code'])
            ->orderBy('i.id')->get()->keyBy('order_id');
        if ($items->count() !== 2 || DB::table('order_items')->where('organization_id', $org)->count() !== 2) {
            throw new RuntimeException('Expected exactly one item in each synthetic order.');
        }

        foreach ([
            $licenseOrderId => ['license', 'SAMPLE-LICENSE-1M', 2],
            $examOrderId => ['internal_exam', 'SAMPLE-INTERNAL-EXAM', 3],
        ] as $orderId => [$kind, $catalogCode, $quantity]) {
            $order = $orders->get($orderId);
            $item = $items->get($orderId);
            if ($item === null
                || $item->product_kind !== $kind
                || $item->catalog_code !== $catalogCode
                || (int) $item->quantity !== $quantity
                || (int) $order->total_amount_minor <= 0
                || (int) $item->total_amount_minor !== (int) $order->total_amount_minor
                || $order->currency !== 'PLN'
                || $item->currency !== $order->currency
                || $order->zero_total_settled_at !== null) {
                throw new RuntimeException('Unexpected synthetic order item or payable snapshot.');
            }
        }

        if ($action !== 'inspect'
            && (DB::table('license_inventory_entries')->where('organization_id', $org)->exists()
                || DB::table('internal_exam_inventory_entries')->where('organization_id', $org)->exists()
                || DB::table('internal_exam_inventory_ledger_entries')->where('organization_id', $org)->exists())) {
            throw new RuntimeException('Purchase fixture refuses existing synthetic inventory.');
        }

        $now = now();
        if ($action === 'settle') {
            foreach ($orders as $order) {
                $payments = DB::table('payments')->where('organization_id', $org)
                    ->where('order_id', $order->id)->lockForUpdate()->get();
                $payment = $payments->first();
                if ($payments->count() !== 1 || $payment === null
                    || $payment->status !== 'pending'
                    || $payment->provider !== 'bank_transfer'
                    || $payment->confirmed_at !== null
                    || $payment->failed_at !== null
                    || (int) $payment->amount_minor !== (int) $order->total_amount_minor
                    || $payment->currency !== $order->currency
                    || $order->booked_at !== null
                    || DB::table('order_payment_settlements')->where('order_id', $order->id)->exists()
                    || DB::table('order_fulfillments')->where('order_id', $order->id)->exists()) {
                    throw new RuntimeException('Expected a single exact pending synthetic bank transfer.');
                }

                DB::table('payments')->where('organization_id', $org)->where('id', $payment->id)
                    ->update(['status' => 'confirmed', 'confirmed_at' => $now]);
                DB::table('order_payment_settlements')->insert([
                    'organization_id' => $org,
                    'order_id' => $order->id,
                    'payment_id' => $payment->id,
                    'settled_at' => $now,
                    'confirmation_source' => 'reconciliation',
                    'source_payment_event_id' => null,
                    'reconciled_by_user_id' => $user,
                    'reconciliation_reason' => 'Synthetic browser projection fixture; no real payment',
                    'created_at' => $now,
                ]);
                DB::table('orders')->where('organization_id', $org)->where('id', $order->id)
                    ->update(['booked_at' => $now]);
                DB::table('order_fulfillments')->insert([
                    'organization_id' => $org,
                    'order_id' => $order->id,
                    'source_kind' => 'payment_settlement',
                    'settlement_payment_id' => $payment->id,
                    'state' => 'pending',
                    'created_at' => $now,
                    'fulfilled_at' => null,
                    'requires_reconciliation_at' => null,
                    'reconciliation_reason' => null,
                ]);
            }
        } elseif ($action === 'fulfill') {
            foreach ($orders as $order) {
                $settlement = DB::table('order_payment_settlements')->where('organization_id', $org)
                    ->where('order_id', $order->id)->first();
                $fulfillment = DB::table('order_fulfillments')->where('organization_id', $org)
                    ->where('order_id', $order->id)->lockForUpdate()->first();
                if ($settlement === null || $fulfillment === null
                    || $settlement->confirmation_source !== 'reconciliation'
                    || $settlement->reconciled_by_user_id !== $user
                    || $fulfillment->source_kind !== 'payment_settlement'
                    || $fulfillment->settlement_payment_id !== $settlement->payment_id
                    || $fulfillment->state !== 'pending'
                    || $order->booked_at === null) {
                    throw new RuntimeException('Expected previously settled synthetic order awaiting fulfillment.');
                }

                $item = $items->get($order->id);
                for ($ordinal = 1; $ordinal <= (int) $item->quantity; $ordinal++) {
                    $id = (string) Str::uuid7();
                    if ($item->product_kind === 'license') {
                        DB::table('license_inventory_entries')->insert([
                            'id' => $id,
                            'organization_id' => $org,
                            'license_product_id' => $item->license_product_id,
                            'source_order_item_id' => $item->id,
                            'source_order_item_grant_ordinal' => $ordinal,
                            'status' => 'available',
                            'granted_at' => $now,
                            'created_at' => $now,
                        ]);
                    } else {
                        DB::table('internal_exam_inventory_entries')->insert([
                            'id' => $id,
                            'organization_id' => $org,
                            'source_type' => 'paid',
                            'source_order_item_id' => $item->id,
                            'source_order_item_grant_ordinal' => $ordinal,
                            'source_adjustment_id' => null,
                            'current_state' => 'available',
                            'created_at' => $now,
                        ]);
                        DB::table('internal_exam_inventory_ledger_entries')->insert([
                            'id' => (string) Str::uuid7(),
                            'organization_id' => $org,
                            'internal_exam_inventory_entry_id' => $id,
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
                    }
                }
                DB::table('order_fulfillments')->where('organization_id', $org)
                    ->where('order_id', $order->id)
                    ->update(['state' => 'fulfilled', 'fulfilled_at' => $now]);
            }
        }

        // Do not disable constraints or triggers. Check the same transaction before returning.
        DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
        DB::statement('SET CONSTRAINTS ALL DEFERRED');

        return [
            'settlements' => DB::table('order_payment_settlements')->where('organization_id', $org)
                ->orderBy('order_id')->get(['order_id', 'payment_id', 'settled_at', 'confirmation_source'])->all(),
            'fulfillments' => DB::table('order_fulfillments')->where('organization_id', $org)
                ->orderBy('order_id')->get(['order_id', 'state', 'settlement_payment_id', 'fulfilled_at'])->all(),
            'license_grants' => DB::table('license_inventory_entries')->where('organization_id', $org)
                ->orderBy('source_order_item_grant_ordinal')->get(['id', 'source_order_item_id', 'source_order_item_grant_ordinal', 'status'])->all(),
            'exam_grants' => DB::table('internal_exam_inventory_entries')->where('organization_id', $org)
                ->orderBy('source_order_item_grant_ordinal')->get(['id', 'source_type', 'source_order_item_id', 'source_order_item_grant_ordinal', 'current_state'])->all(),
            'ledger' => DB::table('internal_exam_inventory_ledger_entries')->where('organization_id', $org)
                ->orderBy('internal_exam_inventory_entry_id')->get(['internal_exam_inventory_entry_id', 'event_type', 'available_delta'])->all(),
        ];
    });
} catch (Throwable $exception) {
    fwrite(STDERR, 'Synthetic purchase fixture failed: '.get_class($exception)."\n");

    exit(1);
}

echo json_encode($data, JSON_THROW_ON_ERROR)."\n";
