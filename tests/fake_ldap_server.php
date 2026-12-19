<?php

declare(strict_types=1);

/**
 * Tiny fake LDAP server used only by tests/run.php to exercise the LDAP client
 * (directory verification, lookup, login, group/role mapping and JIT
 * provisioning) without an external directory server.
 * Usage: php tests/fake_ldap_server.php  -> prints the chosen port on stdout.
 */

function len(int $n): string
{
    if ($n < 128) {
        return chr($n);
    }
    $bytes = '';
    while ($n > 0) {
        $bytes = chr($n & 0xff) . $bytes;
        $n >>= 8;
    }
    return chr(0x80 | strlen($bytes)) . $bytes;
}

function tlv(int $tag, string $content): string
{
    return chr($tag) . len(strlen($content)) . $content;
}

function octet(string $v): string
{
    return tlv(0x04, $v);
}

function enum(int $v): string
{
    return tlv(0x0a, chr($v));
}

function readBytes($conn, int $length): ?string
{
    $buf = '';
    while (strlen($buf) < $length) {
        $chunk = @fread($conn, $length - strlen($buf));
        if ($chunk === false || $chunk === '') {
            return null;
        }
        $buf .= $chunk;
    }
    return $buf;
}

function readTlv($conn): ?array
{
    $head = readBytes($conn, 2);
    if ($head === null) {
        return null;
    }
    $tag = ord($head[0]);
    $lenByte = ord($head[1]);
    if ($lenByte < 128) {
        $length = $lenByte;
    } else {
        $octets = $lenByte & 0x7f;
        $lengthBytes = readBytes($conn, $octets);
        if ($lengthBytes === null) {
            return null;
        }
        $length = 0;
        for ($i = 0; $i < $octets; $i++) {
            $length = ($length << 8) | ord($lengthBytes[$i]);
        }
    }
    $content = $length > 0 ? readBytes($conn, $length) : '';
    if ($content === null) {
        return null;
    }
    return ['tag' => $tag, 'content' => $content];
}

function readInnerTlv(string $data, int &$offset): ?array
{
    if ($offset + 2 > strlen($data)) {
        return null;
    }
    $tag = ord($data[$offset]);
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
    $content = substr($data, $offset, $length);
    $offset += $length;
    return ['tag' => $tag, 'content' => $content];
}

function decodeFilter(int $tag, string $content): string
{
    if ($tag === 0xa0 || $tag === 0xa1 || $tag === 0xa2) {
        $op = $tag === 0xa0 ? '&' : ($tag === 0xa1 ? '|' : '!');
        $out = '';
        $offset = 0;
        while ($offset < strlen($content)) {
            $child = readInnerTlv($content, $offset);
            if ($child === null) {
                break;
            }
            $out .= decodeFilter($child['tag'], $child['content']);
        }
        return '(' . $op . $out . ')';
    }
    if ($tag === 0xa3) {
        $offset = 0;
        $attr = readInnerTlv($content, $offset);
        $val = readInnerTlv($content, $offset);
        return '(' . ($attr['content'] ?? '') . '=' . ($val['content'] ?? '') . ')';
    }
    if ($tag === 0xa4) {
        $offset = 0;
        $attr = readInnerTlv($content, $offset);
        $subs = readInnerTlv($content, $offset);
        $parts = '';
        $off = 0;
        while ($subs !== null && $off < strlen($subs['content'])) {
            $part = readInnerTlv($subs['content'], $off);
            if ($part === null) {
                break;
            }
            $parts .= $part['content'];
            if ($part['tag'] !== 0x82) {
                $parts .= '*';
            }
        }
        return '(' . ($attr['content'] ?? '') . '=' . $parts . ')';
    }
    if ($tag === 0x87) {
        return '(' . $content . '=*)';
    }
    return '';
}

function encodeEntry(string $dn, array $attrs): string
{
    $attrBlocks = '';
    foreach ($attrs as $name => $values) {
        $vals = '';
        foreach ((array) $values as $value) {
            $vals .= octet((string) $value);
        }
        $attrBlocks .= tlv(0x30, octet((string) $name) . tlv(0x31, $vals));
    }
    return tlv(0x64, octet($dn) . tlv(0x30, $attrBlocks));
}

