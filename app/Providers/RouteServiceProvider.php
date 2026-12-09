<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Foundation\Support\Providers\RouteServiceProvider as ServiceProvider;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

class RouteServiceProvider extends ServiceProvider
{
    /**
     * The path to the "home" route for your application.
     *
     * This is used by Laravel authentication to redirect users after login.
     *
     * @var string
     */
    public const HOME = '/home';

    /**
     * The controller namespace for the application.
     *
     * When present, controller route declarations will automatically be prefixed with this namespace.
     *
     * @var string|null
     */
    // protected $namespace = 'App\\Http\\Controllers';

    /**
     * Define your route model bindings, pattern filters, etc.
     *
     * @return void
     */
    public function boot()
    {
        $this->configureRateLimiting();

        $this->routes(function () {
            Route::prefix('api')
                ->middleware('api')
                ->namespace($this->namespace)
                ->group(base_path('routes/api.php'));

            Route::middleware('web')
                ->namespace($this->namespace)
                ->group(base_path('routes/web.php'));
        });
    }

    /**
     * Configure the rate limiters for the application.
     *
     * @return void
     */
    protected function configureRateLimiting()
    {
        // Todas las llamadas autenticadas a /api/v1/mux/* las hace el CRM
        // servidor-a-servidor con el mismo token y desde la misma IP: con el
        // limite por defecto del esqueleto (60/min por IP) la plataforma entera
        // compartia 60 reproducciones de video por minuto y el excedente
        // recibia 429. MUX_API_RATE_LIMIT permite ajustarlo por entorno.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('mux.api_rate_limit', 600)))
                ->by(optional($request->user())->id ?: $request->ip());
        });

        // Los webhooks de Mux llegan en ráfagas (varios eventos por asset) y
        // no deben compartir el límite de 60/min de la API: un 429 haría que
        // Mux reintentase y retrasaría la actualización de estados.
        RateLimiter::for('mux-webhook', function (Request $request) {
            return Limit::perMinute(max(1, (int) config('mux.webhook_rate_limit', 600)))
                ->by($request->ip());
        });
    }
}
