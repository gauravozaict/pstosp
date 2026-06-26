<?php

namespace App\Services;

use Carbon\CarbonImmutable;

class DateFilterService
{
    /**
     * @return array<string, mixed>|array{error: string}
     */
    public function buildCreatedAtFilter(string $mode, ?string $after, ?string $before): array
    {
        if ($mode === 'after') {
            if (!$after) {
                return ['error' => 'The after date is required for mode=after'];
            }
            $gte = CarbonImmutable::createFromFormat('Y-m-d', $after)
                ->startOfDay()
                ->format('Y-m-d H:i:s');
            return ['date_add' => '>[' . $gte . ']'];
        }

        if ($mode === 'before') {
            if (!$before) {
                return ['error' => 'The before date is required for mode=before'];
            }
            $lte = CarbonImmutable::createFromFormat('Y-m-d', $before)
                ->endOfDay()
                ->format('Y-m-d H:i:s');
            return ['date_add' => '<[' . $lte . ']'];
        }

        if ($mode === 'between') {
            if (!$after || !$before) {
                return ['error' => 'Both after and before dates are required for mode=between'];
            }
            $from = CarbonImmutable::createFromFormat('Y-m-d', $after)->startOfDay();
            $to = CarbonImmutable::createFromFormat('Y-m-d', $before)->endOfDay();
            if ($from->greaterThan($to)) {
                return ['error' => 'The after date must be before or equal to the before date'];
            }
            return ['date_add' => '[' . $from->format('Y-m-d H:i:s') . ' ' . $to->format('Y-m-d H:i:s') . ']'];
        }

        return ['error' => 'Invalid mode: ' . $mode];
    }
}
