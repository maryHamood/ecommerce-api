<?php

namespace App\Http\Controllers;

use Illuminate\Support\Facades\Redis;
use Illuminate\Http\Response;

class MetricsController extends Controller
{
    private const BUCKETS = [
        '0.1',
        '0.25',
        '0.5',
        '1',
        '2.5',
        '5',
        '10',
    ];

    public function __invoke(): Response
    {
        $instance = env('APP_INSTANCE_ID', gethostname() ?: 'app');
        $prefix = "monitoring:{$instance}:";

        $requests = (int) (Redis::get($prefix . 'http_requests_total') ?? 0);
        $errors = (int) (Redis::get($prefix . 'http_requests_errors_total') ?? 0);

        $count = (int) (
            Redis::get($prefix . 'http_request_duration_seconds_count') ?? 0
        );

        $sum = (float) (
            Redis::get($prefix . 'http_request_duration_seconds_sum') ?? 0
        );

        $lines = [
            '# HELP http_requests_total Total HTTP requests.',
            '# TYPE http_requests_total counter',
            sprintf(
                'http_requests_total{instance="%s"} %d',
                $instance,
                $requests
            ),

            '# HELP http_requests_errors_total Total HTTP requests with server errors.',
            '# TYPE http_requests_errors_total counter',
            sprintf(
                'http_requests_errors_total{instance="%s"} %d',
                $instance,
                $errors
            ),

            '# HELP http_request_duration_seconds HTTP request duration in seconds.',
            '# TYPE http_request_duration_seconds histogram',
        ];

        foreach (self::BUCKETS as $bucket) {
            $value = (int) (
                Redis::get(
                    $prefix . 'http_request_duration_seconds_bucket:' . $bucket
                ) ?? 0
            );

            $lines[] = sprintf(
                'http_request_duration_seconds_bucket{instance="%s",le="%s"} %d',
                $instance,
                $bucket,
                $value
            );
        }

        $infinity = (int) (
            Redis::get(
                $prefix . 'http_request_duration_seconds_bucket:+Inf'
            ) ?? 0
        );

        $lines[] = sprintf(
            'http_request_duration_seconds_bucket{instance="%s",le="+Inf"} %d',
            $instance,
            $infinity
        );

        $lines[] = sprintf(
            'http_request_duration_seconds_sum{instance="%s"} %s',
            $instance,
            $sum
        );

        $lines[] = sprintf(
            'http_request_duration_seconds_count{instance="%s"} %d',
            $instance,
            $count
        );

        return response(
            implode("\n", $lines) . "\n",
            200,
            [
                'Content-Type' => 'text/plain; version=0.0.4; charset=utf-8',
            ]
        );
    }
}
