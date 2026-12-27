<?php

use App\Console\Commands\CalendarInternalWaitlistMigrationCommand;
use App\Console\Commands\CalendarInternalWaitlistMigrationPlanValidateCommand;
use App\Console\Commands\CalendarWorktimeMigrationCommand;
use App\Console\Commands\CalendarRecurringSeriesMigrationCommand;
use App\Console\Commands\CalendarRecurringSeriesMigrationPlanValidateCommand;
use App\Console\Commands\CrmCommunicationTemplatesMigrationCommand;
use App\Console\Commands\CrmCommunicationTemplatesMigrationPlanValidateCommand;
use App\Console\Commands\CrmRecordNotesMigrationCommand;
use App\Console\Commands\GoLiveEvidenceCommand;
use App\Console\Commands\GroupTheoryAttendanceMigrationCommand;
use App\Console\Commands\GroupTheoryAttendanceMigrationPlanValidateCommand;
use App\Console\Commands\LearnerBookingOfficeRequestMigrationCommand;
use App\Console\Commands\LearnerBookingOfficeRequestPlanValidateCommand;
use App\Console\Commands\OperationalAlertSmokeCommand;
use App\Console\Commands\ProductionOperationsSmokeCommand;
use App\Console\Commands\ProductionPreflightCommand;
use App\Console\Commands\PublicInquiriesMigrationCommand;
use App\Console\Commands\ReconciliationAlertSmokeCommand;
use App\Console\Commands\RetentionRunCommand;
use App\Console\Commands\SalesCrmAccessMigrationCommand;
use App\Console\Commands\SalesCrmLeadsMigrationCommand;
use App\Console\Commands\SalesCrmPrivacyMigrationCommand;
use App\Modules\ResourcesCore\ResourceDomainException;
use App\Support\Operations\ProductionHealthController;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

return Application::configure(basePath: dirname(__DIR__))
    ->withCommands([CalendarInternalWaitlistMigrationCommand::class, CalendarInternalWaitlistMigrationPlanValidateCommand::class, GroupTheoryAttendanceMigrationCommand::class, GroupTheoryAttendanceMigrationPlanValidateCommand::class, GoLiveEvidenceCommand::class, OperationalAlertSmokeCommand::class, ProductionOperationsSmokeCommand::class, ProductionPreflightCommand::class, ReconciliationAlertSmokeCommand::class, RetentionRunCommand::class, SalesCrmAccessMigrationCommand::class, SalesCrmLeadsMigrationCommand::class, CalendarWorktimeMigrationCommand::class, CalendarRecurringSeriesMigrationCommand::class, CalendarRecurringSeriesMigrationPlanValidateCommand::class, SalesCrmPrivacyMigrationCommand::class, LearnerBookingOfficeRequestMigrationCommand::class, LearnerBookingOfficeRequestPlanValidateCommand::class, CrmRecordNotesMigrationCommand::class, CrmCommunicationTemplatesMigrationCommand::class, PublicInquiriesMigrationCommand::class, CrmCommunicationTemplatesMigrationPlanValidateCommand::class])
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function (): void {
            Route::get('/health/live', [ProductionHealthController::class, 'live']);
            Route::get('/health/ready', [ProductionHealthController::class, 'ready']);
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        //
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
        // Routing may render exceptions before ResourceApiMiddleware's catch block sees them.
        // Preserve the same public error envelope at the framework exception boundary.
        $exceptions->render(function (AuthenticationException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => 'UNAUTHENTICATED',
                    'message' => 'Authentication required.',
                    'request_id' => (string) $request->attributes->get('request_id'),
                ],
            ], 401);
        });
        $exceptions->render(function (AccessDeniedHttpException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => 'FORBIDDEN',
                    'message' => 'Operation is not permitted.',
                    'request_id' => (string) $request->attributes->get('request_id'),
                ],
            ], 403);
        });
        $exceptions->render(function (ResourceDomainException $exception, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'error' => [
                    'code' => $exception->machineCode,
                    'message' => $exception->getMessage(),
                    'request_id' => (string) $request->attributes->get('request_id'),
                ],
            ], $exception->httpStatus);
        });

        // Route middleware may not observe every exception raised by earlier
        // framework middleware. Keep the public API error envelope consistent
        // at the final exception boundary without exposing internal details.
        $exceptions->render(function (QueryException $exception, Request $request) {
            if (! $request->is('api/*')) {
                return null;
            }

            $requestId = (string) ($request->attributes->get('request_id') ?: Str::uuid7());

            return response()->json([
                'error' => [
                    'code' => 'INTERNAL_ERROR',
                    'message' => 'Unexpected server error.',
                    'request_id' => $requestId,
                ],
            ], 500)->header('X-Request-Id', $requestId);
        });
    })->create();
