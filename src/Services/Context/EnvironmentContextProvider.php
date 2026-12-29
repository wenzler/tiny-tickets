<?php

declare(strict_types=1);

namespace TinyTickets\Services\Context;

use DateTimeImmutable;
use TinyTickets\Contracts\ContextProviderInterface;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\EvaluationContextRequestDTO;
use TinyTickets\Support\Dates;

/** Standard read-only/time/timezone/feature environment context provider. */
final class EnvironmentContextProvider implements ContextProviderInterface
{
    /** @var callable|null */
    private readonly mixed $clock;

    public function __construct(private readonly bool $readOnly = false, ?callable $clock = null)
    {
        $this->clock = $clock;
    }

    public function id(): string { return 'core:context.environment'; }
    public function appId(): string { return 'core'; }

    public function attributes(): array
    {
        return [
            'core.attr.environment.read_only',
            'core.attr.environment.now',
            'core.attr.environment.timezone',
            'core.attr.environment.features',
        ];
    }

    public function relations(): array { return []; }

    public function provide(EvaluationContextRequestDTO $request, AuthContextDTO $ctx, array $base): array
    {
        unset($base);
        $now = $this->clock !== null ? ($this->clock)() : Dates::now();
        if ($now instanceof DateTimeImmutable) {
            $now = $now->format('Y-m-d\TH:i:s.v\Z');
        }
        $now = (string) $now;
        $timezone = trim((string) (($request->environment['timezone'] ?? null) ?: ($ctx->tenant->timezone ?? 'UTC')));
        if ($timezone === '') {
            $timezone = 'UTC';
        }
        $features = [];
        foreach (is_array($request->environment['features'] ?? null) ? $request->environment['features'] : [] as $feature) {
            if (is_string($feature) && trim($feature) !== '') {
                $features[] = trim($feature);
            }
        }
        $features = array_values(array_unique($features));
        $environment = [
            'read_only' => $this->readOnly,
            'now' => $now,
            'timezone' => $timezone,
            'features' => $features,
        ];
        return [
            'environment' => $environment,
            'attributes' => [
                'core.attr.environment.read_only' => $this->readOnly,
                'core.attr.environment.now' => $now,
                'core.attr.environment.timezone' => $timezone,
                'core.attr.environment.features' => $features,
            ],
        ];
    }
}
