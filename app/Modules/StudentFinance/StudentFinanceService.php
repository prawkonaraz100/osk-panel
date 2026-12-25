<?php

namespace App\Modules\StudentFinance;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\StudentsCourses\StudentCourseScopeAuthorizer;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @phpstan-type StudentChargeRow object{
 *     id: mixed,
 *     organization_id: mixed,
 *     student_id: mixed,
 *     course_enrollment_id: mixed,
 *     title: mixed,
 *     amount_minor: mixed,
 *     currency: mixed,
 *     due_at: mixed,
 *     cancelled_at: mixed,
 *     created_at: mixed
 * }
 * @phpstan-type StudentPaymentRow object{
 *     id: mixed,
 *     student_id: mixed,
 *     charge_id: mixed,
 *     amount_minor: mixed,
 *     currency: mixed,
 *     paid_at: mixed,
 *     payment_method: mixed,
 *     note: mixed,
 *     reversed_at: mixed,
 *     reversal_reason: mixed,
 *     created_at: mixed
 * }
 */
final class StudentFinanceService
{
    public function __construct(
        private readonly StudentCourseScopeAuthorizer $scopeAuthorizer,
        private readonly AtomicAuditOutbox $auditOutbox,
    ) {}

    /** @return list<array<string,mixed>> */
    public function listCharges(string $sessionId, string $studentId): array
    {
        $membership = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.view', $studentId);
        $today = $this->organizationToday((string) $membership['organization_id']);

        return array_values(DB::table('student_charges')
            ->where('organization_id', $membership['organization_id'])
            ->where('student_id', $studentId)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (object $row): array => $this->presentCharge($row, $today))
            ->all());
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function createCharge(string $sessionId, string $studentId, array $input, string $requestId): array
    {
        $actor = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.create_charge', $studentId);
        [$amountMinor, $currency] = $this->money($input['amount'] ?? null, true);
        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            throw ResourceDomainException::rule('Charge title is required.');
        }

        return DB::transaction(function () use ($actor, $studentId, $input, $requestId, $amountMinor, $currency, $title): array {
            $student = DB::table('students')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $studentId)
                ->lockForUpdate()
                ->first();
            if ($student === null) {
                throw ResourceDomainException::notFound();
            }

            $courseId = $this->nullableString($input['course_enrollment_id'] ?? null);
            if ($courseId !== null) {
                $course = DB::table('course_enrollments')
                    ->where('organization_id', $actor['organization_id'])
                    ->where('id', $courseId)
                    ->where('student_id', $studentId)
                    ->first();
                if ($course === null) {
                    throw ResourceDomainException::rule('Charge course must belong to the same Student and organization.');
                }
            }

            $id = (string) Str::uuid7();
            DB::table('student_charges')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'student_id' => $studentId,
                'course_enrollment_id' => $courseId,
                'title' => $title,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'due_at' => $input['due_at'] ?? null,
                'created_by_user_id' => $actor['user_id'],
                'created_at' => now(),
            ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'student_charge_created', 'student_charge', $id, $requestId,
                ['fields' => [], 'state' => 'absent'],
                ['fields' => ['student_id', 'course_enrollment_id', 'amount_minor', 'currency'], 'state' => 'open'],
            );

