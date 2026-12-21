<?php

namespace App\Modules\OrganizationExpenses;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use DateTimeImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * @phpstan-type ExpenseRow object{id:string,category:string,course_enrollment_id:?string,description:string,amount_minor:int|string,currency:string,incurred_on:string,created_at:string}
 */
final class OrganizationExpenseService
{
    private const CATEGORIES = [
        'fuel',
        'vehicle_service',
        'payroll',
        'leasing',
        'insurance',
        'rent',
        'marketing',
        'other',
    ];

    public function __construct(
        private readonly TenantAuthorizer $authorizer,
        private readonly AtomicAuditOutbox $auditOutbox,
    ) {}

    /** @return list<array<string,mixed>> */
    public function courseOptions(string $sessionId): array
    {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $organizationId = $membership['organization_id'];
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'organization_expenses.view');
        $this->authorizer->requireOrganizationPermission($sessionId, $organizationId, 'courses.view');

        return array_values(DB::table('course_enrollments as c')
            ->join('students as s', function ($join): void {
                $join->on('s.organization_id', '=', 'c.organization_id')
                    ->on('s.id', '=', 'c.student_id');
            })
            ->join('driving_categories as d', 'd.id', '=', 'c.driving_category_id')
            ->where('c.organization_id', $organizationId)
            ->whereNull('c.cancelled_at')
            ->orderByDesc('c.started_at')
            ->orderBy('s.last_name')
            ->orderBy('s.first_name')
            ->limit(500)
            ->get(['c.id', 'c.started_at', 'c.training_type', 'd.code as category_code', 's.first_name', 's.last_name'])
            ->map(static fn (object $row): array => [
                'id' => (string) $row->id,
                'label' => trim((string) $row->first_name.' '.(string) $row->last_name).' · '.(string) $row->category_code.' · '.(string) $row->started_at,
            ])->all());
    }

    /** @return list<array<string,mixed>> */
    public function list(
        string $sessionId,
        ?string $from = null,
        ?string $to = null,
        ?string $category = null,
        ?string $courseEnrollmentId = null,
    ): array {
        $membership = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission(
            $sessionId,
            $membership['organization_id'],
            'organization_expenses.view',
        );

        $query = DB::table('organization_expenses')
            ->where('organization_id', $membership['organization_id'])
            ->whereNull('cancelled_at')
            ->orderByDesc('incurred_on')
            ->orderByDesc('id');

        if ($from !== null) {
            $query->where('incurred_on', '>=', $from);
        }

        if ($to !== null) {
            $query->where('incurred_on', '<=', $to);
        }

        if ($category !== null) {
            $query->where('category', $category);
        }

        if ($courseEnrollmentId !== null) {
            $query->where('course_enrollment_id', $courseEnrollmentId);
        }

        /** @var Collection<int, ExpenseRow> $rows */
        $rows = $query->limit(500)->get();

        return array_values($rows->map(fn (object $row): array => $this->present($row))->all());
    }

    /**
     * @param  array<string,mixed>  $input
     * @return array<string,mixed>
     */
    public function create(string $sessionId, array $input, string $requestId): array
    {
        $actor = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission(
            $sessionId,
            $actor['organization_id'],
            'organization_expenses.manage',
        );

        $category = (string) ($input['category'] ?? '');
        $description = trim((string) ($input['description'] ?? ''));
        $amount = filter_var($input['amount_minor'] ?? null, FILTER_VALIDATE_INT);
        $date = (string) ($input['incurred_on'] ?? '');
        $courseEnrollmentId = isset($input['course_enrollment_id']) && $input['course_enrollment_id'] !== '' ? (string) $input['course_enrollment_id'] : null;
        if ($courseEnrollmentId !== null && ! DB::table('course_enrollments')->where('id', $courseEnrollmentId)->where('organization_id', $actor['organization_id'])->exists()) {
            throw ResourceDomainException::rule('The selected course does not belong to this organization.');
        }
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);

        if (
            ! in_array($category, self::CATEGORIES, true)
            || $description === ''
            || mb_strlen($description) > 255
            || $amount === false
            || $amount < 1
            || $amount > 2147483647
            || $parsed === false
            || $parsed->format('Y-m-d') !== $date
        ) {
            throw ResourceDomainException::rule('Invalid expense category, description, amount or incurred date.');
        }

        return DB::transaction(function () use ($actor, $category, $description, $amount, $date, $courseEnrollmentId, $requestId): array {
            $id = (string) Str::uuid7();

            DB::table('organization_expenses')->insert([
                'id' => $id,
                'organization_id' => $actor['organization_id'],
                'category' => $category,
                'course_enrollment_id' => $courseEnrollmentId,
                'description' => $description,
                'amount_minor' => $amount,
                'currency' => 'PLN',
                'incurred_on' => $date,
                'created_by_user_id' => $actor['user_id'],
                'created_at' => now(),
            ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['id'],
                $actor['user_id'],
                'organization_expense_created',
                'organization_expense',
                $id,
                $requestId,
                ['fields' => [], 'state' => 'absent'],
                ['fields' => ['category', 'course_enrollment_id', 'amount_minor', 'currency', 'incurred_on'], 'state' => 'active'],
            );

            /** @var ExpenseRow $row */
            $row = DB::table('organization_expenses')->where('id', $id)->firstOrFail();

            return $this->present($row);
        });
    }

    /** @return array<string,mixed> */
    public function cancel(string $sessionId, string $expenseId, string $reason, string $requestId): array
    {
        $actor = $this->authorizer->activeMembershipForSession($sessionId);
        $this->authorizer->requireOrganizationPermission(
            $sessionId,
            $actor['organization_id'],
            'organization_expenses.manage',
        );

        $reason = trim($reason);

        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ResourceDomainException::rule('Expense cancellation reason is required and limited to 255 characters.');
        }

        return DB::transaction(function () use ($actor, $expenseId, $reason, $requestId): array {
            $expense = DB::table('organization_expenses')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $expenseId)
                ->lockForUpdate()
                ->first();

            if ($expense === null) {
                throw ResourceDomainException::notFound();
            }

            if ($expense->cancelled_at !== null) {
                throw ResourceDomainException::conflict('Expense cancellation is write-once.');
            }

            DB::table('organization_expenses')
                ->where('organization_id', $actor['organization_id'])
                ->where('id', $expenseId)
                ->update([
                    'cancelled_at' => now(),
                    'cancelled_by_user_id' => $actor['user_id'],
                    'cancellation_reason' => $reason,
                ]);

            $this->auditOutbox->recordOrganizationEvent(
                $actor['organization_id'],
                $actor['id'],
                $actor['user_id'],
                'organization_expense_cancelled',
                'organization_expense',
                $expenseId,
                $requestId,
                ['fields' => ['category', 'amount_minor', 'incurred_on'], 'state' => 'active'],
                ['fields' => ['cancelled_at'], 'state' => 'cancelled'],
                $reason,
            );

            /** @var ExpenseRow $row */
            $row = DB::table('organization_expenses')->where('id', $expenseId)->firstOrFail();

            return $this->present($row);
        });
    }

    /**
     * @param  ExpenseRow  $row
     * @return array<string,mixed>
     */
    private function present(object $row): array
    {
        return [
            'id' => (string) $row->id,
            'category' => (string) $row->category,
            'course_enrollment_id' => $row->course_enrollment_id === null ? null : (string) $row->course_enrollment_id,
            'description' => (string) $row->description,
            'amount' => [
                'amount_minor' => (int) $row->amount_minor,
                'currency' => (string) $row->currency,
            ],
            'incurred_on' => (string) $row->incurred_on,
            'created_at' => (string) $row->created_at,
        ];
    }
}
