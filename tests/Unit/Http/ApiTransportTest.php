<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Http;

use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ApiTransport;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeClock;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;

final class ApiTransportTest extends TestCase
{
    use AhAssertions;

    private FakeTransport $http;

    private FakeClock $clock;

    protected function setUp(): void
    {
        $this->http = new FakeTransport;
        $this->clock = new FakeClock(1_800_000_000);
    }

    private function api(int $readAttempts = 2): ApiTransport
    {
        return new ApiTransport($this->http, $this->clock, new Config(readAttempts: $readAttempts));
    }

    public function test_reads_retry_a_transient_failure_after_the_default_second(): void
    {
        $this->http->queue(new Response(503), Response::json(['ok' => true]));

        $this->assertSame(['ok' => true], $this->api()->send('GET', '/mobile-services/test', safe: true));
        $this->assertCount(2, $this->http->requests());
        $this->assertSame([1000], $this->clock->sleeps());
    }

    public function test_a_short_retry_after_is_honoured_and_longer_ones_are_not_slept(): void
    {
        $this->http->queue(new Response(429, '', ['Retry-After' => '2']), Response::json(['ok' => true]));
        $this->assertSame(['ok' => true], $this->api()->send('GET', '/mobile-services/test', safe: true));
        $this->assertSame([2000], $this->clock->sleeps());
    }

    public function test_long_retry_after_is_reported_without_sleeping_or_retrying(): void
    {
        $this->http->queue(new Response(429, '', ['Retry-After' => '120']));

        $error = $this->assertAhError(Reason::RateLimited, fn (): array => $this->api()->send('GET', '/mobile-services/test', safe: true));

        $this->assertSame(120, $error->retryAfter);
        $this->assertSame(429, $error->status);
        $this->assertCount(1, $this->http->requests());
        $this->assertSame([], $this->clock->sleeps());
    }

    public function test_http_date_retry_after_uses_the_injected_clock(): void
    {
        $this->http->queue(new Response(429, '', ['Retry-After' => gmdate('D, d M Y H:i:s \G\M\T', 1_800_000_120)]));

        $error = $this->assertAhError(Reason::RateLimited, fn (): array => $this->api()->send('GET', '/mobile-services/test', safe: true));

        $this->assertSame(120, $error->retryAfter);
        $this->assertSame([], $this->clock->sleeps());
    }

    public function test_connection_errors_are_retried_with_a_growing_delay_and_then_reported(): void
    {
        $this->http->queue(new ConnectionException, new ConnectionException, new ConnectionException);

        $error = $this->assertAhError(Reason::Connection, fn (): array => $this->api(3)->send('GET', '/mobile-services/test', safe: true));

        $this->assertSame([250, 500], $this->clock->sleeps());
        $this->assertCount(3, $this->http->requests());
        $this->assertFalse($error->outcomeUnknown);
        $this->assertSame('Cannot reach AH. Check connectivity before trying again.', $error->getMessage());
    }

    public function test_read_attempts_are_clamped_to_one_through_three(): void
    {
        $this->assertSame(1, (new Config(readAttempts: 0))->readAttempts);
        $this->assertSame(3, (new Config(readAttempts: 9))->readAttempts);

        $this->http->queue(new Response(500), new Response(500), new Response(500), new Response(500));
        $this->assertAhError(Reason::Upstream, fn (): array => $this->api(9)->send('GET', '/mobile-services/test', safe: true));
        $this->assertCount(3, $this->http->requests());
        $this->assertSame([1000, 1000], $this->clock->sleeps());
    }

    public function test_writes_are_never_replayed_and_report_an_unknown_outcome_on_connection_loss(): void
    {
        $this->http->queue(new ConnectionException);

        $error = $this->assertAhError(Reason::Connection, fn (): array => $this->api(3)->send('POST', '/graphql', ['query' => 'mutation { change }'], 'private-token'));

        $this->assertTrue($error->outcomeUnknown);
        $this->assertCount(1, $this->http->requests());
        $this->assertSame([], $this->clock->sleeps());
        $this->assertStringNotContainsString('private-token', (string) $error);
    }

    public function test_write_failures_are_not_retried_and_only_server_errors_leave_the_outcome_unknown(): void
    {
        foreach ([[503, true], [500, true], [429, false], [400, false], [403, false]] as [$status, $unknown]) {
            $this->http = new FakeTransport;
            $this->http->queue(new Response($status));

            $error = $this->assertAhError(match ($status) {
                403 => Reason::AccessDenied,
                429 => Reason::RateLimited,
                400 => Reason::Graphql,
                default => Reason::Upstream,
            }, fn (): array => $this->api(3)->send('POST', '/graphql', [], 'token'));

            $this->assertSame($unknown, $error->outcomeUnknown, (string) $status);
            $this->assertCount(1, $this->http->requests());
        }

        $this->assertSame([], $this->clock->sleeps());
    }

