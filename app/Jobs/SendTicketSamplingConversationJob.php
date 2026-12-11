<?php

namespace App\Jobs;

use Bluerhinos\phpMQTT;

class SendTicketSamplingConversationJob extends Job
{
    protected $data;
    protected $users;

    public function __construct(array $data)
    {
        $this->data = $data['data'];
        $this->users = $data['users'];
    }

    public function handle()
    {
        $host = trim((string) env('MQTT_HOST', ''));
        $port = (int) env('MQTT_PORT', 0);
        if ($host === '' || $port <= 0) {
            return;
        }

        $username = env('MQTT_USERNAME', env('MQTT_USER', 'Admin'));
        $payload = json_encode($this->data, JSON_THROW_ON_ERROR);
        $client = new phpMQTT($host, $port, 'ts-' . bin2hex(random_bytes(8)));
        if (!$client->connect(true, null, $username, env('MQTT_PASSWORD'))) {
            return;
        }

        try {
            foreach ($this->users as $user) {
                $client->publish('/notification/' . $user->id, $payload, 0);
            }
        } finally {
            $client->close();
        }
    }
}
