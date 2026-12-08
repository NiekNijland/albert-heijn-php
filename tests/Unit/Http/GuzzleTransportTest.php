<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Http;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request as PsrRequest;
use GuzzleHttp\Psr7\Response as PsrResponse;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Http\GuzzleTransport;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Http\Response;
use PHPUnit\Framework\TestCase;
use Throwable;

final class GuzzleTransportTest extends TestCase
{
    /** @var list<array<string, mixed>> */
    private array $history = [];

    private function transport(MockHandler $mock): GuzzleTransport
    {
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($this->history));

        return new GuzzleTransport(new Client(['handler' => $stack]));
    }

    public function test_sends_method_url_headers_and_body_and_maps_the_response(): void
    {
        $transport = $this->transport(new MockHandler([new PsrResponse(201, ['Retry-After' => '5', 'X-Multi' => ['a', 'b']], '{"ok":true}')]));

        $response = $transport->send(new Request('POST', 'https://api.ah.nl/graphql', ['Authorization' => 'Bearer t', 'Content-Type' => 'application/json'], '{"q":1}', 7, 3));

        $this->assertSame(201, $response->status);
        $this->assertSame('{"ok":true}', $response->body);
        $this->assertSame('5', $response->header('retry-after'));
        $this->assertSame('a, b', $response->header('X-Multi'));
        $sent = $this->history[0]['request'];
        $this->assertInstanceOf(PsrRequest::class, $sent);
        $this->assertSame('POST', $sent->getMethod());
        $this->assertSame('Bearer t', $sent->getHeaderLine('Authorization'));
        $this->assertSame('{"q":1}', (string) $sent->getBody());
        $this->assertSame(7, $this->history[0]['options']['timeout']);
        $this->assertSame(3, $this->history[0]['options']['connect_timeout']);
    }

    public function test_error_statuses_and_redirects_are_returned_not_thrown_or_followed(): void
    {
        $transport = $this->transport(new MockHandler([
            new PsrResponse(500, [], 'down'),
            new PsrResponse(302, ['Location' => 'https://evil.example/']),
        ]));

        $this->assertSame(500, $transport->send(new Request('GET', 'https://api.ah.nl/mobile-services/x'))->status);
        $this->assertSame(302, $transport->send(new Request('GET', 'https://api.ah.nl/mobile-services/x'))->status);
        $this->assertCount(2, $this->history);
        $this->assertFalse($this->history[0]['options']['allow_redirects']);
        $this->assertFalse($this->history[0]['options']['http_errors']);
    }

    public function test_connection_failures_become_connection_exceptions_without_secrets(): void
    {
        $request = new PsrRequest('GET', 'https://api.ah.nl/secret-path?token=abc');
        $transport = $this->transport(new MockHandler([new ConnectException('cURL error 6: could not resolve https://api.ah.nl/secret-path?token=abc', $request)]));

        try {
            $transport->send(new Request('GET', 'https://api.ah.nl/secret-path?token=abc', ['Authorization' => 'Bearer private']));
            $this->fail('Expected a connection exception.');
        } catch (ConnectionException $exception) {
            $this->assertStringNotContainsString('secret-path', $exception->getMessage());
            $this->assertStringNotContainsString('private', (string) $exception);
            $this->assertNotInstanceOf(Throwable::class, $exception->getPrevious());
        }
    }

    public function test_the_default_client_is_created_when_none_is_given(): void
    {
        $this->assertInstanceOf(GuzzleTransport::class, new GuzzleTransport);
    }

    public function test_requests_hide_credentials_in_debug_output_and_responses_normalise_header_names(): void
    {
        $request = new Request('GET', 'https://api.ah.nl/x', ['Authorization' => 'Bearer private'], 'body-secret');

        $this->assertStringNotContainsString('private', print_r($request, true));
        $this->assertStringNotContainsString('body-secret', print_r($request, true));
        $this->assertSame('Bearer private', $request->header('authorization'));
        $this->assertNull($request->header('X-Missing'));
        $this->assertSame('x', (new Response(200, '', ['Content-TYPE' => 'x']))->header('content-type'));
        $this->assertSame('', (new Response(200))->header('missing'));
        $this->assertNull((new Response(200, 'not json'))->decoded());
        $this->assertSame(['a' => 1], Response::json(['a' => 1])->decoded());
    }
}
