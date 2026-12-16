<?php

declare(strict_types=1);

namespace TinyTickets\CiDiscovery;

use RuntimeException;

/**
 * CI discovery / autoregistration runner used by bin/ci-discovery.
 *
 * It accepts inventory context (IP ranges, location, owner, tenant hints,
 * arbitrary key=value parameters), obtains full CI JSON definitions either
 * from a plugin command or stdin/JSON input, and POSTs/PATCHes them to the
 * Tiny Tickets assets API using a scoped API token.
 */
final class DiscoveryRunner
{
    private const DEFAULT_ASSET_KEYS = [
        'name', 'type', 'description', 'lifecycleStatus', 'criticality', 'environment',
        'ownerId', 'supportGroupId', 'location', 'serviceHours', 'availabilityTarget',
        'vendor', 'version', 'licenseType', 'licenseExpiry',
        'hostname', 'ipAddress', 'operatingSystem', 'model', 'serialNumber', 'assetTag',
        'goLiveDate', 'endOfSupportDate', 'reviewDate', 'notes',
    ];

    /** @param array<string, mixed> $options */
    public function __construct(
        private readonly array $options,
        private readonly string $apiUrl,
        private readonly string $token,
        private readonly bool $logToStderr = true,
    ) {
    }

    /**
     * Build the context passed to discovery plugins.
     *
     * @return array<string, mixed>
     */
    public function context(): array
    {
        $defaults = [];
        foreach (self::DEFAULT_ASSET_KEYS as $key) {
            if (isset($this->options['defaults'][$key]) && $this->options['defaults'][$key] !== '') {
                $defaults[$key] = $this->options['defaults'][$key];
            }
        }
        if (!isset($defaults['location']) && isset($this->options['location']) && $this->options['location'] !== '') {
            $defaults['location'] = $this->options['location'];
        }
        if (!isset($defaults['ownerId']) && isset($this->options['ownerId']) && $this->options['ownerId'] !== '') {
            $defaults['ownerId'] = $this->options['ownerId'];
        }
        return [
            'action' => 'discover',
            'tenant' => $this->options['tenant'] ?? null,
            'ipRanges' => $this->ipRanges(),
            'location' => $this->options['location'] ?? null,
            'owner' => $this->options['owner'] ?? null,
            'defaults' => $defaults,
            'params' => $this->options['params'] ?? [],
            'generatedAt' => gmdate('c'),
        ];
    }

