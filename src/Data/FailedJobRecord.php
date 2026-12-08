<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Data;

use Carbon\CarbonImmutable;

final class FailedJobRecord
{
    public function __construct(
        public readonly int $id,
        public readonly ?string $uuid,
        public readonly string $connection,
        public readonly string $queue,
        public readonly string $payload,
        public readonly string $exception,
        public readonly CarbonImmutable $failedAt,
        public readonly string $jobClass,
        public readonly string $exceptionClass,
        public readonly string $exceptionMessage,
    ) {
    }

    public static function fromRow(object $row): self
    {
        $payload = (string) ($row->payload ?? '{}');
        $exception = (string) ($row->exception ?? '');

        $decoded = json_decode($payload, true);
        $jobClass = 'UnknownJob';
        if (is_array($decoded)) {
            $jobClass = (string) (
                $decoded['displayName']
                ?? ($decoded['data']['commandName'] ?? null)
                ?? ($decoded['job'] ?? null)
                ?? 'UnknownJob'
            );
        }

        [$exceptionClass, $exceptionMessage] = self::parseExceptionHeader($exception);

        $uuid = isset($row->uuid) && is_string($row->uuid) && $row->uuid !== ''
            ? $row->uuid
            : (is_array($decoded) && isset($decoded['uuid']) && is_string($decoded['uuid']) ? $decoded['uuid'] : null);

        $failedAtRaw = (string) ($row->failed_at ?? 'now');

        return new self(
            id: (int) ($row->id ?? 0),
            uuid: $uuid,
            connection: (string) ($row->connection ?? 'database'),
            queue: (string) ($row->queue ?? 'default'),
            payload: $payload,
            exception: $exception,
            failedAt: CarbonImmutable::parse($failedAtRaw),
            jobClass: $jobClass,
            exceptionClass: $exceptionClass,
            exceptionMessage: $exceptionMessage,
        );
    }

    /**
     * @return array{0: string, 1: string}
     */
    private static function parseExceptionHeader(string $trace): array
    {
        $firstLine = trim(strtok($trace, "\r\n") ?: '');
        if ($firstLine === '') {
            return ['UnknownException', ''];
        }

        if (preg_match('/^([A-Za-z0-9_\\\\]+):\s*(.*)$/', $firstLine, $matches) === 1) {
            return [$matches[1], trim($matches[2])];
        }

        if (preg_match('/^exception\s+\'([^\']+)\'\s+with\s+message\s+\'(.*)\'/i', $firstLine, $matches) === 1) {
            return [$matches[1], trim($matches[2])];
        }

        return ['UnknownException', $firstLine];
    }
}
