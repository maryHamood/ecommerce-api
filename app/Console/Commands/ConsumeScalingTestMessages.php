<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\Connection\ConnectionFactory;

class ConsumeScalingTestMessages extends Command
{
    protected $signature = 'scaling:rabbitmq:consume {worker}';

    protected $description = 'Consume messages from the isolated scaling test queue';

    public function handle(): int
    {
        $worker = (string) $this->argument('worker');

        if (!preg_match('/^worker-[1-3]$/', $worker)) {
            $this->error('Worker name must be worker-1, worker-2, or worker-3.');

            return self::FAILURE;
        }

        $connection = ConnectionFactory::make(
            Config::get('queue.connections.rabbitmq')
        );

        $channel = null;

        try {
            $channel = $connection->channel();

            $queue = 'scaling.test';

            // Each worker receives one unacknowledged message at a time.
            $channel->basic_qos(null, 1, null);

            $this->info("{$worker} is waiting for messages...");

            $callback = function (AMQPMessage $message) use ($worker): void {
                try {
                    $data = json_decode(
                        $message->getBody(),
                        true,
                        512,
                        JSON_THROW_ON_ERROR
                    );

                    if (!isset($data['message_id'])) {
                        throw new \RuntimeException('Invalid test message.');
                    }

                    $this->line(sprintf(
                        '%s processed message #%s',
                        $worker,
                        $data['message_id']
                    ));

                    $message->ack();
                } catch (Throwable $e) {
                    $this->error(
                        "{$worker} failed: " . $e->getMessage()
                    );

                    $message->reject(false);
                }
            };

            $channel->basic_consume(
                $queue,
                '',
                false,
                false,
                false,
                false,
                $callback
            );

            while ($channel->is_consuming()) {
                $channel->wait();
            }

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
