<?php

use App\Modules\AuditNotification\ActivityNotificationController;
use App\Modules\CalendarTraining\AvailabilitySlotController;
use App\Modules\CalendarTraining\CalendarDrivingLessonController;
use App\Modules\CalendarTraining\CalendarEventController;
use App\Modules\CalendarTraining\CalendarResourceUtilizationController;
use App\Modules\CalendarTraining\CalendarSubscriptionFeedController;
use App\Modules\CalendarTraining\CalendarWaitlistController;
use App\Modules\CalendarTraining\CalendarWorktimeController;
use App\Modules\CalendarTraining\CalendarWorktimeSettingsController;
use App\Modules\CalendarTraining\DrivingScheduleProposalController;
use App\Modules\CalendarTraining\FreeDrivingLessonWindowSearchController;
use App\Modules\CalendarTraining\GroupTrainingSessionController;
use App\Modules\CalendarTraining\LearnerBookingController;
use App\Modules\CalendarTraining\LearnerBookingFeatureAccess;
use App\Modules\CalendarTraining\LearnerBookingRequestController;
use App\Modules\CalendarTraining\LearnerSlotPublicationController;
use App\Modules\CalendarTraining\RecurringDrivingLessonSeriesController;
use App\Modules\CalendarTraining\TrainingSessionController;
use App\Modules\CommerceDashboard\CommerceDashboardController;
use App\Modules\CommerceDashboard\DashboardController;
use App\Modules\FormalDocuments\FormalTrainingDocumentController;
use App\Modules\IdentityTenant\AuthSessionController;
use App\Modules\IdentityTenant\PasswordRecoveryController;
use App\Modules\IdentityTenant\SampleLegalDocumentController;
use App\Modules\IdentityTenant\SocialAuthController;
use App\Modules\InternalExams\InternalExamController;
use App\Modules\LearningAccess\LearningAccessController;
use App\Modules\OrganizationExpenses\OrganizationExpenseController;
use App\Modules\OrganizationFinancialReports\OrganizationFinancialReportController;
use App\Modules\OrganizationSettings\OrganizationSettingsController;
use App\Modules\OwnerCockpit\OwnerCockpitController;
use App\Modules\ResourcesCore\ResourceApiMiddleware;
use App\Modules\ResourcesCore\ResourceController;
use App\Modules\SalesCrm\CrmCommunicationTemplatesController;
use App\Modules\SalesCrm\CrmRecordNotesController;
use App\Modules\SalesCrm\PublicInquiryController;
use App\Modules\SalesCrm\SalesCrmAccessController;
use App\Modules\SalesCrm\SalesCrmOrganizationAccess;
use App\Modules\SalesCrm\SalesCrmSegmentsController;
use App\Modules\SalesCrm\SalesLeadController;
use App\Modules\SalesCrm\SalesLeadPrivacyController;
use App\Modules\SalesCrm\SalesOfficeSegmentBulkActionController;
use App\Modules\SalesCrm\SalesOfficeSegmentController;
use App\Modules\SalesCrm\SalesStudentAttentionQueueController;
use App\Modules\StudentFinance\StudentFinanceController;
use App\Modules\StudentProgress\StudentProgressController;
use App\Modules\StudentsCourses\PrivateViewController;
use App\Modules\StudentsCourses\StudentCourseController;
use App\Modules\StudentsCourses\TeamPrivateViewController;
use App\Modules\UploadsAssets\UploadAssetController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Route;

Route::get('/calendar/subscriptions/{organizationId}/{instructorId}.ics', CalendarSubscriptionFeedController::class)
    ->whereUuid('organizationId')->whereUuid('instructorId')->middleware('throttle:30,1');

