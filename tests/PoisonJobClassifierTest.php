<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Tests;

use AdamBlansett\QueueDlqGuard\Data\FailedJobRecord;
use AdamBlansett\QueueDlqGuard\Services\PoisonJobClassifier;
use Carbon\CarbonImmutable;

final class PoisonJobClassifierTest extends TestCase
{
    public function test_classifies_deterministic_poison_exceptions_as_high_risk(): void
    {
        $classifier = $this->app->make(PoisonJobClassifier::class);
        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');

        $record = FailedJobRecord::fromRow((object) [
            'id' => 1,
            'uuid' => 'u-1',
            'connection' => 'redis',
            'queue' => 'billing',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SyncCustomer']),
            'exception' => "Illuminate\\Database\\Eloquent\\ModelNotFoundException: No query results for model [App\\Models\\User] 42",
            'failed_at' => $now->toDateTimeString(),
        ]);

        $classified = $classifier->classifyBatch([$record], $now);

        $this->assertTrue($classified[1]->isPoison);
        $this->assertSame('high', $classified[1]->riskLevel);
        $this->assertContains(
            'deterministic_exception:Illuminate\\Database\\Eloquent\\ModelNotFoundException',
            $classified[1]->reasons,
        );
    }

    public function test_normalizes_ids_and_uuids_to_detect_poison_loops(): void
    {
        $classifier = new PoisonJobClassifier(
            poisonExceptions: [],
            repeatThreshold: 3,
            windowMinutes: 60,
        );
        $now = CarbonImmutable::parse('2026-12-08T12:00:00Z');

        $records = [];
        foreach ([101, 202, 303] as $idx => $entityId) {
            $records[] = FailedJobRecord::fromRow((object) [
                'id' => $idx + 1,
                'uuid' => "u-{$idx}",
                'connection' => 'sqs',
                'queue' => 'webhooks',
                'payload' => json_encode(['displayName' => 'App\\Jobs\\DeliverWebhook']),
                'exception' => "RuntimeException: Upstream 422 rejected entity {$entityId} for uuid 550e8400-e29b-41d4-a716-446655440000",
                'failed_at' => $now->subMinutes(5)->toDateTimeString(),
            ]);
        }

        $classified = $classifier->classifyBatch($records, $now);

        $this->assertSame($classified[1]->signatureHash, $classified[2]->signatureHash);
        $this->assertSame($classified[2]->signatureHash, $classified[3]->signatureHash);
        $this->assertTrue($classified[1]->isPoison);
        $this->assertSame(3, $classified[1]->occurrences);
        $this->assertSame('medium', $classified[1]->riskLevel);
        $this->assertContains('poison_loop:3_in_60m', $classified[1]->reasons);
    }

    public function test_detects_payload_deserialization_errors(): void
    {
        $classifier = new PoisonJobClassifier(poisonExceptions: [], repeatThreshold: 10);
        $record = FailedJobRecord::fromRow((object) [
            'id' => 9,
            'uuid' => 'u-9',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\BrokenJob']),
            'exception' => 'ErrorException: unserialize(): Error at offset 12 of 48 bytes',
            'failed_at' => '2026-12-08 12:00:00',
        ]);

        $classified = $classifier->classifyBatch([$record]);

        $this->assertTrue($classified[9]->isPoison);
        $this->assertContains('payload_deserialization_failure', $classified[9]->reasons);
    }

    public function test_does_not_flag_isolated_transient_failures_as_poison(): void
    {
        $classifier = $this->app->make(PoisonJobClassifier::class);
        $record = FailedJobRecord::fromRow((object) [
            'id' => 11,
            'uuid' => 'u-11',
            'connection' => 'redis',
            'queue' => 'emails',
            'payload' => json_encode(['displayName' => 'App\\Jobs\\SendReceipt']),
            'exception' => 'RuntimeException: SMTP connection reset by peer',
            'failed_at' => CarbonImmutable::now()->toDateTimeString(),
        ]);

        $classified = $classifier->classifyBatch([$record]);

        $this->assertFalse($classified[11]->isPoison);
        $this->assertSame('low', $classified[11]->riskLevel);
        $this->assertSame([], $classified[11]->reasons);
    }
}
