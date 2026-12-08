<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Testing;

use Closure;
use LogicException;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Http\TransportInterface;

/**
 * Scripted transport: responses are queued per path (or globally) and every request is recorded. A request without
 * a scripted response fails loudly instead of reaching the network.
 */
final class FakeTransport implements TransportInterface
{
    /** @var list<Request> */
    private array $requests = [];

    /** @var list<Response|ConnectionException|Closure(Request): (Response|ConnectionException)> */
    private array $queue = [];

    /** @var array<string, list<Response|ConnectionException|Closure(Request): (Response|ConnectionException)>> */
    private array $routes = [];

    /** @var array<string, Response|ConnectionException|Closure(Request): (Response|ConnectionException)> */
    private array $fixed = [];

    /**
     * Queues responses for any path, consumed in order.
     *
     * @param  Response|ConnectionException|Closure(Request): (Response|ConnectionException)  ...$responses
     */
    public function queue(Response|ConnectionException|Closure ...$responses): self
    {
        foreach ($responses as $response) {
            $this->queue[] = $response;
        }

        return $this;
    }

    /**
     * Queues responses for one path (for example /graphql), consumed in order and preferred over queue().
     *
     * @param  Response|ConnectionException|Closure(Request): (Response|ConnectionException)  ...$responses
     */
    public function on(string $path, Response|ConnectionException|Closure ...$responses): self
    {
        foreach ($responses as $response) {
            $this->routes[$path][] = $response;
        }

        return $this;
    }

    /**
     * Answers every request to a path with the same response once its queue is empty.
     *
     * @param  Response|ConnectionException|Closure(Request): (Response|ConnectionException)  $response
     */
    public function always(string $path, Response|ConnectionException|Closure $response): self
    {
        $this->fixed[$path] = $response;

        return $this;
    }

    public function send(Request $request): Response
    {
        $this->requests[] = $request;
        $path = self::path($request);

        $next = null;
        if (isset($this->routes[$path]) && $this->routes[$path] !== []) {
            $next = array_shift($this->routes[$path]);
        } elseif ($this->queue !== []) {
            $next = array_shift($this->queue);
        } elseif (isset($this->fixed[$path])) {
            $next = $this->fixed[$path];
        }

        if ($next === null) {
            throw new LogicException('FakeTransport has no response for '.$request->method.' '.$path.'.');
        }

        if ($next instanceof Closure) {
            $next = $next($request);
        }

        if ($next instanceof ConnectionException) {
            throw $next;
        }

        return $next;
    }

    /**
     * @return list<Request>
     */
    public function requests(): array
    {
        return $this->requests;
    }

    /**
     * @return list<Request>
     */
    public function requestsTo(string $path): array
    {
        return array_values(array_filter($this->requests, static fn (Request $request): bool => self::path($request) === $path));
    }

    public static function path(Request $request): string
    {
        $path = parse_url($request->url, PHP_URL_PATH);

        return is_string($path) ? $path : '';
    }

    /**
     * Decoded JSON body of a request (GraphQL calls and token calls).
     *
     * @return array<string, mixed>
     */
    public static function body(Request $request): array
    {
        $decoded = json_decode($request->body ?? '', true);

        if (! is_array($decoded)) {
            return [];
        }

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }
}
