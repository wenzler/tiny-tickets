<?php

declare(strict_types=1);

namespace TinyTickets\Auth;

use RuntimeException;

/**
 * Small dependency-free LDAP v3 client (simple bind + subtree search over
 * LDAPS or StartTLS). Intended for per-tenant user lookup and authentication
 * without requiring the PHP ldap extension.
 */
final class LdapClient
{
    private int $messageId = 0;

    /**
     * @param array{
     *   host:string, port:int, encryption:string, tlsVerify:bool,
     *   baseDn:string, bindDn:string, bindPassword:string,
     *   userFilter:string, nameAttribute:string, emailAttribute:string,
     *   idAttribute:string, titleAttribute?:string, phoneAttribute?:string, locationAttribute?:string,
     *   groupAttribute?:string, organisationAttribute?:string
     * } $config
     */
    public function __construct(private readonly array $config)
    {
    }

    /**
     * Test the service connection and base DN. Returns the bind/search status.
     *
     * @return array{ok:bool, message:string}
     */
    public function test(): array
    {
        try {
            $socket = $this->connect();
            try {
                $this->bind($socket, (string) $this->config['bindDn'], (string) $this->config['bindPassword']);
                $entries = $this->searchOn($socket, $this->baseDn(), '(objectClass=*)', ['dn'], 1);
                return ['ok' => true, 'message' => sprintf('Connection successful; %d directory entr%s visible at the base DN.', count($entries), count($entries) === 1 ? 'y' : 'ies')];
            } finally {
                $this->close($socket);
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'message' => $e->getMessage()];
        }
    }

    /** @return array{dn:string, name:string, email:string, title:string, phone:string, location:string}|null */
    public function authenticate(string $login, string $password): ?array
    {
        if (trim($login) === '' || $password === '') {
            return null;
        }
        $socket = $this->connect();
        try {
            $this->bind($socket, (string) $this->config['bindDn'], (string) $this->config['bindPassword']);
            $filter = str_replace('{login}', self::escapeFilterValue($login), (string) $this->config['userFilter']);
            $attrs = $this->searchAttributes();
            $entries = $this->searchOn($socket, $this->baseDn(), $filter, $attrs, 1);
        } catch (LdapException $e) {
            if ($e->resultCode === 49) {
                return null;
            }
            throw $e;
        } finally {
            $this->close($socket);
        }
        if ($entries === []) {
            return null;
        }
        $entry = $entries[0];
        $userSocket = $this->connect();
        try {
            $this->bind($userSocket, $entry['dn'], $password);
        } catch (LdapException $e) {
            if ($e->resultCode === 49) {
                return null;
            }
            throw $e;
        } finally {
            $this->close($userSocket);
        }
        return $this->normalizeEntry($entry, $login);
    }

    /** Check that a specific DN exists in the directory (base-object search). */
    public function entryExists(string $dn): bool
    {
        $dn = trim($dn);
        if ($dn === '') {
            return false;
        }
        $socket = $this->connect();
        try {
            $this->bind($socket, (string) $this->config['bindDn'], (string) $this->config['bindPassword']);
            try {
                $entries = $this->searchOn($socket, $dn, '(objectClass=*)', ['1.1'], 1, 0);
                return $entries !== [];
            } catch (LdapException $e) {
                // 32 noSuchObject, 34 invalidDNSyntax
                if (in_array($e->resultCode, [32, 34], true)) {
                    return false;
                }
                throw $e;
            }
        } finally {
            $this->close($socket);
        }
    }

