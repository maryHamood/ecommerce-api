<?php

namespace App\Console\Commands;

use App\Services\RabbitMQ\ConfirmedPublisher;
use App\Services\RabbitMQ\Handlers\OrderCreatedEmailHandler;
use App\Services\RabbitMQ\Handlers\OrderCreatedAdminHandler;
use App\Services\RabbitMQ\Handlers\OrderStatusChangedCustomerHandler;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use PhpAmqpLib\Message\AMQPMessage;
use Throwable;
use VladimirYuldashev\LaravelQueueRabbitMQ\Queue\Connection\ConnectionFactory;

class ConsumeRabbitMQMessages extends Command
{
    protected $signature = 'rabbitmq:consume
        {queue : Queue name}
        {--max-retries=3 : Maximum retry attempts}';

    protected $description = 'Consume RabbitMQ messages';

    private const QUEUES = [
        'ecommerce.order.created.email' => [
            'consumer' => 'email',
            'retry_key' => 'order.created.email.retry',
            'handler' => OrderCreatedEmailHandler::class,
        ],
        'ecommerce.order.created.admin' => [
            'consumer' => 'admin',
            'retry_key' => 'order.created.admin.retry',
            'handler' => OrderCreatedAdminHandler::class,
        ],
        'ecommerce.order.status_changed.customer' => [
            'consumer' => 'customer',
            'retry_key' => 'order.status_changed.customer.retry',
            'handler' => OrderStatusChangedCustomerHandler::class,
        ],
    ];