    /**
     * Collect CI definitions from JSON input, plugin output or single-host flags.
     *
     * @param array<string, mixed> $context optionally refreshed context (with tenant)
     * @return array<int, array<string, mixed>>
     */
    public function collect(array $context): array
    {
        if (!empty($this->options['input'])) {
            $source = (string) $this->options['input'];
            $raw = $source === '-' ? stream_get_contents(STDIN) : @file_get_contents($source);
            if ($raw === false) {
                throw new RuntimeException('Unable to read CI JSON input: ' . $source);
            }
            $decoded = json_decode($raw, true);
            if (!is_array($decoded)) {
                throw new RuntimeException('CI JSON input is not valid JSON.');
            }
            $items = $this->extractItems($decoded);
        } elseif (!empty($this->options['plugin'])) {
            $items = $this->runPlugin($context);
        } else {
            $ci = [];
            $hostname = trim((string) ($this->options['hostname'] ?? ''));
            $ip = trim((string) ($this->options['ip'] ?? ''));
            $name = trim((string) ($this->options['name'] ?? ''));
            if ($hostname !== '') {
                $ci['hostname'] = $hostname;
            }
            if ($ip !== '') {
                $ci['ipAddress'] = $ip;
            }
            if ($name !== '') {
                $ci['name'] = $name;
            }
            if ($ci === [] && empty($this->options['defaults'])) {
                throw new RuntimeException('Provide --input JSON, --plugin COMMAND, or single-host flags such as --hostname/--ip-address/--name.');
            }
            $items = [$ci];
        }

        $defaults = is_array($context['defaults'] ?? null) ? $context['defaults'] : [];
        $out = [];
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $ci = array_merge($defaults, array_filter($item, static fn ($v): bool => $v !== null && $v !== ''));
            if (!isset($ci['type']) || !is_string($ci['type']) || $ci['type'] === '') {
                $ci['type'] = 'server';
            }
            if (!isset($ci['name']) || !is_string($ci['name']) || trim($ci['name']) === '') {
                $ci['name'] = (string) ($ci['hostname'] ?? $ci['ipAddress'] ?? '');
            }
            if (trim((string) ($ci['name'] ?? '')) === '') {
                throw new RuntimeException('A discovered CI is missing a name/hostname/IP address.');
            }
            $out[] = $ci;
        }
        if ($out === []) {
            throw new RuntimeException('Discovery returned no CI JSON definitions.');
        }
        return $out;
    }

    /**
     * Send CI definitions to core. With --update each definition is matched to
     * an existing CI by assetTag, hostname, IP address or name and PATCHed;
     * otherwise a new CI is registered.
     *
     * @param array<int, array<string, mixed>> $definitions
     * @return array<int, array<string, mixed>>
     */
    public function submit(array $definitions): array
    {
        $update = !empty($this->options['update']);
        $existing = [];
        if ($update) {
            $existing = $this->request('GET', '/assets');
            $existing = is_array($existing['rows'] ?? null) ? $existing['rows'] : [];
        }
        $results = [];
        foreach ($definitions as $definition) {
            $payload = $definition;
            try {
                if ($update) {
                    $match = $this->findMatch($payload, $existing);
                    if ($match !== null) {
                        $response = $this->request('PATCH', '/assets/' . rawurlencode((string) $match['id']), $payload);
                        $asset = is_array($response['data'] ?? null) ? $response['data'] : [];
                        $results[] = ['status' => 'updated', 'name' => $payload['name'] ?? '', 'id' => $asset['id'] ?? null, 'ciNumber' => $asset['ciNumber'] ?? null];
                        continue;
                    }
                }
                $response = $this->request('POST', '/assets', $payload, [201]);
                $asset = is_array($response['data'] ?? null) ? $response['data'] : [];
                $results[] = ['status' => 'created', 'name' => $payload['name'] ?? '', 'id' => $asset['id'] ?? null, 'ciNumber' => $asset['ciNumber'] ?? null];
            } catch (\Throwable $e) {
                $results[] = ['status' => 'failed', 'name' => $payload['name'] ?? '', 'error' => $e->getMessage()];
                $this->log('CI ' . ($payload['name'] ?? '?') . ' failed: ' . $e->getMessage());
            }
        }
        return $results;
    }

    /** @return array<string, mixed> */
    public function fetchAuthContext(): array
    {
        return $this->request('GET', '/auth/context');
    }

    /** @return string[] */
    private function ipRanges(): array
    {
        $raw = $this->options['ipRanges'] ?? [];
        if (is_string($raw)) {
            $raw = preg_split('/[\s,]+/', $raw) ?: [];
        }
        return array_values(array_filter(array_map('trim', is_array($raw) ? $raw : []), static fn (string $v): bool => $v !== ''));
    }

    /** @return array<int, mixed> */
    private function extractItems(array $decoded): array
    {
        if (array_is_list($decoded)) {
            return $decoded;
        }
        foreach (['items', 'cis', 'ci'] as $key) {
            if (isset($decoded[$key]) && is_array($decoded[$key])) {
                $value = $decoded[$key];
                return array_is_list($value) ? $value : [$value];
            }
        }
        return [$decoded];
    }

    /**
     * @param array<string, mixed> $context
     * @return array<int, array<string, mixed>>
     */
    private function runPlugin(array $context): array
    {
        $command = (string) $this->options['plugin'];
        foreach ((array) ($this->options['pluginArgs'] ?? []) as $arg) {
            $command .= ' ' . escapeshellarg((string) $arg);
        }
        $timeout = max(1, (int) ($this->options['pluginTimeout'] ?? 3600));
        $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $process = @proc_open($command, $descriptors, $pipes);
        if (!is_resource($process)) {
            throw new RuntimeException('Unable to start discovery plugin command.');
        }
        fwrite($pipes[0], json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);
        $stdout = '';
        $stderr = '';
        $start = microtime(true);
        $timedOut = false;
        while (true) {
            $status = proc_get_status($process);
            $stdout .= (string) stream_get_contents($pipes[1]);
            $stderr .= (string) stream_get_contents($pipes[2]);
            if (!$status['running']) {
                break;
            }
            if (microtime(true) - $start > $timeout) {
                $timedOut = true;
                proc_terminate($process, 9);
                break;
            }
            usleep(50_000);
        }
        $stdout .= (string) stream_get_contents($pipes[1]);
        $stderr .= (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($process);
        if ($timedOut) {
            throw new RuntimeException('Discovery plugin timed out after ' . $timeout . ' seconds.');
        }
        if ($stderr !== '') {
            $this->log(trim($stderr));
        }
        if ($exit !== 0) {
            throw new RuntimeException('Discovery plugin exited with code ' . $exit . '.');
        }
        $decoded = json_decode(trim($stdout), true);
        if (!is_array($decoded)) {
            throw new RuntimeException('Discovery plugin did not return valid JSON.');
        }
        return $this->extractItems($decoded);
    }

    /** @param array<string, mixed> $payload @param array<int, array<string, mixed>> $existing */
    private function findMatch(array $payload, array $existing): ?array
    {
        $tag = trim((string) ($payload['assetTag'] ?? ''));
        $hostname = strtolower(trim((string) ($payload['hostname'] ?? '')));
        $ip = trim((string) ($payload['ipAddress'] ?? ''));
        $name = strtolower(trim((string) ($payload['name'] ?? '')));
        foreach ($existing as $row) {
            if (!is_array($row)) {
                continue;
            }
            if ($tag !== '' && strcasecmp(trim((string) ($row['assetTag'] ?? '')), $tag) === 0) {
                return $row;
            }
            if ($hostname !== '' && strtolower(trim((string) ($row['hostname'] ?? ''))) === $hostname) {
                return $row;
            }
            if ($ip !== '' && trim((string) ($row['ipAddress'] ?? '')) === $ip) {
                return $row;
            }
            if ($name !== '' && strtolower(trim((string) ($row['name'] ?? ''))) === $name) {
                return $row;
            }
        }
        return null;
    }

    /**
     * @param array<string, mixed>|null $body
     * @param int[] $expectedStatuses
     * @return array<string, mixed>
     */
    private function request(string $method, string $path, ?array $body = null, array $expectedStatuses = [200]): array
    {
        $url = rtrim($this->apiUrl, '/') . $path;
        $headers = [
            'Accept: application/json',
            'Authorization: Bearer ' . $this->token,
            'User-Agent: TinyTickets-CiDiscovery/1.0',
        ];
        $content = null;
        if ($body !== null) {
            $content = json_encode($body, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            $headers[] = 'Content-Type: application/json';
        }
        $http = [
            'method' => $method,
            'header' => implode("\r\n", $headers),
            'ignore_errors' => true,
            'timeout' => 30,
        ];
        if ($content !== null) {
            $http['content'] = $content;
        }
        $context = stream_context_create([
            'http' => $http,
            'ssl' => ['verify_peer' => true, 'verify_peer_name' => true],
        ]);
        $response = @file_get_contents($url, false, $context);
        $responseHeaders = $http_response_header ?? [];
        $status = 0;
        foreach ($responseHeaders as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $header, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        $decoded = json_decode((string) $response, true);
        if ($status === 0 || $status >= 400 || !is_array($decoded)) {
            $message = is_array($decoded) && isset($decoded['error']['message']) ? (string) $decoded['error']['message'] : 'API request failed (HTTP ' . $status . ').';
            $details = is_array($decoded['error']['details']['fields'] ?? null) ? ' ' . json_encode($decoded['error']['details']['fields']) : '';
            throw new RuntimeException($message . $details . ' [HTTP ' . $status . ']');
        }
        return $decoded;
    }

    private function log(string $message): void
    {
        if ($this->logToStderr && defined('STDERR')) {
            @fwrite(STDERR, $message . "\n");
        }
    }
}