    /**
     * Look up directory users for the provisioning UI.
     *
     * @return array<int, array{dn:string, name:string, email:string, title:string, phone:string, location:string}>
     */
    public function lookup(string $query, int $limit = 20): array
    {
        $query = trim($query);
        if ($query === '') {
            return [];
        }
        $escaped = self::escapeFilterValue($query);
        $filter = sprintf(
            '(|(mail=*%1$s*)(userPrincipalName=*%1$s*)(displayName=*%1$s*)(sAMAccountName=*%1$s*)(uid=*%1$s*))',
            $escaped
        );
        $socket = $this->connect();
        try {
            $this->bind($socket, (string) $this->config['bindDn'], (string) $this->config['bindPassword']);
            $attrs = $this->searchAttributes();
            $entries = $this->searchOn($socket, $this->baseDn(), $filter, $attrs, max(1, min(100, $limit)));
        } finally {
            $this->close($socket);
        }
        $out = [];
        foreach ($entries as $entry) {
            $normalized = $this->normalizeEntry($entry, '');
            if ($normalized['email'] === '' && $normalized['name'] === '') {
                continue;
            }
            $out[] = [
                'dn' => $normalized['dn'],
                'name' => $normalized['name'],
                'email' => $normalized['email'],
                'title' => $normalized['title'],
                'phone' => $normalized['phone'],
                'location' => $normalized['location'],
                'organisation' => $normalized['organisation'],
                'groups' => $normalized['groups'],
            ];
        }
        return $out;
    }

    /**
     * Find one directory user by login/email without checking a password.
     * Used for on-demand provisioning when an agent selects/logs a request
     * for a directory user.
     *
     * @return array{dn:string, name:string, email:string, title:string, phone:string, location:string, organisation:string, groups:string[]}|null
     */
    public function findUser(string $login): ?array
    {
        $login = trim($login);
        if ($login === '') {
            return null;
        }
        $socket = $this->connect();
        try {
            $this->bind($socket, (string) $this->config['bindDn'], (string) $this->config['bindPassword']);
            $filter = str_replace('{login}', self::escapeFilterValue($login), (string) $this->config['userFilter']);
            $entries = $this->searchOn($socket, $this->baseDn(), $filter, $this->searchAttributes(), 1);
        } catch (LdapException $e) {
            if (in_array($e->resultCode, [32, 34], true)) {
                return null;
            }
            throw $e;
        } finally {
            $this->close($socket);
        }
        if ($entries === []) {
            return null;
        }
        return $this->normalizeEntry($entries[0], $login);
    }

    /** @return string[] */
    private function searchAttributes(): array
    {
        return array_values(array_unique(array_filter([
            (string) $this->config['nameAttribute'],
            (string) $this->config['emailAttribute'],
            (string) $this->config['idAttribute'],
            (string) ($this->config['titleAttribute'] ?? 'title'),
            (string) ($this->config['phoneAttribute'] ?? 'telephoneNumber'),
            (string) ($this->config['locationAttribute'] ?? 'physicalDeliveryOfficeName'),
            (string) ($this->config['groupAttribute'] ?? 'memberOf'),
            (string) ($this->config['organisationAttribute'] ?? 'company'),
            'displayName', 'cn', 'mail', 'userPrincipalName', 'sAMAccountName', 'uid',
            'title', 'telephoneNumber', 'physicalDeliveryOfficeName', 'memberOf', 'company', 'o', 'department',
        ])));
    }

    /**
     * @param array{dn:string, attributes:array<string,string[]>} $entry
     * @return array{dn:string, name:string, email:string, title:string, phone:string, location:string, organisation:string, groups:string[]}
     */
    private function normalizeEntry(array $entry, string $fallbackLogin): array
    {
        $attrs = $entry['attributes'];
        $first = static function (string $name, array $fallbacks = []) use ($attrs): string {
            foreach (array_merge([$name], $fallbacks) as $candidate) {
                $key = strtolower($candidate);
                if (!empty($attrs[$key][0])) {
                    return trim((string) $attrs[$key][0]);
                }
            }
            return '';
        };
        $name = $first((string) $this->config['nameAttribute'], ['displayName', 'cn']);
        $email = strtolower($first((string) $this->config['emailAttribute'], ['mail', 'userPrincipalName']));
        if ($email === '' && filter_var($fallbackLogin, FILTER_VALIDATE_EMAIL) !== false) {
            $email = strtolower($fallbackLogin);
        }
        if ($name === '') {
            $name = explode('@', $email)[0] ?: $fallbackLogin;
        }
        $title = $first((string) ($this->config['titleAttribute'] ?? 'title'), ['title', 'description']);
        $phone = $first((string) ($this->config['phoneAttribute'] ?? 'telephoneNumber'), ['telephoneNumber', 'mobile', 'ipPhone']);
        $location = $first((string) ($this->config['locationAttribute'] ?? 'physicalDeliveryOfficeName'), ['physicalDeliveryOfficeName', 'office', 'l']);
        $organisation = $first((string) ($this->config['organisationAttribute'] ?? 'company'), ['company', 'organizationName', 'o', 'department']);
        $groupAttr = strtolower((string) ($this->config['groupAttribute'] ?? 'memberOf'));
        $groups = [];
        foreach (($attrs[$groupAttr] ?? $attrs['memberof'] ?? []) as $value) {
            $value = trim((string) $value);
            if ($value !== '' && !in_array($value, $groups, true)) {
                $groups[] = $value;
            }
        }
        return [
            'dn' => $entry['dn'],
            'name' => $name,
            'email' => $email,
            'title' => $title,
            'phone' => $phone,
            'location' => $location,
            'organisation' => $organisation,
            'groups' => $groups,
        ];
    }

