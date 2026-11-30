<?php

declare(strict_types=1);

namespace Flagline\Http;

/**
 * HTTP over PHP's stream wrappers: no curl, no dependencies. Redirects are not followed, so
 * the SDK key is only ever sent to the configured base URL.
 */
final class StreamTransport implements Transport
{
    public function get(string $url, array $headers, float $timeoutSeconds): Response
    {
        $lines = ['Connection: close'];
        foreach ($headers as $name => $value) {
            $lines[] = $name.': '.$value;
        }

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'header' => implode("\r\n", $lines),
                'timeout' => $timeoutSeconds,
                'ignore_errors' => true,
                'follow_location' => 0,
                'max_redirects' => 1,
                'protocol_version' => 1.1,
            ],
        ]);

        // The deadline also covers connecting, which the context timeout alone does not.
        $previous = ini_set('default_socket_timeout', (string) max(1, (int) ceil($timeoutSeconds)));
        $http_response_header = [];
        $failure = null;

        // Capture the stream warning as the failure detail instead of handing it to the
        // host application's error handler.
        set_error_handler(static function (int $severity, string $message) use (&$failure): bool {
            $failure = $message;

            return true;
        });

        try {
            $body = file_get_contents($url, false, $context);
        } finally {
            restore_error_handler();
            if ($previous !== false) {
                ini_set('default_socket_timeout', $previous);
            }
        }

        $responseHeaders = function_exists('http_get_last_response_headers')
            ? (http_get_last_response_headers() ?? [])
            : $http_response_header;

        if ($body === false || $responseHeaders === []) {
            throw new TransportException('request failed: '.($failure ?? 'no response'));
        }

        [$status, $parsed] = self::parseHeaders($responseHeaders);

        return new Response($status, $parsed, $body);
    }

    /**
     * Status and headers of the last response in a raw header list.
     *
     * @param  list<string>  $lines
     * @return array{0: int, 1: array<string, string>}
     */
    public static function parseHeaders(array $lines): array
    {
        $status = 0;
        $headers = [];

        foreach ($lines as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                // A new status line starts a new response (e.g. after 100 Continue).
                $status = (int) $m[1];
                $headers = [];

                continue;
            }

            $colon = strpos($line, ':');
            if ($colon !== false) {
                $headers[strtolower(trim(substr($line, 0, $colon)))] = trim(substr($line, $colon + 1));
            }
        }

        return [$status, $headers];
    }
}