$fixtures = [
    [
        'dn' => 'CN=Alice Example,OU=People,DC=contoso,DC=example',
        'password' => 'LdapSecret123!',
        'attrs' => [
            'displayName' => ['Alice Example'], 'cn' => ['Alice Example'],
            'mail' => ['alice.example@contoso.example'], 'userPrincipalName' => ['alice.example@contoso.example'],
            'uid' => ['alice'], 'sAMAccountName' => ['alice'], 'entryUUID' => ['uuid-alice-0001'],
            'title' => ['Service Desk Analyst'], 'telephoneNumber' => ['+44 20 7000 0001'],
            'physicalDeliveryOfficeName' => ['London HQ'], 'company' => ['Contoso Manufacturing'],
            'memberOf' => ['CN=TinyTickets-Agents,OU=Groups,DC=contoso,DC=example', 'CN=TinyTickets-IncidentManagers,OU=Groups,DC=contoso,DC=example'],
        ],
    ],
    [
        'dn' => 'CN=Bob Buyer,OU=People,DC=contoso,DC=example',
        'password' => 'LdapSecret123!',
        'attrs' => [
            'displayName' => ['Bob Buyer'], 'cn' => ['Bob Buyer'],
            'mail' => ['bob.buyer@contoso.example'], 'userPrincipalName' => ['bob.buyer@contoso.example'],
            'uid' => ['bob.buyer'], 'sAMAccountName' => ['bob.buyer'], 'entryUUID' => ['uuid-bob-0002'],
            'title' => ['Procurement Manager'], 'telephoneNumber' => ['+44 20 7000 0002'],
            'physicalDeliveryOfficeName' => ['Manchester Office'], 'company' => ['Contoso Manufacturing'],
            'memberOf' => [],
        ],
    ],
    [
        'dn' => 'CN=Evan Example,OU=People,DC=contoso,DC=example',
        'password' => 'LdapSecret123!',
        'attrs' => [
            'displayName' => ['Evan Example'], 'cn' => ['Evan Example'],
            'mail' => ['evan.example@fabrikam.example'], 'userPrincipalName' => ['evan.example@fabrikam.example'],
            'uid' => ['evan'], 'sAMAccountName' => ['evan'], 'entryUUID' => ['uuid-evan-0003'],
            'title' => ['Operations Lead'], 'telephoneNumber' => ['+44 20 7000 0003'],
            'physicalDeliveryOfficeName' => ['Bristol Office'], 'company' => ['Fabrikam Ltd'],
            'memberOf' => ['CN=TinyTickets-Agents,OU=Groups,DC=contoso,DC=example'],
        ],
    ],
    [
        'dn' => 'CN=Sync Sam,OU=People,DC=contoso,DC=example',
        'password' => 'LdapSecret123!',
        'attrs' => [
            'displayName' => ['Sync Sam'], 'cn' => ['Sync Sam'],
            'mail' => ['sync.sam@contoso.example'], 'userPrincipalName' => ['sync.sam@contoso.example'],
            'uid' => ['sync.sam'], 'sAMAccountName' => ['sync.sam'], 'entryUUID' => ['uuid-sync-0005'],
            'title' => ['Documentation Lead'], 'telephoneNumber' => ['+44 20 7000 0005'],
            'physicalDeliveryOfficeName' => ['Leeds Office'], 'company' => ['Contoso Manufacturing'],
            'memberOf' => ['CN=DocReviewers,OU=Groups,DC=contoso,DC=example', 'CN=TinyTickets-Agents,OU=Groups,DC=contoso,DC=example'],
        ],
    ],
    [
        'dn' => 'CN=Cara Contractor,OU=Contractors,DC=contoso,DC=example',
        'password' => 'LdapSecret123!',
        'attrs' => [
            'displayName' => ['Cara Contractor'], 'cn' => ['Cara Contractor'],
            'mail' => ['cara.contractor@contoso.example'], 'userPrincipalName' => ['cara.contractor@contoso.example'],
            'uid' => ['cara'], 'sAMAccountName' => ['cara'], 'entryUUID' => ['uuid-cara-0004'],
            'title' => ['Contractor'], 'company' => ['Contoso Manufacturing'],
            'memberOf' => ['CN=TinyTickets-ChangeManagers,OU=Groups,DC=contoso,DC=example'],
        ],
    ],
];

