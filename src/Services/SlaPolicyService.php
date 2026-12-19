<?php

declare(strict_types=1);

namespace TinyTickets\Services;

use TinyTickets\Contracts\SlaPolicyRepositoryInterface;
use TinyTickets\Core\HttpException;
use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\SlaPolicyDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Ids;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Tenant SLA policy: pause conditions, service-request response/fulfilment
 * targets by priority, change implementation targets by change type and the
 * near-breach threshold. Missing records use documented 24/7-compatible
 * defaults, so existing tenants keep working without migration.
 */
final class SlaPolicyService
{
    public const REQUEST_STATUSES = ['new', 'approved', 'in_progress', 'fulfilled', 'rejected', 'cancelled'];

    public const DEFAULT_REQUEST_RESPONSE = [
        'critical' => 30,
        'high' => 60,
        'medium' => 240,
        'low' => 480,
    ];

    public const DEFAULT_REQUEST_FULFILMENT = [
        'critical' => 240,
        'high' => 480,
        'medium' => 1440,
        'low' => 2880,
    ];

    public const DEFAULT_CHANGE_IMPLEMENTATION = [
        'emergency' => 240,
        'normal' => 4320,
        'standard' => 1440,
    ];

    public function __construct(
        private readonly SlaPolicyRepositoryInterface $repo,
        private readonly ItsmConfig $config,
    ) {
    }

    public function forTenant(string $tenantId): SlaPolicyDTO
    {
        $stored = $this->repo->findForTenant($tenantId);
        $defaults = $this->defaults($tenantId);
        if ($stored === null) {
            return $defaults;
        }
        return new SlaPolicyDTO(
            id: $stored->id,
            tenantId: $tenantId,
            incidentPauseStatuses: array_values(array_unique(array_merge(['on_hold'], $stored->incidentPauseStatuses))),
            requestResponseMinutes: array_merge($defaults->requestResponseMinutes, $stored->requestResponseMinutes),
            requestFulfilmentMinutes: array_merge($defaults->requestFulfilmentMinutes, $stored->requestFulfilmentMinutes),
            changeImplementationMinutes: array_merge($defaults->changeImplementationMinutes, $stored->changeImplementationMinutes),
            requestPauseStatuses: $stored->requestPauseStatuses,
            changePauseStatuses: $stored->changePauseStatuses,
            nearBreachPercent: $stored->nearBreachPercent,
            createdAt: $stored->createdAt,
            updatedAt: $stored->updatedAt,
        );
    }

    public function defaults(string $tenantId): SlaPolicyDTO
    {
        $requestResponse = [];
        $requestFulfilment = [];
        foreach ($this->config->priorityIds() as $priority) {
            $requestResponse[$priority] = self::DEFAULT_REQUEST_RESPONSE[$priority] ?? 240;
            $requestFulfilment[$priority] = self::DEFAULT_REQUEST_FULFILMENT[$priority] ?? 1440;
        }
        $changeImplementation = [];
        foreach ($this->config->changeTypeIds() as $type) {
            $changeImplementation[$type] = self::DEFAULT_CHANGE_IMPLEMENTATION[$type] ?? 4320;
        }
        return new SlaPolicyDTO(
            id: '',
            tenantId: $tenantId,
            incidentPauseStatuses: ['on_hold'],
            requestResponseMinutes: $requestResponse,
            requestFulfilmentMinutes: $requestFulfilment,
            changeImplementationMinutes: $changeImplementation,
            requestPauseStatuses: [],
            changePauseStatuses: [],
            nearBreachPercent: 20,
            createdAt: '',
            updatedAt: '',
        );
    }

    /** @return array<string, mixed> */
    public function api(AuthContextDTO $ctx): array
    {
        $policy = $this->forTenant($ctx->tenant->id);
        $data = $policy->toArray();
        $data['defaults'] = $this->defaults($ctx->tenant->id)->toArray();
        $data['priorityIds'] = $this->config->priorityIds();
        $data['changeTypeIds'] = $this->config->changeTypeIds();
        return $data;
    }

