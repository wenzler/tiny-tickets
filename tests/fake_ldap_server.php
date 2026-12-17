<?php

declare(strict_types=1);

/**
 * Tiny fake LDAP server used only by tests/run.php to exercise the LDAP client
 * and directory-presence verification without an external directory server.
 * Usage: php tests/fake_ldap_server.php  -> prints the chosen port on stdout.
 * Supports simple bind, base-object entry existence (returns noSuchObject for
 * DNs containing "missing"), and exits when terminated.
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
        $idValue = 0;
        $idContent = $idTlv['content'];
        for ($i = 0; $i < strlen($idContent); $i++) {
            $idValue = ($idValue << 8) | ord($idContent[$i]);
        }

        if ($op['tag'] === 0x60) {
            // BindResponse: success
            $bind = enum(0) . octet('') . octet('');
            fwrite($conn, tlv(0x30, $idRaw . tlv(0x61, $bind)));
            continue;
        }
        if ($op['tag'] === 0x63) {
            $off = 0;
            $baseTlv = readInnerTlv($op['content'], $off);
            $baseDn = $baseTlv ? $baseTlv['content'] : '';
            if (str_contains(strtolower($baseDn), 'missing')) {
                $done = enum(32) . octet('') . octet('No such object');
                fwrite($conn, tlv(0x30, $idRaw . tlv(0x65, $done)));
            } else {
                // SearchResultEntry with the requested base DN and no attrs.
                $entry = octet($baseDn) . tlv(0x30, '');
                fwrite($conn, tlv(0x30, $idRaw . tlv(0x64, $entry)));
                $done = enum(0) . octet('') . octet('');
                fwrite($conn, tlv(0x30, $idRaw . tlv(0x65, $done)));
            }
            continue;
        }
        if ($op['tag'] === 0x42) {
            break; // UnbindRequest
        }
    }
    @fclose($conn);
}
