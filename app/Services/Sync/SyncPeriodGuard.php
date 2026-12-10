<?php

namespace App\Services\Sync;

use App\Enums\BusinessPeriodStatus;
use App\Exceptions\SyncClosedPeriodException;
use App\Exceptions\SyncTransientException;
use App\Models\BusinessPeriod;
use App\Models\Shop;
use Illuminate\Database\Eloquent\Collection;

class SyncPeriodGuard
{
    /**
     * Lock shop business periods in deterministic PRIMARY id ASC order and validate intended_business_date (Q5, R-Q1).
     *
     * Rules:
     * 1. If the shop has no business periods at all -> returns [latest_period => null, active_period => null].
     * 2. If a period exists for intended_business_date and is OPEN -> exact match!
     * 3. If a period exists for intended_business_date and is CLOSED -> SyncClosedPeriodException (awaiting_resolution).
     * 4. If an OPEN period exists with business_date > intended_business_date, or latest CLOSED period >= intended_business_date
     *    -> NEVER silently post into a later period! Throws SyncClosedPeriodException (awaiting_resolution).
     * 5. If intended_business_date > latestPeriod.business_date -> future/unopened period -> SyncTransientException (retry_wait).
     *
     * @return array{latest_period: ?BusinessPeriod, active_period: ?BusinessPeriod}
     */
    public function resolveAndLockForIntendedDate(Shop $lockedShop, string $intendedBusinessDate): array
    {
        /** @var Collection<int, BusinessPeriod> $periods */
        $periods = BusinessPeriod::query()
            ->where('shop_id', $lockedShop->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($periods->isEmpty()) {
            return [
                'latest_period' => null,
                'active_period' => null,
            ];
        }

        /** @var BusinessPeriod $latestPeriod */
        $latestPeriod = $periods->sortByDesc('period_number')->first();

        /** @var BusinessPeriod|null $matchedDatePeriod */
        $matchedDatePeriod = $periods->first(
            static fn (BusinessPeriod $p): bool => $p->business_date->toDateString() === $intendedBusinessDate
        );

        if ($matchedDatePeriod !== null) {
            if ($matchedDatePeriod->status === BusinessPeriodStatus::OPEN) {
                return [
                    'latest_period' => $latestPeriod,
                    'active_period' => $matchedDatePeriod,
                ];
            }

            throw SyncClosedPeriodException::forDate($intendedBusinessDate, (int) $matchedDatePeriod->id);
        }

        /** @var BusinessPeriod|null $openPeriod */
        $openPeriod = $periods->first(
            static fn (BusinessPeriod $p): bool => $p->status === BusinessPeriodStatus::OPEN
        );

        if ($openPeriod !== null && $intendedBusinessDate < $openPeriod->business_date->toDateString()) {
            /** @var BusinessPeriod|null $closedRef */
            $closedRef = $periods
                ->filter(static fn (BusinessPeriod $p): bool => $p->status === BusinessPeriodStatus::CLOSED)
                ->sortByDesc('period_number')
                ->first();

            throw SyncClosedPeriodException::forDate($intendedBusinessDate, $closedRef?->id);
        }

        if ($intendedBusinessDate <= $latestPeriod->business_date->toDateString()) {
            throw SyncClosedPeriodException::forDate($intendedBusinessDate, (int) $latestPeriod->id);
        }

        throw new SyncTransientException(
            "Target business period for {$intendedBusinessDate} is not open yet.",
            'TARGET_BUSINESS_PERIOD_NOT_OPEN'
        );
    }
}
