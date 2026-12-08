<?php

declare(strict_types=1);

namespace AdamBlansett\QueueDlqGuard\Console\Commands;

use AdamBlansett\QueueDlqGuard\Data\ReplayFilter;
use AdamBlansett\QueueDlqGuard\Services\DlqInspector;
use Illuminate\Console\Command;

final class QuarantineDlqCommand extends Command
{
    protected $signature = 'queue:dlq:quarantine
        {--queue= : Filter quarantined jobs by queue name}
        {--export= : File path to export quarantined poison jobs (JSON or CSV)}
        {--format=json : Export format (json or csv)}';

    protected $description = 'List quarantined poison jobs and optionally export them to JSON or CSV';

    public function handle(DlqInspector $inspector): int
    {
        $format = strtolower(trim((string) ($this->option('format') ?? 'json')));
        $exportOption = $this->option('export');
        $exportPath = is_string($exportOption) && trim($exportOption) !== '' ? trim($exportOption) : null;

        if (!in_array($format, ['json', 'csv'], true)) {
            $this->error("Unsupported export format \"{$format}\". Expected \"json\" or \"csv\".");

            return self::FAILURE;
        }

        $queueOpt = $this->option('queue');
        $filter = new ReplayFilter(
            queue: is_string($queueOpt) && $queueOpt !== '' ? $queueOpt : null,
        );

        $report = $inspector->inspect(
            filter: $filter,
            checkThresholds: false,
        );

        $quarantined = [];
        foreach ($report['records'] as $record) {
            $classification = $report['classifications'][$record->id] ?? null;
            if ($classification === null || !$classification->isPoison) {
                continue;
            }

            $quarantined[] = [
                'id' => $record->id,
                'uuid' => $record->uuid,
                'connection' => $record->connection,
                'queue' => $record->queue,
                'job_class' => $record->jobClass,
                'exception_class' => $record->exceptionClass,
                'signature_hash' => $classification->signatureHash,
                'risk_level' => $classification->riskLevel,
                'reasons' => $classification->reasons,
                'failed_at' => $record->failedAt->toIso8601String(),
                'exception_message' => $record->exceptionMessage,
            ];
        }

        $count = count($quarantined);
        $this->info("Quarantined Poison Jobs: {$count} job(s).");

        if ($count === 0) {
            $this->comment('No quarantined poison jobs matched the current filter.');
        } else {
            $rows = array_map(static fn (array $item): array => [
                (string) $item['id'],
                $item['uuid'] ?? '-',
                $item['queue'],
                $item['job_class'],
                $item['exception_class'],
                $item['signature_hash'],
                strtoupper($item['risk_level']),
            ], $quarantined);

            $this->table(
                ['ID', 'UUID', 'Queue', 'Job Class', 'Exception', 'Signature', 'Risk'],
                $rows,
            );
        }

        if ($exportPath !== null) {
            if (!$this->writeExport($exportPath, $format, $quarantined)) {
                $this->error("Failed to write quarantined jobs export to {$exportPath}.");

                return self::FAILURE;
            }

            $this->info("Exported {$count} quarantined job(s) to {$exportPath} ({$format}).");
        }

        return self::SUCCESS;
    }

    /**
     * @param list<array{
     *   id: int,
     *   uuid: ?string,
     *   connection: string,
     *   queue: string,
     *   job_class: string,
     *   exception_class: string,
     *   signature_hash: string,
     *   risk_level: string,
     *   reasons: list<string>,
     *   failed_at: string,
     *   exception_message: string
     * }> $items
     */
    private function writeExport(string $path, string $format, array $items): bool
    {
        $dir = dirname($path);
        if ($dir !== '' && !is_dir($dir) && !mkdir($dir, 0777, true) && !is_dir($dir)) {
            return false;
        }

        if ($format === 'json') {
            $encoded = json_encode($items, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

            return file_put_contents($path, $encoded . "\n") !== false;
        }

        $handle = fopen($path, 'wb');
        if ($handle === false) {
            return false;
        }

        try {
            $headers = [
                'id',
                'uuid',
                'connection',
                'queue',
                'job_class',
                'exception_class',
                'signature_hash',
                'risk_level',
                'reasons',
                'failed_at',
                'exception_message',
            ];
            fputcsv($handle, $headers, ',', '"', '\\');

            foreach ($items as $item) {
                fputcsv($handle, [
                    (string) $item['id'],
                    $item['uuid'] ?? '',
                    $item['connection'],
                    $item['queue'],
                    $item['job_class'],
                    $item['exception_class'],
                    $item['signature_hash'],
                    $item['risk_level'],
                    implode('; ', $item['reasons']),
                    $item['failed_at'],
                    $item['exception_message'],
                ], ',', '"', '\\');
            }
        } finally {
            fclose($handle);
        }

        return true;
    }
}