    private function baseDn(): string
    {
        return trim((string) $this->config['baseDn']);
    }

    /** @return resource */
    private function connect()
    {
        $host = trim((string) $this->config['host']);
        $port = (int) $this->config['port'];
        $encryption = strtolower((string) $this->config['encryption']);
        if ($host === '' || $port < 1 || $port > 65535) {
            throw new RuntimeException('LDAP host or port is not configured.');
        }
        $verify = (bool) ($this->config['tlsVerify'] ?? true);
        $ssl = [
            'verify_peer' => $verify,
            'verify_peer_name' => $verify,
            'allow_self_signed' => !$verify,
        ];
        $context = stream_context_create(['ssl' => $ssl]);
        $scheme = $encryption === 'ldaps' ? 'ssl://' : 'tcp://';
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($scheme . $host . ':' . $port, $errno, $errstr, 8, STREAM_CLIENT_CONNECT, $context);
        if (!is_resource($socket)) {
            throw new RuntimeException('Unable to connect to the directory server: ' . ($errstr !== '' ? $errstr : 'error ' . $errno));
        }
        stream_set_timeout($socket, 8);
        if ($encryption === 'starttls') {
            try {
                $this->startTls($socket, $context);
            } catch (\Throwable $e) {
                $this->close($socket);
                throw $e;
            }
        } elseif (!in_array($encryption, ['ldaps', 'none'], true)) {
            $this->close($socket);
            throw new RuntimeException('Unsupported LDAP encryption setting.');
        }
        return $socket;
    }

    /** @param resource $socket */
    private function close($socket): void
    {
        if (is_resource($socket)) {
            @fclose($socket);
        }
    }

    /**
     * @param resource $socket
     * @param resource $context
     */
    private function startTls($socket, $context): void
    {
        $op = self::tlv(0x80, '1.3.6.1.4.1.1466.20037');
        $response = $this->exchange($socket, 0x77, $op, 0x78);
        $this->assertResult($response, 'StartTLS');
        $method = STREAM_CRYPTO_METHOD_TLS_CLIENT;
        if (defined('STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT')) {
            $method |= STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT;
        }
        if (@stream_socket_enable_crypto($socket, true, $method) !== true) {
            throw new RuntimeException('Unable to negotiate TLS with the directory server.');
        }
    }

    /** @param resource $socket */
    private function bind($socket, string $dn, string $password): void
    {
        $op = self::integer(3) . self::octet($dn) . self::tlv(0x80, $password);
        $response = $this->exchange($socket, 0x60, $op, 0x61);
        $this->assertResult($response, 'bind');
    }