$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if (!is_resource($server)) {
    fwrite(STDERR, "fake ldap bind failed: {$errstr}\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
$port = (int) substr((string) $name, strrpos((string) $name, ':') + 1);
echo $port . "\n";
fflush(STDOUT);

while (true) {
    $conn = @stream_socket_accept($server, 60);
    if (!is_resource($conn)) {
        continue;
    }
    stream_set_timeout($conn, 5);
    while (true) {
        $message = readTlv($conn);
        if ($message === null || $message['tag'] !== 0x30) {
            break;
        }
        $offset = 0;
        $idTlv = readInnerTlv($message['content'], $offset);
        if ($idTlv === null) {
            break;
        }
        $idRaw = substr($message['content'], 0, $offset);
        $op = readInnerTlv($message['content'], $offset);
        if ($op === null) {
            break;
        }

        if ($op['tag'] === 0x60) {
            $off = 0;
            readInnerTlv($op['content'], $off); // version INTEGER
            $dnTlv = readInnerTlv($op['content'], $off);
            $pwTlv = readInnerTlv($op['content'], $off);
            $bindDn = strtolower((string) ($dnTlv['content'] ?? ''));
            $password = (string) ($pwTlv['content'] ?? '');
            $code = 0;
            if ($bindDn !== '') {
                $fixture = null;
                foreach ($fixtures as $candidate) {
                    if (strtolower($candidate['dn']) === $bindDn) {
                        $fixture = $candidate;
                        break;
                    }
                }
                if ($fixture !== null && $password !== $fixture['password']) {
                    $code = 49;
                }
            }
            $bind = enum($code) . octet('') . octet($code === 49 ? 'Invalid credentials' : '');
            fwrite($conn, tlv(0x30, $idRaw . tlv(0x61, $bind)));
            continue;
        }
        if ($op['tag'] === 0x63) {
            $off = 0;
            $baseTlv = readInnerTlv($op['content'], $off);
            $scopeTlv = readInnerTlv($op['content'], $off);
            $baseDn = (string) ($baseTlv['content'] ?? '');
            $scope = 0;
            if ($scopeTlv !== null && $scopeTlv['content'] !== '') {
                $scope = ord($scopeTlv['content'][0]);
            }
            // skip deref, size, time, typesOnly
            for ($i = 0; $i < 4; $i++) {
                readInnerTlv($op['content'], $off);
            }
            $filterTlv = readInnerTlv($op['content'], $off);
            $filter = $filterTlv !== null ? decodeFilter($filterTlv['tag'], $filterTlv['content']) : '';
            if (str_contains(strtolower($baseDn), 'missing')) {
                $done = enum(32) . octet('') . octet('No such object');
                fwrite($conn, tlv(0x30, $idRaw . tlv(0x65, $done)));
                continue;
            }
            if ($scope === 0 || strcasecmp($filter, '(objectClass=*)') === 0) {
                fwrite($conn, tlv(0x30, $idRaw . encodeEntry($baseDn, [])));
                $done = enum(0) . octet('') . octet('');
                fwrite($conn, tlv(0x30, $idRaw . tlv(0x65, $done)));
                continue;
            }
            // Subtree user search: match fixture users under the base DN.
            preg_match_all('/=([^()]+)/', $filter, $matches);
            $terms = [];
            foreach ($matches[1] as $rawValue) {
                $rawValue = trim($rawValue);
                if ($rawValue === '*' || $rawValue === '') {
                    continue;
                }
                foreach (explode('*', $rawValue) as $part) {
                    $part = strtolower(trim($part));
                    if ($part !== '') {
                        $terms[] = $part;
                    }
                }
            }
            foreach ($fixtures as $fixture) {
                if (!str_ends_with(strtolower($fixture['dn']), strtolower($baseDn))) {
                    continue;
                }
                $haystack = strtolower($fixture['dn']);
                foreach ($fixture['attrs'] as $values) {
                    foreach ((array) $values as $value) {
                        $haystack .= ' ' . strtolower((string) $value);
                    }
                }
                $matched = $terms !== [];
                foreach ($terms as $term) {
                    if (!str_contains($haystack, $term)) {
                        $matched = false;
                        break;
                    }
                }
                if ($matched) {
                    fwrite($conn, tlv(0x30, $idRaw . encodeEntry($fixture['dn'], $fixture['attrs'])));
                }
            }
            $done = enum(0) . octet('') . octet('');
            fwrite($conn, tlv(0x30, $idRaw . tlv(0x65, $done)));
            continue;
        }
        if ($op['tag'] === 0x42) {
            break; // UnbindRequest
        }
    }
    @fclose($conn);
}
