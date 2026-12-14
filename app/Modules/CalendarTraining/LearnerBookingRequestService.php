<?php

namespace App\Modules\CalendarTraining;

use App\Modules\AuditNotification\AtomicAuditOutbox;
use App\Modules\IdentityTenant\TenantAuthorizer;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Modules\ResourcesCore\ResourceIdempotency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

final class LearnerBookingRequestService
{
    public function __construct(
        private readonly LearnerBookingScopeAuthorizer $learnerScope,
        private readonly TenantAuthorizer $tenant,
        private readonly ResourceIdempotency $idempotency,
        private readonly AtomicAuditOutbox $audit,
    ) {}

    public function submit(string $sessionId, string $frameworkSessionId, string $courseId, string $publicationId, string $slotId, int $slotVersion, string $key, string $requestId): array
    {
        $snapshot = $this->learnerScope->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId);
        if (!Str::isUuid($publicationId) || !Str::isUuid($slotId) || $slotVersion < 1 || !Str::isUuid($key)) {
            throw ResourceDomainException::notFound();
        }

        return DB::transaction(function () use ($sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion, $key, $requestId, $snapshot): array {
            $this->requireSchema();
            DB::table('organizations')->where('id', $snapshot['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('students')->where('organization_id', $snapshot['organization_id'])->where('id', $snapshot['student_id'])->lockForUpdate()->firstOrFail();
            DB::table('course_enrollments')->where('organization_id', $snapshot['organization_id'])->where('id', $courseId)->lockForUpdate()->firstOrFail();
            $account = DB::table('student_learning_accounts')->where('organization_id', $snapshot['organization_id'])->where('id', $snapshot['learner_account_id'])->lockForUpdate()->first();
            if ($account === null) { throw ResourceDomainException::notFound(); }
            DB::table('users')->where('id', $snapshot['user_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id', $sessionId)->lockForUpdate()->firstOrFail();
            DB::table('auth_login_identifiers')->where('id', $account->auth_login_identifier_id)->lockForUpdate()->firstOrFail();
            if ($this->learnerScope->requireAuditIdentity($sessionId, $frameworkSessionId, $courseId) !== $snapshot) {
                throw ResourceDomainException::notFound();
            }

            return $this->idempotency->execute(
                $snapshot['organization_id'],
                'availability.learner_booking_request.submit',
                $key,
                [...$snapshot, 'publication_id'=>$publicationId, 'slot_id'=>$slotId, 'slot_version'=>$slotVersion],
                function () use ($sessionId, $frameworkSessionId, $courseId, $publicationId, $slotId, $slotVersion, $snapshot, $requestId): array {
                    $slot = DB::table('availability_slots')->where('organization_id',$snapshot['organization_id'])->where('id',$slotId)->lockForUpdate()->first();
                    $publication = DB::table('learner_slot_publications')->where('organization_id',$snapshot['organization_id'])->where('availability_slot_id',$slotId)->where('id',$publicationId)->lockForUpdate()->first();
                    if ($slot === null || $publication === null) { throw ResourceDomainException::notFound(); }
                    $this->learnerScope->requirePublishedSlot($sessionId,$frameworkSessionId,$courseId,$publicationId,$slotId,$slotVersion);
                    if ($slot->status !== 'available' || $slot->booked_student_id !== null || $slot->training_session_id !== null) {
                        throw ResourceDomainException::rule('The published slot is no longer available.');
                    }
                    $existing = DB::table('learner_booking_requests')->where('organization_id',$snapshot['organization_id'])
                        ->where('student_id',$snapshot['student_id'])->where('availability_slot_id',$slotId)
                        ->where('status','pending')->lockForUpdate()->first();
                    if ($existing !== null) {
                        return ['status'=>200,'resource_type'=>'learner_booking_request','resource_id'=>(string)$existing->id,'body'=>$this->present($existing)];
                    }
                    $id = (string) Str::uuid7();
                    $now = now();
                    DB::table('learner_booking_requests')->insert([
                        'id'=>$id,'organization_id'=>$snapshot['organization_id'],'student_id'=>$snapshot['student_id'],
                        'course_enrollment_id'=>$courseId,'availability_slot_id'=>$slotId,'publication_id'=>$publicationId,
                        'slot_version'=>$slotVersion,'status'=>'pending','version'=>1,'idempotency_key'=>(string) Str::uuid7(),
                        'submitted_by_user_id'=>$snapshot['user_id'],'submitted_by_learner_account_id'=>$snapshot['learner_account_id'],
                        'decided_by_membership_id'=>null,'decision_reason'=>null,'created_at'=>$now,'updated_at'=>$now,'decided_at'=>null,
                    ]);
                    DB::table('learner_booking_request_events')->insert([
                        'id'=>(string)Str::uuid7(),'organization_id'=>$snapshot['organization_id'],'request_id'=>$id,'sequence'=>1,
                        'from_status'=>null,'to_status'=>'pending','request_version_before'=>null,'request_version_after'=>1,
                        'actor_kind'=>'learner','actor_user_id'=>$snapshot['user_id'],'actor_membership_id'=>null,'reason'=>null,'occurred_at'=>$now,
                    ]);
                    $this->audit->recordLearnerEvent($snapshot['organization_id'],$snapshot['user_id'],$snapshot['learner_account_id'],
                        'availability.learner_booking_request.submitted','learner_booking_request',$id,$requestId,
                        ['fields'=>[],'state'=>'absent'],['fields'=>['status','slot_id','course_id'],'state'=>'pending']);
                    $row=DB::table('learner_booking_requests')->where('id',$id)->firstOrFail();
                    return ['status'=>201,'resource_type'=>'learner_booking_request','resource_id'=>$id,'body'=>$this->present($row)];
                },
            )['body'];
        });
    }

    public function learnerIndex(string $sessionId, string $frameworkSessionId, string $courseId): array
    {
        $actor=$this->learnerScope->requireCourse($sessionId,$frameworkSessionId,$courseId);
        $this->requireSchema();
        $rows=DB::table('learner_booking_requests')->where('organization_id',$actor['organization_id'])
            ->where('student_id',$actor['student_id'])->where('course_enrollment_id',$courseId)
            ->orderByDesc('created_at')->limit(50)->get();
        return ['items'=>$rows->map(fn($row)=>$this->present($row))->all()];
    }

    public function withdraw(string $sessionId, string $frameworkSessionId, string $courseId, string $requestId, int $expectedVersion, string $key, string $requestTraceId): array
    {
        $actor=$this->learnerScope->requireAuditIdentity($sessionId,$frameworkSessionId,$courseId);
        if(!Str::isUuid($requestId)||$expectedVersion<1||!Str::isUuid($key)) throw ResourceDomainException::notFound();
        return DB::transaction(function() use($actor,$sessionId,$frameworkSessionId,$courseId,$requestId,$expectedVersion,$key,$requestTraceId): array {
            DB::table('organizations')->where('id',$actor['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('students')->where('organization_id',$actor['organization_id'])->where('id',$actor['student_id'])->lockForUpdate()->firstOrFail();
            $row=DB::table('learner_booking_requests')->where('organization_id',$actor['organization_id'])->where('id',$requestId)->lockForUpdate()->first();
            if($row===null||$row->student_id!==$actor['student_id']||$row->course_enrollment_id!==$courseId) throw ResourceDomainException::notFound();
            if((int)$row->version!==$expectedVersion) throw ResourceDomainException::rule('The request version is stale.');
            if($row->status!=='pending') throw ResourceDomainException::rule('Only a pending request can be withdrawn.');
            $now=now();
            DB::table('learner_booking_requests')->where('id',$requestId)->update(['status'=>'withdrawn','version'=>$expectedVersion+1,'updated_at'=>$now,'decided_at'=>$now]);
            DB::table('learner_booking_request_events')->insert([
                'id'=>(string)Str::uuid7(),'organization_id'=>$actor['organization_id'],'request_id'=>$requestId,'sequence'=>$expectedVersion+1,
                'from_status'=>'pending','to_status'=>'withdrawn','request_version_before'=>$expectedVersion,'request_version_after'=>$expectedVersion+1,
                'actor_kind'=>'learner','actor_user_id'=>$actor['user_id'],'actor_membership_id'=>null,'reason'=>null,'occurred_at'=>$now,
            ]);
            $this->audit->recordLearnerEvent($actor['organization_id'],$actor['user_id'],$actor['learner_account_id'],
                'availability.learner_booking_request.withdrawn','learner_booking_request',$requestId,$requestTraceId,
                ['fields'=>['status'],'state'=>'pending'],['fields'=>['status'],'state'=>'withdrawn']);
            return $this->present(DB::table('learner_booking_requests')->where('id',$requestId)->firstOrFail());
        });
    }

    public function officeQueue(string $sessionId, ?string $status='pending'): array
    {
        $membership=$this->tenant->activeMembershipForSession($sessionId);
        $this->tenant->requireOrganizationPermission($sessionId,$membership['organization_id'],'learner_booking_requests.review');
        $this->requireSchema();
        $query=DB::table('learner_booking_requests')->where('organization_id',$membership['organization_id']);
        if($status!==null) $query->where('status',$status);
        return ['items'=>$query->orderBy('created_at')->limit(100)->get()->map(fn($row)=>$this->present($row))->all()];
    }

    public function reject(string $sessionId,string $requestId,int $expectedVersion,string $reason,string $key,string $requestTraceId): array
    {
        $membership=$this->tenant->activeMembershipForSession($sessionId);
        $this->tenant->requireOrganizationPermission($sessionId,$membership['organization_id'],'learner_booking_requests.review');
        if(!Str::isUuid($requestId)||$expectedVersion<1||!Str::isUuid($key)) throw ResourceDomainException::notFound();
        return DB::transaction(function() use($sessionId,$requestId,$expectedVersion,$reason,$key,$requestTraceId,$membership): array {
            DB::table('organizations')->where('id',$membership['organization_id'])->lockForUpdate()->firstOrFail();
            DB::table('auth_sessions')->where('id',$sessionId)->lockForUpdate()->firstOrFail();
            DB::table('organization_memberships')->where('id',$membership['id'])->lockForUpdate()->firstOrFail();
            $row=DB::table('learner_booking_requests')->where('organization_id',$membership['organization_id'])->where('id',$requestId)->lockForUpdate()->first();
            if($row===null) throw ResourceDomainException::notFound();
            if((int)$row->version!==$expectedVersion) throw ResourceDomainException::rule('The request version is stale.');
            if($row->status!=='pending') throw ResourceDomainException::rule('Only a pending request can be rejected.');
            $now=now();
            DB::table('learner_booking_requests')->where('id',$requestId)->update(['status'=>'rejected','version'=>$expectedVersion+1,'updated_at'=>$now,'decided_at'=>$now,'decided_by_membership_id'=>$membership['id'],'decision_reason'=>$reason]);
            DB::table('learner_booking_request_events')->insert([
                'id'=>(string)Str::uuid7(),'organization_id'=>$membership['organization_id'],'request_id'=>$requestId,'sequence'=>$expectedVersion+1,
                'from_status'=>'pending','to_status'=>'rejected','request_version_before'=>$expectedVersion,'request_version_after'=>$expectedVersion+1,
                'actor_kind'=>'organization_membership','actor_user_id'=>$membership['user_id'],'actor_membership_id'=>$membership['id'],'reason'=>$reason,'occurred_at'=>$now,
            ]);
            $this->audit->recordOrganizationEvent($membership['organization_id'],$membership['id'],$membership['user_id'],
                'availability.learner_booking_request.rejected','learner_booking_request',$requestId,$requestTraceId,
                ['fields'=>['status'],'state'=>'pending'],['fields'=>['status','decision_reason'],'state'=>'rejected']);
            return $this->present(DB::table('learner_booking_requests')->where('id',$requestId)->firstOrFail());
        });
    }

    private function requireSchema(): void
    {
        if(!Schema::hasTable('learner_booking_requests')||!Schema::hasTable('learner_booking_request_events')) {
            throw new ResourceDomainException('LEARNER_BOOKING_REQUESTS_UNAVAILABLE',503,'Learner booking request schema is not available.');
        }
    }

    private function present(object $row): array
    {
        return ['id'=>(string)$row->id,'course_enrollment_id'=>(string)$row->course_enrollment_id,'slot_id'=>(string)$row->availability_slot_id,
            'publication_id'=>(string)$row->publication_id,'slot_version'=>(int)$row->slot_version,'status'=>(string)$row->status,
            'version'=>(int)$row->version,'decision_reason'=>$row->decision_reason,'created_at'=>(string)$row->created_at,
            'decided_at'=>$row->decided_at===null?null:(string)$row->decided_at];
    }
}
