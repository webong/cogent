<?php

declare(strict_types=1);

namespace Webong\Cogent\Contracts;

/**
 * Read-only view of per-parent aggregate counts and truncation flags.
 *
 * Implementations can be produced by any batch counter (bundled or
 * application-specific) and applied to a collection via
 * {@see \Webong\Cogent\Concerns\BatchesRelations::applyBatchCountResult()}.
 */
interface ParentCounts
{
    /**
     * Get the aggregate count for a parent key.
     */
    public function get(int|string $key): int;

    /**
     * Whether the count for a parent key was truncated (capped).
     */
    public function isTruncated(int|string $key): bool;
}
