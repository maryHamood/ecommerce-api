<?php

namespace App\Console\Commands;

use App\Services\RabbitMQ\ConfirmedPublisher;
use Illuminate\Console\Command;
use Throwable;

class PublishScalingTestMessages extends Command
{
    protected $signature = 'scaling:rabbitmq:publish {count=30}';

    protected $description = 'Publish test messages to the scaling queue';

    public function handle(ConfirmedPublisher $publisher): int
    {
        $count = (int) $this->argument('count');

        if ($count < 1) {
            $this->error('Count must be greater than zero.');

            return self::FAILURE;
        }

        $exchange = 'scaling.test.exchange';
        $routingKey = 'scaling.test';

        try {
            for ($i = 1; $i <= $count; $i++) {
                $message = json_encode([
                    'message_id' => $i,
                    'created_at' => now()->toIso8601String(),
                    'payload' => [
                        'type' => 'scaling_worker_test',
                    ],
                ], JSON_THROW_ON_ERROR);

                $publisher->publish(
                    $exchange,
                    $routingKey,
                    $message
                );

                $this->line("Published message {$i}/{$count}");
            }

            $this->info("Successfully published {$count} messages.");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }
}
