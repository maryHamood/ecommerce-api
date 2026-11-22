<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Throwable;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\Connection\ConnectionFactory;

class SetupScalingRabbitMQ extends Command
{
    protected $signature = 'scaling:rabbitmq:setup';

    protected $description = 'Create an isolated RabbitMQ queue for scaling worker tests';

    public function handle(): int
    {
        $connection = ConnectionFactory::make(
            Config::get('queue.connections.rabbitmq')
        );

        $channel = null;

        try {
            $channel = $connection->channel();

            $exchange = 'scaling.test.exchange';
            $queue = 'scaling.test';
            $routingKey = 'scaling.test';

            $channel->exchange_declare(
                $exchange,
                'direct',
                false,
                true,
                false
            );

            $channel->queue_declare(
                $queue,
                false,
                true,
                false,
                false
            );

            $channel->queue_bind(
                $queue,
                $exchange,
                $routingKey
            );

            $this->info('Scaling RabbitMQ topology created successfully.');
            $this->line("Exchange: {$exchange}");
            $this->line("Queue: {$queue}");
            $this->line("Routing key: {$routingKey}");

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        } finally {
            try {
                $channel?->close();
            } catch (Throwable) {
            }

            try {
                $connection->close();
            } catch (Throwable) {
            }
        }
    }
}
