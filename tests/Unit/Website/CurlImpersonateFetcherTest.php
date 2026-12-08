<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Tests\Unit\Website;

use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ConnectionException;
use NiekNijland\AlbertHeijn\Tests\AhAssertions;
use NiekNijland\AlbertHeijn\Website\CurlImpersonateFetcher;
use NiekNijland\AlbertHeijn\Website\WebsiteResponse;
use PHPUnit\Framework\TestCase;

/**
 * Runs the real fetcher against a fake curl executable (a shell script that records its arguments, standard input
 * and environment, and answers with canned output).
 */
final class CurlImpersonateFetcherTest extends TestCase
{
    use AhAssertions;

    private string $directory;

    protected function setUp(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The fake curl is a POSIX shell script.');
        }

        $this->directory = sys_get_temp_dir().'/ah-curl-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        file_put_contents($this->directory.'/curl', <<<'SH'
        #!/bin/sh
        d="$(dirname "$0")"
        printf '%s\n' "$@" > "$d/argv.txt"
        cat > "$d/stdin.txt"
        env > "$d/env.txt"
        if [ -f "$d/sleep.txt" ]; then sleep "$(cat "$d/sleep.txt")"; fi
        cat "$d/stdout.txt"
        exit "$(cat "$d/exit.txt")"
        SH);
        chmod($this->directory.'/curl', 0755);
        $this->respond("<html><title>AH</title></html>\n200\t\ttext/html; charset=utf-8\t");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory.'/*') ?: [] as $file) {
            unlink($file);
        }

        rmdir($this->directory);
    }

    private function respond(string $stdout, int $exit = 0): void
    {
        file_put_contents($this->directory.'/stdout.txt', $stdout);
        file_put_contents($this->directory.'/exit.txt', (string) $exit);
    }

    private function fetcher(?string $proxy = null, int $timeout = 20): CurlImpersonateFetcher
    {
        return new CurlImpersonateFetcher($this->directory.'/curl', 'chrome142', $proxy, $timeout, 5);
    }

    private function recorded(string $name): string
    {
        return (string) file_get_contents($this->directory.'/'.$name.'.txt');
    }

    public function test_the_response_is_split_into_body_and_write_out_metadata(): void
    {
        $this->respond("<html>\nmulti line\n</html>\n302\thttps://www.ah.nl/producten/x\ttext/html\t7");

        $response = $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar');

        $this->assertSame(302, $response->status);
        $this->assertSame("<html>\nmulti line\n</html>", $response->body);
        $this->assertSame('https://www.ah.nl/producten/x', $response->redirectUrl);
        $this->assertSame('text/html', $response->contentType);
        $this->assertSame('7', $response->retryAfter);
    }

    public function test_an_absent_retry_after_header_and_trailing_tab_are_empty(): void
    {
        $response = $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar');

        $this->assertNull($response->retryAfter);
        $this->assertSame('', $response->redirectUrl);
        $this->assertSame('text/html; charset=utf-8', $response->contentType);
        $this->assertSame('<html><title>AH</title></html>', $response->body);
    }

    public function test_the_arguments_are_fixed_and_the_configuration_travels_on_stdin(): void
    {
        $this->fetcher('http://user:private-proxy-password@proxy.example:8000')->fetch('https://www.ah.nl/producten?q=1', '/tmp/ah jar');

        $this->assertSame("-q\n--impersonate\nchrome142\n--config\n-\n", $this->recorded('argv'));
        $stdin = $this->recorded('stdin');
        $this->assertStringContainsString("silent\nshow-error\ncompressed\n", $stdin);
        $this->assertStringContainsString("url = \"https://www.ah.nl/producten?q=1\"\n", $stdin);
        $this->assertStringContainsString("connect-timeout = 5\nmax-time = 20\nmax-filesize = 8000000\n", $stdin);
        $this->assertStringContainsString("cookie = \"/tmp/ah jar\"\ncookie-jar = \"/tmp/ah jar\"\n", $stdin);
        $this->assertStringContainsString('write-out = "\n%{http_code}\t%{redirect_url}\t%{content_type}\t%header{retry-after}"'."\n", $stdin);
        $this->assertStringContainsString("proxy = \"http://user:private-proxy-password@proxy.example:8000\"\n", $stdin);
        $this->assertStringNotContainsString('private-proxy-password', $this->recorded('argv'));
        $this->assertStringNotContainsString('www.ah.nl', $this->recorded('argv'));
    }

    public function test_without_a_proxy_no_proxy_line_is_sent(): void
    {
        $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar');

        $this->assertStringNotContainsString('proxy', $this->recorded('stdin'));
    }

    public function test_quotes_and_backslashes_are_escaped_in_values(): void
    {
        $configuration = $this->fetcher()->configuration('https://www.ah.nl/a"b\\c', '/tmp/"jar"');

        $this->assertStringContainsString('url = "https://www.ah.nl/a\\"b\\\\c"', $configuration);
        $this->assertStringContainsString('cookie = "/tmp/\\"jar\\""', $configuration);
    }

    public function test_values_with_line_breaks_or_nul_bytes_are_rejected_before_a_process_starts(): void
    {
        foreach ([["https://www.ah.nl/a\nheader=x", '/tmp/jar'], ["https://www.ah.nl/a\rx", '/tmp/jar'], ["https://www.ah.nl/a\0", '/tmp/jar'], ['https://www.ah.nl/a', "/tmp/jar\nx"]] as [$url, $jar]) {
            $this->assertAhError(Reason::InvalidArgument, fn (): WebsiteResponse => $this->fetcher()->fetch($url, $jar));
        }

        $this->assertFileDoesNotExist($this->directory.'/argv.txt');
        $this->assertAhError(Reason::InvalidArgument, fn (): WebsiteResponse => $this->fetcher("http://proxy\nx")->fetch('https://www.ah.nl/a', '/tmp/jar'));
    }

    public function test_proxy_environment_variables_are_cleared_for_the_child_while_the_rest_is_inherited(): void
    {
        $names = ['HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'http_proxy', 'https_proxy', 'all_proxy'];
        foreach ($names as $name) {
            putenv($name.'=http://leak.example:1');
        }
        putenv('AH_TEST_MARKER=kept');

        try {
            $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar');
        } finally {
            foreach ($names as $name) {
                putenv($name);
            }
            putenv('AH_TEST_MARKER');
        }

        $environment = $this->recorded('env');
        $this->assertStringNotContainsString('leak.example', $environment);
        $this->assertStringContainsString('AH_TEST_MARKER=kept', $environment);
    }

    public function test_transient_curl_exit_codes_are_connection_exceptions_that_carry_the_code(): void
    {
        foreach ([6, 7, 18, 28, 35, 52, 55, 56, 92] as $code) {
            $this->respond('', $code);

            try {
                $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar');
                $this->fail('Expected a connection exception.');
            } catch (ConnectionException $exception) {
                $this->assertSame($code, $exception->exitCode);
            }
        }
    }

    public function test_other_exit_codes_are_transport_errors(): void
    {
        $this->respond('', 1);

        $error = $this->assertAhError(Reason::Transport, fn (): WebsiteResponse => $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar'));

        $this->assertSame('curl-impersonate failed (exit 1). Verify the configured binary and browser profile.', $error->getMessage());
    }

    public function test_a_missing_binary_is_a_transport_error(): void
    {
        $fetcher = new CurlImpersonateFetcher($this->directory.'/does-not-exist');

        $this->assertAhError(Reason::Transport, static fn (): WebsiteResponse => $fetcher->fetch('https://www.ah.nl/producten', '/tmp/jar'));
    }

    public function test_output_without_metadata_is_an_invalid_response(): void
    {
        foreach (['', 'no newline at all', "body\nnot-a-status\ttext/html", "body\n\t\t\t"] as $output) {
            $this->respond($output);

            $this->assertAhError(Reason::InvalidResponse, fn (): WebsiteResponse => $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar'));
        }
    }

    public function test_a_hanging_process_is_stopped_after_the_timeout_and_reported_as_transient(): void
    {
        file_put_contents($this->directory.'/sleep.txt', '10');

        $started = microtime(true);
        try {
            (new CurlImpersonateFetcher($this->directory.'/curl', 'chrome142', null, 1, 1, 0))->fetch('https://www.ah.nl/producten', '/tmp/jar');
            $this->fail('Expected a timeout.');
        } catch (ConnectionException $exception) {
            $this->assertSame(28, $exception->exitCode);
        }

        $this->assertLessThan(5.0, microtime(true) - $started);
    }

    public function test_an_oversized_response_is_refused(): void
    {
        $this->respond(str_repeat('a', 8_200_000)."\n200\t\ttext/html\t");

        $this->assertAhError(Reason::Transport, fn (): WebsiteResponse => $this->fetcher()->fetch('https://www.ah.nl/producten', '/tmp/jar'));
    }

    public function test_the_fetcher_is_built_from_the_configuration(): void
    {
        $fetcher = CurlImpersonateFetcher::fromConfig(new Config(timeout: 9, connectTimeout: 3, curlBinary: $this->directory.'/curl', browserProfile: 'chrome99', proxy: 'socks5://p:1'));

        $fetcher->fetch('https://www.ah.nl/producten', '/tmp/jar');

        $this->assertStringContainsString('chrome99', $this->recorded('argv'));
        $this->assertStringContainsString("connect-timeout = 3\nmax-time = 9\n", $this->recorded('stdin'));
        $this->assertStringContainsString('proxy = "socks5://p:1"', $this->recorded('stdin'));
    }
}
