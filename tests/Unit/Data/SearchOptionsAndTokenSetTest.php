<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Data;

use NiekNijland\AlbertHeijn\Data\SearchOptions;
use NiekNijland\AlbertHeijn\Data\TokenSet;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;

final class SearchOptionsAndTokenSetTest extends TestCase
{
    use AhAssertions;

    public function test_default_search_parameters(): void
    {
        $this->assertSame(['query' => '', 'page' => 0, 'size' => 30, 'sortOn' => 'RELEVANCE'], (new SearchOptions)->parameters());
    }

    public function test_optional_parameters_follow_the_required_ones(): void
    {
        $options = new SearchOptions('melk', 2, 10, 6401, 'PRICELOWHIGH', 'AH');

        $this->assertSame(['query' => 'melk', 'page' => 2, 'size' => 10, 'sortOn' => 'PRICELOWHIGH', 'taxonomyId' => 6401, 'brand' => 'AH'], $options->parameters());
        $this->assertSame(3, $options->withPage(3)->page);
    }

    public function test_bounds_are_enforced(): void
    {
        $invalid = [
            ['query' => str_repeat('a', 201)], ['page' => -1], ['size' => 0], ['size' => 101], ['taxonomyId' => 0], ['sort' => 'RANDOM'], ['sort' => 'relevance'],
        ];

        foreach ($invalid as $arguments) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): SearchOptions => new SearchOptions(...$arguments));
        }

        $this->assertSame(200, mb_strlen((new SearchOptions(str_repeat('é', 200), size: 100))->query));
    }

    public function test_every_documented_sort_is_accepted(): void
    {
        foreach (['RELEVANCE', 'PRICEHIGHLOW', 'PRICELOWHIGH', 'TAXONOMY', 'NUTRISCORE'] as $sort) {
            $this->assertSame($sort, (new SearchOptions(sort: $sort))->sort);
        }
    }

    public function test_token_sets_never_expose_secrets(): void
    {
        $token = new TokenSet('access-secret', 'refresh-secret', 123, true);

        foreach ([print_r($token, true), json_encode($token), serialize($token), json_encode($token->__debugInfo())] as $output) {
            $this->assertStringNotContainsString('access-secret', (string) $output);
            $this->assertStringNotContainsString('refresh-secret', (string) $output);
            $this->assertStringContainsString('[redacted]', (string) $output);
        }

        ob_start();
        var_dump($token);
        $dump = (string) ob_get_clean();
        $this->assertStringNotContainsString('access-secret', $dump);
    }

    public function test_usable_requires_more_than_sixty_seconds_of_validity(): void
    {
        $token = new TokenSet('a', null, 1_000_100, false);

        $this->assertTrue($token->usable(1_000_039));
        $this->assertFalse($token->usable(1_000_040));
        $this->assertFalse($token->usable(1_000_200));
    }

    public function test_from_response_computes_expiry_and_keeps_the_previous_refresh_token(): void
    {
        $previous = new TokenSet('old', 'previous-refresh', 0, true);

        $kept = TokenSet::fromResponse(['access_token' => 'new', 'expires_in' => 7200], true, 1000, $previous);
        $rotated = TokenSet::fromResponse(['access_token' => 'new', 'refresh_token' => 'rotated', 'expires_in' => 7200], true, 1000, $previous);
        $anonymous = TokenSet::fromResponse(['access_token' => 'anon', 'expires_in' => 60], false, 1000);

        $this->assertSame('previous-refresh', $kept->refreshToken);
        $this->assertSame(8200, $kept->expiresAt);
        $this->assertSame('rotated', $rotated->refreshToken);
        $this->assertNull($anonymous->refreshToken);
        $this->assertFalse($anonymous->authenticated);
    }

    public function test_from_response_rejects_malformed_payloads(): void
    {
        foreach ([[], ['access_token' => null, 'expires_in' => 5], ['access_token' => 'a'], ['access_token' => 'a', 'expires_in' => 0], ['access_token' => 'a', 'expires_in' => '5'], ['access_token' => 'a', 'expires_in' => 5, 'refresh_token' => 1]] as $data) {
            $this->assertAhError(Reason::InvalidResponse, static fn (): TokenSet => TokenSet::fromResponse($data, true, 0));
        }
    }

    public function test_expired_zeroes_only_the_expiry(): void
    {
        $expired = (new TokenSet('a', 'r', 5000, true))->expired();

        $this->assertSame(0, $expired->expiresAt);
        $this->assertSame('a', $expired->accessToken);
        $this->assertSame('r', $expired->refreshToken);
        $this->assertTrue($expired->authenticated);
    }
}