    /**
     * @param resource $socket
     * @param string[] $attributes
     * @return array<int, array{dn:string, attributes:array<string,string[]>}>
     */
    private function searchOn($socket, string $baseDn, string $filter, array $attributes, int $limit, int $scope = 2): array
    {
        $attrs = '';
        foreach ($attributes as $attribute) {
            $attrs .= self::octet($attribute);
        }
        $op = self::octet($baseDn)
            . self::enumerated($scope)
            . self::enumerated(0)
            . self::integer(max(1, $limit))
            . self::integer(8)
            . "\x01\x00"
            . self::encodeFilter($filter)
            . self::tlv(0x30, $attrs);
        $this->writeAll($socket, $this->message($op, 0x63));
        $entries = [];
        while (true) {
            $operation = $this->readOperation($socket);
            [$tag, $content] = $operation;
            if ($tag === 0x64) {
                $offset = 0;
                $dn = self::readTlvContent($content, $offset);
                $attrsContent = self::readTlvContent($content, $offset);
                $offset = 0;
                $map = [];
                while ($offset < strlen($attrsContent)) {
                    $attrBlock = self::readTlvRaw($attrsContent, $offset);
                    if ($attrBlock === null) {
                        break;
                    }
                    $attrContent = substr($attrBlock, self::headerLength($attrBlock), self::contentLength($attrBlock));
                    $innerOffset = 0;
                    $name = self::readTlvContent($attrContent, $innerOffset);
                    $valuesRaw = self::readTlvContent($attrContent, $innerOffset);
                    $valueOffset = 0;
                    $values = [];
                    while ($valueOffset < strlen($valuesRaw)) {
                        $value = self::readTlvContent($valuesRaw, $valueOffset);
                        $values[] = $value;
                        if ($valueOffset <= 0) {
                            break;
                        }
                    }
                    $map[strtolower($name)] = $values;
                }
                $entries[] = ['dn' => $dn, 'attributes' => $map];
                if (count($entries) >= $limit) {
                    $this->sendAbandon($socket);
                    break;
                }
            } elseif ($tag === 0x65) {
                $this->assertResult($content, 'search');
                break;
            }
        }
        return $entries;
    }

    /** @param resource $socket */
    private function sendAbandon($socket): void
    {
        // Best effort: a fresh connection per operation is closed afterwards anyway.
    }

    /** @param resource $socket */
    private function assertResult(string $content, string $operation): void
    {
        $offset = 0;
        $tag = ord($content[$offset] ?? "\x0a");
        $offset++;
        $len = ord($content[$offset] ?? "\x00");
        $offset++;
        if ($len >= 128) {
            $offset += $len & 0x7f;
        }
        $code = (int) ord($content[$offset] ?? "\x00");
        if ($code !== 0) {
            $diag = '';
            // Best-effort diagnostic extraction: search for the last OCTET STRING text.
            if (preg_match('/[A-Za-z][ -~]{2,}/', $content, $m) === 1) {
                $diag = trim($m[0]);
            }
            throw new LdapException(sprintf('LDAP %s failed (result code %d%s)', $operation, $code, $diag !== '' ? ': ' . $diag : ''), $code);
        }
    }

    /** @param resource $socket */
    private function exchange($socket, int $requestTag, string $opContent, int $responseTag): string
    {
        $this->writeAll($socket, $this->message($opContent, $requestTag));
        $operation = $this->readOperation($socket);
        if ($operation[0] !== $responseTag) {
            throw new RuntimeException('Unexpected LDAP response.');
        }
        return $operation[1];
    }

    private function message(string $opContent, int $opTag): string
    {
        $this->messageId++;
        return self::sequence(self::integer($this->messageId) . self::tlv($opTag, $opContent));
    }

    /**
     * @param resource $socket
     * @return array{0:int, 1:string}
     */
    private function readOperation($socket): array
    {
        $header = $this->readBytes($socket, 2);
        $tag = ord($header[0]);
        $lenByte = ord($header[1]);
        if ($lenByte < 128) {
            $len = $lenByte;
        } else {
            $octets = $lenByte & 0x7f;
            if ($octets === 0 || $octets > 4) {
                throw new RuntimeException('Invalid LDAP response length.');
            }
            $len = 0;
            foreach (str_split($this->readBytes($socket, $octets)) as $b) {
                $len = ($len << 8) | ord($b);
            }
        }
        $content = $this->readBytes($socket, $len);
        if ($tag !== 0x30) {
            throw new RuntimeException('Invalid LDAP message envelope.');
        }
        $offset = 0;
        $idTag = ord($content[$offset] ?? "\x02");
        $offset++;
        $idLen = ord($content[$offset] ?? "\x00");
        $offset++;
        if ($idLen >= 128) {
            $extra = $idLen & 0x7f;
            $offset += $extra;
            $idLen = 0;
        }
        $offset += $idLen;
        // Skip the message ID; read the protocolOp TLV.
        $opTag = ord($content[$offset] ?? "\x00");
        $offset++;
        $opLenByte = ord($content[$offset] ?? "\x00");
        $offset++;
        if ($opLenByte < 128) {
            $opLen = $opLenByte;
        } else {
            $octets = $opLenByte & 0x7f;
            $opLen = 0;
            for ($i = 0; $i < $octets; $i++) {
                $opLen = ($opLen << 8) | ord($content[$offset++] ?? "\x00");
            }
        }
        return [$opTag, substr($content, $offset, $opLen)];
    }

