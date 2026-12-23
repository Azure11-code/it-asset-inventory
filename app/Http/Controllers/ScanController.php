<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Condition;
use App\Models\Employee;
use App\Models\Location;
use Illuminate\Http\Request;
use Inertia\Inertia;

class ScanController extends Controller
{
    /**
     * Shortest string that may be treated as a tag when recovering one
     * from a polluted lookup. Without a floor, an asset tagged "A" would
     * answer for every scan that happened to start with an A.
     */
    private const SHORTEST_TAG = 4;

    /** Camera + manual-entry scan page. */
    public function index()
    {
        return Inertia::render('Scan/Index');
    }


    /**
     * The asset a scanned tag refers to, forgiving of a tag with the rest
     * of the sticker stuck to the end of it.
     *
     * A phone's camera reads the whole QR code — the link and the lines of
     * text under it — and builds one URL from it, because a URL parser
     * drops the newlines between them. The lookup then arrives asking for
     * "2026AIM0407PRINTER 2026AIM0407S/N E81467H6X112258".
     *
     * New stickers end their link with a '#' so the folded-in text lands in
     * the fragment, which never reaches a server. This is here for the ones
     * already printed and stuck to devices, which cannot be fixed that way.
     */
    private function findByTag(string $tag): ?Asset
    {
        $asset = Asset::where('asset_tag', $tag)
            ->orWhere('asset_tag', strtoupper($tag))
            ->first();

        if ($asset || mb_strlen($tag) < self::SHORTEST_TAG) {
            return $asset;
        }

        // The longest recorded tag this string begins with. Longest, so
        // that a set piece ("…-01") is preferred over the bare number it
        // is built on rather than the other way round.
        return Asset::whereRaw('? LIKE CONCAT(asset_tag, ?)', [strtoupper($tag), '%'])
            ->whereRaw('CHAR_LENGTH(asset_tag) >= ?', [self::SHORTEST_TAG])
            ->orderByRaw('CHAR_LENGTH(asset_tag) DESC')
            ->first();
    }

    /** Lookup by tag, render the result page (details + inline action forms). */
    public function lookup(Request $request)
    {
        $tag = trim((string) $request->query('tag'));

        if ($tag === '') {
            return Inertia::render('Scan/Result', ['asset' => null, 'searched' => '']);
        }

        $asset = $this->findByTag($tag)
            ?->loadMissing([
                'brand:id,name', 'category:id,name',
                'condition:id,name,tone',
                'currentHolder:id,first_name,middle_name,last_name,department_id',
                'currentHolder.department:id,name',
                'currentLocation:id,name',
                'department:id,name',
            ]);

        return Inertia::render('Scan/Result', [
            'searched' => $tag,
            'asset'    => $asset ? [
                'id'              => $asset->id,
                'asset_tag'       => $asset->asset_tag,
                'serial_number'   => $asset->serial_number,
                'model'           => $asset->model,
                'category'        => $asset->category ? ['id' => $asset->category->id, 'name' => $asset->category->name] : null,
                'brand'           => $asset->brand ? ['id' => $asset->brand->id, 'name' => $asset->brand->name] : null,
                'current_status'  => $asset->current_status,
                'current_holder'  => $asset->currentHolder ? [
                    'id'         => $asset->currentHolder->id,
                    'full_name'  => $asset->currentHolder->full_name,
                    'department' => $asset->currentHolder->department?->name,
                ] : null,
                'current_location'=> $asset->currentLocation ? ['id' => $asset->currentLocation->id, 'name' => $asset->currentLocation->name] : null,
                'department'      => $asset->department ? ['id' => $asset->department->id, 'name' => $asset->department->name] : null,
                'purchase_date'   => $asset->purchase_date?->format('Y-m-d'),
                'deployment_date' => $asset->deployment_date?->format('Y-m-d'),
                'warranty_until'  => $asset->warranty_until?->format('Y-m-d'),
                'notes'           => $asset->notes,
            ] : null,
            'lookups' => $asset ? [
                'employees'  => Employee::where('status', 'active')->orderBy('last_name')
                                    ->get(['id','first_name','middle_name','last_name'])
                                    ->map(fn ($e) => ['id' => $e->id, 'name' => $e->full_name])->values(),
                'locations'  => Location::select('id', 'name')->orderBy('name')->get(),
                'conditions' => Condition::where('is_active', true)->select('id', 'name', 'tone')->orderBy('sort_order')->get(),
            ] : null,
        ]);
    }
}
