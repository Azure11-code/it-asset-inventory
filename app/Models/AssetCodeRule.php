<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Collection;

class AssetCodeRule extends Model
{
    protected $fillable = [
        'label', 'prefix_start', 'prefix_end', 'category_id', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'prefix_start' => 'integer',
        'prefix_end'   => 'integer',
        'is_active'    => 'boolean',
        'sort_order'   => 'integer',
    ];

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The next asset tag this rule should hand out, or null when its range
     * has nothing left. Format: {YEAR}AIM{4-digit-number}
     *
     * Numbers restart every year, which is how the fleet is actually
     * numbered, so only this year's tags are consulted.
     */
    public function nextTag(?int $year = null): ?array
    {
        $year   = $year ?: (int) date('Y');
        $prefix = "{$year}AIM";

        $used = $this->numbersInUse($prefix);

        // Carry on after the last number in use — the way the numbers are
        // read off a shelf, and what someone picking the rule expects to see.
        $next = $used->isEmpty() ? $this->prefix_start : $used->max() + 1;

        // Past the end of the range, drop back to the lowest number nobody
        // has. Without this a single asset numbered near the top would report
        // the whole range as full while most of it stood empty.
        if ($next > $this->prefix_end) {
            $next = $this->firstFreeNumber($used);
        }

        if ($next === null || $next > $this->prefix_end) {
            return null;
        }

        return [
            'number'    => $next,
            'formatted' => $prefix . str_pad($next, 4, '0', STR_PAD_LEFT),
            'year'      => $year,
        ];
    }

    /**
     * Every number inside this rule's range that already has an asset on it,
     * for one year.
     *
     * Removed assets count too: the row stays in the table, so the form's own
     * uniqueness check still refuses the tag. Offering it would fill the
     * field in and then reject what it filled in.
     */
    private function numbersInUse(string $prefix): Collection
    {
        return Asset::withTrashed()
            ->where('asset_tag', 'like', "{$prefix}%")
            ->pluck('asset_tag')
            ->map(function (string $tag) use ($prefix) {
                // "2026AIM0500-01" is the desktop of the set numbered 500:
                // the suffix names the piece, not the number. Reading the
                // whole tag as one number made every set piece invisible, and
                // the rule then offered a number already on two labels.
                return preg_match('/^' . preg_quote($prefix, '/') . '(\d+)/', $tag, $match)
                    ? (int) $match[1]
                    : null;
            })
            ->filter(fn ($n) => $n !== null && $n >= $this->prefix_start && $n <= $this->prefix_end)
            ->unique()
            ->values();
    }

    /** The lowest number in the range nobody has, or null when there is none. */
    private function firstFreeNumber(Collection $used): ?int
    {
        $taken = array_flip($used->all());

        for ($n = $this->prefix_start; $n <= $this->prefix_end; $n++) {
            if (! isset($taken[$n])) {
                return $n;
            }
        }

        return null;
    }
}
