<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Illuminate\Validation\ValidationException;
use Illuminate\Auth\AuthenticationException;
use Throwable;

class ObservabilityMiddleware
{
    private const BUCKETS = [
        0.1,
        0.25,
        0.5,
        1,
        2.5,
        5,
        10,
    ];

    public function handle(Request $request, Closure $next): Response
    {
        if ($request->is('metrics')) {
            return $next($request);
        }
        $correlationId = $request->header('X-Correlation-ID');

        if (
            !is_string($correlationId) ||
            !preg_match('/^[A-Za-z0-9._-]{1,100}$/D', $correlationId)
        ) {
            $correlationId = (string) Str::uuid();
        }

        $request->attributes->set('correlation_id', $correlationId);

        $startedAt = hrtime(true);

        try {
            $response = $next($request);

            $status = $response->getStatusCode();
            $durationSeconds = (hrtime(true) - $startedAt) / 1e9;

            $this->recordMetrics($status, $durationSeconds);

            $response->headers->set('X-Correlation-ID', $correlationId);

            $this->writeLog(
                $request,
                $correlationId,
                $status,
                $durationSeconds
            );

            return $response;

        } catch (Throwable $e) {
            $status = $this->exceptionStatus($e);
            $durationSeconds = (hrtime(true) - $startedAt) / 1e9;

            $this->recordMetrics($status, $durationSeconds);

            $this->writeLog(
                $request,
                $correlationId,
                $status,
                $durationSeconds
            );

            throw $e;
        }
    }

    private function exceptionStatus(Throwable $e): int
    {
        if ($e instanceof ValidationException) {
            return 422;
        }

        if ($e instanceof AuthenticationException) {
            return 401;
        }

        if (method_exists($e, 'getStatusCode')) {
            return (int) $e->getStatusCode();
        }

        return 500;
    }

    private function recordMetrics(
        int $status,
        float $durationSeconds
    ): void {
        try {
            $instance = env('APP_INSTANCE_ID', gethostname() ?: 'app');

            $prefix = "monitoring:{$instance}:";

            Redis::incr($prefix . 'http_requests_total');

            if ($status >= 500) {
                Redis::incr($prefix . 'http_requests_errors_total');
            }

            Redis::incr($prefix . 'http_request_duration_seconds_count');

            Redis::incrbyfloat(
                $prefix . 'http_request_duration_seconds_sum',
                $durationSeconds
            );

            foreach (self::BUCKETS as $bucket) {
                if ($durationSeconds <= $bucket) {
                    Redis::incr(
                        $prefix . 'http_request_duration_seconds_bucket:' . $bucket
                    );
                }
            }

            Redis::incr(
                $prefix . 'http_request_duration_seconds_bucket:+Inf'
            );

        } catch (Throwable $e) {
            Log::channel('observability')->warning(
                'metrics_recording_failed',
                [
                    'error' => $e->getMessage(),
                ]
            );
        }
    }

    private function writeLog(
        Request $request,
        string $correlationId,
        int $status,
        float $durationSeconds
    ): void {
        $level = match (true) {
            $status >= 500 => 'error',
            $status >= 400 => 'warning',
            default => 'info',
        };

        Log::channel('observability')->log(
            $level,
            'http_request',
            [
                'correlation_id' => $correlationId,
                'instance' => env('APP_INSTANCE_ID', gethostname() ?: 'app'),
                'method' => $request->method(),
                'path' => $request->path(),
                'status' => $status,
                'duration_ms' => round($durationSeconds * 1000, 2),
            ]
        );
    }
}
