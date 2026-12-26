<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;

/**
 * Shared outbound remote-provider URL/security policy. Reuses the Doc Drawer
 * SSRF guards (scheme, embedded credentials, private/metadata IP ranges) and
 * adds an explicit host allowlist plus bounded timeout/response/retry limits.
 */
final class ProviderHttpPolicy
{
    /** @return array<string,mixed> */
    public static function defaults(): array
    {
        return [
            'requireHttps' => true,
            'allowInsecureHttp' => false,
            'verifyTls' => true,
            'clientCertPath' => '',
            'clientKeyPath' => '',
            'caFile' => '',
            'allowedHosts' => [],
            'allowPrivateHosts' => false,
            'timeoutSeconds' => 10,
            'maxResponseBytes' => 1_048_576,
            'maxRetries' => 2,
            'retryBackoffMs' => 100,
            'correlationId' => null,
            'idempotencyKey' => null,
            'idempotent' => false,
            'sleeper' => null,
        ];
    }

    /** @param array<string,mixed> $options @return array<string,mixed> */
    public static function normaliseOptions(array $options): array
    {
        $base = self::defaults();
        $merged = array_replace($base, $options);
        $merged['requireHttps'] = (bool) $merged['requireHttps'];
        $merged['allowInsecureHttp'] = (bool) $merged['allowInsecureHttp'] || !$merged['requireHttps'];
        $merged['verifyTls'] = (bool) $merged['verifyTls'];
        $merged['allowPrivateHosts'] = (bool) $merged['allowPrivateHosts'];
        foreach (['clientCertPath', 'clientKeyPath', 'caFile'] as $tlsPathKey) {
            $value = is_string($merged[$tlsPathKey] ?? null) ? trim($merged[$tlsPathKey]) : '';
            $merged[$tlsPathKey] = preg_match('/[\x00-\x1F\x7F]/', $value) === 1 ? '' : $value;
        }
        $hosts = [];
        $rawHosts = is_array($merged['allowedHosts']) ? $merged['allowedHosts'] : [];
        foreach ($rawHosts as $host) {
            if (is_string($host) && trim($host) !== '') {
                $hosts[] = strtolower(rtrim(trim($host), '.'));
            }
        }
        $merged['allowedHosts'] = array_values(array_unique($hosts));
        $merged['timeoutSeconds'] = max(1, min(30, (int) $merged['timeoutSeconds']));
        $merged['maxResponseBytes'] = max(1024, min(1_048_576, (int) $merged['maxResponseBytes']));
        $merged['maxRetries'] = max(0, min(5, (int) $merged['maxRetries']));
        $merged['retryBackoffMs'] = max(0, min(5000, (int) $merged['retryBackoffMs']));
        return $merged;
    }

    /** @param array<string,mixed> $options @return array{scheme:string,host:string,port:int,path:string,url:string} */
    public static function assertUrlAllowed(string $url, array $options = []): array
    {
        $options = self::normaliseOptions($options);
        $security = [
            'requireHttps' => $options['allowInsecureHttp'] ? false : (bool) $options['requireHttps'],
            'allowInsecureHttp' => (bool) $options['allowInsecureHttp'],
            'allowPrivateNetworks' => (bool) $options['allowPrivateHosts'],
        ];
        try {
            $parsed = DrawerConnectorSecurity::assertUrlAllowed($url, $security, false);
        } catch (RuntimeException $e) {
            throw new RuntimeException('provider_url_blocked: ' . $e->getMessage());
        }
        $host = strtolower((string) $parsed['host']);
        $allowed = $options['allowedHosts'];
        if (is_array($allowed) && $allowed !== []) {
            $matched = false;
            foreach ($allowed as $pattern) {
                if (!is_string($pattern) || $pattern === '') {
                    continue;
                }
                $pattern = strtolower(rtrim(trim($pattern), '.'));
                if ($pattern === $host) {
                    $matched = true;
                    break;
                }
                if (str_starts_with($pattern, '*.')) {
                    $suffix = substr($pattern, 1);
                    if (str_ends_with($host, $suffix) && $host !== substr($suffix, 1)) {
                        $matched = true;
                        break;
                    }
                }
            }
            if (!$matched) {
                throw new RuntimeException('provider_host_not_allowed: The provider host is not in the configured allowlist.');
            }
        }
        return $parsed;
    }

    public static function hostFromUrl(string $url): string
    {
        $parts = @parse_url(trim($url));
        if (!is_array($parts) || empty($parts['host'])) {
            throw new RuntimeException('Enter a valid absolute provider URL including scheme and host.');
        }
        return strtolower(rtrim((string) $parts['host'], '.'));
    }
}
