<?php

namespace App\Providers;

use App\Http\Middleware\AuthenticateAdmin;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Facades\Schema;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Schema::defaultStringLength(191);

        // Pisa el alias del paquete jwt-auth (se registra antes que este provider).
        $this->app['router']->aliasMiddleware('jwt.auth', AuthenticateAdmin::class);
    }
}