    /** @param resource $socket */
    private function readBytes($socket, int $length): string
    {
        $buffer = '';
        while (strlen($buffer) < $length) {
            $chunk = @fread($socket, $length - strlen($buffer));
            if ($chunk === false || $chunk === '') {
                $meta = stream_get_meta_data($socket);
                throw new RuntimeException(!empty($meta['timed_out']) ? 'LDAP read timed out.' : 'LDAP connection closed unexpectedly.');
            }
            $buffer .= $chunk;
        }
        return $buffer;
    }

    /** @param resource $socket */
    private function writeAll($socket, string $data): void
    {
        $written = 0;
        $length = strlen($data);
        while ($written < $length) {
            $chunk = @fwrite($socket, substr($data, $written));
            if ($chunk === false || $chunk === 0) {
                throw new RuntimeException('LDAP write failed.');
            }
            $written += $chunk;
        }
    }

    private static function tlv(int $tag, string $content): string
    {
        return chr($tag) . self::length(strlen($content)) . $content;
    }

    private static function length(int $length): string
    {
        if ($length < 128) {
            return chr($length);
        }
        $bytes = '';
        while ($length > 0) {
            $bytes = chr($length & 0xff) . $bytes;
            $length >>= 8;
        }
        return chr(0x80 | strlen($bytes)) . $bytes;
    }

    private static function integer(int $value): string
    {
        if ($value === 0) {
            return self::tlv(0x02, "\x00");
        }
        $bytes = '';
        while ($value > 0) {
            $bytes = chr($value & 0xff) . $bytes;
            $value >>= 8;
        }
        if ((ord($bytes[0]) & 0x80) !== 0) {
            $bytes = "\x00" . $bytes;
        }
        return self::tlv(0x02, $bytes);
    }

    private static function enumerated(int $value): string
    {
        $bytes = '';
        do {
            $bytes = chr($value & 0xff) . $bytes;
            $value >>= 8;
        } while ($value > 0);
        return self::tlv(0x0a, $bytes);
    }

    private static function octet(string $value): string
    {
        return self::tlv(0x04, $value);
    }

    private static function sequence(string $content): string
    {
        return self::tlv(0x30, $content);
    }

    private static function headerLength(string $raw): int
    {
        $lenByte = ord($raw[1] ?? "\x00");
        if ($lenByte < 128) {
            return 2;
        }
        return 2 + ($lenByte & 0x7f);
    }

    private static function contentLength(string $raw): int
    {
        $lenByte = ord($raw[1] ?? "\x00");
        if ($lenByte < 128) {
            return $lenByte;
        }
        $octets = $lenByte & 0x7f;
        $len = 0;
        for ($i = 0; $i < $octets; $i++) {
            $len = ($len << 8) | ord($raw[2 + $i] ?? "\x00");
        }
        return $len;
    }

    private static function readTlvRaw(string $data, int &$offset): ?string
    {
        $start = $offset;
        if ($offset + 2 > strlen($data)) {
            return null;
        }
        $lenByte = ord($data[$offset + 1]);
        $offset += 2;
        if ($lenByte < 128) {
            $length = $lenByte;
        } else {
            $octets = $lenByte & 0x7f;
            $length = 0;
            for ($i = 0; $i < $octets; $i++) {
                $length = ($length << 8) | ord($data[$offset++] ?? "\x00");
            }
        }
        $offset += $length;
        return substr($data, $start, $offset - $start);
    }

