<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class DlqThresholdExceeded
{
    use Dispatchable;
    use SerializesModels;

    /**
     * @param array<string, mixed> $context
     */
    public function __construct(
        public readonly string $metric,
        public readonly int $currentValue,
        public readonly int $threshold,
        public readonly array $context = [],
    ) {
    }
}
