<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Http;

use LogicException;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Http\Request;
use NiekNijland\AlbertHeijn\Http\Response;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;

final class ResilienceTest extends TestCase
{
    use AhAssertions;

    private const NOW = 1_800_000_000;

    private const REFRESH = '/mobile-auth/v1/auth/token/refresh';

    private const AUTH_ERROR = ['errors' => [['extensions' => ['code' => 'UNAUTHENTICATED']]]];

    private const BASKET_OK = ['data' => ['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => ['itemsInList' => []]]]];

    private function fake(): FakeAlbertHeijn
    {
        return (new FakeAlbertHeijn(self::NOW))->connect('personal', 'old');
    }

    public function test_a_rejected_read_token_is_refreshed_once_and_the_read_is_repeated(): void
    {
        $fake = $this->fake();
        $fake->transport->on('/graphql', new Response(401), Response::json(['data' => ['member' => ['id' => 123]]]));
        $fake->transport->on(self::REFRESH, Response::json(['access_token' => 'new', 'expires_in' => 7200]));

        $this->assertSame(123, $fake->client('personal')->account()->profile()['id']);

        $this->assertSame('fake-refresh-token', $fake->tokens->get('personal')?->refreshToken);
        $this->assertCount(3, $fake->transport->requests());
        $this->assertSame('Bearer old', $fake->transport->requests()[0]->header('Authorization'));
        $this->assertSame('Bearer new', $fake->transport->requests()[2]->header('Authorization'));
        $this->assertSame([], $fake->clock->sleeps());
    }

    public function test_graphql_authentication_errors_refresh_reads_once(): void
    {
        $fake = $this->fake();
        $fake->transport->on('/graphql', Response::json(self::AUTH_ERROR), Response::json(['data' => ['member' => ['id' => 123]]]));
        $fake->transport->on(self::REFRESH, Response::json(['access_token' => 'new', 'expires_in' => 7200]));

        $this->assertSame(123, $fake->client('personal')->account()->profile()['id']);
        $this->assertCount(3, $fake->transport->requests());
    }

    public function test_repeated_rejections_stop_after_one_refresh_and_leave_the_token_expired(): void
    {
        $fake = $this->fake();
        $fake->transport->always('/graphql', Response::json(self::AUTH_ERROR));
        $fake->transport->always(self::REFRESH, Response::json(['access_token' => 'new', 'expires_in' => 7200]));

        $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client('personal')->account()->profile());

        $this->assertFalse($fake->tokens->get('personal')?->usable(self::NOW) ?? true);
        $this->assertCount(3, $fake->transport->requests());
    }

    public function test_repeated_http_401_reads_stop_after_one_refresh(): void
    {
        $fake = $this->fake();
        $fake->transport->always('/graphql', new Response(401));
        $fake->transport->always(self::REFRESH, Response::json(['access_token' => 'new', 'expires_in' => 7200]));

        $error = $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client('personal')->account()->profile());

        $this->assertSame(401, $error->status);
        $this->assertCount(3, $fake->transport->requests());
    }

    public function test_http_rejected_writes_fail_and_only_refresh_on_the_next_explicit_call(): void
    {
        $this->assertRejectedWriteRefreshesNextCall(new Response(401, json_encode(self::AUTH_ERROR, JSON_THROW_ON_ERROR)));
    }

    public function test_graphql_rejected_writes_fail_and_only_refresh_on_the_next_explicit_call(): void
    {
        $this->assertRejectedWriteRefreshesNextCall(Response::json(self::AUTH_ERROR));
    }

    private function assertRejectedWriteRefreshesNextCall(Response $rejection): void
    {
        $fake = $this->fake();
        $fake->transport->on('/graphql', $rejection, Response::json(self::BASKET_OK));
        $fake->transport->on(self::REFRESH, Response::json(['access_token' => 'new', 'expires_in' => 7200]));
        $basket = $fake->client('personal')->basket();

        $this->assertAhError(Reason::Authentication, static fn (): array => $basket->add(129400));

        $this->assertCount(1, $fake->transport->requests());
        $this->assertFalse($fake->tokens->get('personal')?->usable(self::NOW) ?? true);
        $this->assertSame([], $basket->add(129400)['itemsInList']);
        $this->assertCount(3, $fake->transport->requests());
        $this->assertSame('Bearer new', $fake->transport->requests()[2]->header('Authorization'));
    }

    public function test_reads_retry_transient_failures_through_the_whole_client(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW, ['readAttempts' => 3]);
        $fake->transport->on('/mobile-services/bonuspage/v3/metadata', new ConnectionException, new Response(503, '', ['Retry-After' => '2']), Response::json(['periods' => []]));

