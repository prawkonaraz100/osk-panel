<?php

use App\Modules\ResourcesCore\ResourceApiMiddleware;
use App\Modules\SalesCrm\SalesLeadController;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

if (PHP_SAPI !== 'cli' || getenv('APP_ENV') !== 'testing') {
    exit(1);
}

require __DIR__.'/../../vendor/autoload.php';
$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

if (! $app->environment('testing')) {
    exit(1);
}

$input = json_decode(stream_get_contents(STDIN), true, flags: JSON_THROW_ON_ERROR);
config(['database.connections.race' => $input['connection'], 'database.default' => 'race']);
DB::selectOne("select set_config('application_name', ?, false)", [$input['key']]);
DB::statement("set lock_timeout = '30s'");

$request = Request::create('/api/v1/sales/leads/'.$input['lead'].'/convert', 'POST', ['mode' => 'create_student']);
$request->headers->set('Idempotency-Key', $input['key']);
$request->headers->set('If-Match', '"v1"');
$session = app('session')->driver('array');
$session->put('auth_session_id', $input['session']);
$request->setLaravelSession($session);

$response = app(ResourceApiMiddleware::class)->handle(
    $request,
    fn (Request $request) => app(SalesLeadController::class)->convert($request, $input['lead']),
);
echo json_encode([
    'status' => $response->getStatusCode(),
    'body' => json_decode($response->getContent(), true, flags: JSON_THROW_ON_ERROR),
], JSON_THROW_ON_ERROR);
