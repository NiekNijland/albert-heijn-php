<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Http;

use JsonException;
use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Support\ClockInterface;
use SensitiveParameter;
use stdClass;

/**
 * The resilience layer around one TransportInterface: path allow-list, headers, bounded retries for reads, HTTP
 * status mapping and JSON decoding. Writes ($safe = false) get exactly one attempt.
 */
final readonly class ApiTransport
{
    public function __construct(
        private TransportInterface $http,
        private ClockInterface $clock,
        private Config $config,
    ) {}

    /**
     * @param  array<string, mixed>  $parameters
     * @return array<array-key, mixed>
     */
    public function send(string $method, string $path, #[SensitiveParameter] array $parameters = [], #[SensitiveParameter] ?string $token = null, bool $safe = false): array
    {
        if (preg_match('~^/(?:mobile-auth/|mobile-services/|graphql$)[a-zA-Z0-9/_.-]*$~D', $path) !== 1) {
            throw AhException::invalidArgument('Only AH API endpoint paths are accepted.');
        }

        $request = $this->request($method, $path, $parameters, $token);
        $attempts = $safe ? $this->config->readAttempts : 1;

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            try {
                $response = $this->http->send($request);
            } catch (ConnectionException) {
                if ($attempt < $attempts) {
                    $this->clock->sleepMilliseconds(250 * $attempt);

                    continue;
                }

                throw new AhException(Reason::Connection, 'Cannot reach AH. Check connectivity before trying again.', outcomeUnknown: ! $safe);
            }

            $status = $response->status;
            $retryAfter = RetryAfter::parse($response->header('Retry-After'), $this->clock->now());

            if (($status >= 500 || $status === 429) && $attempt < $attempts && ($retryAfter === null || $retryAfter <= 2)) {
                $this->clock->sleepMilliseconds(($retryAfter ?? 1) * 1000);

                continue;
            }

            if (! $response->successful()) {
                $reason = match ($status) {
                    401 => Reason::Authentication,
                    403 => Reason::AccessDenied,
                    404 => Reason::NotFound,
                    429 => Reason::RateLimited,
                    400 => $path === '/graphql' ? Reason::Graphql : Reason::Upstream,
                    default => Reason::Upstream,
                };

                throw new AhException($reason, 'AH request failed (HTTP '.$status.').', $status, $retryAfter, ! $safe && $status >= 500);
            }

            if ($status === 204) {
                return [];
            }

            $data = $response->decoded();

            if ($data instanceof stdClass) {
                return get_object_vars($data);
            }

            if (! is_array($data)) {
                throw new AhException(Reason::InvalidResponse, 'AH returned a non-JSON response.', $status, outcomeUnknown: ! $safe);
            }

            return $data;
        }

        throw AhException::malformed();
    }

    /**
     * @param  array<string, mixed>  $parameters
     */
    private function request(string $method, string $path, #[SensitiveParameter] array $parameters, #[SensitiveParameter] ?string $token): Request
    {
        $headers = [
            'Accept' => 'application/json',
            'Content-Type' => 'application/json',
            'User-Agent' => $this->config->userAgent,
            'x-application' => 'AHWEBSHOP',
        ];

        if ($token !== null) {
            $headers['Authorization'] = 'Bearer '.$token;
        }

        $url = $this->config->baseUrl.$path;
        $body = null;

        if ($method === 'GET') {
            if ($parameters !== []) {
                $url .= '?'.$this->queryString($parameters);
            }
        } else {
            try {
                $body = json_encode($parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            } catch (JsonException) {
                throw AhException::invalidArgument('Request parameters must be valid UTF-8 text.');
            }
        }

        return new Request($method, $url, $headers, $body, $this->config->timeout, $this->config->connectTimeout);
    }

    /**
     * Scalars become key=value; a list becomes the key repeated once per element (ids=1&ids=2).
     *
     * @param  array<string, mixed>  $parameters
     */
    private function queryString(array $parameters): string
    {
        $pairs = [];

        foreach ($parameters as $key => $value) {
            foreach (is_array($value) ? array_values($value) : [$value] as $item) {
                $pairs[] = [$key => $item];
            }
        }

        return implode('&', array_filter(array_map(static fn (array $pair): string => http_build_query($pair, '', '&', PHP_QUERY_RFC3986), $pairs), static fn (string $part): bool => $part !== ''));
    }
}
