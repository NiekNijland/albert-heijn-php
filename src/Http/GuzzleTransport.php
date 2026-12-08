<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;

final readonly class GuzzleTransport implements TransportInterface
{
    private ClientInterface $client;

    public function __construct(?ClientInterface $client = null)
    {
        $this->client = $client ?? new Client;
    }

    public function send(Request $request): Response
    {
        $options = [
            'headers' => $request->headers,
            'timeout' => $request->timeout,
            'connect_timeout' => $request->connectTimeout,
            'http_errors' => false,
            'allow_redirects' => false,
        ];

        if ($request->body !== null) {
            $options['body'] = $request->body;
        }

        try {
            $response = $this->client->request($request->method, $request->url, $options);
        } catch (GuzzleException) {
            // Guzzle exceptions embed the request (URL, headers, body), so nothing of them is carried over.
            throw new ConnectionException('The HTTP exchange could not be completed.');
        }

        $headers = [];
        foreach ($response->getHeaders() as $name => $values) {
            $headers[(string) $name] = implode(', ', $values);
        }

        return new Response($response->getStatusCode(), (string) $response->getBody(), $headers);
    }
}
