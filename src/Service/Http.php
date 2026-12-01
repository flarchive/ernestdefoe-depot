<?php

namespace ErnestDefoe\Depot\Service;

use GuzzleHttp\Client;
use Psr\Http\Message\ResponseInterface;

/**
 * Every outbound call Depot makes (Packagist, the forge's releases, GitHub),
 * through one client with short timeouts, so a slow service costs a skipped
 * file and never a stuck run. One place, so a test can see each call.
 */
class Http
{
    private ?Client $client = null;

    public function get(string $url, array $options = []): ResponseInterface
    {
        $this->client ??= new Client(['timeout' => 6, 'connect_timeout' => 3, 'headers' => ['User-Agent' => 'Depot-for-Flarum']]);

        return $this->client->get($url, $options);
    }
}
