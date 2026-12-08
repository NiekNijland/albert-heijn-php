<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Http;

use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Testing\FakeTransport;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use PHPUnit\Framework\TestCase;

final class ApiClientLookupTest extends TestCase
{
    use AhAssertions;

    public function test_a_lookup_with_null_data_is_not_found_with_or_without_errors(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->respond('/graphql', ['data' => null])->respond('/graphql', ['data' => null, 'errors' => [['message' => 'Subgraph errors redacted', 'path' => ['product']]]]);

        $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client()->recipes()->get(1));
        $this->assertAhError(Reason::NotFound, static fn (): array => $fake->client()->recipes()->get(1));
    }

    public function test_a_lookup_with_data_and_errors_stays_a_graphql_error(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->respond('/graphql', ['data' => ['recipe' => ['id' => 1]], 'errors' => [['message' => 'partial']]]);

        $this->assertAhError(Reason::Graphql, static fn (): array => $fake->client()->recipes()->get(1));
    }

    public function test_a_non_lookup_with_null_data_and_errors_is_a_graphql_error_and_without_errors_malformed(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->respond('/graphql', ['data' => null, 'errors' => [['message' => 'Subgraph errors redacted']]])->respond('/graphql', ['data' => null]);

        $this->assertAhError(Reason::Graphql, static fn (): array => $fake->client()->categories()->topLevel());
        $this->assertAhError(Reason::InvalidResponse, static fn (): array => $fake->client()->categories()->topLevel());
    }

    public function test_an_authentication_error_is_not_mistaken_for_not_found(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->respond('/graphql', ['data' => null, 'errors' => [['message' => 'no', 'extensions' => ['code' => 'FORBIDDEN']]]]);

        $this->assertAhError(Reason::Authentication, static fn (): array => $fake->client()->recipes()->get(1));
    }

    public function test_phase_two_reads_are_anonymous_get_and_post_requests_without_member_tokens(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->graphql(['productTopLevelTaxonomies' => []]);

        $fake->client()->categories()->topLevel();

        $request = $fake->transport->requests()[0];
        $this->assertSame('Bearer fake-anonymous-token', $request->header('Authorization'));
        $this->assertSame('POST', $request->method);
        $this->assertSame('/graphql', FakeTransport::path($request));
    }
}