Route::middleware(ResourceApiMiddleware::class)->prefix('api/v1')->group(function (): void {
    Route::get('/development/sample/legal/terms/current', [SampleLegalDocumentController::class, 'currentTerms']);
    Route::post('/auth/register', [AuthSessionController::class, 'register']);
    Route::post('/auth/login', [AuthSessionController::class, 'login']);
    Route::post('/auth/logout', [AuthSessionController::class, 'logout']);
    Route::post('/auth/password/forgot', [PasswordRecoveryController::class, 'forgot']);
    Route::post('/auth/password/reset', [PasswordRecoveryController::class, 'reset']);
    Route::get('/auth/social/{provider}/redirect', [SocialAuthController::class, 'redirect']);
    Route::get('/auth/social/{provider}/callback', [SocialAuthController::class, 'callback']);
    Route::get('/auth/sessions', [AuthSessionController::class, 'list']);
    Route::delete('/auth/sessions/{sessionId}', [AuthSessionController::class, 'revoke']);
    Route::post('/auth/account-closure-requests', [AuthSessionController::class, 'requestAccountClosure']);
    // Lightweight authenticated heartbeat: ResourceApiMiddleware validates X-Office-Context before this response.
    Route::get('/office-context', static fn () => response()->noContent());
    Route::get('/organization', [OrganizationSettingsController::class, 'organizationGet']);
    Route::patch('/organization', [OrganizationSettingsController::class, 'organizationUpdate']);
    Route::get('/organization/financial-report', [OrganizationFinancialReportController::class, 'show']);
    Route::get('/organization/financial-report/courses/{courseEnrollmentId}/expenses', [OrganizationFinancialReportController::class, 'showCourseExpenses'])->whereUuid('courseEnrollmentId');
    Route::get('/owner-cockpit', [OwnerCockpitController::class, 'show']);
    Route::get('/organization/settings/sales-crm-access', [SalesCrmAccessController::class, 'show']);
    Route::put('/organization/settings/sales-crm-access', [SalesCrmAccessController::class, 'update']);
    Route::get('/organization/settings/finance-reminders', [OrganizationSettingsController::class, 'financeRemindersGet']);
    Route::put('/organization/settings/finance-reminders', [OrganizationSettingsController::class, 'financeRemindersUpdate']);
    Route::get('/organization/settings', [OrganizationSettingsController::class, 'settingsGet']);
    Route::patch('/organization/settings', [OrganizationSettingsController::class, 'settingsUpdate']);
    Route::get('/organization/accepted-terms', [OrganizationSettingsController::class, 'acceptedTermsGet']);
    Route::get('/private-views/{area}', PrivateViewController::class);
    Route::put('/private-views/{area}', PrivateViewController::class);
    Route::get('/private-views/{area}/team', TeamPrivateViewController::class);
    Route::put('/private-views/{area}/team', TeamPrivateViewController::class);

    Route::post('/public/inquiries', [PublicInquiryController::class, 'submit'])->middleware('throttle:5,1');
    Route::get('/organization/settings/public-inquiries', [PublicInquiryController::class, 'settings']);
    Route::put('/organization/settings/public-inquiries', [PublicInquiryController::class, 'updateSettings']);
    Route::get('/public-inquiries', [PublicInquiryController::class, 'index']);
    Route::post('/public-inquiries/{inquiryId}/approve', [PublicInquiryController::class, 'approve'])
        ->whereUuid('inquiryId')->middleware(SalesCrmOrganizationAccess::class);
    Route::post('/public-inquiries/{inquiryId}/reject', [PublicInquiryController::class, 'reject'])->whereUuid('inquiryId');

    Route::get('/crm/communication-templates', [CrmCommunicationTemplatesController::class, 'index']);
    Route::post('/crm/communication-templates', [CrmCommunicationTemplatesController::class, 'store']);
    Route::patch('/crm/communication-templates/{templateId}', [CrmCommunicationTemplatesController::class, 'update'])->whereUuid('templateId');
    Route::post('/crm/communication-templates/preview', [CrmCommunicationTemplatesController::class, 'preview']);
    Route::post('/crm/communication-templates/{templateId}/archive', [CrmCommunicationTemplatesController::class, 'archive'])->whereUuid('templateId');

    Route::get('/crm/records/{entityType}/{recordId}/notes', [CrmRecordNotesController::class, 'notes'])->whereUuid('recordId');
    Route::post('/crm/records/{entityType}/{recordId}/notes', [CrmRecordNotesController::class, 'addNote'])->whereUuid('recordId');
    Route::post('/crm/records/{entityType}/{recordId}/notes/{noteId}/redact', [CrmRecordNotesController::class, 'redactNote'])->whereUuid('recordId')->whereUuid('noteId');
    Route::get('/crm/records/{entityType}/{recordId}/attachments', [CrmRecordNotesController::class, 'attachments'])->whereUuid('recordId');
    Route::get('/crm/records/{entityType}/{recordId}/attachments/{attachmentId}/download', [CrmRecordNotesController::class, 'download'])->whereUuid('recordId')->whereUuid('attachmentId');
    Route::delete('/crm/records/{entityType}/{recordId}/attachments/{attachmentId}', [CrmRecordNotesController::class, 'deleteAttachment'])->whereUuid('recordId')->whereUuid('attachmentId');

    Route::middleware(SalesCrmOrganizationAccess::class)->group(function (): void {
        Route::get('/sales/archived-leads', [SalesLeadPrivacyController::class, 'archivedLeads']);
        Route::get('/sales/privacy-policy', [SalesLeadPrivacyController::class, 'policyGet']);
        Route::put('/sales/privacy-policy', [SalesLeadPrivacyController::class, 'policyUpdate']);
        Route::get('/sales/retention/preview', [SalesLeadPrivacyController::class, 'retentionPreview']);
        Route::post('/sales/leads/{leadId}/archive', [SalesLeadPrivacyController::class, 'archive'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/restore', [SalesLeadPrivacyController::class, 'restore'])->whereUuid('leadId');
        Route::get('/sales/leads/{leadId}/marketing-consents', [SalesLeadPrivacyController::class, 'consents'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/marketing-consents', [SalesLeadPrivacyController::class, 'grantConsent'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/marketing-consents/revoke', [SalesLeadPrivacyController::class, 'revokeConsent'])->whereUuid('leadId');
        Route::get('/sales/leads/{leadId}/privacy-holds', [SalesLeadPrivacyController::class, 'privacyHolds'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/privacy-holds', [SalesLeadPrivacyController::class, 'addHold'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/privacy-holds/{holdId}/release', [SalesLeadPrivacyController::class, 'releaseHold'])->whereUuid('leadId')->whereUuid('holdId');
        Route::post('/sales/leads/{leadId}/anonymize', [SalesLeadPrivacyController::class, 'anonymize'])->whereUuid('leadId');
        Route::get('/sales/office-tasks', [SalesLeadController::class, 'officeTasksIndex']);
        Route::post('/sales/office-tasks', [SalesLeadController::class, 'officeTasksStore']);
        Route::post('/sales/office-tasks/{taskId}/actions', [SalesLeadController::class, 'officeTaskAction'])->whereUuid('taskId');
        Route::get('/sales/office-tasks/{taskId}/history', [SalesLeadController::class, 'officeTaskHistory'])->whereUuid('taskId');
        Route::get('/sales/report', [SalesLeadController::class, 'report']);
        Route::get('/sales/student-attention-queue', [SalesStudentAttentionQueueController::class, 'index']);
        Route::get('/sales/office-segments/saved', [SalesOfficeSegmentController::class, 'savedStudents']);
        Route::post('/sales/office-segments', [SalesOfficeSegmentController::class, 'store']);
        Route::patch('/sales/office-segments/{segmentId}', [SalesOfficeSegmentController::class, 'update'])->whereUuid('segmentId');
        Route::post('/sales/office-segments/{segmentId}/archive', [SalesOfficeSegmentController::class, 'archive'])->whereUuid('segmentId');
        Route::get('/sales/office-segments', [SalesOfficeSegmentController::class, 'index']);
        Route::post('/sales/office-segments/{segmentId}/bulk-actions/preview', [SalesOfficeSegmentBulkActionController::class, 'preview'])->whereUuid('segmentId');
        Route::post('/sales/office-segments/{segmentId}/bulk-actions', [SalesOfficeSegmentBulkActionController::class, 'execute'])->whereUuid('segmentId');
        Route::get('/sales/office-segments/bulk-action-reports/{batchId}', [SalesOfficeSegmentBulkActionController::class, 'report'])->whereUuid('batchId');
        Route::post('/sales/office-segments/bulk-action-reports/{batchId}/pause', [SalesOfficeSegmentBulkActionController::class, 'pause'])->whereUuid('batchId');
        Route::post('/sales/office-segments/bulk-action-reports/{batchId}/resume', [SalesOfficeSegmentBulkActionController::class, 'resume'])->whereUuid('batchId');
        Route::get('/sales/segments', [SalesCrmSegmentsController::class, 'index']);
        Route::post('/sales/segments', [SalesCrmSegmentsController::class, 'store']);
        Route::post('/sales/segments/{segmentId}/snapshots', [SalesCrmSegmentsController::class, 'snapshot'])->whereUuid('segmentId');
        Route::get('/sales/segments/{segmentId}/leads', [SalesCrmSegmentsController::class, 'leads'])->whereUuid('segmentId');
        Route::patch('/sales/segments/{segmentId}', [SalesCrmSegmentsController::class, 'update'])->whereUuid('segmentId');
        Route::post('/sales/segments/{segmentId}/archive', [SalesCrmSegmentsController::class, 'archive'])->whereUuid('segmentId');
        Route::post('/sales/segments/{segmentId}/bulk-actions/preview', [SalesCrmSegmentsController::class, 'preview'])->whereUuid('segmentId');
        Route::post('/sales/segments/{segmentId}/bulk-actions/execute', [SalesCrmSegmentsController::class, 'execute'])->whereUuid('segmentId');
        Route::get('/sales/members', [SalesLeadController::class, 'members']);
        Route::get('/sales/leads', [SalesLeadController::class, 'index']);
        Route::post('/sales/leads', [SalesLeadController::class, 'store']);
        Route::get('/sales/leads/{leadId}', [SalesLeadController::class, 'show'])->whereUuid('leadId');
        Route::patch('/sales/leads/{leadId}', [SalesLeadController::class, 'update'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/transitions', [SalesLeadController::class, 'transition'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/convert', [SalesLeadController::class, 'convert'])->whereUuid('leadId');
        Route::get('/sales/leads/{leadId}/duplicate-candidates', [SalesLeadController::class, 'duplicateCandidates'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/assign', [SalesLeadController::class, 'assign'])->whereUuid('leadId');
        Route::get('/sales/leads/{leadId}/contacts', [SalesLeadController::class, 'contacts'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/contacts', [SalesLeadController::class, 'recordContact'])->whereUuid('leadId');
        Route::post('/sales/lead-tasks/bulk-complete', [SalesLeadController::class, 'bulkCompleteTasks']);
        Route::get('/sales/leads/{leadId}/tasks', [SalesLeadController::class, 'tasksIndex'])->whereUuid('leadId');
        Route::post('/sales/leads/{leadId}/tasks', [SalesLeadController::class, 'tasksStore'])->whereUuid('leadId');
    });

    Route::get('/locations', [ResourceController::class, 'locationsList']);
    Route::post('/locations', [ResourceController::class, 'locationsCreate']);
    Route::get('/locations/{locationId}', [ResourceController::class, 'locationsGet']);
    Route::patch('/locations/{locationId}', [ResourceController::class, 'locationsUpdate']);
    Route::post('/locations/{locationId}/archive', [ResourceController::class, 'locationsArchive']);
    Route::post('/locations/{locationId}/restore', [ResourceController::class, 'locationsRestore']);
    Route::get('/location-types', [ResourceController::class, 'locationTypes']);
    Route::get('/geography/cities', [ResourceController::class, 'cities']);
    Route::get('/driving-categories', [ResourceController::class, 'drivingCategories']);
    Route::get('/languages', [ResourceController::class, 'languages']);

    Route::post('/uploads/presign', [UploadAssetController::class, 'presign']);
    Route::post('/uploads/{uploadId}/complete', [UploadAssetController::class, 'complete']);

    Route::get('/staff', [ResourceController::class, 'staffList']);
    Route::post('/staff', [ResourceController::class, 'staffCreate']);
    Route::get('/staff/{staffId}', [ResourceController::class, 'staffGet']);
    Route::patch('/staff/{staffId}', [ResourceController::class, 'staffUpdate']);
    Route::get('/staff/{staffId}/archive-impact', [ResourceController::class, 'staffArchiveImpact'])->whereUuid('staffId');
    Route::post('/staff/{staffId}/archive', [ResourceController::class, 'staffArchive']);
    Route::post('/staff/{staffId}/restore', [ResourceController::class, 'staffRestore']);
    Route::post('/staff/{staffId}/user-account', [ResourceController::class, 'staffAccountCreate']);
    Route::delete('/staff/{staffId}/user-account', [ResourceController::class, 'staffAccountRevoke']);
    Route::get('/staff/{staffId}/permissions', [ResourceController::class, 'staffPermissionsGet']);
    Route::put('/staff/{staffId}/permissions', [ResourceController::class, 'staffPermissionsReplace']);
    Route::get('/staff-types', [ResourceController::class, 'staffTypes']);

    Route::get('/vehicles', [ResourceController::class, 'vehiclesList']);
    Route::post('/vehicles', [ResourceController::class, 'vehiclesCreate']);
    Route::get('/vehicles/{vehicleId}', [ResourceController::class, 'vehiclesGet']);
    Route::patch('/vehicles/{vehicleId}', [ResourceController::class, 'vehiclesUpdate']);
    Route::get('/vehicles/{vehicleId}/archive-impact', [ResourceController::class, 'vehiclesArchiveImpact'])->whereUuid('vehicleId');
    Route::post('/vehicles/{vehicleId}/archive', [ResourceController::class, 'vehiclesArchive']);
    Route::post('/vehicles/{vehicleId}/restore', [ResourceController::class, 'vehiclesRestore']);
    Route::get('/vehicles/{vehicleId}/documents', [ResourceController::class, 'vehicleDocumentsList']);
    Route::post('/vehicles/{vehicleId}/documents', [ResourceController::class, 'vehicleDocumentsCreate']);
    Route::patch('/vehicles/{vehicleId}/documents/{documentId}', [ResourceController::class, 'vehicleDocumentsUpdate']);

    Route::get('/students', [StudentCourseController::class, 'studentsList']);
    Route::post('/students', [StudentCourseController::class, 'studentsCreate']);
    Route::get('/students/{studentId}', [StudentCourseController::class, 'studentsGet']);
    Route::patch('/students/{studentId}', [StudentCourseController::class, 'studentsUpdate']);
    Route::get('/students/{studentId}/preview', [StudentCourseController::class, 'studentsPreview']);
    Route::post('/students/{studentId}/archive', [StudentCourseController::class, 'studentsArchive']);
    Route::post('/students/{studentId}/restore', [StudentCourseController::class, 'studentsRestore']);

    Route::get('/students/{studentId}/progress', [StudentProgressController::class, 'get']);

    Route::get('/students/{studentId}/learning-accounts', [LearningAccessController::class, 'accountsList']);
    Route::post('/students/{studentId}/learning-accounts', [LearningAccessController::class, 'accountsCreate']);
    Route::patch('/students/{studentId}/learning-accounts/{accountId}', [LearningAccessController::class, 'accountsUpdate']);
    Route::post('/students/{studentId}/learning-accounts/{accountId}/password-reset', [LearningAccessController::class, 'resetPassword']);
    Route::post('/students/{studentId}/learning-accounts/{accountId}/access-handoffs', [LearningAccessController::class, 'createHandoff']);
    Route::get('/students/{studentId}/learning-accounts/{accountId}/access-handoffs/{handoffId}/pdf', [LearningAccessController::class, 'downloadHandoffPdf']);
    Route::post('/learning-accesses/bulk-access-document', [LearningAccessController::class, 'bulkAccessDocument']);

    Route::post('/license-orders', [CommerceDashboardController::class, 'licenseOrdersCreate']);
    Route::get('/license-products', [LearningAccessController::class, 'products']);
    Route::get('/license-products/{productId}/languages', [LearningAccessController::class, 'productLanguages']);
    Route::get('/license-inventory', [LearningAccessController::class, 'inventory']);
    Route::get('/license-assignments', [LearningAccessController::class, 'assignments']);
    Route::post('/license-assignments', [LearningAccessController::class, 'assignmentCreate']);
    Route::get('/license-assignments/{assignmentId}', [LearningAccessController::class, 'assignmentGet']);
    Route::post('/license-assignments/{assignmentId}/activate', [LearningAccessController::class, 'assignmentActivate']);
    Route::post('/license-assignments/{assignmentId}/revoke-unactivated', [LearningAccessController::class, 'assignmentRevoke']);
    Route::get('/students/{studentId}/learning-accounts/{accountId}/license-assignments', [LearningAccessController::class, 'history']);

    Route::get('/students/{studentId}/charges', [StudentFinanceController::class, 'chargesList']);
    Route::post('/students/{studentId}/charges', [StudentFinanceController::class, 'chargesCreate']);
    Route::post('/students/{studentId}/charges/{chargeId}/split', [StudentFinanceController::class, 'chargesSplit']);
    Route::post('/students/{studentId}/charges/{chargeId}/cancel', [StudentFinanceController::class, 'chargesCancel']);
    Route::get('/students/{studentId}/payments', [StudentFinanceController::class, 'paymentsList']);
    Route::post('/students/{studentId}/payments', [StudentFinanceController::class, 'paymentsRecord']);
    Route::post('/students/{studentId}/payments/{paymentId}/reverse', [StudentFinanceController::class, 'paymentsReverse']);
    Route::get('/organization-expenses/course-options', [OrganizationExpenseController::class, 'courseOptions']);
    Route::get('/organization-expenses', [OrganizationExpenseController::class, 'index']);
    Route::post('/organization-expenses', [OrganizationExpenseController::class, 'store']);
    Route::post('/organization-expenses/{expenseId}/cancel', [OrganizationExpenseController::class, 'cancel']);
    Route::get('/finance/overdue-students', [StudentFinanceController::class, 'overdueStudents']);
    Route::get('/finance/summary', [StudentFinanceController::class, 'organizationSummary']);
    Route::get('/students/{studentId}/finance-summary', [StudentFinanceController::class, 'summary']);

    Route::get('/course-owner-members', [StudentCourseController::class, 'courseOwnerMembers']);
    Route::get('/students/{studentId}/course-enrollments', [StudentCourseController::class, 'coursesList']);
    Route::post('/students/{studentId}/course-enrollments', [StudentCourseController::class, 'coursesCreate']);
    Route::get('/course-enrollments/{courseEnrollmentId}', [StudentCourseController::class, 'coursesGet']);
    Route::patch('/course-enrollments/{courseEnrollmentId}', [StudentCourseController::class, 'coursesUpdate']);
    Route::post('/course-enrollments/{courseEnrollmentId}/cancel', [StudentCourseController::class, 'coursesCancel']);
    Route::post('/course-enrollments/{courseEnrollmentId}/restore', [StudentCourseController::class, 'coursesRestore']);
    Route::post('/course-enrollments/{courseEnrollmentId}/stage-transitions', [StudentCourseController::class, 'coursesChangeStage']);
    Route::get('/course-enrollments/{courseEnrollmentId}/requirements', [StudentCourseController::class, 'courseRequirementsGet']);
    Route::post('/course-enrollments/{courseEnrollmentId}/requirement-context', [StudentCourseController::class, 'courseRequirementsUpdateContext']);
    Route::post('/course-enrollments/{courseEnrollmentId}/exemption-decisions', [StudentCourseController::class, 'courseRequirementsAddExemptionDecision']);
    Route::get('/course-enrollments/{courseEnrollmentId}/recognized-external-training', [StudentCourseController::class, 'externalTrainingList']);
    Route::post('/course-enrollments/{courseEnrollmentId}/recognized-external-training', [StudentCourseController::class, 'externalTrainingCreate']);
    Route::post('/course-enrollments/{courseEnrollmentId}/recognized-external-training/{recordId}/revoke', [StudentCourseController::class, 'externalTrainingRevoke']);

    Route::get('/course-enrollments/{courseEnrollmentId}/formal-documents/preview', [FormalTrainingDocumentController::class, 'preview']);
    Route::get('/course-enrollments/{courseEnrollmentId}/formal-documents/freshness', [FormalTrainingDocumentController::class, 'freshness']);
    Route::get('/course-enrollments/{courseEnrollmentId}/formal-documents', [FormalTrainingDocumentController::class, 'list']);
    Route::post('/course-enrollments/{courseEnrollmentId}/formal-documents', [FormalTrainingDocumentController::class, 'approve']);
    Route::get('/formal-training-documents/{documentId}/events', [FormalTrainingDocumentController::class, 'events']);
    Route::post('/formal-training-documents/{documentId}/delivery-events', [FormalTrainingDocumentController::class, 'deliveryEvent']);
    Route::get('/formal-training-documents/{documentId}/file', [FormalTrainingDocumentController::class, 'download']);

    Route::get('/course-enrollments/{courseEnrollmentId}/training-sessions', [TrainingSessionController::class, 'list']);
    Route::post('/course-enrollments/{courseEnrollmentId}/training-sessions', [TrainingSessionController::class, 'create']);
    Route::get('/training-sessions/{sessionId}', [TrainingSessionController::class, 'get']);
    Route::patch('/training-sessions/{sessionId}', [TrainingSessionController::class, 'update']);
    Route::put('/training-sessions/{sessionId}/attendance', [TrainingSessionController::class, 'attendance']);
    Route::post('/training-sessions/{sessionId}/complete', [TrainingSessionController::class, 'complete']);
    Route::post('/training-sessions/{sessionId}/cancel', [TrainingSessionController::class, 'cancel']);
    Route::get('/course-enrollments/{courseEnrollmentId}/training-hours', [TrainingSessionController::class, 'hours']);
    Route::post('/course-enrollments/{courseEnrollmentId}/training-hour-corrections', [TrainingSessionController::class, 'correctHours']);

    Route::get('/group-training-attendance/courses', [GroupTrainingSessionController::class, 'eligibleCourses']);
    Route::get('/group-training-sessions', [GroupTrainingSessionController::class, 'index']);
    Route::post('/group-training-sessions', [GroupTrainingSessionController::class, 'create']);
    Route::get('/group-training-sessions/{groupSessionId}', [GroupTrainingSessionController::class, 'show'])->whereUuid('groupSessionId');
    Route::put('/group-training-sessions/{groupSessionId}/participants/{participantId}/attendance', [GroupTrainingSessionController::class, 'attendance'])->whereUuid('groupSessionId')->whereUuid('participantId');
    Route::post('/group-training-sessions/{groupSessionId}/participants/{participantId}/attendance-corrections', [GroupTrainingSessionController::class, 'correctAttendance'])->whereUuid('groupSessionId')->whereUuid('participantId');
    Route::post('/group-training-sessions/{groupSessionId}/complete', [GroupTrainingSessionController::class, 'complete'])->whereUuid('groupSessionId');
    Route::get('/group-training-attendance/debt', [GroupTrainingSessionController::class, 'debt']);

    Route::get('/learner/courses', [LearnerBookingController::class, 'courses']);
    Route::post('/learner/courses/{courseId}/slots/{slotId}/reschedule', [LearnerBookingController::class, 'reschedule']);
    Route::post('/learner/courses/{courseId}/slots/{slotId}/cancel', [LearnerBookingController::class, 'cancel']);
    Route::get('/learner/courses/{courseId}/bookings', [LearnerBookingController::class, 'bookings']);
    Route::get('/learner/courses/{courseId}/offers', [LearnerBookingController::class, 'offers']);
    Route::get('/learner/courses/{courseId}/upcoming', [LearnerBookingController::class, 'upcoming']);
    Route::post('/learner/courses/{courseId}/slots/{slotId}/book', [LearnerBookingController::class, 'book']);
    Route::get('/learner/courses/{courseId}/booking-requests', [LearnerBookingRequestController::class, 'learnerIndex']);
    Route::post('/learner/courses/{courseId}/slots/{slotId}/booking-requests', [LearnerBookingRequestController::class, 'submit']);
    Route::post('/learner/courses/{courseId}/booking-requests/{requestId}/withdraw', [LearnerBookingRequestController::class, 'withdraw']);
    Route::get('/calendar/learner-booking-requests', [LearnerBookingRequestController::class, 'officeQueue']);
    Route::post('/calendar/learner-booking-requests/{requestId}/approve', [LearnerBookingRequestController::class, 'approve']);
    Route::post('/calendar/learner-booking-requests/{requestId}/reject', [LearnerBookingRequestController::class, 'reject']);

    Route::post('/availability-slots/learner-publications/preview-bulk', [LearnerSlotPublicationController::class, 'previewBulk']);
    Route::post('/availability-slots/learner-publications/bulk', [LearnerSlotPublicationController::class, 'publishBulk']);
    Route::get('/availability-slots/{slotId}/learner-publication', [LearnerSlotPublicationController::class, 'inspect']);
    Route::get('/availability-slots/{slotId}/learner-publication/preview', [LearnerSlotPublicationController::class, 'preview']);
    Route::post('/availability-slots/{slotId}/learner-publication', [LearnerSlotPublicationController::class, 'publish']);
    Route::post('/availability-slots/{slotId}/learner-publication/{publicationId}/withdraw', [LearnerSlotPublicationController::class, 'withdraw']);

    Route::get('/calendar/waitlist', [CalendarWaitlistController::class, 'index']);
    Route::get('/calendar/waitlist/settings', [CalendarWaitlistController::class, 'settings']);
    Route::put('/calendar/waitlist/settings', [CalendarWaitlistController::class, 'updateSettings']);
    Route::post('/calendar/waitlist', [CalendarWaitlistController::class, 'store']);
    Route::put('/calendar/waitlist/{entryId}', [CalendarWaitlistController::class, 'update'])->whereUuid('entryId');
    Route::post('/calendar/waitlist/{entryId}/priority', [CalendarWaitlistController::class, 'reprioritize'])->whereUuid('entryId');
    Route::post('/calendar/waitlist/{entryId}/offer', [CalendarWaitlistController::class, 'offer'])->whereUuid('entryId');
    Route::post('/calendar/waitlist/{entryId}/reject', [CalendarWaitlistController::class, 'reject'])->whereUuid('entryId');
    Route::get('/calendar/waitlist/{entryId}/suggestions', [CalendarWaitlistController::class, 'suggestions'])->whereUuid('entryId');
    Route::get('/calendar/waitlist/cancelled-lessons/{sessionId}/candidates', [CalendarWaitlistController::class, 'cancelledLessonCandidates'])->whereUuid('sessionId');
    Route::post('/calendar/waitlist/cancelled-lessons/{sessionId}/offers', [CalendarWaitlistController::class, 'offerCancelledLesson'])->whereUuid('sessionId');
    Route::post('/calendar/waitlist/cancelled-lesson-offers/{offerId}/accept', [CalendarWaitlistController::class, 'acceptCancelledLessonOffer'])->whereUuid('offerId');
    Route::post('/calendar/waitlist/cancelled-lesson-offers/{offerId}/reject', [CalendarWaitlistController::class, 'rejectCancelledLessonOffer'])->whereUuid('offerId');
    Route::post('/calendar/waitlist/{entryId}/accept', [CalendarWaitlistController::class, 'accept'])->whereUuid('entryId');
    Route::post('/calendar/waitlist/{entryId}/close', [CalendarWaitlistController::class, 'close'])->whereUuid('entryId');
    Route::post('/calendar/waitlist/{entryId}/retention-hold', [CalendarWaitlistController::class, 'placeRetentionLegalHold'])->whereUuid('entryId');
    Route::delete('/calendar/waitlist/{entryId}/retention-hold', [CalendarWaitlistController::class, 'releaseRetentionLegalHold'])->whereUuid('entryId');

    Route::get('/availability-slots', [AvailabilitySlotController::class, 'list']);
    Route::get('/instructors/{instructorId}/absences', [AvailabilitySlotController::class, 'instructorAbsences'])->whereUuid('instructorId');
    Route::put('/instructors/{instructorId}/absences', [AvailabilitySlotController::class, 'replaceInstructorAbsences'])->whereUuid('instructorId');
    Route::post('/instructors/{instructorId}/absences/resolve', [AvailabilitySlotController::class, 'resolveInstructorAbsences'])->whereUuid('instructorId');
    Route::get('/instructors/{instructorId}/weekly-template', [AvailabilitySlotController::class, 'weeklyTemplate'])->whereUuid('instructorId');
    Route::put('/instructors/{instructorId}/weekly-template', [AvailabilitySlotController::class, 'replaceWeeklyTemplate'])->whereUuid('instructorId');
    Route::post('/instructors/{instructorId}/weekly-template/generate', [AvailabilitySlotController::class, 'generateFromTemplate'])->whereUuid('instructorId');
    Route::post('/availability-slots/generate-weekly', [AvailabilitySlotController::class, 'generateWeekly']);
    Route::post('/availability-slots', [AvailabilitySlotController::class, 'create']);
    Route::patch('/availability-slots/{slotId}', [AvailabilitySlotController::class, 'update']);
    Route::post('/availability-slots/{slotId}/book', [AvailabilitySlotController::class, 'book']);
    Route::post('/availability-slots/{slotId}/formalize', [AvailabilitySlotController::class, 'formalize']);
    Route::post('/availability-slots/{slotId}/cancel', [AvailabilitySlotController::class, 'cancel']);

    Route::post('/calendar/driving-lessons/preflight', [CalendarDrivingLessonController::class, 'preflight']);
    Route::post('/calendar/driving-lessons/{sessionId}/reschedule-preflight', [CalendarDrivingLessonController::class, 'preflightUpdate'])->whereUuid('sessionId');
    Route::post('/calendar/driving-lessons', [CalendarDrivingLessonController::class, 'create']);
    Route::post('/calendar/driving-lessons/bulk-copy', [CalendarDrivingLessonController::class, 'bulkCopy']);
    Route::post('/calendar/driving-lessons/series', [RecurringDrivingLessonSeriesController::class, 'create']);
    Route::get('/calendar/driving-lesson-series', [RecurringDrivingLessonSeriesController::class, 'index']);
    Route::get('/calendar/driving-lesson-series/{seriesId}', [RecurringDrivingLessonSeriesController::class, 'show'])->whereUuid('seriesId');
    Route::post('/calendar/driving-lesson-series/{seriesId}/changes/preview', [RecurringDrivingLessonSeriesController::class, 'preview'])->whereUuid('seriesId');
    Route::post('/calendar/driving-lesson-series/{seriesId}/changes', [RecurringDrivingLessonSeriesController::class, 'reschedule'])->whereUuid('seriesId');
    Route::post('/calendar/driving-lesson-series/{seriesId}/cancellations', [RecurringDrivingLessonSeriesController::class, 'cancel'])->whereUuid('seriesId');
    Route::post('/calendar/driving-lessons/bulk-reschedule', [TrainingSessionController::class, 'bulkReschedule']);
    Route::post('/calendar/driving-lessons/bulk-assign', [TrainingSessionController::class, 'bulkAssign']);
    Route::post('/calendar/driving-lessons/bulk-cancel', [TrainingSessionController::class, 'bulkCancel']);
    Route::post('/calendar/driving-lessons/bulk-complete', [TrainingSessionController::class, 'bulkComplete']);
    Route::post('/calendar/driving-schedule-proposals/preview', [DrivingScheduleProposalController::class, 'preview']);
    Route::post('/calendar/driving-schedule-proposals/accept', [DrivingScheduleProposalController::class, 'accept']);
    Route::get('/calendar/driving-lessons/{sessionId}', [CalendarDrivingLessonController::class, 'get']);

    Route::get('/calendar/instructors/{instructorId}/subscription', [CalendarEventController::class, 'subscriptionStatus'])->whereUuid('instructorId');
    Route::put('/calendar/instructors/{instructorId}/subscription', [CalendarEventController::class, 'changeSubscription'])->whereUuid('instructorId');
    Route::get('/calendar/day-plan.pdf', [CalendarEventController::class, 'exportDailyPlanPdf']);
    Route::get('/calendar/export.ics', [CalendarEventController::class, 'exportIcs']);
    Route::get('/organization/settings/calendar-worktime', [CalendarWorktimeSettingsController::class, 'show']);
    Route::put('/organization/settings/calendar-worktime', [CalendarWorktimeSettingsController::class, 'update']);
    Route::get('/calendar/worktime/access', [CalendarWorktimeController::class, 'access']);
    Route::get('/calendar/worktime', [CalendarWorktimeController::class, 'index']);
    Route::post('/calendar/worktime', [CalendarWorktimeController::class, 'store']);
    Route::patch('/calendar/worktime/{entryId}', [CalendarWorktimeController::class, 'update'])->whereUuid('entryId');
    Route::post('/calendar/worktime/{entryId}/void', [CalendarWorktimeController::class, 'void'])->whereUuid('entryId');
    Route::get('/calendar/worktime/{entryId}/history', [CalendarWorktimeController::class, 'history'])->whereUuid('entryId');

    Route::get('/calendar/resource-utilization/access', [CalendarResourceUtilizationController::class, 'access']);
    Route::get('/calendar/resource-utilization', [CalendarResourceUtilizationController::class, 'index']);
    Route::get('/calendar/free-driving-windows', FreeDrivingLessonWindowSearchController::class);
    Route::get('/calendar/context', [CalendarEventController::class, 'context']);
    Route::get('/calendar/events', [CalendarEventController::class, 'list']);
    Route::post('/calendar/events', [CalendarEventController::class, 'create']);
    Route::get('/calendar/events/{eventId}', [CalendarEventController::class, 'get']);
    Route::patch('/calendar/events/{eventId}', [CalendarEventController::class, 'update']);
    Route::post('/calendar/events/{eventId}/cancel', [CalendarEventController::class, 'cancel']);
    Route::post('/calendar/events/{eventId}/complete', [CalendarEventController::class, 'complete']);

    Route::get('/orders', [CommerceDashboardController::class, 'ordersList']);
    Route::get('/orders/{orderId}', [CommerceDashboardController::class, 'ordersGet']);
    Route::post('/orders/{orderId}/payments', [CommerceDashboardController::class, 'orderPaymentsCreate']);
    Route::get('/payments', [CommerceDashboardController::class, 'paymentsList']);
    Route::get('/purchase-history', [CommerceDashboardController::class, 'purchaseHistoryList']);
    Route::get('/service-entitlements', [CommerceDashboardController::class, 'serviceEntitlementsList']);
    Route::post('/service-entitlements/{entitlementId}/activate', [CommerceDashboardController::class, 'serviceEntitlementsActivate']);
    Route::get('/dashboard', [DashboardController::class, 'get']);

    Route::get('/audit-logs', [ActivityNotificationController::class, 'auditLogsList']);
    Route::get('/activity', [ActivityNotificationController::class, 'activityList']);
    Route::get('/notifications/preferences', [ActivityNotificationController::class, 'preferencesGet']);
    Route::put('/notifications/preferences', [ActivityNotificationController::class, 'preferencesUpdate']);
    Route::get('/notifications', [ActivityNotificationController::class, 'notificationsList']);
    Route::post('/notifications/{notificationId}/read', [ActivityNotificationController::class, 'notificationsMarkRead']);

    Route::get('/internal-exam/purchase-offer', [CommerceDashboardController::class, 'examPurchaseOffer']);
    Route::post('/internal-exam/orders', [CommerceDashboardController::class, 'examOrdersCreate']);
    Route::get('/internal-exam/inventory', [InternalExamController::class, 'inventory']);
    Route::post('/internal-exam/inventory-adjustments', [InternalExamController::class, 'inventoryAdjust']);
    Route::get('/internal-exam/capabilities', [InternalExamController::class, 'capabilities']);
    Route::get('/internal-exam/subjects', [InternalExamController::class, 'subjects']);
    Route::get('/course-enrollments/{courseEnrollmentId}/internal-exam-attempts', [InternalExamController::class, 'attemptsForCourse']);
    Route::post('/course-enrollments/{courseEnrollmentId}/internal-exam-attempts', [InternalExamController::class, 'attemptCreate']);
    Route::get('/internal-exam-attempts/{attemptId}', [InternalExamController::class, 'attemptGet']);
    Route::patch('/internal-exam-attempts/{attemptId}', [InternalExamController::class, 'attemptPatch']);
    Route::post('/internal-exam-attempts/{attemptId}/accesses', [InternalExamController::class, 'accessCreate']);
    Route::post('/internal-exam-accesses/{accessId}/send', [InternalExamController::class, 'accessSend']);
    Route::post('/internal-exam-accesses/{accessId}/revoke', [InternalExamController::class, 'accessRevoke']);
    Route::post('/internal-exam-accesses/{accessId}/start', [InternalExamController::class, 'accessStart']);
    Route::get('/exam-stations', [InternalExamController::class, 'stationsList']);
    Route::post('/exam-stations', [InternalExamController::class, 'stationRegister']);
    Route::post('/exam-stations/{stationId}/credential', [InternalExamController::class, 'stationCredentialProvision']);
    Route::post('/exam-stations/{stationId}/credential/rotate', [InternalExamController::class, 'stationCredentialRotate']);
    Route::post('/exam-stations/heartbeat', [InternalExamController::class, 'stationHeartbeat']);
    Route::post('/internal-exam-stations/heartbeat', [InternalExamController::class, 'stationHeartbeat']);
    Route::post('/internal-exam-attempts/{attemptId}/station-transfer', [InternalExamController::class, 'stationTransfer']);
    Route::post('/internal-exam-attempts/{attemptId}/submit', [InternalExamController::class, 'attemptSubmit']);
    Route::post('/internal-exam-attempts/{attemptId}/technical-abort', [InternalExamController::class, 'technicalAbort']);
    Route::get('/internal-exam-attempts/{attemptId}/result', [InternalExamController::class, 'result']);
    Route::get('/internal-exam-attempts/{attemptId}/questions', [InternalExamController::class, 'questions']);
    Route::get('/internal-exam-attempts/{attemptId}/documents/answer-sheet.pdf', [InternalExamController::class, 'answerSheetPdf']);
});

Route::get('/regulamin/sample-terms-v1', [SampleLegalDocumentController::class, 'termsDocument']);
Route::view('/login', 'app');
Route::view('/register', 'app');
Route::view('/forgot-password', 'app');
Route::view('/reset-password', 'app');
Route::view('/', 'app');
Route::view('/sprzedaz', 'app');
Route::view('/zapytania', 'app');
Route::view('/zapytanie', 'app');
Route::view('/kursanci', 'app');
Route::view('/kursanci/{studentId}', 'app');
Route::view('/lokalizacje', 'app');
Route::view('/pracownicy', 'app');
Route::view('/pracownicy/{staffId}', 'app');
Route::view('/pojazdy', 'app');
Route::view('/pojazdy/{vehicleId}', 'app');
Route::view('/kalendarz', 'app');
Route::get('/moje-jazdy', function (Request $request, LearnerBookingFeatureAccess $featureAccess) {
    abort_unless($featureAccess->globalEnabled(), 404);

    $sessionId = $request->session()->get('auth_session_id');
    if ($featureAccess->hasAuthenticatedSession(
        is_string($sessionId) ? $sessionId : null,
        $request->session()->getId(),
    )) {
        abort_unless($featureAccess->isEnabledForCurrentSession(
            is_string($sessionId) ? $sessionId : null,
            $request->session()->getId(),
        ), 404);
    }

    return response()->view('app')->header('Cache-Control', 'no-store');
});

Route::get('/learner.webmanifest', function (Request $request, LearnerBookingFeatureAccess $featureAccess) {
    $sessionId = $request->session()->get('auth_session_id');
    abort_unless($featureAccess->isEnabledForCurrentSession(
        is_string($sessionId) ? $sessionId : null,
        $request->session()->getId(),
    ), 404);

    return response()->make(File::get(resource_path('pwa/learner.webmanifest')), 200, [
        'Content-Type' => 'application/manifest+json; charset=utf-8',
        'Cache-Control' => 'no-store',
        'X-Content-Type-Options' => 'nosniff',
    ]);
});

Route::get('/learner-sw.js', function (Request $request, LearnerBookingFeatureAccess $featureAccess) {
    $sessionId = $request->session()->get('auth_session_id');
    abort_unless($featureAccess->isEnabledForCurrentSession(
        is_string($sessionId) ? $sessionId : null,
        $request->session()->getId(),
    ), 404);

    return response()->make(File::get(resource_path('pwa/learner-sw.js')), 200, [
        'Content-Type' => 'application/javascript; charset=utf-8',
        'Cache-Control' => 'no-store',
        'Service-Worker-Allowed' => '/',
        'X-Content-Type-Options' => 'nosniff',
    ]);
});

Route::view('/historia-zakupow', 'app');
Route::view('/wydatki', 'app');
Route::view('/raporty-finansowe', 'app');
Route::view('/raporty/wlasciciela', 'app');
Route::view('/ustawienia', 'app');
Route::view('/licencje/wykup', 'app');
Route::view('/licencje/panel', 'app');
Route::view('/egzamin-wewnetrzny/wykup', 'app');
Route::view('/egzamin-wewnetrzny/panel', 'app');
