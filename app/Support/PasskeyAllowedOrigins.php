<?php

namespace App\Support;

final class PasskeyAllowedOrigins
{
    /**
     * @return list<string>
     */
    public static function fromAppUrl(string $appUrl, string $environment): array
    {
        $parts = parse_url(trim($appUrl));
        if (
            ! is_array($parts)
            || ! isset($parts['scheme'], $parts['host'])
            || ! in_array(strtolower($parts['scheme']), ['http', 'https'], true)
        ) {
            return [];
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        $originHost = str_contains($host, ':') && ! str_starts_with($host, '[')
            ? '['.$host.']'
            : $host;
        $appOrigin = $scheme.'://'.$originHost
            .(isset($parts['port']) ? ':'.$parts['port'] : '');
        $isLocalEnvironment = in_array($environment, ['local', 'testing'], true);
        $isLocalHost = in_array(trim($host, '[]'), ['localhost', '127.0.0.1', '::1'], true);
        $origins = $isLocalHost && ! $isLocalEnvironment ? [] : [$appOrigin];

        if ($isLocalEnvironment) {
            $origins[] = 'http://localhost';
            $origins[] = 'http://localhost:8000';
        }

        return array_values(array_unique($origins));
    }
}