    private static function readTlvContent(string $data, int &$offset): string
    {
        if ($offset + 2 > strlen($data)) {
            return '';
        }
        $offset++; // tag
        $lenByte = ord($data[$offset++]);
        if ($lenByte < 128) {
            $length = $lenByte;
        } else {
            $octets = $lenByte & 0x7f;
            $length = 0;
            for ($i = 0; $i < $octets; $i++) {
                $length = ($length << 8) | ord($data[$offset++] ?? "\x00");
            }
        }
        $content = substr($data, $offset, $length);
        $offset += $length;
        return $content;
    }

    public static function escapeFilterValue(string $value): string
    {
        return strtr($value, [
            '\\' => '\\5c',
            '*' => '\\2a',
            '(' => '\\28',
            ')' => '\\29',
            "\0" => '\\00',
        ]);
    }

    /** Encode a RFC 4515 filter string into an LDAP filter BER value. */
    public static function encodeFilter(string $filter): string
    {
        $filter = trim($filter);
        if (!str_starts_with($filter, '(') || !str_ends_with($filter, ')')) {
            throw new RuntimeException('Invalid LDAP filter.');
        }
        $inner = substr($filter, 1, -1);
        if ($inner === '') {
            throw new RuntimeException('Invalid LDAP filter.');
        }
        $op = $inner[0];
        if (in_array($op, ['&', '|', '!'], true)) {
            $children = self::splitFilterChildren(substr($inner, 1));
            $content = '';
            foreach ($children as $child) {
                $content .= self::encodeFilter($child);
            }
            $tag = match ($op) {
                '&' => 0xa0,
                '|' => 0xa1,
                '!' => 0xa2,
                default => 0xa0,
            };
            return self::tlv($tag, $content);
        }
        $equals = strpos($inner, '=');
        if ($equals === false || $equals === 0) {
            throw new RuntimeException('Unsupported LDAP filter.');
        }
        $attribute = trim(substr($inner, 0, $equals));
        $rawValue = substr($inner, $equals + 1);
        if ($rawValue === '*') {
            return self::tlv(0x87, $attribute);
        }
        $value = self::unescapeFilterValue($rawValue);
        if (!str_contains($value, '*')) {
            return self::tlv(0xa3, self::octet($attribute) . self::octet($value));
        }
        $parts = explode('*', $value);
        $substrings = '';
        $count = count($parts);
        foreach ($parts as $index => $part) {
            if ($part === '') {
                continue;
            }
            if ($index === 0) {
                $substrings .= self::tlv(0x80, $part);
            } elseif ($index === $count - 1) {
                $substrings .= self::tlv(0x82, $part);
            } else {
                $substrings .= self::tlv(0x81, $part);
            }
        }
        return self::tlv(0xa4, self::octet($attribute) . self::tlv(0x30, $substrings));
    }

    /** @return string[] */
    private static function splitFilterChildren(string $input): array
    {
        $children = [];
        $depth = 0;
        $start = null;
        $length = strlen($input);
        for ($i = 0; $i < $length; $i++) {
            $char = $input[$i];
            if ($char === '(') {
                if ($depth === 0) {
                    $start = $i;
                }
                $depth++;
            } elseif ($char === ')') {
                $depth--;
                if ($depth === 0 && $start !== null) {
                    $children[] = substr($input, $start, $i - $start + 1);
                    $start = null;
                }
            }
        }
        if ($children === []) {
            throw new RuntimeException('Invalid LDAP filter.');
        }
        return $children;
    }

    private static function unescapeFilterValue(string $value): string
    {
        // Preserve literal '*' for substring filters but decode RFC 4515 escapes.
        $out = '';
        $length = strlen($value);
        for ($i = 0; $i < $length; $i++) {
            if ($value[$i] === '\\' && $i + 2 < $length && ctype_xdigit(substr($value, $i + 1, 2))) {
                $out .= chr((int) hexdec(substr($value, $i + 1, 2)));
                $i += 2;
            } else {
                $out .= $value[$i];
            }
        }
        return $out;
    }
}
