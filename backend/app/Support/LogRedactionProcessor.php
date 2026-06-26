<?php

namespace App\Support;

use Illuminate\Log\Logger;
use Monolog\LogRecord;

class LogRedactionProcessor
{
    private const SENSITIVE_KEYS = [
        'access_token',
        'api_key',
        'api_secret',
        'password',
        'secret',
        'token',
        'authorization',
        'refresh_token',
    ];

    public function __invoke(Logger $logger): void
    {
        $logger->getLogger()->pushProcessor(function (array|LogRecord $record): array|LogRecord {
            if ($record instanceof LogRecord) {
                return $record->with(
                    context: $this->redactArray($record->context),
                    extra: $this->redactArray($record->extra),
                );
            }

            return $this->redactRecordArray($record);
        });
    }

    private function redactRecordArray(array $record): array
    {
        if (isset($record['context']) && is_array($record['context'])) {
            $record['context'] = $this->redactArray($record['context']);
        }

        if (isset($record['extra']) && is_array($record['extra'])) {
            $record['extra'] = $this->redactArray($record['extra']);
        }

        return $record;
    }

    private function redactArray(array $data): array
    {
        foreach ($data as $key => $value) {
            if ($this->isSensitive($key)) {
                $data[$key] = '[REDACTED]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redactArray($value);
            }
        }

        return $data;
    }

    private function isSensitive(string $key): bool
    {
        $lower = strtolower($key);

        foreach (self::SENSITIVE_KEYS as $pattern) {
            if (str_contains($lower, $pattern)) {
                return true;
            }
        }

        return false;
    }
}