        $this->assertSame([], $fake->client()->bonus()->periods());
        $this->assertSame([250, 2000], $fake->clock->sleeps());
    }

    public function test_anonymous_and_unconnected_profiles_cannot_mutate_baskets(): void
    {
        $fake = new FakeAlbertHeijn(self::NOW);

        foreach (['anonymous', 'missing-account'] as $profile) {
            $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client($profile)->basket()->add(129400));
        }

        $this->assertSame([], $fake->transport->requests());
    }

    public function test_graphql_errors_fail_the_whole_call_without_leaking_messages(): void
    {
        $fake = $this->fake();
        $fake->transport->on('/graphql',
            Response::json(['data' => ['basketItemsAdd' => ['result' => []]], 'errors' => [['message' => 'private body', 'extensions' => ['code' => 'INTERNAL_SERVER_ERROR']]]]),
            Response::json(['data' => ['basketItemsAdd' => ['status' => 'FAILURE', 'errorMessage' => 'private body']]]),
            Response::json(['errors' => [['message' => 'private body', 'extensions' => ['code' => 'FORBIDDEN']]]]),
        );
        $basket = $fake->client('personal')->basket();

        foreach ([Reason::Graphql, Reason::MutationRejected, Reason::Authentication] as $reason) {
            $error = $this->assertAhError($reason, static fn (): array => $basket->add(129400));

            $this->assertStringNotContainsString('private body', $error->getMessage());
            $this->assertTrue($error->outcomeUnknown);
        }

        $this->assertCount(3, $fake->transport->requests());
    }

    public function test_graphql_errors_on_reads_do_not_flag_an_unknown_outcome(): void
    {
        $fake = $this->fake();
        $fake->transport->on('/graphql', Response::json(['errors' => [['extensions' => ['code' => 'BAD']]]]), Response::json(['errors' => [['extensions' => ['code' => 'FORBIDDEN']]]]));
        $account = $fake->client('personal')->account();

        $this->assertFalse($this->assertAhError(Reason::Graphql, static fn (): array => $account->profile())->outcomeUnknown);
        $this->assertAhError(Reason::Authentication, static fn (): array => $account->profile());
        $this->assertCount(2, $fake->transport->requests());
    }

    public function test_malformed_write_responses_preserve_uncertainty_without_replaying(): void
    {
        $fake = $this->fake();
        $fake->transport->on('/graphql',
            Response::json(['data' => null]),
            Response::json(['errors' => 'malformed']),
            Response::json(['data' => ['basketItemsAdd' => null]]),
            Response::json(['data' => ['basketItemsAdd' => ['status' => 'SUCCESS', 'result' => null]]]),
            Response::json(['errors' => [['extensions' => 'broken']]]),
            Response::json(['errors' => [['extensions' => ['code' => 5]]]]),
        );
        $basket = $fake->client('personal')->basket();

        foreach (range(1, 6) as $attempt) {
            $error = $this->assertAhError(Reason::InvalidResponse, static fn (): array => $basket->add(129400));

            $this->assertTrue($error->outcomeUnknown, (string) $attempt);
            $this->assertCount($attempt, $fake->transport->requests());
        }
    }

    public function test_graphql_calls_send_empty_variables_as_an_object(): void
    {
        $fake = $this->fake();
        $fake->graphql(['basket' => ['summary' => null]]);

        $fake->client('personal')->basket()->get();

        $this->assertStringContainsString('"variables":{}', (string) $fake->transport->requests()[0]->body);
    }

    public function test_token_failures_before_a_write_never_report_an_unknown_cart_outcome(): void
    {
        $cases = [
            [Response::json(['access_token' => null]), Reason::InvalidResponse],
            [new Response(503), Reason::Upstream],
            [new ConnectionException, Reason::Connection],
        ];

        foreach ($cases as [$response, $reason]) {
            $fake = new FakeAlbertHeijn(self::NOW);
            $fake->tokens->put('personal', new TokenSet('expired', 'refresh', 0, true));
            $fake->transport->on(self::REFRESH, $response);

            $error = $this->assertAhError($reason, static fn (): array => $fake->client('personal')->basket()->add(129400));

            $this->assertFalse($error->outcomeUnknown);
            $this->assertCount(1, $fake->transport->requests());
            $this->assertSame([], $fake->transport->requestsTo('/graphql'));
        }
    }

    public function test_secrets_never_appear_in_errors(): void
    {
        $fake = $this->fake();
        $fake->transport->on('/graphql', static fn (Request $request): ConnectionException => new ConnectionException('failed '.$request->url.' '.$request->header('Authorization')));

        $error = $this->assertAhError(Reason::Connection, static fn (): array => $fake->client('personal')->basket()->add(129400));

        $this->assertStringNotContainsString('old', $error->getMessage());
        $this->assertStringNotContainsString('Bearer', (string) $error);
    }

    public function test_the_fake_transport_fails_loudly_without_a_scripted_response(): void
    {
        $this->expectException(LogicException::class);
        (new FakeTransport)->send(new Request('GET', 'https://api.ah.nl/mobile-services/x'));
    }
}
