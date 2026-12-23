<?php

namespace App\Services;

use App\Models\Asset;

/**
 * The text encoded in an asset tag's QR code.
 *
 * A printed sticker is read in two situations, and the code has to serve
 * both: out in the warehouse with no signal, where the scanner can only show
 * what the code itself carries, and at a desk, where the link is the point.
 * A QR code cannot tell the two apart — it is one fixed string — so it holds
 * a few readable details *and* the link, link first so scanners offer it.
 *
 * It holds only a few. A QR code's squares get finer with every character
 * put into it, and a code a phone cannot read carries nothing at all. What
 * stays is what identifies the device — what it is, its code, its serial —
 * and, when there is room, who has it. The dates, the specifications and
 * the rest of the set were dropped: the label prints the dates beside the
 * code, and everything else is one tap away down the link.
 */
class AssetTagPayload
{
    /**
     * Characters a code may carry before its printed squares get too fine.
     *
     * At this length the code needs at most 45x45 squares, about 0.69 mm
     * each on a 7.71 cm label — well clear of the ~0.4 mm where phone
     * cameras start to fail. The budget this replaced was 287 characters,
     * which fit far more detail but drove the code to 65x65 and 0.43 mm
     * squares, and phones could not read it off the print at all.
     *
     * Raising this is not free: every 20 or so characters past it costs
     * another ring of squares and makes the printed code harder to scan.
     */
    public const BUDGET = 122;

    public function for(Asset $asset): string
    {
        $link = $this->link($asset);

        // Richest first. The holder goes first when it will not fit — it is
        // the one line that stops being true without the sticker changing.
        // The link always survives: it stays right whatever happens to the
        // asset, and it is what makes the rest reachable.
        $candidates = [
            [$link, $this->identityLine($asset), $this->serialLine($asset), ...$this->holderLine($asset)],
            [$link, $this->identityLine($asset), $this->serialLine($asset)],
            [$link, $this->identityLine($asset)],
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
     * The link, ending in a '#'.
     *
     * A phone's camera reads the whole sticker — link and text together —
     * and builds one URL out of it, because a URL parser quietly drops the
     * newlines between the lines. Without the '#' the rest of the sticker
     * is swallowed by the query string and the lookup arrives asking for
     * "2026AIM0407PRINTER 2026AIM0407S/N E81467H6X112258".
     *
     * With it, everything the camera folds in lands in the fragment, and a
     * fragment is never sent to a server. The query string stays clean
     * whatever follows it on the label.
     */
    private function link(Asset $asset): string
    {
        return url('/scan/lookup?tag=' . urlencode((string) $asset->asset_tag)) . '#';
    }

    /** "PRINTER 2026AIM0407" — what it is and which one it is. */
    private function identityLine(Asset $asset): string
    {
        $type = strtoupper((string) ($asset->category?->name ?: 'DEVICE'));

        return trim($type . ' ' . $asset->asset_tag);
    }

    /**
     * "S/N E81467H6X112258".
     *
     * Spelled out even when there is none, so a reader comparing the code
     * against the device knows the serial is missing rather than wondering
     * whether the code simply left it out.
     */
    private function serialLine(Asset $asset): string
    {
        return 'S/N ' . ($asset->serial_number ?: 'N/A');
    }

    /** Who has it, and where they work — dropped first when space runs short. */
    private function holderLine(Asset $asset): array
    {
        $holder = $asset->currentHolder?->full_name;
        if (! $holder) {
            return [];
        }

        $department = $asset->currentHolder?->department?->name;

        return [$holder . ($department ? ' - ' . $department : '')];
    }
}
