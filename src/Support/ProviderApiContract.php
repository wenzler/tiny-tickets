<?php

declare(strict_types=1);

namespace TinyTickets\Support;

use TinyTickets\Core\HttpException;
use TinyTickets\Core\Request;

/**
 * Installation-to-installation provider API v1 negotiation contract.
 *
 * Canonical paths live under /api/provider/{version}/{provider}/... and use
 * the vendor media type application/vnd.tiny-tickets.provider.v1+json. The
 * path version, version header, query/body apiVersion and Accept media type
 * are checked consistently; legacy /api/apps and portal aliases remain v1
 * compatibility routes.
 */
final class ProviderApiContract
{
    public const VERSION = 'v1';
    public const SUPPORTED_VERSIONS = ['v1'];
    public const MEDIA_TYPE = 'application/vnd.tiny-tickets.provider.v1+json';
    public const HEADER = 'X-Tiny-Tickets-Provider-API';
    public const INSTALL_ID_HEADER = 'X-Federation-Install-Id';
    public const PEER_ID_HEADER = 'X-Federation-Peer-Id';
    public const PATH_PREFIX = '/api/provider';

    /** @param array<string,mixed> $config */
    public static function fromConfig(array $config): array
    {
        $federation = is_array($config['federation'] ?? null) ? $config['federation'] : [];
        $supported = [];
        foreach (($federation['supportedApiVersions'] ?? self::SUPPORTED_VERSIONS) as $version) {
            if (is_string($version) && trim($version) !== '') {
                $supported[] = trim($version);
            }
        }
        if ($supported === []) {
            $supported = self::SUPPORTED_VERSIONS;
        }
        $version = trim((string) ($federation['apiVersion'] ?? self::VERSION));
        if (!in_array($version, $supported, true)) {
            $version = $supported[0];
        }
        $limits = is_array($federation['limits'] ?? null) ? $federation['limits'] : [];
        return [
            'apiVersion' => $version,
            'supportedVersions' => array_values(array_unique($supported)),
            'mediaType' => trim((string) ($federation['mediaType'] ?? self::MEDIA_TYPE)) ?: self::MEDIA_TYPE,
            'apiVersionHeader' => trim((string) ($federation['apiVersionHeader'] ?? self::HEADER)) ?: self::HEADER,
            'authModes' => array_values(array_filter(array_map('strval', is_array($federation['authModes'] ?? null) ? $federation['authModes'] : ['client_credentials']))),
            'directions' => array_values(array_filter(array_map('strval', is_array($federation['directions'] ?? null) ? $federation['directions'] : ['outbound', 'inbound']))),
            'localOwnerTypes' => array_values(array_filter(array_map('strval', is_array($federation['localOwnerTypes'] ?? null) ? $federation['localOwnerTypes'] : ['incident', 'project', 'work_item']))),
            'remoteObjectTypes' => array_values(array_filter(array_map('strval', is_array($federation['remoteObjectTypes'] ?? null) ? $federation['remoteObjectTypes'] : ['incident', 'project', 'work_item']))),
            'legacyPaths' => array_values(array_filter(array_map('strval', is_array($federation['legacyPaths'] ?? null) ? $federation['legacyPaths'] : []))),
            'deprecationPolicy' => (string) ($federation['deprecationPolicy'] ?? ''),
            'limits' => [
                'maxPeersPerTenant' => max(1, min(1000, (int) ($limits['maxPeersPerTenant'] ?? 100))),
                'maxReferencesPerTenant' => max(1, min(10000, (int) ($limits['maxReferencesPerTenant'] ?? 2000))),
                'maxAllowedScopes' => max(1, min(200, (int) ($limits['maxAllowedScopes'] ?? 50))),
                'maxProjectionBytes' => max(256, min(65536, (int) ($limits['maxProjectionBytes'] ?? 8192))),
                'maxProjectionDepth' => max(1, min(8, (int) ($limits['maxProjectionDepth'] ?? 3))),
                'maxProjectionKeys' => max(1, min(200, (int) ($limits['maxProjectionKeys'] ?? 40))),
                'maxStringLength' => max(32, min(10000, (int) ($limits['maxStringLength'] ?? 1000))),
                'maxIdempotencyReceiptsPerTenant' => max(10, min(5000, (int) ($limits['maxIdempotencyReceiptsPerTenant'] ?? 500))),
                'clockSkewSeconds' => max(1, min(3600, (int) ($limits['clockSkewSeconds'] ?? 300))),
            ],
        ];
    }

    /** @param array<string,mixed> $config */
    public static function assertVersion(string $version, array $config = []): string
    {
        $settings = self::fromConfig($config);
        $version = strtolower(trim($version));
        if ($version === '' || !in_array($version, $settings['supportedVersions'], true)) {
            throw new HttpException(406, 'provider_api_version_unsupported', 'This provider API version is not supported by the installation.', [
                'requestedVersion' => $version,
                'supportedVersions' => $settings['supportedVersions'],
                'apiVersion' => $settings['apiVersion'],
            ]);
        }
        return $version;
    }

    /**
     * Validate version header, Accept media type and optional query apiVersion.
     * Missing values default to v1 for compatibility.
     *
     * @param array<string,mixed> $config
     */
    public static function assertRequest(Request $request, array $config = [], ?string $pathVersion = null): string
    {
        $settings = self::fromConfig($config);
        if ($pathVersion !== null && trim($pathVersion) !== '') {
            self::assertVersion($pathVersion, $config);
        }
        $requested = [];
        $headerName = strtolower($settings['apiVersionHeader']);
        $header = trim((string) ($request->header($headerName) ?? $request->header(self::HEADER) ?? ''));
        if ($header !== '') {
            $requested[] = $header;
        }
        $queryVersion = trim((string) ($request->query('apiVersion') ?? ''));
        if ($queryVersion !== '') {
            $requested[] = $queryVersion;
        }
        $accept = (string) ($request->header('accept') ?? '');
        if (stripos($accept, 'application/vnd.tiny-tickets.provider.') !== false) {
            if (preg_match('#application/vnd\.tiny-tickets\.provider\.([a-z0-9._-]+)\+json#i', $accept, $matches) === 1) {
                $requested[] = strtolower($matches[1]);
            } elseif (stripos($accept, $settings['mediaType']) === false) {
                $requested[] = 'unsupported';
            }
        }
        foreach ($requested as $candidate) {
            $normalised = strtolower(trim($candidate));
            if (!in_array($normalised, $settings['supportedVersions'], true)) {
                throw new HttpException(406, 'provider_api_version_unsupported', 'This provider API version is not supported by the installation.', [
                    'requestedVersion' => $candidate,
                    'supportedVersions' => $settings['supportedVersions'],
                    'apiVersion' => $settings['apiVersion'],
                ]);
            }
        }
        return $settings['apiVersion'];
    }

    /** @param array<string,mixed> $config @return array<string,string> */
    public static function responseHeaders(array $config = []): array
    {
        $settings = self::fromConfig($config);
        return [
            $settings['apiVersionHeader'] => $settings['apiVersion'],
            'X-Provider-Api-Version' => $settings['apiVersion'],
        ];
    }

    /** @param array<string,mixed> $config */
    public static function responseContentType(array $config = []): string
    {
        $settings = self::fromConfig($config);
        return $settings['mediaType'] . '; charset=utf-8';
    }
}
