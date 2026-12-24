<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\AuthContextDTO;
use TinyTickets\Dto\RequesterDTO;
use TinyTickets\Dto\SlaDTO;
use TinyTickets\Dto\TicketDTO;
use TinyTickets\Support\Dates;
use TinyTickets\Support\Input;
use TinyTickets\Support\ItsmConfig;

/**
 * Transforms untrusted request payloads into ticket DTOs / whitelisted change
 * sets. It performs coercion and whitelisting only; business validation and
 * workflow rules are enforced by TicketService.
 */
final class TicketInputTransformer
{
    private const PATCH_STRING_FIELDS = [
        'title', 'description', 'category', 'subcategory', 'impact', 'urgency',
        'channel', 'status', 'groupId', 'assigneeId', 'resolutionCode', 'resolutionNotes',
        'customerOrganisationId', 'customerContactId', 'siteId', 'contractId', 'projectId', 'workItemId',
    ];

    public function __construct(private readonly ItsmConfig $config)
    {
    }

    public function fromCreate(array $input, AuthContextDTO $ctx, string $id, string $now): TicketDTO
    {
        $canOnBehalf = $ctx->can('app:tiny_tickets:tickets.createOnBehalf');
        $title = Input::str($input, 'title', '') ?? '';
        $description = Input::str($input, 'description', '') ?? '';

        $requesterName = $ctx->user->name;
        $requesterEmail = $ctx->user->email;
        $requesterPhone = $ctx->user->phone;
        $requesterLocation = $ctx->user->location;
        $requesterJobTitle = $ctx->user->title !== '' ? $ctx->user->title : null;
        if ($canOnBehalf) {
            $inputName = Input::str($input, 'requesterName', '') ?? '';
            $inputEmail = strtolower(Input::str($input, 'requesterEmail', '') ?? '');
            if ($inputName !== '' || $inputEmail !== '') {
                $requesterName = $inputName;
                $requesterEmail = $inputEmail;
            }
            if (array_key_exists('requesterPhone', $input)) {
                $candidate = trim(Input::str($input, 'requesterPhone', '') ?? '');
                $requesterPhone = $candidate !== '' ? $candidate : null;
            }
            if (array_key_exists('requesterLocation', $input)) {
                $candidate = trim(Input::str($input, 'requesterLocation', '') ?? '');
                $requesterLocation = $candidate !== '' ? $candidate : null;
            }
            if (array_key_exists('requesterJobTitle', $input)) {
                $candidate = trim(Input::str($input, 'requesterJobTitle', '') ?? '');
                $requesterJobTitle = $candidate !== '' ? $candidate : null;
            }
        }

        // Only staff (anyone who can work incidents) may link configuration items.
        $assetIds = $ctx->can('app:tiny_tickets:tickets.update') ? Input::stringList($input['assetIds'] ?? []) : [];
        $knowledgeArticleIds = ($ctx->can('app:tiny_tickets:tickets.update') || $canOnBehalf)
            ? Input::stringList($input['knowledgeArticleIds'] ?? [])
            : [];

        $notify = array_key_exists('notifyRequester', $input) ? Input::bool($input['notifyRequester'], true) : true;
        $requester = new RequesterDTO(
            name: $requesterName,
            email: $requesterEmail,
            notifyRequester: $notify,
            emailPreferenceUpdatedAt: $now,
            emailPreferenceSource: $requesterEmail === $ctx->user->email ? 'self_service' : 'agent',
            phone: $requesterPhone !== '' ? $requesterPhone : null,
            location: $requesterLocation !== '' ? $requesterLocation : null,
            jobTitle: $requesterJobTitle !== '' ? $requesterJobTitle : null,
        );

        $channel = 'portal';
        if ($canOnBehalf) {
            $candidate = Input::str($input, 'channel', 'portal') ?? 'portal';
            $channel = $candidate !== '' ? $candidate : 'portal';
        }

        $category = Input::str($input, 'category', 'other') ?? 'other';
        $subcategory = Input::str($input, 'subcategory', '') ?? '';
        $impact = Input::str($input, 'impact', 'medium') ?? 'medium';
        $urgency = Input::str($input, 'urgency', 'medium') ?? 'medium';
        $major = Input::bool($input['majorIncident'] ?? false, false);
        $link = static function (string $key) use ($input, $canOnBehalf): ?string {
            if (!$canOnBehalf && !in_array($key, ['customerOrganisationId'], true)) {
                return null;
            }
            $value = Input::str($input, $key, '') ?? '';
            return $value !== '' ? $value : null;
        };
        $staffLinks = $canOnBehalf || ($ctx->can('app:tiny_tickets:tickets.update') ?? false);

        return new TicketDTO(
            id: $id,
            tenantId: $ctx->tenant->id,
            number: '',
            type: 'incident',
            title: $title,
            description: $description,
            status: 'new',
            priority: $this->config->derivePriority($impact, $urgency, $major),
            impact: $impact,
            urgency: $urgency,
            majorIncident: $major,
            category: $category !== '' ? $category : 'other',
            subcategory: $subcategory !== '' ? $subcategory : null,
            channel: $channel,
            reportedById: $ctx->user->id,
            assetIds: $assetIds,
            requester: $requester,
            groupId: null,
            assigneeId: null,
            resolutionCode: null,
            resolutionNotes: null,
            sla: new SlaDTO(),
            comments: [],
            events: [],
            version: 1,
            createdAt: $now,
            updatedAt: $now,
            resolvedAt: null,
            closedAt: null,
            customerOrganisationId: $staffLinks ? $link('customerOrganisationId') : null,
            customerContactId: $staffLinks ? $link('customerContactId') : null,
            siteId: $staffLinks ? $link('siteId') : null,
            contractId: $staffLinks ? $link('contractId') : null,
            projectId: $staffLinks ? (trim((string) ($input['projectId'] ?? '')) ?: null) : null,
            workItemId: $staffLinks ? (trim((string) ($input['workItemId'] ?? '')) ?: null) : null,
            knowledgeArticleIds: $knowledgeArticleIds,
        );
    }

    /**
     * Whitelist and lightly normalise a PATCH payload. Unknown keys are dropped.
     *
     * @return array<string, mixed>
     */
    public function normalizePatch(array $input): array
    {
        $changes = [];
        foreach (self::PATCH_STRING_FIELDS as $key) {
            if (!array_key_exists($key, $input)) {
                continue;
            }
            $value = $input[$key];
            if ($value === null) {
                $changes[$key] = null;
            } elseif (is_string($value) || is_int($value) || is_float($value)) {
                $changes[$key] = trim((string) $value);
            } else {
                $changes[$key] = $value; // Invalid type; validation reports it.
            }
        }
        if (array_key_exists('majorIncident', $input)) {
            $changes['majorIncident'] = Input::bool($input['majorIncident'], false);
        }
        if (array_key_exists('assetIds', $input)) {
            $changes['assetIds'] = Input::stringList($input['assetIds']);
        }
        if (array_key_exists('knowledgeArticleIds', $input)) {
            $changes['knowledgeArticleIds'] = Input::stringList($input['knowledgeArticleIds']);
        }
        return $changes;
    }
}