            return $this->presentCharge(DB::table('student_charges')->where('id', $id)->firstOrFail());
        });
    }

    /** @param array<string,mixed> $money
     * @return array<string,mixed>
     */
    public function createFromCourseCost(string $sessionId, string $courseId, array $money, string $requestId): array
    {
        $actor = $this->scopeAuthorizer->requireCourseTarget($sessionId, 'student_finance.create_charge', $courseId);
        [$amountMinor, $currency] = $this->money($money, true);

        return DB::transaction(function () use ($actor, $courseId, $requestId, $amountMinor, $currency): array {
            $course = DB::table('course_enrollments')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $courseId)
                ->lockForUpdate()
                ->first();
            if ($course === null) {
                throw ResourceDomainException::notFound();
            }

            $origin = DB::table('course_cost_charge_origins')
                ->where('organization_id', $actor['organization_id'])
                ->where('course_enrollment_id', $courseId)
                ->first();
            if ($origin !== null) {
                $existing = DB::table('student_charges')
                    ->where('organization_id', $actor['organization_id'])
                    ->where('id', $origin->student_charge_id)
                    ->where('student_id', $course->student_id)
                    ->first();
                if ($existing === null) {
                    throw ResourceDomainException::conflict('Course cost origin points to a missing or mismatched charge.');
                }

                return $this->presentCharge($existing);
            }

            $categoryCode = DB::table('driving_categories')->where('id', $course->driving_category_id)->value('code');
            $title = 'Kurs kat. '.(is_string($categoryCode) && $categoryCode !== '' ? $categoryCode : '—');
            $chargeId = (string) Str::uuid7();
            $now = now();

            DB::table('student_charges')->insert([
                'id' => $chargeId,
                'organization_id' => $actor['organization_id'],
                'student_id' => $course->student_id,
                'course_enrollment_id' => $courseId,
                'title' => $title,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'due_at' => null,
                'created_by_user_id' => $actor['user_id'],
                'created_at' => $now,
            ]);
            DB::table('course_cost_charge_origins')->insert([
                'organization_id' => $actor['organization_id'],
                'course_enrollment_id' => $courseId,
                'student_id' => $course->student_id,
                'student_charge_id' => $chargeId,
                'source_amount_minor' => $amountMinor,
                'source_currency' => $currency,
                'created_at' => $now,
            ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'student_charge_created', 'student_charge', $chargeId, $requestId,
                ['fields' => [], 'state' => 'absent'],
                ['fields' => ['student_id', 'course_enrollment_id', 'amount_minor', 'currency'], 'state' => 'open'],
            );

            return $this->presentCharge(DB::table('student_charges')->where('id', $chargeId)->firstOrFail());
        });
    }

    public function authorizeSplit(string $sessionId, string $studentId): void
    {
        $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.create_charge', $studentId);
        $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.cancel_charge', $studentId);
    }

    /**
     * @param  list<array{amount_minor:int,due_at:string}>  $installments
     * @return array<string,mixed>
     */
    public function splitCharge(string $sessionId, string $studentId, string $chargeId, array $installments, string $requestId): array
    {
        $actor = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.create_charge', $studentId);
        $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.cancel_charge', $studentId);

        return DB::transaction(function () use ($sessionId, $studentId, $chargeId, $installments, $requestId, $actor): array {
            DB::table('students')->where('organization_id', $actor['organization_id'])->where('id', $studentId)->lockForUpdate()->firstOrFail();
            $charge = $this->lockedCharge($actor['organization_id'], $studentId, $chargeId);
            if ($charge->cancelled_at !== null || DB::table('student_payments')->where('organization_id', $actor['organization_id'])->where('charge_id', $chargeId)->exists()) {
                throw ResourceDomainException::conflict('Only active charges without any payment history can be split.');
            }
            if (count($installments) < 2 || count($installments) > 24) {
                throw ResourceDomainException::rule('An installment schedule requires 2 to 24 installments.');
            }
            $total = 0;
            $previous = null;
            foreach ($installments as $installment) {
                $date = $installment['due_at'];
                $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
                if ($installment['amount_minor'] <= 0 || $parsed === false || $parsed->format('Y-m-d') !== $date || ($previous !== null && $date <= $previous)) {
                    throw ResourceDomainException::rule('Installments require positive amounts and strictly increasing valid due dates.');
                }
                $total += $installment['amount_minor'];
                $previous = $date;
            }
            if ($total !== (int) $charge->amount_minor) {
                throw ResourceDomainException::rule('Installments must sum exactly to the original charge.');
            }

            $this->cancelCharge($sessionId, $studentId, $chargeId, 'Rozłożenie należności na raty', $requestId);
            $created = [];
            foreach ($installments as $index => $installment) {
                $created[] = $this->createCharge($sessionId, $studentId, [
                    'title' => mb_substr((string) $charge->title, 0, 220).' — rata '.($index + 1).'/'.count($installments),
                    'amount' => ['amount_minor' => $installment['amount_minor'], 'currency' => (string) $charge->currency],
                    'course_enrollment_id' => $charge->course_enrollment_id,
                    'due_at' => $installment['due_at'],
                ], $requestId);
            }

            return ['id' => $chargeId, 'installments' => $created];
        });
    }

    /** @return array<string,mixed> */
    public function cancelCharge(string $sessionId, string $studentId, string $chargeId, string $reason, string $requestId): array
    {
        $actor = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.cancel_charge', $studentId);
        $reason = trim($reason);
        if ($reason === '') {
            throw ResourceDomainException::rule('Cancellation reason is required.');
        }

        return DB::transaction(function () use ($actor, $studentId, $chargeId, $reason, $requestId): array {
            $charge = $this->lockedCharge($actor['organization_id'], $studentId, $chargeId);
            if ($charge->cancelled_at !== null) {
                throw ResourceDomainException::conflict('Charge cancellation is write-once.');
            }
            if ($this->validPaidMinor($actor['organization_id'], $chargeId) !== 0) {
                throw ResourceDomainException::conflict('Charge with active payments cannot be cancelled before all payments are reversed.');
            }

            $now = now();
            DB::table('student_charges')->where('id', $chargeId)->update([
                'cancelled_at' => $now,
                'cancelled_by_user_id' => $actor['user_id'],
                'cancellation_reason' => $reason,
            ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'student_charge_cancelled', 'student_charge', $chargeId, $requestId,
                ['fields' => [], 'state' => 'open'],
                ['fields' => ['cancelled_at'], 'state' => 'cancelled'],
                $reason,
            );

            return $this->presentCharge(DB::table('student_charges')->where('id', $chargeId)->firstOrFail());
        });
    }

    /** @return list<array<string,mixed>> */
    public function listPayments(string $sessionId, string $studentId): array
    {
        $membership = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.view', $studentId);

        return array_values(DB::table('student_payments')
            ->where('organization_id', $membership['organization_id'])
            ->where('student_id', $studentId)
            ->orderByDesc('paid_at')
            ->orderByDesc('id')
            ->get()
            ->map(fn (object $row): array => $this->presentPayment($row))
            ->all());
    }

    /** @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function recordPayment(string $sessionId, string $studentId, array $input, string $requestId): array
    {
        $actor = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.record_payment', $studentId);
        [$amountMinor, $currency] = $this->money($input['amount'] ?? null, false);
        $chargeId = (string) ($input['charge_id'] ?? '');

        return DB::transaction(function () use ($actor, $studentId, $input, $requestId, $amountMinor, $currency, $chargeId): array {
            $charge = $this->lockedCharge($actor['organization_id'], $studentId, $chargeId);
            if ($charge->cancelled_at !== null) {
                throw ResourceDomainException::conflict('Cannot record a payment on a cancelled charge.');
            }
            if ($currency !== (string) $charge->currency) {
                throw ResourceDomainException::rule('Payment currency must match charge currency.');
            }

            $paidMinor = $this->validPaidMinor($actor['organization_id'], $chargeId);
            $remainingMinor = (int) $charge->amount_minor - $paidMinor;
            if ($amountMinor > $remainingMinor) {
                throw ResourceDomainException::conflict('Payment exceeds the remaining charge amount.');
            }

            $id = (string) Str::uuid7();
            DB::table('student_payments')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'student_id' => $studentId,
                'charge_id' => $chargeId,
                'amount_minor' => $amountMinor,
                'currency' => $currency,
                'paid_at' => (string) $input['paid_at'],
                'payment_method' => $this->nullableString($input['payment_method'] ?? null),
                'note' => $this->nullableString($input['note'] ?? null),
                'received_by_user_id' => $actor['user_id'],
                'created_at' => now(),
            ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'student_payment_recorded', 'student_payment', $id, $requestId,
                ['fields' => [], 'state' => 'absent'],
                ['fields' => ['student_id', 'charge_id', 'amount_minor', 'currency', 'paid_at'], 'state' => 'active'],
            );

            return $this->presentPayment(DB::table('student_payments')->where('id', $id)->firstOrFail());
        });
    }

    /** @return array<string,mixed> */
    public function reversePayment(string $sessionId, string $studentId, string $paymentId, string $reason, string $requestId): array
    {
        $actor = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.reverse_payment', $studentId);
        $reason = trim($reason);
        if ($reason === '') {
            throw ResourceDomainException::rule('Reversal reason is required.');
        }

        return DB::transaction(function () use ($actor, $studentId, $paymentId, $reason, $requestId): array {
            $snapshot = DB::table('student_payments')
                ->where('organization_id', $actor['organization_id'])
                ->where('student_id', $studentId)
                ->where('id', $paymentId)
                ->first();
            if ($snapshot === null) {
                throw ResourceDomainException::notFound();
            }

            $this->lockedCharge($actor['organization_id'], $studentId, (string) $snapshot->charge_id);
            $payment = DB::table('student_payments')
                ->where('organization_id', $actor['organization_id'])
                ->where('student_id', $studentId)
                ->where('id', $paymentId)
                ->where('charge_id', $snapshot->charge_id)
                ->lockForUpdate()
                ->first();
            if ($payment === null) {
                throw ResourceDomainException::notFound();
            }
            if ($payment->reversed_at !== null) {
                throw ResourceDomainException::conflict('Payment reversal is write-once.');
            }

            DB::table('student_payments')->where('id', $paymentId)->update([
                'reversed_at' => now(),
                'reversed_by_user_id' => $actor['user_id'],
                'reversal_reason' => $reason,
            ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'], $actor['id'], $actor['user_id'],
                'student_payment_reversed', 'student_payment', $paymentId, $requestId,
                ['fields' => [], 'state' => 'active'],
                ['fields' => ['reversed_at'], 'state' => 'reversed'],
                $reason,
            );

            return $this->presentPayment(DB::table('student_payments')->where('id', $paymentId)->firstOrFail());
        });
    }

    /** @return array<string,mixed> */
    public function summary(string $sessionId, string $studentId): array
    {
        $membership = $this->scopeAuthorizer->requireStudentTarget($sessionId, 'student_finance.view', $studentId);
        $organizationId = (string) $membership['organization_id'];
        $today = $this->organizationToday($organizationId);
        $payments = DB::table('student_payments')
            ->where('organization_id', $organizationId)
            ->where('student_id', $studentId)
            ->whereNull('reversed_at')
            ->groupBy('charge_id')
            ->selectRaw('charge_id, SUM(amount_minor) AS paid_minor');
        $rows = DB::table('student_charges as c')
            ->leftJoinSub($payments, 'p', fn ($join) => $join->on('p.charge_id', '=', 'c.id'))
            ->where('c.organization_id', $organizationId)
            ->where('c.student_id', $studentId)
            ->whereNull('c.cancelled_at')
            ->get([
                'c.course_enrollment_id',
                'c.amount_minor',
                'c.currency',
                'c.due_at',
                DB::raw('COALESCE(p.paid_minor, 0) AS paid_minor'),
            ]);

        $totalCharged = 0;
        $totalPaid = 0;
        $totalOverdue = 0;
        $byCourse = [];
        foreach ($rows as $row) {
            $charged = (int) $row->amount_minor;
            $paid = (int) $row->paid_minor;
            $remaining = max(0, $charged - $paid);
            $overdue = $remaining > 0 && $row->due_at !== null && (string) $row->due_at < $today;
            $courseId = $row->course_enrollment_id === null ? null : (string) $row->course_enrollment_id;
            $key = $courseId ?? '__unassigned__';
            $totalCharged += $charged;
            $totalPaid += $paid;
            if ($overdue) {
                $totalOverdue += $remaining;
            }
            if (! isset($byCourse[$key])) {
                $byCourse[$key] = [
                    'course_enrollment_id' => $courseId,
                    'total_charged' => 0,
                    'total_paid' => 0,
                    'balance' => 0,
                    'overdue' => 0,
                    'open_charges' => 0,
                    'overdue_charges' => 0,
                ];
            }
            $byCourse[$key]['total_charged'] += $charged;
            $byCourse[$key]['total_paid'] += $paid;
            $byCourse[$key]['balance'] += $remaining;
            if ($remaining > 0) {
                $byCourse[$key]['open_charges']++;
            }
            if ($overdue) {
                $byCourse[$key]['overdue'] += $remaining;
                $byCourse[$key]['overdue_charges']++;
            }
        }

        $courseSummaries = array_values(array_map(static function (array $course): array {
            foreach (['total_charged', 'total_paid', 'balance', 'overdue'] as $field) {
                $course[$field] = ['amount_minor' => $course[$field], 'currency' => 'PLN'];
            }
            return $course;
        }, $byCourse));
        usort($courseSummaries, static fn (array $left, array $right): int =>
            ($left['course_enrollment_id'] ?? '~~~~') <=> ($right['course_enrollment_id'] ?? '~~~~')
        );

        return [
            'total_charged' => ['amount_minor' => $totalCharged, 'currency' => 'PLN'],
            'total_paid' => ['amount_minor' => $totalPaid, 'currency' => 'PLN'],
            'balance' => ['amount_minor' => $totalCharged - $totalPaid, 'currency' => 'PLN'],
            'overdue' => ['amount_minor' => $totalOverdue, 'currency' => 'PLN'],
            'by_course' => $courseSummaries,
        ];
    }

    /** @return array{currency:string,total_charged_minor:int,total_paid_minor:int,balance_minor:int,overdue_minor:int,students_with_balance:int} */
    public function organizationSummary(string $sessionId): array
    {
        $today = now('Europe/Warsaw')->toDateString();
        $totals = $this->organizationLedger($sessionId)
            ->selectRaw('COALESCE(SUM(c.amount_minor), 0) AS charged')
            ->selectRaw('COALESCE(SUM(COALESCE(p.paid_minor, 0)), 0) AS paid')
            ->selectRaw('COALESCE(SUM(CASE WHEN c.due_at < ? THEN c.amount_minor - COALESCE(p.paid_minor, 0) ELSE 0 END), 0) AS overdue', [$today])
            ->selectRaw('COUNT(DISTINCT CASE WHEN c.amount_minor > COALESCE(p.paid_minor, 0) THEN c.student_id END) AS students_with_balance')
            ->firstOrFail();

        return [
            'currency' => 'PLN',
            'total_charged_minor' => (int) $totals->charged,
            'total_paid_minor' => (int) $totals->paid,
            'balance_minor' => (int) $totals->charged - (int) $totals->paid,
            'overdue_minor' => (int) $totals->overdue,
            'students_with_balance' => (int) $totals->students_with_balance,
        ];
    }

    /** @return list<array{student_id:string,first_name:string,last_name:string,overdue_minor:int,oldest_due_at:string}> */
    public function overdueStudents(string $sessionId): array
    {
        $today = now('Europe/Warsaw')->toDateString();

        return array_values($this->organizationLedger($sessionId)
            ->join('students as s', function ($join): void {
                $join->on('s.organization_id', '=', 'c.organization_id')
                    ->on('s.id', '=', 'c.student_id');
            })
            ->where('c.due_at', '<', $today)
            ->whereRaw('c.amount_minor > COALESCE(p.paid_minor, 0)')
            ->groupBy('s.id', 's.first_name', 's.last_name')
            ->selectRaw('s.id AS student_id, s.first_name, s.last_name, SUM(c.amount_minor - COALESCE(p.paid_minor, 0)) AS overdue_minor, MIN(c.due_at) AS oldest_due_at')
            ->orderBy('s.last_name')
            ->orderBy('s.first_name')
            ->orderBy('s.id')
            ->get()
            ->map(static fn (object $row): array => [
                'student_id' => (string) $row->student_id,
                'first_name' => (string) $row->first_name,
                'last_name' => (string) $row->last_name,
                'overdue_minor' => (int) $row->overdue_minor,
                'oldest_due_at' => (string) $row->oldest_due_at,
            ])->all());
    }

    private function organizationLedger(string $sessionId): Builder
    {
        $visibility = $this->scopeAuthorizer->visibility($sessionId, 'student_finance.view');
        if (! $visibility['unrestricted']) {
            throw new AuthorizationException('Organization finance scope required.');
        }

        $organizationId = $visibility['membership']['organization_id'];
        $payments = DB::table('student_payments')
            ->where('organization_id', $organizationId)
            ->whereNull('reversed_at')
            ->groupBy('organization_id', 'charge_id')
            ->selectRaw('organization_id, charge_id, SUM(amount_minor) AS paid_minor');

        return DB::table('student_charges as c')
            ->leftJoinSub($payments, 'p', function ($join): void {
                $join->on('p.organization_id', '=', 'c.organization_id')
                    ->on('p.charge_id', '=', 'c.id');
            })
            ->where('c.organization_id', $organizationId)
            ->whereNull('c.cancelled_at');
    }

    /** @return array<string,mixed>|null */
    public function courseCostProjection(string $organizationId, string $courseId): ?array
    {
        $origin = DB::table('course_cost_charge_origins')
            ->where('organization_id', $organizationId)
            ->where('course_enrollment_id', $courseId)
            ->first();

        return $origin === null ? null : [
            'amount_minor' => (int) $origin->source_amount_minor,
            'currency' => (string) $origin->source_currency,
        ];
    }

    /** @return StudentChargeRow */
    private function lockedCharge(string $organizationId, string $studentId, string $chargeId): object
    {
        $charge = DB::table('student_charges')
            ->where('organization_id', $organizationId)
            ->where('student_id', $studentId)
            ->where('id', $chargeId)
            ->lockForUpdate()
            ->first();
        if ($charge === null) {
            throw ResourceDomainException::notFound();
        }

        /** @var StudentChargeRow $charge */
        return $charge;
    }

    private function validPaidMinor(string $organizationId, string $chargeId): int
    {
        return (int) DB::table('student_payments')
            ->where('organization_id', $organizationId)
            ->where('charge_id', $chargeId)
            ->whereNull('reversed_at')
            ->sum('amount_minor');
    }

    /** @return array{0:int,1:string} */
    private function money(mixed $money, bool $allowZero): array
    {
        if (! is_array($money) || ! array_key_exists('amount_minor', $money) || ! array_key_exists('currency', $money)) {
            throw ResourceDomainException::rule('Money requires amount_minor and currency.');
        }

        $amountMinor = filter_var($money['amount_minor'], FILTER_VALIDATE_INT);
        $currency = strtoupper(trim((string) $money['currency']));
        if ($amountMinor === false || ($allowZero ? $amountMinor < 0 : $amountMinor <= 0)) {
            throw ResourceDomainException::rule($allowZero ? 'Amount cannot be negative.' : 'Payment amount must be positive.');
        }
        if (preg_match('/^[A-Z]{3}$/', $currency) !== 1) {
            throw ResourceDomainException::rule('Currency must be a three-letter code.');
        }
        if ($currency !== 'PLN') {
            throw ResourceDomainException::rule('Student Finance MVP supports PLN only.');
        }

        return [(int) $amountMinor, $currency];
    }

    /** @return array<string,mixed> */
    private function presentCharge(object $row, ?string $today = null): array
    {
        /** @var StudentChargeRow $row */
        $paidMinor = $this->validPaidMinor((string) $row->organization_id, (string) $row->id);
        $remainingMinor = max(0, (int) $row->amount_minor - $paidMinor);
        $status = $row->cancelled_at !== null
            ? 'cancelled'
            : ($remainingMinor === 0 ? 'paid' : ($paidMinor > 0 ? 'partially_paid' : 'open'));
        $today ??= $this->organizationToday((string) $row->organization_id);
        $dueState = $row->cancelled_at !== null
            ? 'cancelled'
            : ($remainingMinor === 0
                ? 'settled'
                : ($row->due_at === null
                    ? 'no_due_date'
                    : ((string) $row->due_at < $today ? 'overdue' : ((string) $row->due_at === $today ? 'due_today' : 'upcoming'))));

        return [
            'id' => (string) $row->id,
            'student_id' => (string) $row->student_id,
            'course_enrollment_id' => $row->course_enrollment_id === null ? null : (string) $row->course_enrollment_id,
            'title' => (string) $row->title,
            'original_amount' => ['amount_minor' => (int) $row->amount_minor, 'currency' => (string) $row->currency],
            'paid_amount' => ['amount_minor' => $paidMinor, 'currency' => (string) $row->currency],
            'remaining_amount' => ['amount_minor' => $remainingMinor, 'currency' => (string) $row->currency],
            'status' => $status,
            'due_state' => $dueState,
            'due_at' => $row->due_at === null ? null : (string) $row->due_at,
            'cancelled_at' => $row->cancelled_at === null ? null : (string) $row->cancelled_at,
            'created_at' => (string) $row->created_at,
        ];
    }

    /** @return array<string,mixed> */
    private function presentPayment(object $row): array
    {
        /** @var StudentPaymentRow $row */
        return [
            'id' => (string) $row->id,
            'student_id' => (string) $row->student_id,
            'charge_id' => (string) $row->charge_id,
            'amount' => ['amount_minor' => (int) $row->amount_minor, 'currency' => (string) $row->currency],
            'paid_at' => (string) $row->paid_at,
            'payment_method' => $row->payment_method === null ? null : (string) $row->payment_method,
            'note' => $row->note === null ? null : (string) $row->note,
            'reversed_at' => $row->reversed_at === null ? null : (string) $row->reversed_at,
            'reversal_reason' => $row->reversal_reason === null ? null : (string) $row->reversal_reason,
            'created_at' => (string) $row->created_at,
        ];
    }

    private function organizationToday(string $organizationId): string
    {
        $timezone = DB::table('organizations')->where('id', $organizationId)->value('timezone');
        $timezone = is_string($timezone) && $timezone !== '' ? $timezone : 'Europe/Warsaw';

        return now($timezone)->toDateString();
    }

    private function nullableString(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