    public function update(AuthContextDTO $ctx, array $input): SlaPolicyDTO
    {
        $this->requireManage($ctx);
        $tenantId = $ctx->tenant->id;
        $current = $this->repo->findForTenant($tenantId);
        $defaults = $this->defaults($tenantId);
        $base = $current !== null ? $this->forTenant($tenantId) : $defaults;
        $errors = [];

        $requestResponse = $this->validateIntMap(
            'requestResponseMinutes',
            array_key_exists('requestResponseMinutes', $input) ? $input['requestResponseMinutes'] : $base->requestResponseMinutes,
            $this->config->priorityIds(),
            $errors
        );
        $requestFulfilment = $this->validateIntMap(
            'requestFulfilmentMinutes',
            array_key_exists('requestFulfilmentMinutes', $input) ? $input['requestFulfilmentMinutes'] : $base->requestFulfilmentMinutes,
            $this->config->priorityIds(),
            $errors
        );
        $changeImplementation = $this->validateIntMap(
            'changeImplementationMinutes',
            array_key_exists('changeImplementationMinutes', $input) ? $input['changeImplementationMinutes'] : $base->changeImplementationMinutes,
            $this->config->changeTypeIds(),
            $errors
        );

        $incidentPause = $this->validateStatusList(
            'incidentPauseStatuses',
            array_key_exists('incidentPauseStatuses', $input) ? $input['incidentPauseStatuses'] : $base->incidentPauseStatuses,
            $this->config->statusIds(),
            $errors
        );
        $incidentPause = array_values(array_unique(array_merge(['on_hold'], $incidentPause)));
        $requestPause = $this->validateStatusList(
            'requestPauseStatuses',
            array_key_exists('requestPauseStatuses', $input) ? $input['requestPauseStatuses'] : $base->requestPauseStatuses,
            self::REQUEST_STATUSES,
            $errors
        );
        $changePause = $this->validateStatusList(
            'changePauseStatuses',
            array_key_exists('changePauseStatuses', $input) ? $input['changePauseStatuses'] : $base->changePauseStatuses,
            $this->config->changeStatusIds(),
            $errors
        );

        $nearBreach = array_key_exists('nearBreachPercent', $input)
            ? Input::int($input['nearBreachPercent'])
            : $base->nearBreachPercent;
        if ($nearBreach === null || $nearBreach < 1 || $nearBreach > 100) {
            $errors['nearBreachPercent'] = 'Near-breach threshold must be a whole number between 1 and 100.';
        }
        if ($errors !== []) {
            throw HttpException::validation($errors);
        }
        $now = Dates::now();
        $policy = new SlaPolicyDTO(
            id: $current?->id ?? Ids::new('slapol'),
            tenantId: $tenantId,
            incidentPauseStatuses: $incidentPause,
            requestResponseMinutes: $requestResponse,
            requestFulfilmentMinutes: $requestFulfilment,
            changeImplementationMinutes: $changeImplementation,
            requestPauseStatuses: $requestPause,
            changePauseStatuses: $changePause,
            nearBreachPercent: (int) $nearBreach,
            createdAt: $current?->createdAt ?? $now,
            updatedAt: $now,
        );
        $this->repo->save($policy);
        return $policy;
    }

    /** @param string[] $allowed @return array<string,int> */
    private function validateIntMap(string $field, mixed $raw, array $allowed, array &$errors): array
    {
        if (!is_array($raw)) {
            $errors[$field] = 'Targets must be an object keyed by ' . implode(', ', $allowed) . '.';
            return [];
        }
        foreach (array_keys($raw) as $key) {
            if (!is_string($key) || !in_array($key, $allowed, true)) {
                $errors[$field] = 'Unknown target key in ' . $field . ': ' . (string) $key;
                return [];
            }
        }
        $out = [];
        foreach ($allowed as $key) {
            if (!array_key_exists($key, $raw)) {
                $errors[$field] = 'Provide a target for ' . $key . ' in ' . $field . '.';
                return [];
            }
            $value = Input::int($raw[$key]);
            if ($value === null || $value < 1 || $value > 525600) {
                $errors[$field] = ucfirst($field) . ' values must be whole numbers between 1 and 525600 minutes.';
                return [];
            }
            $out[$key] = $value;
        }
        return $out;
    }

    /** @param string[] $allowed @return string[] */
    private function validateStatusList(string $field, mixed $raw, array $allowed, array &$errors): array
    {
        $list = Input::stringList(is_array($raw) ? $raw : ($raw === null || $raw === '' ? [] : [$raw]));
        foreach ($list as $status) {
            if (!in_array($status, $allowed, true)) {
                $errors[$field] = 'Select valid statuses for ' . $field . '.';
                return [];
            }
        }
        return $list;
    }

    private function requireManage(AuthContextDTO $ctx): void
    {
        if (!$ctx->canAny(['app:tiny_tickets:data.manage', 'app:tiny_tickets:data.approve'])) {
            throw HttpException::forbidden('You do not have permission to manage the SLA policy.');
        }
    }
}
