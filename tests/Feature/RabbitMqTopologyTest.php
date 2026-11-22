<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

class RabbitMqTopologyTest extends TestCase
{
    public function test_workers_wait_for_completed_topology_setup(): void
    {
        $compose = file_get_contents(base_path('docker-compose.yml'));

        $this->assertIsString($compose);
        $this->assertStringContainsString('rabbitmq-diagnostics', $compose);
        $this->assertStringContainsString('rabbitmq-topology-setup', $compose);
        $this->assertStringContainsString('service_completed_successfully', $compose);
        $this->assertStringContainsString('rabbitmq:setup', $compose);
    }
}
