<?php

namespace App\Services;

use App\Models\Asset;
use Illuminate\Support\Collection;

/**
 * The text encoded in an asset tag's QR code.
 *
 * A printed sticker is read in two situations, and the code has to serve
 * both: out in the warehouse with no signal, where the scanner can only show
 * what the code itself carries, and at a desk, where the link is the point.
 * A QR code cannot tell the two apart — it is one fixed string — so it holds
 * the readable details *and* the link, link first so scanners offer it.
 *
 * What goes in is what the label beside it cannot say: the other pieces of
 * the set, who holds it, what is inside it. The label already prints the
 * type, code, serial and dates.
 */
class AssetTagPayload
{
    /**
     * Characters a code may carry before its printed squares get too fine.
     *
     * At this length the code needs 65x65 squares, which on a 7.71 cm label
     * works out around 0.43 mm each — still comfortably above the ~0.4 mm
     * where phone cameras start to fail. Past it the details are trimmed
     * rather than the code allowed to get denser.
     */
    public const BUDGET = 287;

    /** A set suffix is exactly two digits; three digits is a sequence number. */
    private const SET_SUFFIX = '/-\d{2}$/';

    /** Month, then day, then year — never the machine ordering. */
    public const DATE_FORMAT = 'm/d/Y';

    public function for(Asset $asset): string
    {
        $link   = url('/scan/lookup?tag=' . urlencode((string) $asset->asset_tag));
        $set    = $this->setLines($asset);
        // No set? Then the asset's own name and serial still belong in the code.
        $own    = $set === [] ? $this->ownLines($asset) : [];
        // Month first, the way the dates are written everywhere else on the
        // sticker and on the accountability form. It costs nothing to read
        // well here: "10/21/2026" is the same ten characters as the machine
        // ordering it replaces, so no detail is pushed out of the code.
        $dates  = [
            'PURCHASED ' . ($asset->purchase_date?->format(self::DATE_FORMAT) ?: 'N/A'),
            'DEPLOYED  ' . ($asset->deployment_date?->format(self::DATE_FORMAT) ?: 'N/A'),
        ];
        $holder = $this->holderLine($asset);
        $spec   = $this->specLine($asset);

        // Richest first; the most perishable lines go first when it will not
        // fit. The link always survives — it is the one thing that stays
        // right when the asset is transferred or upgraded.
        $candidates = [
            [$link, ...$set, ...$own, ...$dates, ...$holder, ...$spec],
            [$link, ...$set, ...$own, ...$dates, ...$holder],
            [$link, ...$set, ...$own, ...$dates],
            [$link, ...$set, ...$own],
            [$link],
        ];

        foreach ($candidates as $lines) {
            $text = implode("\n", $lines);
            if (mb_strlen($text) <= self::BUDGET) {
                return $text;
            }
        }

        return $link;
    }

    /**
     * The pieces of the set this asset belongs to.
     *
     * A desktop and the monitor bought with it are tagged "-01" and "-02" on
     * one number. The old printed stickers listed both serials and the app's
     * tag has room for only one, so the code carries the rest.
     */
    private function setLines(Asset $asset): array
    {
        $tag  = (string) $asset->asset_tag;
        $base = preg_replace(self::SET_SUFFIX, '', $tag);

        if ($base === $tag) {
            return [];
        }

        $pieces = Asset::with('category:id,name')
            ->where('asset_tag', 'like', $base . '-%')
            ->orderBy('asset_tag')
            ->get(['id', 'asset_tag', 'serial_number', 'category_id'])
            ->filter(fn (Asset $a) => preg_match('/^' . preg_quote($base, '/') . '-\d{2}$/', $a->asset_tag));

        if ($pieces->count() < 2) {
            return [];
        }

        return array_merge(['SET ' . $base], $pieces->map(function (Asset $a) use ($base) {
            $suffix = substr($a->asset_tag, strlen($base));

            return trim(sprintf(
                '%s %s  S/N %s',
                strtoupper($a->category?->name ?: '?'),
                $suffix,
                $a->serial_number ?: 'N/A'
            ));
        })->values()->all());
    }

    private function ownLines(Asset $asset): array
    {
        return [
            trim(strtoupper((string) ($asset->category?->name ?: 'DEVICE')) . ' ' . $asset->asset_tag),
            'S/N ' . ($asset->serial_number ?: 'N/A'),
        ];
    }

    private function holderLine(Asset $asset): array
    {
        $holder = $asset->currentHolder?->full_name;
        if (! $holder) {
            return [];
        }

        $department = $asset->currentHolder?->department?->name;

        return ['HOLDER ' . $holder . ($department ? ' - ' . $department : '')];
    }

    /** Processor, memory, every drive, then the operating system. */
    private function specLine(Asset $asset): array
    {
        $specs = $this->specifications($asset);

        $bits = [];
        if ($cpu = $specs->get('processor'))             $bits[] = $this->tidyProcessor($cpu);
        if ($ram = $specs->get('ram') ?: $specs->get('memory')) $bits[] = $this->tidyCapacity($ram);

        $specs->filter(fn ($v, $k) => str_starts_with($k, 'storage'))
            ->sortKeys()
            ->each(function ($v) use (&$bits) { $bits[] = $this->tidyCapacity($v); });

        if ($os = $specs->get('os name'))                $bits[] = $this->tidyOs($os);

        $bits = array_values(array_filter($bits, fn ($b) => $b !== ''));

        return $bits ? ['SPEC ' . implode(' / ', $bits)] : [];
    }

    /** Keys were typed by hand, so they are matched loosely. */
    private function specifications(Asset $asset): Collection
    {
        return collect($asset->specifications ?? [])
            ->mapWithKeys(function ($s) {
                if (! is_array($s)) {
                    return [];
                }
                $key = rtrim(trim(strtolower((string) ($s['key'] ?? ''))), ':');

                return [$key => trim((string) ($s['value'] ?? ''))];
            })
            ->filter();
    }

    /** "12th Gen Intel(R) Core(TM) i5-12400" reads as "Intel i5-12400". */
    private function tidyProcessor(string $value): string
    {
        $value = preg_replace('/\(\s*[rR]\s*\)|\(\s*[tT][mM]\s*\)/', '', $value);
        $value = preg_replace('/\b\d+(st|nd|rd|th)\s+Gen(eration)?\b/i', '', $value);
        $value = preg_replace('/\bCore\b/i', '', $value);
        $value = preg_replace('/\(\s*\)/', '', $value);

        return trim(preg_replace('/\s{2,}/', ' ', $value));
    }

    /** "512 GB SSD" reads as "512GB SSD": a size is one word, not two. */
    private function tidyCapacity(string $value): string
    {
        return trim(preg_replace('/(\d+)\s+(GB|TB|MB)\b/i', '$1$2', $value));
    }

    /** Space on a label is short, and "Win 11 Pro" loses nothing. */
    private function tidyOs(string $value): string
    {
        return trim(preg_replace('/^Windows\s+/i', 'Win ', $value));
    }
}
