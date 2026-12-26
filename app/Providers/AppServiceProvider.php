<?php

namespace App\Providers;

use App\Modules\SalesCrm\SalesCrmLeadSegmentProjection;
use App\Modules\SalesCrm\SalesCrmSegmentsService;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\\Modules\\SalesCrm\\SalesCrmLeadSegmentProjection::class, \App\\Modules\\SalesCrm\\SalesCrmSegmentsService::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        //
    }
}
