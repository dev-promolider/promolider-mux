<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     *
     * @return void
     */
    public function register()
    {
        // Servicio Mux (SDK oficial muxinc/mux-php). Constructor lanza
        // MuxNotConfiguredException (503) si faltan MUX_TOKEN_ID/MUX_TOKEN_SECRET.
        $this->app->bind(\App\Services\Mux\MuxService::class, function ($app) {
            return new \App\Services\Mux\MuxService($app['config']['mux']);
        });

        $this->app->singleton(\App\Services\Mux\MuxAssetStore::class, function () {
            return new \App\Services\Mux\MuxAssetStore();
        });
    }

    /**
     * Bootstrap any application services.
     *
     * @return void
     */
    public function boot()
    {
        //
    }
}
