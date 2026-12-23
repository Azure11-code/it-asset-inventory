<?php

namespace App\Services;

use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * The condition an asset is assumed to be in, going by its age alone.
 *
 * One rule for every kind of device, set by the people who run the
 * inventory:
 *
 *     under 6 months   NEW
 *     6 months - 3 yrs GOOD
 *     3 - 5 yrs        FAIR
 *     over 5 yrs       POOR
 *
 * It is an assumption, not an observation. Age cannot see a cracked
 * screen or a dead fan, so whatever this returns is a starting point that
 * a person is expected to correct when the device says otherwise. Nothing
 * here writes to an asset on its own: the form offers it, the backfill
 * command applies it when asked, and both leave a hand-made choice alone.
 */
class AssetConditionByAge
{
    /**
     * The bands, youngest first. A band applies when the age in months is
     * under `under_months`; the last band catches everything past the rest.
     */
    public const BANDS = [
        ['under_months' => 6,    'condition' => 'NEW'],
        ['under_months' => 36,   'condition' => 'GOOD'],
        ['under_months' => 60,   'condition' => 'FAIR'],
        ['under_months' => null, 'condition' => 'POOR'],
    ];

    /**
     * The condition name for a purchase date, or null when there is no date.
     *
     * Null rather than a guess: 199 assets have no purchase date recorded,
     * and there is nothing to work from for those. Saying "NEW" because the
     * date is missing would be inventing a fact.
     */
    public function forPurchaseDate(?CarbonInterface $purchased, ?CarbonInterface $asOf = null): ?string
    {
        if (! $purchased) {
            return null;
        }

        $months = $this->ageInMonths($purchased, $asOf);

        foreach (self::BANDS as $band) {
            if ($band['under_months'] === null || $months < $band['under_months']) {
                return $band['condition'];
            }
        }

        return null;
    }

    /**
     * Whole months between the purchase and now.
     *
     * Taken as an absolute value: a purchase date typed a day into the
     * future is a typo, not a device that does not exist yet, and it should
     * still read as new rather than fall off the end of the bands.
     */
    public function ageInMonths(CarbonInterface $purchased, ?CarbonInterface $asOf = null): int
    {
        return (int) abs($purchased->diffInMonths($asOf ?: Carbon::now()));
    }

    /** The bands as the asset form needs them, to offer the same answer. */
    public function bands(): array
    {
        return self::BANDS;
    }
}
