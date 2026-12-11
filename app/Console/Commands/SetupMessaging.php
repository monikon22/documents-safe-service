<?php

namespace App\Console\Commands;

use App\Queue\MessagingTopology;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class SetupMessaging extends Command
{
    protected $signature = 'messaging:setup {connection=rabbitmq : Queue connection to declare}';

    protected $description = 'Declare the RabbitMQ queues (idempotent)';

    public function handle(MessagingTopology $topology): int
    {
        $queues = $topology->ensure((string) $this->argument('connection'));

        Log::info('messaging.setup', ['queues' => $queues]);
        $this->info('Declared: '.implode(', ', $queues));

        return self::SUCCESS;
    }
}
