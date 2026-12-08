<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Data;

final class PoisonClassification
{
    /**
     * @param list<string> $reasons
     */
    public function __construct(
        public readonly bool $isPoison,
        public readonly string $riskLevel,
        public readonly array $reasons,
        public readonly string $signatureHash,
        public readonly int $occurrences,
    ) {
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'is_poison' => $this->isPoison,
            'risk_level' => $this->riskLevel,
            'reasons' => $this->reasons,
            'signature_hash' => $this->signatureHash,
            'occurrences' => $this->occurrences,
        ];
    }
}
