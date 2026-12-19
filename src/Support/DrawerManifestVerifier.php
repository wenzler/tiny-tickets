<?php

declare(strict_types=1);

namespace TinyTickets\Support;

/**
 * Canonical hashing and verification helpers for immutable Doc Drawer
 * revision snapshot manifests and detached ECDSA P-256 signatures.
 */
final class DrawerManifestVerifier
{
    public const SCHEMA = 'tiny-tickets-drawer-manifest-v1';

    /** @param array<string, mixed> $manifest @return array<string, mixed> */
    public static function content(array $manifest): array
    {
        $pdf = is_array($manifest['pdf'] ?? null) ? [
            'filename' => (string) ($manifest['pdf']['filename'] ?? ''),
            'sizeBytes' => max(0, (int) ($manifest['pdf']['sizeBytes'] ?? 0)),
            'sha256' => (string) ($manifest['pdf']['sha256'] ?? ''),
        ] : null;
        $connectors = [];
        foreach (is_array($manifest['connectorSnapshots'] ?? null) ? $manifest['connectorSnapshots'] : [] as $snapshot) {
            if (is_array($snapshot)) {
                $connectors[] = $snapshot;
            }
        }
        return [
            'schema' => self::SCHEMA,
            'revisionHash' => (string) ($manifest['revisionHash'] ?? ''),
            'revisionNumber' => max(1, (int) ($manifest['revisionNumber'] ?? 1)),
            'title' => (string) ($manifest['title'] ?? ''),
            'message' => (string) ($manifest['message'] ?? ''),
            'authorName' => (string) ($manifest['authorName'] ?? ''),
            'revisionCreatedAt' => (string) ($manifest['revisionCreatedAt'] ?? ''),
            'attachments' => self::normalizeAttachments(is_array($manifest['attachments'] ?? null) ? $manifest['attachments'] : []),
            'workflow' => self::normalizeWorkflow(is_array($manifest['workflow'] ?? null) ? $manifest['workflow'] : []),
            'connectorSnapshots' => $connectors,
            'pdf' => $pdf,
        ];
    }