    public function handle(ConfirmedPublisher $publisher): int
    {
        $queue = (string) $this->argument('queue');

        if (!isset(self::QUEUES[$queue])) {
            $this->error('Unsupported queue: ' . $queue);
            return self::FAILURE;
        }

        $definition = self::QUEUES[$queue];
        $maxRetries = max(0, (int) $this->option('max-retries'));

        $connection = null;
        $channel = null;

        try {
            $config = Config::get('queue.connections.rabbitmq');

            $connection = ConnectionFactory::make($config);
            $channel = $connection->channel();

            $channel->basic_qos(null, 1, null);

            $channel->basic_consume(
                $queue,
                '',
                false,
                false,
                false,
                false,
                function (AMQPMessage $message) use (
                    $channel,
                    $publisher,
                    $definition,
                    $maxRetries,
                    $queue
                ): void {
                    $tag = $message->getDeliveryTag();

                    $eventId = null;
                    $correlationId = null;

                    try {
                        $envelope = json_decode(
                            $message->getBody(),
                            true,
                            512,
                            JSON_THROW_ON_ERROR
                        );

                        if (
                            !is_array($envelope) ||
                            empty($envelope['event_id']) ||
                            empty($envelope['event_type']) ||
                            !isset($envelope['payload']) ||
                            !is_array($envelope['payload'])
                        ) {
                            throw new \RuntimeException(
                                'Invalid RabbitMQ event envelope.'
                            );
                        }

                        $eventId = (string) $envelope['event_id'];

                        $correlationId = $envelope['correlation_id'] ?? null;

                        if (
                            !is_string($correlationId) ||
                            !preg_match(
                                '/^[A-Za-z0-9._-]{1,100}$/D',
                                $correlationId
                            )
                        ) {
                            $correlationId = (string) Str::uuid();

                            Log::channel('observability')->warning(
                                'rabbitmq_message_missing_correlation_id',
                                [
                                    'queue' => $queue,
                                    'event_id' => $eventId,
                                    'correlation_id' => $correlationId,
                                ]
                            );
                        }

                        $envelope['correlation_id'] = $correlationId;

                        $eventType = (string) $envelope['event_type'];
                        $payload = $envelope['payload'];

                        $expectedType = match ($definition['consumer']) {
                            'email', 'admin' => 'OrderCreated',
                            'customer' => 'OrderStatusChanged',
                        };

                        if ($eventType !== $expectedType) {
                            throw new \RuntimeException(
                                'Unexpected event type for this queue.'
                            );
                        }

                        $handler = app($definition['handler']);

                        $handler->handle(
                            $eventId,
                            $payload,
                            $correlationId
                        );

                        $channel->basic_ack($tag);

                        Log::channel('observability')->info(
                            'rabbitmq_message_processed',
                            [
                                'queue' => $queue,
                                'consumer' => $definition['consumer'],
                                'event_id' => $eventId,
                                'correlation_id' => $correlationId,
                                'status' => 'completed',
                            ]
                        );
                    } catch (Throwable $e) {
                        Log::channel('observability')->error(
                            'rabbitmq_consumer_processing_failed',
                            [
                                'queue' => $queue,
                                'event_id' => $eventId,
                                'correlation_id' => $correlationId,
                                'error' => $e->getMessage(),
                            ]
                        );

                        $checkEnvelope = json_decode(
                            $message->getBody(),
                            true
                        );

                        if (!is_array($checkEnvelope)) {
                            $channel->basic_reject($tag, false);

                            Log::channel('observability')->error(
                                'rabbitmq_malformed_message_moved_to_dlq',
                                [
                                    'queue' => $queue,
                                    'event_id' => $eventId,
                                    'correlation_id' => $correlationId,
                                ]
                            );

                            return;
                        }

                        if (
                            !is_string($correlationId) ||
                            !preg_match(
                                '/^[A-Za-z0-9._-]{1,100}$/D',
                                $correlationId
                            )
                        ) {
                            $existingCorrelationId =
                                $checkEnvelope['correlation_id'] ?? null;

                            if (
                                is_string($existingCorrelationId) &&
                                preg_match(
                                    '/^[A-Za-z0-9._-]{1,100}$/D',
                                    $existingCorrelationId
                                )
                            ) {
                                $correlationId = $existingCorrelationId;
                            } else {
                                $correlationId = (string) Str::uuid();
                            }
                        }

                        $checkEnvelope['correlation_id'] = $correlationId;

                        try {
                            $retryCount = (int) (
                                $checkEnvelope['_retry_count'] ?? 0
                            );

                            if ($retryCount < $maxRetries) {
                                $checkEnvelope['_retry_count'] = $retryCount + 1;

                                $publisher->publish(
                                    'ecommerce.events.retry',
                                    $definition['retry_key'],
                                    json_encode(
                                        $checkEnvelope,
                                        JSON_THROW_ON_ERROR
                                    )
                                );

                                $channel->basic_ack($tag);

                                Log::channel('observability')->warning(
                                    'rabbitmq_message_sent_to_retry',
                                    [
                                        'queue' => $queue,
                                        'event_id' => $eventId,
                                        'correlation_id' => $correlationId,
                                        'retry_count' => $retryCount + 1,
                                    ]
                                );
                            } else {
                                $channel->basic_reject($tag, false);

                                Log::channel('observability')->error(
                                    'rabbitmq_message_moved_to_dlq',
                                    [
                                        'queue' => $queue,
                                        'event_id' => $eventId,
                                        'correlation_id' => $correlationId,
                                        'retry_count' => $retryCount,
                                    ]
                                );
                            }
                        } catch (Throwable $retryError) {
                            Log::channel('observability')->critical(
                                'rabbitmq_retry_publishing_failed',
                                [
                                    'queue' => $queue,
                                    'event_id' => $eventId,
                                    'correlation_id' => $correlationId,
                                    'error' => $retryError->getMessage(),
                                ]
                            );

                            $channel->basic_nack($tag, false, true);
                            $channel->stop_consuming();
                        }
                    }
                }
            );

            $this->info('Consuming queue: ' . $queue);

            while ($channel->is_consuming()) {
                $channel->wait();
            }

            return self::SUCCESS;
        } catch (Throwable $e) {
            $this->error('Consumer stopped: ' . $e->getMessage());

            Log::channel('observability')->error(
                'rabbitmq_consumer_stopped',
                [
                    'queue' => $queue,
                    'error' => $e->getMessage(),
                ]
            );

            return self::FAILURE;
        } finally {
            try {
                $channel?->close();
            } catch (Throwable) {
            }

            try {
                $connection?->close();
            } catch (Throwable) {
            }
        }
    }
}
