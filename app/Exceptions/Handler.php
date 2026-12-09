<?php

namespace App\Exceptions;

use App\Exceptions\MuxNotConfiguredException;

use Illuminate\Foundation\Exceptions\Handler as ExceptionHandler;
use Throwable;

class Handler extends ExceptionHandler
{
    /**
     * A list of the exception types that are not reported.
     *
     * @var array<int, class-string<Throwable>>
     */
    protected $dontReport = [
        //
    ];

    /**
     * A list of the inputs that are never flashed for validation exceptions.
     *
     * @var array<int, string>
     */
    protected $dontFlash = [
        'current_password',
        'password',
        'password_confirmation',
    ];

    /**
     * Register the exception handling callbacks for the application.
     *
     * @return void
     */
    public function register()
    {
        $this->reportable(function (Throwable $e) {
            //
        });

        // Mux no configurado -> 503
        $this->renderable(function (MuxNotConfiguredException $e, $request) {
            return response()->json([
                'error'   => 'mux_not_configured',
                'message' => $e->getMessage(), // "Mux no está configurado..."
            ], 503);
        });

        // Error de la API de Mux -> 502
        $this->renderable(function (\MuxPhp\ApiException $e, $request) {
            return response()->json([
                'error'   => 'mux_api_error',
                'message' => $e->getMessage(),
                'mux_code'=> $e->getCode(),
            ], 502);
        });
    }
}
