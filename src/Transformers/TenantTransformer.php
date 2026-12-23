<?php

declare(strict_types=1);

namespace TinyTickets\Transformers;

use TinyTickets\Dto\TenantDTO;
use TinyTickets\Support\TenantStorageProfile;

final class TenantTransformer
{
    /** @return array<string, mixed> */
    public function toApi(TenantDTO $tenant, bool $isCurrent = false): array
    {
        return [
            'id' => $tenant->id,
            'name' => $tenant->name,
            'slug' => $tenant->slug,
            'supportEmail' => $tenant->supportEmail,
            'timezone' => $tenant->timezone,
            'brandColor' => $tenant->brandColor,
            'domains' => array_values($tenant->domains),
            'logoUrl' => $tenant->logoUrl,
            'loginMessage' => $tenant->loginMessage,
            'storage' => TenantStorageProfile::publicSummary($tenant->storage),
            'strictFourEyes' => $tenant->strictFourEyes,
            'isCurrent' => $isCurrent,
            'createdAt' => $tenant->createdAt,
            'updatedAt' => $tenant->updatedAt,
        ];
    }
}