    public function test_statuses_map_to_reasons_with_the_documented_message(): void
    {
        foreach ([[401, Reason::Authentication], [403, Reason::AccessDenied], [404, Reason::NotFound], [429, Reason::RateLimited], [418, Reason::Upstream], [302, Reason::Upstream]] as [$status, $reason]) {
            $this->http = new FakeTransport;
            $this->http->queue(new Response($status, 'private body', ['Set-Cookie' => 'secret=1']));

            $error = $this->assertAhError($reason, fn (): array => $this->api(1)->send('GET', '/mobile-services/test', safe: true));

            $this->assertSame('AH request failed (HTTP '.$status.').', $error->getMessage());
            $this->assertSame($status, $error->status);
        }
    }

    public function test_html_and_empty_bodies_are_not_api_data(): void
    {
        foreach (['<html>Challenge</html>', '', 'null', '"text"', '5'] as $body) {
            $this->http = new FakeTransport;
            $this->http->queue(new Response(200, $body));

            $error = $this->assertAhError(Reason::InvalidResponse, fn (): array => $this->api()->send('POST', '/mobile-services/test', ['a' => 1], 'token'));

            $this->assertTrue($error->outcomeUnknown);
            $this->assertCount(1, $this->http->requests());
        }
    }

    public function test_no_content_and_empty_objects_are_empty_arrays(): void
    {
        $this->http->queue(new Response(204), new Response(200, '{}'));

        $this->assertSame([], $this->api()->send('GET', '/mobile-services/a', safe: true));
        $this->assertSame([], $this->api()->send('GET', '/mobile-services/b', safe: true));
    }

    public function test_only_ah_api_paths_are_accepted_and_nothing_is_sent_for_others(): void
    {
        foreach (['/other', '/mobile-services/../x?y', 'https://evil.example/mobile-services/x', '/graphql/extra', '/mobile-services/a b', '/mobile-services/x?y=1', "/graphql\n", ''] as $path) {
            $this->assertAhError(Reason::InvalidArgument, fn (): array => $this->api()->send('GET', $path));
        }

        $this->assertSame([], $this->http->requests());

        $this->http->queue(new Response(200, '{}'), new Response(200, '{}'), new Response(200, '{}'));
        foreach (['/mobile-auth/v1/auth/token', '/mobile-services/product/search/v2', '/graphql'] as $path) {
            $this->api()->send('GET', $path);
        }
        $this->assertCount(3, $this->http->requests());
    }

    public function test_requests_carry_the_documented_headers_and_encode_get_parameters_as_a_query(): void
    {
        $this->http->queue(new Response(200, '{}'));

        $this->api()->send('GET', '/mobile-services/test', ['query' => 'verse melk', 'page' => 1], 'abc', true);

        $request = $this->http->requests()[0];
        $this->assertSame('GET', $request->method);
        $this->assertSame('https://api.ah.nl/mobile-services/test?query=verse%20melk&page=1', $request->url);
        $this->assertNull($request->body);
        $this->assertSame('application/json', $request->header('Accept'));
        $this->assertSame('application/json', $request->header('Content-Type'));
        $this->assertSame('Appie/9.28', $request->header('User-Agent'));
        $this->assertSame('AHWEBSHOP', $request->header('x-application'));
        $this->assertSame('Bearer abc', $request->header('Authorization'));
        $this->assertSame(20, $request->timeout);
        $this->assertSame(5, $request->connectTimeout);
    }

    public function test_post_sends_json_without_a_token_header_when_there_is_none_and_honours_the_base_url(): void
    {
        $this->http->queue(new Response(200, '{}'));
        $api = new ApiTransport($this->http, $this->clock, new Config(userAgent: 'Test/1', timeout: 9, connectTimeout: 2, baseUrl: 'http://localhost:8080/'));

        $api->send('POST', '/mobile-auth/v1/auth/token/anonymous', ['clientId' => 'appie-ios', 'url' => 'https://a/b', 'name' => 'é']);

        $request = $this->http->requests()[0];
        $this->assertSame('http://localhost:8080/mobile-auth/v1/auth/token/anonymous', $request->url);
        $this->assertSame('{"clientId":"appie-ios","url":"https://a/b","name":"é"}', $request->body);
        $this->assertNull($request->header('Authorization'));
        $this->assertSame('Test/1', $request->header('User-Agent'));
        $this->assertSame(9, $request->timeout);
    }

    public function test_parameters_that_are_not_valid_utf8_are_rejected_before_any_io(): void
    {
        $this->assertAhError(Reason::InvalidArgument, fn (): array => $this->api()->send('POST', '/graphql', ['name' => "\xB1\x31"]));
        $this->assertSame([], $this->http->requests());
    }
}
