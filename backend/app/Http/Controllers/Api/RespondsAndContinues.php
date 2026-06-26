<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;

trait RespondsAndContinues
{
    private function respondAndContinue(JsonResponse $response, callable $callback): JsonResponse
    {
        app()->terminating(function () use ($response, $callback) {
            if (ob_get_level() > 0) {
                ob_end_flush();
            }
            flush();

            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }

            session_write_close();

            Log::info('Finalizing response; dispatching migration job', [
                'status' => $response->getStatusCode(),
            ]);

            $callback();
        });

        return $response;
    }
}