    /** @param array<string, mixed> $manifest */
    public static function hash(array $manifest): string
    {
        return hash('sha256', (string) json_encode(self::content($manifest), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /** @param array<int, array<string, mixed>> $attachments @param array<int, array<string, mixed>> $connectorSnapshots */
    public static function revisionHash(string $title, string $markdown, array $attachments, array $connectorSnapshots = []): string
    {
        $payload = $title . "\n" . $markdown . "\n" . json_encode($attachments, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($connectorSnapshots !== []) {
            $payload .= "\n" . json_encode(array_values($connectorSnapshots), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        return hash('sha256', $payload);
    }

    /** @param array<int, array<string, mixed>> $attachments @return array<int, array<string, mixed>> */
    private static function normalizeAttachments(array $attachments): array
    {
        $rows = [];
        foreach ($attachments as $attachment) {
            if (!is_array($attachment)) {
                continue;
            }
            $rows[] = [
                'filename' => (string) ($attachment['filename'] ?? ''),
                'mime' => (string) ($attachment['mime'] ?? ''),
                'sizeBytes' => max(0, (int) ($attachment['sizeBytes'] ?? 0)),
                'sha256' => (string) ($attachment['sha256'] ?? ''),
            ];
        }
        usort($rows, static fn (array $a, array $b): int => strcmp($a['sha256'], $b['sha256']) ?: strcmp($a['filename'], $b['filename']));
        return $rows;
    }

    /** @param array<int, array<string, mixed>> $workflow @return array<int, array<string, mixed>> */
    private static function normalizeWorkflow(array $workflow): array
    {
        $rows = [];
        foreach ($workflow as $event) {
            if (!is_array($event)) {
                continue;
            }
            $rows[] = [
                'action' => (string) ($event['action'] ?? ''),
                'byName' => (string) ($event['byName'] ?? ''),
                'at' => (string) ($event['at'] ?? ''),
                'note' => (string) ($event['note'] ?? ''),
                'selfApproved' => (bool) ($event['selfApproved'] ?? false),
            ];
        }
        return $rows;
    }

    /**
     * Verify the manifest content hash, revision source hash, PDF bytes and
     * all non-revoked approval/cryptographic signatures.
     *
     * @param array<string, mixed> $manifest
     * @param array<string, mixed>|null $revision
     * @return array<string, mixed>
     */
    public static function verifyRecord(array $manifest, ?array $revision = null, ?string $pdfBytes = null, bool $checkRevision = true): array
    {
        $issues = [];
        $computed = self::hash($manifest);
        $stored = (string) ($manifest['hash'] ?? '');
        $contentValid = $stored !== '' && hash_equals($stored, $computed);
        if (!$contentValid) {
            $issues[] = 'Manifest content hash does not match its immutable content.';
        }
        $revisionValid = true;
        if ($checkRevision) {
            if ($revision === null) {
                $revisionValid = false;
                $issues[] = 'Referenced page revision is missing.';
            } else {
                $revHash = (string) ($revision['hash'] ?? '');
                $recomputed = self::revisionHash(
                    (string) ($revision['title'] ?? ''),
                    (string) ($revision['markdown'] ?? ''),
                    is_array($revision['attachments'] ?? null) ? $revision['attachments'] : [],
                    is_array($revision['connectorSnapshots'] ?? null) ? $revision['connectorSnapshots'] : []
                );
                if ($revHash === '' || !hash_equals($recomputed, $revHash)) {
                    $revisionValid = false;
                    $issues[] = 'Referenced revision source hash does not match its content.';
                }
                if ($revHash === '' || !hash_equals((string) ($manifest['revisionHash'] ?? ''), $revHash)) {
                    $revisionValid = false;
                    $issues[] = 'Manifest revision hash does not match the referenced revision.';
                }
                if ((string) ($manifest['title'] ?? '') !== (string) ($revision['title'] ?? '')
                    || (string) ($manifest['message'] ?? '') !== (string) ($revision['message'] ?? '')
                    || (int) ($manifest['revisionNumber'] ?? 0) !== (int) ($revision['revisionNumber'] ?? 0)
                    || (string) ($manifest['authorName'] ?? '') !== (string) ($revision['authorName'] ?? '')
                    || (string) ($manifest['revisionCreatedAt'] ?? '') !== (string) ($revision['createdAt'] ?? '')) {
                    $revisionValid = false;
                    $issues[] = 'Manifest metadata does not match the referenced revision.';
                }
            }
        }
        $pdfValid = true;
        if (is_array($manifest['pdf'] ?? null)) {
            $expectedHash = (string) ($manifest['pdf']['sha256'] ?? '');
            $expectedSize = (int) ($manifest['pdf']['sizeBytes'] ?? 0);
            if ($pdfBytes === null) {
                $pdfValid = false;
                $issues[] = 'Registered PDF snapshot bytes are missing.';
            } elseif (strlen($pdfBytes) !== $expectedSize || $expectedHash === '' || !hash_equals($expectedHash, hash('sha256', $pdfBytes))) {
                $pdfValid = false;
                $issues[] = 'Registered PDF snapshot hash does not match its bytes.';
            }
        }
        $signatureValid = true;
        $signatures = [];
        $auditCount = 0;
        $cryptoCount = 0;
        $validCryptoCount = 0;
        foreach (is_array($manifest['signatures'] ?? null) ? $manifest['signatures'] : [] as $signature) {
            if (!is_array($signature)) {
                continue;
            }
            $type = (string) ($signature['type'] ?? '');
            $revoked = !empty($signature['revokedAt']);
            $signedHash = (string) ($signature['signedHash'] ?? '');
            $hashMatches = $contentValid && $signedHash !== '' && hash_equals($stored, $signedHash);
            $valid = false;
            if (!$revoked) {
                if ($type === 'audit') {
                    $valid = $hashMatches && (string) ($signature['byName'] ?? '') !== '';
                    $auditCount++;
                } elseif ($type === 'crypto') {
                    $cryptoCount++;
                    $valid = $hashMatches && self::verifyCryptoSignature($stored, (string) ($signature['signatureBase64'] ?? ''), $signature);
                    if ($valid) {
                        $validCryptoCount++;
                    }
                }
                if (!$valid) {
                    $signatureValid = false;
                    $issues[] = sprintf('Signature %s failed verification.', (string) ($signature['id'] ?? 'signature'));
                }
            } elseif ($type === 'audit') {
                $auditCount++;
            } elseif ($type === 'crypto') {
                $cryptoCount++;
            }
            $signatures[] = [
                'id' => $signature['id'] ?? null,
                'type' => $type,
                'byId' => $signature['byId'] ?? null,
                'byName' => $signature['byName'] ?? null,
                'role' => $signature['role'] ?? null,
                'at' => $signature['at'] ?? null,
                'algorithm' => $signature['algorithm'] ?? null,
                'keyLabel' => $signature['keyLabel'] ?? null,
                'keyFingerprint' => $signature['keyFingerprint'] ?? null,
                'signedHash' => $signedHash,
                'valid' => $valid,
                'revoked' => $revoked,
                'revokedAt' => $signature['revokedAt'] ?? null,
                'revokedByName' => $signature['revokedByName'] ?? null,
                'revokeReason' => $signature['revokeReason'] ?? null,
            ];
        }
        $integrityValid = $contentValid && $revisionValid && $pdfValid && $signatureValid;
        $revokedManifest = !empty($manifest['revokedAt']);
        $status = $revokedManifest ? 'revoked' : ((string) ($revision['status'] ?? '') === 'superseded' ? 'superseded' : 'active');
        return [
            'valid' => $integrityValid && !$revokedManifest,
            'integrityValid' => $integrityValid,
            'contentValid' => $contentValid,
            'revisionValid' => $revisionValid,
            'pdfValid' => $pdfValid,
            'signatureValid' => $signatureValid,
            'status' => $status,
            'active' => $status === 'active',
            'revokedAt' => $manifest['revokedAt'] ?? null,
            'revokeReason' => $manifest['revokeReason'] ?? null,
            'computedHash' => $computed,
            'auditSignatureCount' => $auditCount,
            'cryptoSignatureCount' => $cryptoCount,
            'validCryptoSignatureCount' => $validCryptoCount,
            'signatures' => $signatures,
            'issues' => $issues,
        ];
    }

    /** @param array<string, mixed> $bundle @return array<string, mixed> */
    public static function verifyBundle(array $bundle, ?string $pdfBytes = null): array
    {
        $manifest = is_array($bundle['manifest'] ?? null) ? $bundle['manifest'] : [];
        $revision = is_array($bundle['revision'] ?? null) ? $bundle['revision'] : null;
        $result = self::verifyRecord($manifest, $revision, $pdfBytes, true);
        if (!empty($bundle['pdfBase64']) && is_string($bundle['pdfBase64']) && $pdfBytes === null) {
            $decoded = base64_decode($bundle['pdfBase64'], true);
            if (is_string($decoded)) {
                $result = self::verifyRecord($manifest, $revision, $decoded, true);
            }
        }
        $result['schema'] = $bundle['schema'] ?? null;
        return $result;
    }

    /** @param array<string, mixed> $signature */
    public static function verifyCryptoSignature(string $hash, string $signatureBase64, array $signature): bool
    {
        if (($signature['algorithm'] ?? '') !== 'ES256' || preg_match('/^[a-f0-9]{64}$/', $hash) !== 1) {
            return false;
        }
        $raw = base64_decode($signatureBase64, true);
        if ($raw === false || $raw === '') {
            return false;
        }
        $der = strlen($raw) === 64 ? self::ecdsaRawToDer($raw) : $raw;
        if ($der === null) {
            return false;
        }
        $pem = self::publicKeyPemFromInput($signature);
        if ($pem === null) {
            return false;
        }
        $key = @openssl_pkey_get_public($pem);
        if ($key === false) {
            return false;
        }
        return openssl_verify($hash, $der, $key, OPENSSL_ALGO_SHA256) === 1;
    }

    /** @param array<string, mixed> $input */
    public static function publicKeyPemFromInput(array $input): ?string
    {
        if (is_string($input['publicKeyPem'] ?? null) && trim($input['publicKeyPem']) !== '') {
            $pem = trim(str_replace(['\\n', "\r\n"], ["\n", "\n"], $input['publicKeyPem']));
            return @openssl_pkey_get_public($pem) !== false ? $pem . (str_ends_with($pem, "\n") ? '' : "\n") : null;
        }
        if (is_array($input['publicKeyJwk'] ?? null)) {
            return self::jwkToPem($input['publicKeyJwk']);
        }
        return null;
    }

    /** @param array<string, mixed> $jwk */
    public static function jwkToPem(array $jwk): ?string
    {
        if (($jwk['kty'] ?? '') !== 'EC' || ($jwk['crv'] ?? '') !== 'P-256') {
            return null;
        }
        $x = self::base64UrlDecode((string) ($jwk['x'] ?? ''));
        $y = self::base64UrlDecode((string) ($jwk['y'] ?? ''));
        if ($x === null || $y === null || strlen($x) !== 32 || strlen($y) !== 32) {
            return null;
        }
        $alg = self::derTag(0x30, hex2bin('06072A8648CE3D0201') . hex2bin('06082A8648CE3D030107'));
        $bitString = self::derTag(0x03, "\x00\x04" . $x . $y);
        $spki = self::derTag(0x30, $alg . $bitString);
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split(base64_encode($spki), 64, "\n") . "-----END PUBLIC KEY-----\n";
        return @openssl_pkey_get_public($pem) !== false ? $pem : null;
    }

    /** @param array<string, mixed> $input */
    public static function keyFingerprintFromInput(array $input): ?string
    {
        $pem = self::publicKeyPemFromInput($input);
        if ($pem === null) {
            return null;
        }
        $key = @openssl_pkey_get_public($pem);
        $details = $key !== false ? openssl_pkey_get_details($key) : false;
        if (is_array($details) && isset($details['ec']['x'], $details['ec']['y'])) {
            return hash('sha256', (string) $details['ec']['x'] . (string) $details['ec']['y']);
        }
        return hash('sha256', preg_replace('/\s+/', '', $pem) ?? $pem);
    }

    private static function base64UrlDecode(string $value): ?string
    {
        if ($value === '') {
            return null;
        }
        $decoded = base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
        return $decoded === false ? null : $decoded;
    }

    private static function ecdsaRawToDer(string $raw): ?string
    {
        if (strlen($raw) !== 64) {
            return null;
        }
        $r = ltrim(substr($raw, 0, 32), "\x00");
        $s = ltrim(substr($raw, 32, 32), "\x00");
        if ($r === '') {
            $r = "\x00";
        }
        if ($s === '') {
            $s = "\x00";
        }
        if ((ord($r[0]) & 0x80) !== 0) {
            $r = "\x00" . $r;
        }
        if ((ord($s[0]) & 0x80) !== 0) {
            $s = "\x00" . $s;
        }
        return self::derTag(0x30, self::derTag(0x02, $r) . self::derTag(0x02, $s));
    }

    private static function derTag(int $tag, string $value): string
    {
        $length = strlen($value);
        if ($length < 0x80) {
            return chr($tag) . chr($length) . $value;
        }
        $lengthBytes = ltrim(pack('N', $length), "\x00");
        return chr($tag) . chr(0x80 | strlen($lengthBytes)) . $lengthBytes . $value;
    }
}
