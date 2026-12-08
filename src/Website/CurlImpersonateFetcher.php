<?php

declare(strict_types=1);

namespace NiekNijland\AlbertHeijn\Website;

use NiekNijland\AlbertHeijn\Config;
use NiekNijland\AlbertHeijn\Exception\AhException;
use NiekNijland\AlbertHeijn\Exception\Reason;
use NiekNijland\AlbertHeijn\Http\ConnectionException;

/**
 * Runs curl-impersonate with proc_open. The curl configuration (URL, timeouts, cookie jar, proxy) goes to the
 * process on stdin (`--config -`), never into argv, so proxy credentials do not show up in process listings.
 */
final readonly class CurlImpersonateFetcher implements WebsiteFetcherInterface
{
    private const int MAX_BODY_BYTES = 8_000_000;

    /** curl exit codes that are worth another attempt: resolve, connect, partial transfer, timeout, TLS, receive. */
    private const array TRANSIENT_EXIT_CODES = [6, 7, 18, 28, 35, 52, 55, 56, 92];

    private const array PROXY_VARIABLES = ['HTTP_PROXY', 'HTTPS_PROXY', 'ALL_PROXY', 'http_proxy', 'https_proxy', 'all_proxy'];

    public function __construct(
        private string $curlBinary = 'curl-impersonate',
        private string $browserProfile = 'chrome142',
        private ?string $proxy = null,
        private int $timeout = 20,
        private int $connectTimeout = 5,
        private int $graceSeconds = 5,
    ) {}

    public static function fromConfig(Config $config): self
    {
        return new self($config->curlBinary, $config->browserProfile, $config->proxy, $config->timeout, $config->connectTimeout);
    }

    public function fetch(string $url, string $cookieJar): WebsiteResponse
    {
        $output = $this->run($this->configuration($url, $cookieJar));

        $output = rtrim($output, "\n");
        $split = strrpos($output, "\n");

        if ($split === false) {
            throw AhException::malformed();
        }

        $metadata = explode("\t", substr($output, $split + 1));

        if (! ctype_digit($metadata[0])) {
            throw AhException::malformed();
        }

        $retryAfter = $metadata[3] ?? '';

        return new WebsiteResponse(
            (int) $metadata[0],
            substr($output, 0, $split),
            $metadata[2] ?? '',
            $metadata[1] ?? '',
            $retryAfter === '' ? null : $retryAfter,
        );
    }

    /**
     * The curl configuration passed on stdin.
     */
    public function configuration(string $url, string $cookieJar): string
    {
        $lines = [
            'silent', 'show-error', 'compressed',
            'url = '.$this->quote($url),
            'connect-timeout = '.$this->connectTimeout,
            'max-time = '.$this->timeout,
            'max-filesize = '.self::MAX_BODY_BYTES,
            'cookie = '.$this->quote($cookieJar),
            'cookie-jar = '.$this->quote($cookieJar),
            'write-out = "\n%{http_code}\t%{redirect_url}\t%{content_type}\t%header{retry-after}"',
        ];

        if ($this->proxy !== null && $this->proxy !== '') {
            $lines[] = 'proxy = '.$this->quote($this->proxy);
        }

        return implode("\n", $lines)."\n";
    }

    private function run(string $configuration): string
    {
        $environment = getenv();
        foreach (self::PROXY_VARIABLES as $variable) {
            unset($environment[$variable]);
        }

        $process = @proc_open(
            [$this->curlBinary, '-q', '--impersonate', $this->browserProfile, '--config', '-'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            $environment,
        );

        if (! is_resource($process)) {
            throw new AhException(Reason::Transport, 'curl-impersonate could not complete the AH request. Verify the curl-impersonate binary and network.');
        }

        try {
            return $this->communicate($process, $pipes, $configuration);
        } finally {
            foreach ($pipes as $pipe) {
                if (is_resource($pipe)) {
                    fclose($pipe);
                }
            }
        }
    }

    /**
     * @param  resource  $process
     * @param  array<int, resource>  $pipes
     */
    private function communicate($process, array $pipes, string $configuration): string
    {
        $remaining = $configuration;
        while ($remaining !== '') {
            $written = @fwrite($pipes[0], $remaining);

            if ($written === false || $written === 0) {
                break;
            }

            $remaining = substr($remaining, $written);
        }

        fclose($pipes[0]);

        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $output = '';
        $open = [1 => $pipes[1], 2 => $pipes[2]];
        $deadline = microtime(true) + $this->timeout + $this->graceSeconds;

        while ($open !== []) {
            $read = array_values($open);
            $write = null;
            $except = null;
            $seconds = max(0.0, $deadline - microtime(true));

            if ($seconds <= 0.0) {
                proc_terminate($process);
                proc_close($process);

                throw new ConnectionException('curl-impersonate timed out.', 28);
            }

            if (@stream_select($read, $write, $except, (int) $seconds, (int) (($seconds - floor($seconds)) * 1_000_000)) === false) {
                break;
            }

            foreach ($read as $stream) {
                $chunk = fread($stream, 65_536);
                $index = $stream === $pipes[1] ? 1 : 2;

                if ($chunk === false || ($chunk === '' && feof($stream))) {
                    unset($open[$index]);

                    continue;
                }

                if ($index === 1) {
                    $output .= $chunk;

                    if (strlen($output) > self::MAX_BODY_BYTES + 65_536) {
                        proc_terminate($process);
                        proc_close($process);

                        throw new AhException(Reason::Transport, 'curl-impersonate returned more data than allowed.');
                    }
                }
                // Standard error is drained and dropped: it can contain the URL.
            }
        }

        $exitCode = proc_close($process);

        if ($exitCode === 0) {
            return $output;
        }

        if (in_array($exitCode, self::TRANSIENT_EXIT_CODES, true)) {
            throw new ConnectionException('curl-impersonate failed (exit '.$exitCode.').', $exitCode);
        }

        throw new AhException(Reason::Transport, 'curl-impersonate failed (exit '.$exitCode.'). Verify the configured binary and browser profile.');
    }

    private function quote(string $value): string
    {
        if (preg_match('/[\r\n\x00]/', $value) === 1) {
            throw AhException::invalidArgument('Newlines and null bytes are not allowed in curl configuration.');
        }

        return '"'.str_replace(['\\', '"'], ['\\\\', '\\"'], $value).'"';
    }
}
