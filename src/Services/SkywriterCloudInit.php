<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Dto\SkywriterGuestImageDTO;
use TinyTickets\Support\ItsmConfig;

/**
 * First-boot cloud-init metadata contract for Skywriter guests.
 *
 * Core only validates and stores non-secret seed metadata (public SSH keys,
 * safe network config, hashed console password hash, hostname and unique
 * instance/seed ids). It never stores plaintext passwords, private keys,
 * tenant tokens or generated seed file contents; the host agent renders and
 * attaches the per-VM NoCloud seed at provisioning time.
 */
final class SkywriterCloudInit
{
    public const KEY_TYPES = [
        'ssh-ed25519', 'ssh-rsa', 'ecdsa-sha2-nistp256', 'ecdsa-sha2-nistp384',
        'ecdsa-sha2-nistp521', 'sk-ssh-ed25519@openssh.com', 'sk-ecdsa-sha2-nistp256@openssh.com',
    ];

    /** @param array<string, mixed> $input @param array<string, mixed> $errors @return array<string, mixed> */
    public static function normalizeOptions(array $input, ItsmConfig $config, array &$errors, string $fieldPrefix = ''): array
    {
        $sky = $config->get('skywriter', []);
        $limits = is_array($sky['guestImageLimits'] ?? null) ? $sky['guestImageLimits'] : [];
        $maxKeys = max(1, min(64, (int) ($limits['maxSshAuthorizedKeys'] ?? 16)));
        $maxKeyLen = max(256, min(8192, (int) ($limits['maxSshKeyLength'] ?? 2048)));
        $maxNet = max(256, min(65536, (int) ($limits['maxNetworkConfigBytes'] ?? 4096)));
        $maxPw = max(16, min(512, (int) ($limits['maxConsolePasswordLength'] ?? 128)));

        self::rejectSecretFields($input, $errors, $fieldPrefix . 'cloudInit');

        $hostname = strtolower(trim((string) ($input['hostname'] ?? '')));
        if ($hostname !== '' && (strlen($hostname) > 253 || preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?(?:\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*$/', $hostname) !== 1)) {
            $errors[$fieldPrefix . 'hostname'] = 'Enter a valid DNS hostname of 253 characters or fewer.';
            $hostname = '';
        }

        $rawKeys = $input['sshAuthorizedKeys'] ?? [];
        if (is_string($rawKeys)) {
            $rawKeys = preg_split('/\r?\n/', trim($rawKeys)) ?: [];
        }
        if (!is_array($rawKeys)) {
            $errors[$fieldPrefix . 'sshAuthorizedKeys'] = 'Provide a list of SSH public keys.';
            $rawKeys = [];
        }
        $keys = [];
        foreach ($rawKeys as $rawKey) {
            if (!is_scalar($rawKey)) {
                $errors[$fieldPrefix . 'sshAuthorizedKeys'] = 'Each SSH public key must be text.';
                break;
            }
            $key = trim((string) $rawKey);
            if ($key === '') continue;
            if (preg_match('/PRIVATE KEY|BEGIN [A-Z ]*KEY/i', $key) === 1) {
                $errors[$fieldPrefix . 'sshAuthorizedKeys'] = 'Private keys are not accepted; provide SSH public keys only.';
                break;
            }
            if (strlen($key) > $maxKeyLen || preg_match('/[\x00-\x1F\x7F]/', $key) === 1) {
                $errors[$fieldPrefix . 'sshAuthorizedKeys'] = 'SSH public key must be a single line of at most ' . $maxKeyLen . ' characters.';
                break;
            }
            $parts = preg_split('/\s+/', $key, 3) ?: [];
            $type = (string) ($parts[0] ?? '');
            $blob = (string) ($parts[1] ?? '');
            $comment = (string) ($parts[2] ?? '');
            if (!in_array($type, self::KEY_TYPES, true) || $blob === '' || preg_match('/^[A-Za-z0-9+\/=]+$/', $blob) !== 1) {
                $errors[$fieldPrefix . 'sshAuthorizedKeys'] = 'Enter a valid OpenSSH public key line (for example ssh-ed25519 AAAA...).';
                break;
            }
            if ($comment !== '' && (strlen($comment) > 160 || preg_match('/[\x00-\x1F\x7F]/', $comment) === 1)) {
                $errors[$fieldPrefix . 'sshAuthorizedKeys'] = 'SSH public key comments must be 160 characters or fewer on one line.';
                break;
            }
            if (!in_array($key, $keys, true)) $keys[] = $key;
        }
        if (count($keys) > $maxKeys) {
            $errors[$fieldPrefix . 'sshAuthorizedKeys'] = 'At most ' . $maxKeys . ' SSH public keys are allowed.';
        }

        $consoleHash = trim((string) ($input['consolePasswordHash'] ?? ''));
        $consolePassword = $input['consolePassword'] ?? null;
        if (is_string($consolePassword) && $consolePassword !== '') {
            if ($consoleHash !== '') {
                $errors[$fieldPrefix . 'consolePassword'] = 'Provide either a console password or an existing hash, not both.';
            } elseif (strlen($consolePassword) < 8 || strlen($consolePassword) > $maxPw || preg_match('/[\x00-\x1F\x7F]/', $consolePassword) === 1) {
                $errors[$fieldPrefix . 'consolePassword'] = 'Console password must be between 8 and ' . $maxPw . ' single-line characters.';
            } else {
                $consoleHash = self::hashPassword($consolePassword);
                if ($consoleHash === '') $errors[$fieldPrefix . 'consolePassword'] = 'Unable to hash the console password.';
            }
        } elseif ($consolePassword !== null && !is_string($consolePassword)) {
            $errors[$fieldPrefix . 'consolePassword'] = 'Console password must be text.';
        }
        if ($consoleHash !== '' && (strlen($consoleHash) > 255 || preg_match('/^\$(?:6|5|y|2[abxy])\$[A-Za-z0-9.\/$=]{8,}$/', $consoleHash) !== 1)) {
            $errors[$fieldPrefix . 'consolePasswordHash'] = 'Provide a valid hashed console password (crypt/yescrypt/bcrypt format), never a plaintext password.';
            $consoleHash = '';
        }

        $networkConfig = $input['networkConfig'] ?? null;
        if (is_array($networkConfig)) {
            self::rejectSecretFields($networkConfig, $errors, $fieldPrefix . 'networkConfig');
            $encoded = json_encode($networkConfig, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (!is_string($encoded) || strlen($encoded) > $maxNet) {
                $errors[$fieldPrefix . 'networkConfig'] = 'Network configuration must be at most ' . $maxNet . ' bytes.';
                $networkConfig = null;
            }
        } elseif (is_string($networkConfig)) {
            $networkConfig = trim($networkConfig);
            if ($networkConfig !== '') {
                if (strlen($networkConfig) > $maxNet || preg_match('/PRIVATE KEY|BEGIN [A-Z ]*KEY/i', $networkConfig) === 1 || preg_match('/[\x00\x08\x0B\x0C\x0E-\x1F]/', $networkConfig) === 1) {
                    $errors[$fieldPrefix . 'networkConfig'] = 'Network configuration must be safe YAML/JSON of at most ' . $maxNet . ' bytes without secrets.';
                    $networkConfig = null;
                } elseif (preg_match('/(?:^|[\s,{])["\']?(?:password|passwd|token|secret|privateKey|apiKey)["\']?\s*[:=]/im', $networkConfig) === 1) {
                    $errors[$fieldPrefix . 'networkConfig'] = 'Network configuration must not contain secret fields.';
                    $networkConfig = null;
                }
            } else {
                $networkConfig = null;
            }
        } elseif ($networkConfig !== null) {
            $errors[$fieldPrefix . 'networkConfig'] = 'Network configuration must be an object or YAML text.';
            $networkConfig = null;
        }

        $provisioningMode = strtolower(trim((string) ($input['provisioningMode'] ?? 'cloud_init'))) ?: 'cloud_init';
        $allowed = [];
        foreach (($sky['guestImageProvisioningModes'] ?? []) as $row) {
            $id = is_array($row) ? (string) ($row['id'] ?? '') : (string) $row;
            if ($id !== '') $allowed[] = $id;
        }
        if ($allowed === []) $allowed = SkywriterGuestImageDTO::PROVISIONING_MODES;
        if (!in_array($provisioningMode, $allowed, true)) {
            $errors[$fieldPrefix . 'provisioningMode'] = 'Select a supported provisioning mode.';
            $provisioningMode = 'cloud_init';
        }
        $enableSerial = ($input['enableSerialConsole'] ?? true) !== false;

        return [
            'hostname' => $hostname,
            'sshAuthorizedKeys' => array_values($keys),
            'networkConfig' => $networkConfig,
            'consolePasswordHash' => $consoleHash,
            'enableSerialConsole' => $enableSerial,
            'provisioningMode' => $provisioningMode,
        ];
    }

    /** @param array<string, mixed> $input @param array<string, mixed> $errors */
    private static function rejectSecretFields(array $input, array &$errors, string $field, int $depth = 0): void
    {
        if ($depth > 5) {
            $errors[$field] = 'Cloud-init metadata is too deeply nested.';
            return;
        }
        foreach ($input as $key => $value) {
            $name = (string) $key;
            if (preg_match('/(?:private.?key|secret|passwd|password|token|credential|api.?key|access.?key|passphrase)/i', $name) === 1
                && !in_array($name, ['consolePassword', 'consolePasswordHash'], true)) {
                $errors[$field] = 'Secret fields are not accepted in cloud-init metadata (use SSH public keys and optional hashed console password only).';
                return;
            }
            if (is_array($value)) {
                self::rejectSecretFields($value, $errors, $field, $depth + 1);
                if (isset($errors[$field])) return;
            } elseif (is_string($value) && preg_match('/-----BEGIN [A-Z ]*PRIVATE KEY-----/', $value) === 1) {
                $errors[$field] = 'Private key material is not accepted in cloud-init metadata.';
                return;
            }
        }
    }

    public static function hashPassword(string $password): string
    {
        if (function_exists('crypt')) {
            $salt = '$6$rounds=5000$' . substr(bin2hex(random_bytes(8)), 0, 16) . '$';
            $hash = @crypt($password, $salt);
            if (is_string($hash) && str_starts_with($hash, '$6$')) return $hash;
        }
        $hash = password_hash($password, PASSWORD_BCRYPT);
        return is_string($hash) ? $hash : '';
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public static function buildProfile(array $options, string $tenantId, string $vmId, string $vmName, ?SkywriterGuestImageDTO $image): array
    {
        $hostname = trim((string) ($options['hostname'] ?? ''));
        if ($hostname === '') {
            $hostname = strtolower(trim((string) preg_replace('/[^A-Za-z0-9.-]+/', '-', $vmName), '-.'));
            if ($hostname === '' || strlen($hostname) > 63) $hostname = 'sw-' . substr(hash('sha256', $vmName), 0, 12);
        }
        $instanceId = 'iid-' . substr(hash('sha256', $tenantId . '|' . $vmId . '|' . $hostname), 0, 32);
        $seedId = 'swseed_' . substr(hash('sha256', 'seed|' . $tenantId . '|' . $vmId . '|' . $instanceId), 0, 24);
        $defaultUser = trim((string) ($options['defaultUser'] ?? $image?->defaultUser ?? ''));
        if ($defaultUser === '' && $image !== null) {
            $defaultUser = match ($image->distro) {
                'ubuntu' => 'ubuntu',
                'debian' => 'debian',
                'rocky' => 'rocky',
                'alma' => 'almalinux',
                'rhel' => 'cloud-user',
                'fedora' => 'fedora',
                'opensuse' => 'opensuse',
                default => 'debian',
            };
        }
        if ($defaultUser === '' || preg_match('/^[a-z_][a-z0-9_-]{0,31}$/', $defaultUser) !== 1) $defaultUser = 'debian';
        $hash = trim((string) ($options['consolePasswordHash'] ?? ''));
        return [
            'seedMode' => 'nocloud',
            'provisioningMode' => (string) ($options['provisioningMode'] ?? 'cloud_init'),
            'instanceId' => $instanceId,
            'seedId' => $seedId,
            'hostname' => $hostname,
            'defaultUser' => $defaultUser,
            'sshAuthorizedKeys' => array_values(is_array($options['sshAuthorizedKeys'] ?? null) ? $options['sshAuthorizedKeys'] : []),
            'networkConfig' => $options['networkConfig'] ?? null,
            'consolePasswordHash' => $hash,
            'consolePasswordConfigured' => $hash !== '',
            'enableSerialConsole' => ($options['enableSerialConsole'] ?? true) !== false,
            'guestImageId' => $image?->id,
        ];
    }

    /** @param array<string, mixed> $profile @return array<string, mixed> */
    public static function publicView(array $profile): array
    {
        if ($profile === []) return [];
        $view = $profile;
        $view['consolePasswordConfigured'] = trim((string) ($view['consolePasswordHash'] ?? '')) !== '';
        unset($view['consolePasswordHash']);
        return $view;
    }

    /**
     * Deterministic NoCloud seed files for preview/tests. Core never persists
     * these files; the host agent renders them with 0600/0700 permissions.
     *
     * @param array<string, mixed> $profile
     * @return array<string, string>
     */
    public static function seedFiles(array $profile, ?SkywriterGuestImageDTO $image = null): array
    {
        $instanceId = preg_replace('/[^A-Za-z0-9._:-]/', '', (string) ($profile['instanceId'] ?? '')) ?: 'iid-unknown';
        $hostname = preg_replace('/[^a-z0-9.-]/', '', strtolower((string) ($profile['hostname'] ?? ''))) ?: 'skywriter-vm';
        $meta = "instance-id: " . $instanceId . "\n"
            . "local-hostname: " . $hostname . "\n";
        $userLines = [
            '#cloud-config',
            'hostname: ' . self::yamlScalar((string) ($profile['hostname'] ?? '')),
            'preserve_hostname: false',
            'disable_root: true',
            'ssh_pwauth: ' . (!empty($profile['consolePasswordHash']) ? 'true' : 'false'),
            'users:',
            '  - name: ' . self::yamlScalar((string) ($profile['defaultUser'] ?? 'debian')),
            '    gecos: Skywriter guest',
            '    shell: /bin/bash',
        ];
        $hash = trim((string) ($profile['consolePasswordHash'] ?? ''));
        $userLines[] = '    lock_passwd: ' . ($hash !== '' ? 'false' : 'true');
        if ($hash !== '') $userLines[] = '    passwd: ' . self::yamlScalar($hash);
        $keys = is_array($profile['sshAuthorizedKeys'] ?? null) ? $profile['sshAuthorizedKeys'] : [];
        if ($keys !== []) {
            $userLines[] = '    ssh_authorized_keys:';
            foreach ($keys as $key) $userLines[] = '      - ' . self::yamlScalar((string) $key);
        }
        if (($profile['enableSerialConsole'] ?? true) === true) {
            $userLines[] = 'runcmd:';
            $userLines[] = '  - [systemctl, enable, --now, serial-getty@ttyS0.service]';
        }
        $network = $profile['networkConfig'] ?? null;
        if (is_array($network)) {
            $networkText = json_encode($network, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT) ?: '{}\n';
        } elseif (is_string($network) && trim($network) !== '') {
            $networkText = trim($network) . "\n";
        } else {
            $networkText = "version: 2\nethernets: {}\n";
        }
        return [
            'meta-data' => $meta,
            'user-data' => implode("\n", $userLines) . "\n",
            'network-config' => $networkText,
        ];
    }

    private static function yamlScalar(string $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '""';
    }
}
