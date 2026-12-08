<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Website;

use NiekNijland\AlbertHeijn\Data\PageResult;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Testing\FakeAlbertHeijn;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Website\WebsiteResponse;
use PHPUnit\Framework\TestCase;

final class WebsiteClientTest extends TestCase
{
    use AhAssertions;

    private const OK = '<html><title>AH</title><a href="/producten/product/wi129400/avocado">Avocado</a></html>';

    public function test_a_page_is_fetched_parsed_and_resolved_against_the_ah_origin(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedPage(self::OK);

        $page = $fake->client()->website()->page('/producten');

        $this->assertSame('https://www.ah.nl/producten', $page->url);
        $this->assertSame('AH', $page->title);
        $this->assertSame([129400], $page->productIds);
        $this->assertSame(['https://www.ah.nl/producten'], $fake->websiteFetcher->urls());
    }

    public function test_the_default_path_and_absolute_urls_are_supported(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedPage(self::OK)->seedPage(self::OK);

        $fake->client()->website()->page();
        $fake->client()->website()->page('https://www.ah.nl/zoeken?query=melk');

        $this->assertSame(['https://www.ah.nl/producten', 'https://www.ah.nl/zoeken?query=melk'], $fake->websiteFetcher->urls());
    }

    public function test_external_credentialed_and_unlisted_urls_are_rejected_before_a_fetch(): void
    {
        $fake = new FakeAlbertHeijn;
        $urls = [
            'https://evil.example/', 'https://www.ah.nl.evil.example/producten', 'https://secret@www.ah.nl/producten', 'https://user:pass@www.ah.nl/producten',
            'http://www.ah.nl/producten', 'https://www.ah.nl:443/producten', "/producten\nheader=x", '/producten x', "/producten\x00", "/producten\x7f", '/producten\\evil',
            'ftp://www.ah.nl/producten', 'https://WWW.AH.NL/producten', '//evil.example/producten', '/account', '/producten-extra', '/inloggen', 'producten', '', 'https://www.ah.nl/mijn/bestellingen',
        ];

        foreach ($urls as $url) {
            $this->assertAhError(Reason::InvalidArgument, static fn (): PageResult => $fake->client()->website()->page($url));
        }

        $this->assertSame([], $fake->websiteFetcher->calls());
    }

    public function test_every_allowed_section_and_the_root_are_accepted(): void
    {
        foreach (['/', '/producten', '/producten/6401/x', '/zoeken', '/allerhande/recepten', '/bonus', '/winkels', '/bonus?x=1'] as $path) {
            $fake = new FakeAlbertHeijn;
            $fake->seedPage(self::OK);

            $this->assertSame('https://www.ah.nl'.$path, $fake->client()->website()->page($path)->url);
        }
    }

    public function test_valid_redirects_are_followed_and_the_final_url_is_reported(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->websiteFetcher->queue(new WebsiteResponse(302, '', 'text/html', 'https://www.ah.nl/producten/6401/groente'));
        $fake->seedPage(self::OK);

        $page = $fake->client()->website()->page('/producten');

        $this->assertSame('https://www.ah.nl/producten/6401/groente', $page->url);
        $this->assertSame(['https://www.ah.nl/producten', 'https://www.ah.nl/producten/6401/groente'], $fake->websiteFetcher->urls());
    }

    public function test_redirects_to_another_host_or_scheme_are_not_followed(): void
    {
        foreach (['https://evil.example/collect', 'http://www.ah.nl/producten', 'https://www.ah.nl/account', '/producten/relative'] as $target) {
            $fake = new FakeAlbertHeijn;
            $fake->websiteFetcher->queue(new WebsiteResponse(302, '', 'text/html', $target));

            $this->assertAhError(Reason::InvalidArgument, static fn (): PageResult => $fake->client()->website()->page('/producten'));
            $this->assertCount(1, $fake->websiteFetcher->calls());
        }
    }

    public function test_redirect_loops_end_with_the_redirect_reason_after_four_fetches(): void
    {
        $fake = new FakeAlbertHeijn;
        $redirect = new WebsiteResponse(301, '', 'text/html', 'https://www.ah.nl/producten');
        $fake->websiteFetcher->queue($redirect, $redirect, $redirect, $redirect, $redirect);

        $error = $this->assertAhError(Reason::Redirect, static fn (): PageResult => $fake->client()->website()->page('/producten'));

        $this->assertSame('AH returned too many redirects.', $error->getMessage());
        $this->assertCount(4, $fake->websiteFetcher->calls());
    }

    public function test_a_redirect_status_without_a_target_is_access_denied(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->websiteFetcher->queue(new WebsiteResponse(302, ''));

        $error = $this->assertAhError(Reason::AccessDenied, static fn (): PageResult => $fake->client()->website()->page('/producten'));

        $this->assertSame(302, $error->status);
    }

