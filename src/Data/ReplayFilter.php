<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Data;

use Carbon\CarbonImmutable;
use InvalidArgumentException;

final class ReplayFilter
{
    public function __construct(
        public readonly ?string $queue = null,
        public readonly ?string $connection = null,
        public readonly ?string $jobClass = null,
        public readonly ?string $exceptionClass = null,
        public readonly ?CarbonImmutable $since = null,
        public readonly ?CarbonImmutable $until = null,
        public readonly ?int $limit = null,
        public readonly int $delayMs = 0,
        public readonly bool $dryRun = false,
        public readonly bool $excludePoison = true,
    ) {
    }

    public static function parseRateToDelayMs(?string $rate): ?int
    {
        if ($rate === null || trim($rate) === '') {
            return null;
        }

        if (preg_match('/^\s*(\d+)\s*\/\s*(s|sec|m|min|h)\s*$/i', $rate, $matches) !== 1) {
            throw new InvalidArgumentException(
                "Invalid rate format \"{$rate}\". Expected e.g. \"50/s\" or \"120/m\".",
            );
        }

        $count = (int) $matches[1];
        if ($count <= 0) {
            throw new InvalidArgumentException('Rate count must be greater than zero.');
        }

        $unit = strtolower($matches[2]);
        $windowMs = match ($unit) {
            's', 'sec' => 1000,
            'm', 'min' => 60000,
            'h' => 3600000,
        };

        return max(1, (int) round($windowMs / $count));
    }
}
