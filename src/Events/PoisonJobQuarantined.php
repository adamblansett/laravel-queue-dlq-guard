<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Events;

use AdamBlansett\QueueDlqGuard\Data\FailedJobRecord;
use AdamBlansett\QueueDlqGuard\Data\PoisonClassification;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

final class PoisonJobQuarantined
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public readonly FailedJobRecord $job,
        public readonly PoisonClassification $classification,
    ) {
    }
}