    public function test_non_200_statuses_map_to_access_denied_or_rate_limited_with_retry_after(): void
    {
        foreach ([[403, Reason::AccessDenied, null], [404, Reason::AccessDenied, null], [429, Reason::RateLimited, 120]] as [$status, $reason, $retryAfter]) {
            $fake = new FakeAlbertHeijn;
            $fake->websiteFetcher->queue(new WebsiteResponse($status, 'Toegang geblokkeerd', 'text/html', '', $retryAfter === null ? null : (string) $retryAfter));

            $error = $this->assertAhError($reason, static fn (): PageResult => $fake->client()->website()->page('/producten'));

            $this->assertSame($status, $error->status);
            $this->assertSame($retryAfter, $error->retryAfter);
            $this->assertSame('AH website request failed (HTTP '.$status.').', $error->getMessage());
            $this->assertStringNotContainsString('geblokkeerd', (string) $error);
        }
    }

    public function test_a_long_retry_after_is_returned_without_sleeping_or_retrying(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->websiteFetcher->queue(new WebsiteResponse(429, 'limited', 'text/html', '', '120'));

        $this->assertAhError(Reason::RateLimited, static fn (): PageResult => $fake->client()->website()->page('/producten'));

        $this->assertCount(1, $fake->websiteFetcher->calls());
        $this->assertSame([], $fake->clock->sleeps());
    }

    public function test_an_http_date_retry_after_is_measured_with_the_injected_clock(): void
    {
        $fake = new FakeAlbertHeijn(1_800_000_000);
        $fake->websiteFetcher->queue(new WebsiteResponse(429, '', 'text/html', '', gmdate('D, d M Y H:i:s \G\M\T', 1_800_000_090)));

        $error = $this->assertAhError(Reason::RateLimited, static fn (): PageResult => $fake->client()->website()->page('/producten'));

        $this->assertSame(90, $error->retryAfter);
    }

    public function test_transient_failures_retry_with_the_same_cookie_jar_and_exact_sleeps(): void
    {
        $fake = new FakeAlbertHeijn(options: ['readAttempts' => 3]);
        $fake->websiteFetcher->queue(
            new ConnectionException('x', 28),
            new WebsiteResponse(503, 'unavailable', 'text/html', '', '0'),
            new WebsiteResponse(200, self::OK),
        );

        $this->assertSame('AH', $fake->client()->website()->page('/producten')->title);

        $jars = array_unique(array_column($fake->websiteFetcher->calls(), 'cookieJar'));
        $this->assertCount(3, $fake->websiteFetcher->calls());
        $this->assertCount(1, $jars);
        $this->assertSame([250, 0], $fake->clock->sleeps());
        $this->assertFileDoesNotExist($jars[0], 'the temporary cookie jar must be removed');
    }

    public function test_server_errors_retry_with_a_default_second_and_a_short_retry_after(): void
    {
        $fake = new FakeAlbertHeijn(options: ['readAttempts' => 3]);
        $fake->websiteFetcher->queue(new WebsiteResponse(500), new WebsiteResponse(429, '', 'text/html', '', '2'), new WebsiteResponse(200, self::OK));

        $fake->client()->website()->page('/producten');

        $this->assertSame([1000, 2000], $fake->clock->sleeps());
    }

    public function test_retries_are_bounded_by_the_read_attempts(): void
    {
        $fake = new FakeAlbertHeijn(options: ['readAttempts' => 2]);
        $fake->websiteFetcher->queue(new WebsiteResponse(503, 'unavailable'), new WebsiteResponse(503, 'unavailable'));

        $error = $this->assertAhError(Reason::AccessDenied, static fn (): PageResult => $fake->client()->website()->page('/producten'));

        $this->assertSame(503, $error->status);
        $this->assertCount(2, $fake->websiteFetcher->calls());
        $this->assertSame([1000], $fake->clock->sleeps());
        $this->assertFileDoesNotExist($fake->websiteFetcher->calls()[0]['cookieJar']);
    }

    public function test_connection_failures_end_as_transport_errors_with_the_exit_code_when_known(): void
    {
        $fake = new FakeAlbertHeijn(options: ['readAttempts' => 2]);
        $fake->websiteFetcher->queue(new ConnectionException('x', 6), new ConnectionException('x', 6));
        $error = $this->assertAhError(Reason::Transport, static fn (): PageResult => $fake->client()->website()->page('/producten'));
        $this->assertSame('curl-impersonate failed (exit 6). Verify the configured binary and browser profile.', $error->getMessage());
        $this->assertSame([250], $fake->clock->sleeps());

        $other = new FakeAlbertHeijn(options: ['readAttempts' => 1]);
        $other->websiteFetcher->queue(new ConnectionException);
        $error = $this->assertAhError(Reason::Transport, static fn (): PageResult => $other->client()->website()->page('/producten'));
        $this->assertSame('Cannot reach the AH website. Check connectivity before trying again.', $error->getMessage());
        $this->assertSame([], $other->clock->sleeps());
    }

    public function test_responses_that_are_not_html_are_invalid(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->websiteFetcher->queue(new WebsiteResponse(200, '{"a":1}', 'application/json'));

        $this->assertAhError(Reason::InvalidResponse, static fn (): PageResult => $fake->client()->website()->page('/producten'));
    }

    public function test_challenge_pages_with_status_200_are_access_denied(): void
    {
        $fake = new FakeAlbertHeijn;
        $fake->seedPage('<html><title>Access Denied</title></html>');

        $this->assertAhError(Reason::AccessDenied, static fn (): PageResult => $fake->client()->website()->page('/producten'));
    }
}
