<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use RuntimeException;

/**
 * SSRF URL policy, security defaults and strict HTML sanitizer for Doc Drawer
 * external connector definitions and proxy responses.
 */
final class DrawerConnectorSecurity
{
    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'requireHttps' => true,
            'allowInsecureHttp' => false,
            'allowPrivateNetworks' => false,
            'allowedRequestHeaders' => ['Accept', 'X-API-Version', 'X-Atlassian-Token'],
            'allowedApiKeyHeaders' => ['X-API-Key', 'X-Auth-Token'],
            'timeoutSeconds' => 5,
            'maxResponseBytes' => 262144,
            'maxRows' => 200,
            'maxColumns' => 40,
            'rateLimitPerMinute' => 30,
            'htmlAllowedTags' => ['p', 'br', 'strong', 'em', 'b', 'i', 'u', 'ul', 'ol', 'li', 'table', 'thead', 'tbody', 'tr', 'th', 'td', 'a', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'code', 'pre', 'span', 'div', 'hr'],
        ];
    }

    /** @return array<string, mixed> */
    public static function load(array $config, ?array $override = null): array
    {
        $base = self::defaults();
        $configured = $config['drawer_connectors']['security'] ?? [];
        if (is_array($configured)) {
            $base = array_replace($base, $configured);
        }
        if (is_array($override)) {
            $base = array_replace($base, $override);
        }
        $base['requireHttps'] = (bool) ($base['requireHttps'] ?? true);
        $base['allowInsecureHttp'] = (bool) ($base['allowInsecureHttp'] ?? false);
        $base['allowPrivateNetworks'] = (bool) ($base['allowPrivateNetworks'] ?? false);
        $base['timeoutSeconds'] = max(1, min(30, (int) ($base['timeoutSeconds'] ?? 5)));
        $base['maxResponseBytes'] = max(1024, min(5_000_000, (int) ($base['maxResponseBytes'] ?? 262144)));
        $base['maxRows'] = max(1, min(1000, (int) ($base['maxRows'] ?? 200)));
        $base['maxColumns'] = max(1, min(100, (int) ($base['maxColumns'] ?? 40)));
        $base['rateLimitPerMinute'] = max(1, min(600, (int) ($base['rateLimitPerMinute'] ?? 30)));
        $base['allowedRequestHeaders'] = array_values(array_filter(array_map('strval', is_array($base['allowedRequestHeaders'] ?? null) ? $base['allowedRequestHeaders'] : [])));
        $base['allowedApiKeyHeaders'] = array_values(array_filter(array_map('strval', is_array($base['allowedApiKeyHeaders'] ?? null) ? $base['allowedApiKeyHeaders'] : [])));
        $base['htmlAllowedTags'] = array_values(array_unique(array_map('strtolower', array_filter(array_map('strval', is_array($base['htmlAllowedTags'] ?? null) ? $base['htmlAllowedTags'] : [])))));
        return $base;
    }

    /**
     * Validate a base URL or fully built request URL against the SSRF policy.
     *
     * @param array<string, mixed> $security
     * @return array{scheme:string,host:string,port:int,path:string,url:string}
     */
    public static function assertUrlAllowed(string $url, array $security, bool $isBaseUrl = false): array
    {
        $url = trim($url);
        if ($url === '' || strlen($url) > 2048) {
            throw new RuntimeException('Enter a valid URL (maximum 2048 characters).');
        }
        if (preg_match('/[\x00-\x20\x7F]/', $url) === 1) {
            throw new RuntimeException('The URL contains invalid control or whitespace characters.');
        }
        $parts = @parse_url($url);
        if (!is_array($parts) || empty($parts['scheme']) || empty($parts['host'])) {
            throw new RuntimeException('Enter a valid absolute URL including scheme and host.');
        }
        $scheme = strtolower((string) $parts['scheme']);
        $httpsOnly = (bool) ($security['requireHttps'] ?? true) && !(bool) ($security['allowInsecureHttp'] ?? false);
        if ($httpsOnly && $scheme !== 'https') {
            throw new RuntimeException('External connectors must use HTTPS.');
        }
        if (!in_array($scheme, $httpsOnly ? ['https'] : ['http', 'https'], true)) {
            throw new RuntimeException('External connectors support only HTTPS (or explicitly allowed HTTP).');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('URLs must not contain embedded credentials.');
        }
        if ($isBaseUrl && (isset($parts['query']) || isset($parts['fragment']))) {
            throw new RuntimeException('The connector base URL must not contain a query string or fragment.');
        }
        $host = strtolower(rtrim((string) $parts['host'], '.'));
        if ($host === '' || !preg_match('/^[a-z0-9.\-]+$|^\[[0-9a-f:]+\]$/i', $host)) {
            throw new RuntimeException('The URL host is invalid.');
        }
        $port = isset($parts['port']) ? (int) $parts['port'] : ($scheme === 'https' ? 443 : 80);
        if ($port < 1 || $port > 65535) {
            throw new RuntimeException('The URL port is invalid.');
        }
        $path = (string) ($parts['path'] ?? '');
        if ($path !== '' && preg_match('/[\x00-\x1F\\\\]/', $path) === 1) {
            throw new RuntimeException('The URL path contains invalid characters.');
        }
        $allowPrivate = (bool) ($security['allowPrivateNetworks'] ?? false);
        if (!$allowPrivate) {
            $bareHost = trim($host, '[]');
            if (in_array($bareHost, ['localhost', 'metadata', 'metadata.google.internal'], true) || str_ends_with($bareHost, '.localhost') || str_ends_with($bareHost, '.local') || str_ends_with($bareHost, '.internal')) {
                throw new RuntimeException('The connector host is blocked by the private-network SSRF policy.');
            }
            $literalIp = filter_var($bareHost, FILTER_VALIDATE_IP) !== false;
            $ips = [];
            if ($literalIp) {
                $ips[] = $bareHost;
            } else {
                $resolved = @gethostbynamel($bareHost);
                if (is_array($resolved)) {
                    foreach ($resolved as $ip) {
                        $ips[] = (string) $ip;
                    }
                }
                $aaaa = @dns_get_record($bareHost, DNS_AAAA);
                if (is_array($aaaa)) {
                    foreach ($aaaa as $record) {
                        if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                            $ips[] = $record['ipv6'];
                        }
                    }
                }
            }
            foreach (array_unique($ips) as $ip) {
                if (self::isPrivateOrReservedIp($ip)) {
                    throw new RuntimeException('The connector host resolves to a private, loopback, link-local or reserved network address blocked by the SSRF policy.');
                }
            }
        }
        $normalized = $scheme . '://' . $host . (isset($parts['port']) ? ':' . $port : '');
        if ($path !== '' && $path !== '/') {
            $normalized .= '/' . ltrim($path, '/');
        }
        return ['scheme' => $scheme, 'host' => $host, 'port' => $port, 'path' => $path, 'url' => $normalized];
    }

    public static function isPrivateOrReservedIp(string $ip): bool
    {
        $ip = trim($ip, '[] ');
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return true;
        }
        $packed = @inet_pton($ip);
        if ($packed === false) {
            return true;
        }
        if (strlen($packed) === 16 && substr($packed, 0, 12) === "\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF") {
            $packed = substr($packed, 12);
        }
        if (strlen($packed) === 4) {
            $long = unpack('N', $packed)[1] ?? 0;
            $cidrs = [
                ['0.0.0.0', 8], ['10.0.0.0', 8], ['100.64.0.0', 10], ['127.0.0.0', 8],
                ['169.254.0.0', 16], ['172.16.0.0', 12], ['192.0.0.0', 24], ['192.0.2.0', 24],
                ['192.168.0.0', 16], ['198.18.0.0', 15], ['198.51.100.0', 24], ['203.0.113.0', 24],
                ['224.0.0.0', 4], ['240.0.0.0', 4],
            ];
            foreach ($cidrs as [$base, $bits]) {
                $baseLong = unpack('N', inet_pton($base))[1] ?? 0;
                $mask = $bits === 0 ? 0 : (0xFFFFFFFF << (32 - $bits)) & 0xFFFFFFFF;
                if (($long & $mask) === ($baseLong & $mask)) {
                    return true;
                }
            }
            return false;
        }
        if (strlen($packed) === 16) {
            if ($packed === inet_pton('::') || $packed === inet_pton('::1')) {
                return true;
            }
            $first = ord($packed[0]);
            if (($first & 0xFE) === 0xFC) { // fc00::/7 unique local
                return true;
            }
            if ($packed[0] === "\xFE" && (ord($packed[1]) & 0xC0) === 0x80) { // fe80::/10 link-local
                return true;
            }
            if ($packed[0] === "\xFF") { // multicast
                return true;
            }
            if (substr($packed, 0, 8) === "\x00\x00\x00\x00\x00\x00\x00\x00" && $packed !== inet_pton('::1')) {
                return true; // unspecified / IPv4-compatible reserved
            }
            return false;
        }
        return true;
    }

    /** @param array<string, mixed> $security */
    public static function sanitizeHtml(string $html, array $security): string
    {
        if ($html === '') {
            return '';
        }
        $allowed = array_fill_keys(is_array($security['htmlAllowedTags'] ?? null) ? $security['htmlAllowedTags'] : [], true);
        $html = str_replace("\0", '', $html);
        // Remove comments, CDATA, declarations and dangerous element blocks with their content.
        $html = preg_replace('/<!--.*?-->/s', '', $html) ?? '';
        $html = preg_replace('/<!\[CDATA\[.*?\]\]>/s', '', $html) ?? '';
        $dangerous = ['script', 'style', 'iframe', 'object', 'embed', 'svg', 'math', 'form', 'template', 'noscript', 'link', 'meta', 'base'];
        foreach ($dangerous as $tag) {
            $html = preg_replace('#<\s*' . $tag . '\b[^>]*>.*?<\s*/\s*' . $tag . '\s*>#is', '', $html) ?? '';
            $html = preg_replace('#<\s*/?\s*' . $tag . '\b[^>]*>#is', '', $html) ?? '';
        }
        $tokens = preg_split('/(<[^>]*>)/s', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
        $out = '';
        $open = [];
        foreach ($tokens as $token) {
            if ($token === '') {
                continue;
            }
            if ($token[0] !== '<') {
                $text = html_entity_decode($token, ENT_QUOTES | ENT_HTML5, 'UTF-8');
                $out .= htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
                continue;
            }
            if (str_starts_with($token, '<!') || str_starts_with($token, '<?')) {
                continue;
            }
            if (preg_match('#^<\s*/\s*([a-zA-Z0-9]+)\s*>$#', $token, $m) === 1) {
                $tag = strtolower($m[1]);
                if (isset($allowed[$tag])) {
                    $out .= '</' . $tag . '>';
                    if (!empty($open[$tag])) {
                        $open[$tag]--;
                    }
                }
                continue;
            }
            if (preg_match('#^<\s*([a-zA-Z0-9]+)([^>]*)>$#s', $token, $m) !== 1) {
                continue;
            }
            $tag = strtolower($m[1]);
            if (!isset($allowed[$tag])) {
                continue;
            }
            $void = in_array($tag, ['br', 'hr'], true);
            $selfClosing = str_ends_with(rtrim($m[2]), '/');
            $attrText = preg_replace('/\/\s*$/', '', $m[2]) ?? $m[2];
            $attrs = self::sanitizeAttributes($tag, $attrText);
            if ($tag === 'a' && !isset($attrs['href'])) {
                // Keep text but drop links without a safe https/mailto URL.
                continue;
            }
            $opening = '<' . $tag;
            foreach ($attrs as $name => $value) {
                $opening .= ' ' . $name . '="' . htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '"';
            }
            if ($tag === 'a') {
                $opening .= ' rel="noopener noreferrer" target="_blank"';
            }
            $opening .= '>';
            $out .= $opening;
            if (!$void && !$selfClosing) {
                $open[$tag] = ($open[$tag] ?? 0) + 1;
            }
        }
        foreach (array_reverse(array_keys($open)) as $tag) {
            for ($i = 0; $i < (int) $open[$tag]; $i++) {
                if (!in_array($tag, ['br', 'hr'], true)) {
                    $out .= '</' . $tag . '>';
                }
            }
        }
        return $out;
    }

    /** @return array<string,string> */
    private static function sanitizeAttributes(string $tag, string $text): array
    {
        $attrs = [];
        if (preg_match_all('/([a-zA-Z_:][a-zA-Z0-9_.:-]*)\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))/', $text, $matches, PREG_SET_ORDER) !== false) {
            foreach ($matches as $match) {
                $name = strtolower($match[1]);
                $value = $match[2] !== '' || str_contains($match[0], '"') ? $match[2] : (($match[3] ?? '') !== '' ? $match[3] : ($match[4] ?? ''));
                if (str_contains($name, 'on') || in_array($name, ['style', 'srcdoc', 'formaction', 'xmlns'], true)) {
                    continue;
                }
                if ($name === 'href' && $tag === 'a') {
                    $trimmed = trim($value);
                    if (preg_match('#^(https://|mailto:)#i', $trimmed) === 1) {
                        $attrs['href'] = $trimmed;
                    }
                } elseif (in_array($name, ['colspan', 'rowspan'], true) && in_array($tag, ['td', 'th'], true)) {
                    if (ctype_digit($value) && (int) $value >= 1 && (int) $value <= 20) {
                        $attrs[$name] = (string) (int) $value;
                    }
                } elseif ($name === 'title' && mb_strlen($value) <= 300) {
                    $attrs[$name] = $value;
                }
            }
        }
        return $attrs;
    }
}
