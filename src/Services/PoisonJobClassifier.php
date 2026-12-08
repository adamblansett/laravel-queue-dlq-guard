<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Services;

use AdamBlansett\QueueDlqGuard\Data\FailedJobRecord;
use AdamBlansett\QueueDlqGuard\Data\PoisonClassification;
use Carbon\CarbonImmutable;

final class PoisonJobClassifier
{
    /**
     * @param list<string> $poisonExceptions
     */
    public function __construct(
        private readonly array $poisonExceptions,
        private readonly int $repeatThreshold = 3,
        private readonly int $windowMinutes = 60,
    ) {
    }

    public function computeSignatureHash(FailedJobRecord $record): string
    {
        $normalized = $this->normalizeMessage($record->exceptionMessage);
        $raw = "{$record->jobClass}|{$record->exceptionClass}|{$normalized}";

        return substr(hash('sha256', $raw), 0, 12);
    }

    public function normalizeMessage(string $message): string
    {
        $msg = strtolower(trim($message));
        // Replace UUIDs
        $msg = (string) preg_replace(
            '/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i',
            '<uuid>',
            $msg,
        );
        // Replace ISO timestamps
        $msg = (string) preg_replace(
            '/\d{4}-\d{2}-\d{2}[t\s]\d{2}:\d{2}:\d{2}(?:\.\d+)?z?/i',
            '<timestamp>',
            $msg,
        );
        // Replace numbers
        $msg = (string) preg_replace('/\b\d+\b/', '<num>', $msg);
        // Collapse whitespace
        return (string) preg_replace('/\s+/', ' ', $msg);
    }

    /**
     * @param list<FailedJobRecord> $records
     * @return array<int, PoisonClassification> Keyed by FailedJobRecord::$id
     */
    public function classifyBatch(array $records, ?CarbonImmutable $referenceTime = null): array
    {
        $now = $referenceTime ?? CarbonImmutable::now();
        $windowStart = $now->subMinutes($this->windowMinutes);

        /** @var array<string, int> $totalBySignature */
        $totalBySignature = [];
        /** @var array<string, int> $windowedBySignature */
        $windowedBySignature = [];
        /** @var array<int, string> $signaturesById */
        $signaturesById = [];

        foreach ($records as $record) {
            $sig = $this->computeSignatureHash($record);
            $signaturesById[$record->id] = $sig;
            $totalBySignature[$sig] = ($totalBySignature[$sig] ?? 0) + 1;

            if ($record->failedAt->greaterThanOrEqualTo($windowStart)) {
                $windowedBySignature[$sig] = ($windowedBySignature[$sig] ?? 0) + 1;
            }
        }

        $results = [];
        foreach ($records as $record) {
            $sig = $signaturesById[$record->id];
            $occurrences = $totalBySignature[$sig] ?? 1;
            $windowCount = $windowedBySignature[$sig] ?? 0;

            $reasons = [];
            $isDeterministic = $this->isDeterministicPoisonException($record);
            if ($isDeterministic) {
                $reasons[] = "deterministic_exception:{$record->exceptionClass}";
            }

            if ($this->isDeserializationFailure($record)) {
                $reasons[] = 'payload_deserialization_failure';
            }

            if ($windowCount >= $this->repeatThreshold) {
                $reasons[] = "poison_loop:{$windowCount}_in_{$this->windowMinutes}m";
            }

            $isPoison = $reasons !== [];
            $riskLevel = match (true) {
                $isDeterministic || count($reasons) >= 2 => 'high',
                $isPoison => 'medium',
                $occurrences >= 2 => 'medium',
                default => 'low',
            };

            $results[$record->id] = new PoisonClassification(
                isPoison: $isPoison,
                riskLevel: $riskLevel,
                reasons: array_values(array_unique($reasons)),
                signatureHash: $sig,
                occurrences: $occurrences,
            );
        }

        return $results;
    }

    private function isDeterministicPoisonException(FailedJobRecord $record): bool
    {
        foreach ($this->poisonExceptions as $configured) {
            $configuredTrimmed = ltrim($configured, '\\');
            $actualTrimmed = ltrim($record->exceptionClass, '\\');

            if (
                $actualTrimmed === $configuredTrimmed
                || str_ends_with($actualTrimmed, '\\' . $configuredTrimmed)
                || (class_exists($actualTrimmed) && class_exists($configuredTrimmed) && is_a($actualTrimmed, $configuredTrimmed, true))
            ) {
                return true;
            }
        }

        return false;
    }

    private function isDeserializationFailure(FailedJobRecord $record): bool
    {
        $haystack = strtolower($record->exceptionClass . ' ' . $record->exceptionMessage);

        return str_contains($haystack, 'unserialize')
            || str_contains($haystack, 'syntax error')
            || str_contains($haystack, 'malformed utf-8')
            || str_contains($haystack, 'cannot deserialize');
    }
}
