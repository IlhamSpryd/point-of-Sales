<?php

declare(strict_types=1);

namespace App\Platform\Exports;

/**
 * Decoupled asynchronous export queue contract callable from Tier 1/2 modules without cross-tier imports.
 */
interface AsyncExportQueueInterface
{
    /**
     * Queue a background master list export task (products, categories, users, roles).
     *
     * @param  array<string, mixed>  $parameters
     * @return array{task_id: int, status: string, status_url: string}
     */
    public function queueMasterListExport(
        string $type,
        array $parameters,
        ?int $requestedBy = null,
        ?int $storeId = null
    ): array;
}
