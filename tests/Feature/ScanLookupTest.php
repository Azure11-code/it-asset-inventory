<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * Looking an asset up from a scanned sticker.
 *
 * A phone's camera reads the whole QR code — the link and the lines of
 * text beneath it — and builds a single URL out of it, because a URL
 * parser drops the newlines. The lookup then arrives carrying the rest of
 * the sticker on the end of the tag, and used to find nothing at all.
 */
class ScanLookupTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private Category $printers;

    protected function setUp(): void
    {
        parent::setUp();

        $this->printers = Category::create(['name' => 'ZZ Printer', 'slug' => 'zz-printer-s', 'prefix' => 'ZZP']);

        $this->admin = User::create([
            'name' => 'Scan Testzzz', 'username' => 'scantestzzz',
            'email' => 'scantestzzz@example.test',
            'password' => bcrypt('secret'), 'is_admin' => true,
        ]);
    }

    private function lookup(string $tag): ?array
    {
        return $this->actingAs($this->admin)
            ->get('/scan/lookup?tag=' . urlencode($tag))
            ->assertOk()
            ->viewData('page')['props']['asset'];
    }

    public function test_a_clean_tag_is_found(): void
    {
        $this->make('ZZSCAN-0001');

        $this->assertSame('ZZSCAN-0001', $this->lookup('ZZSCAN-0001')['asset_tag']);
    }

    /**
     * The exact string the phone sent when this was reported.
     *
     * The sticker held three lines; the camera folded them into one URL
     * and the query string arrived with all of it in the tag.
     */
    public function test_a_tag_with_the_rest_of_the_sticker_stuck_to_it_is_found(): void
    {
        $this->make('ZZSCAN-0407', ['serial_number' => 'E81467H6X112258']);

        $scanned = 'ZZSCAN-0407ZZ PRINTER ZZSCAN-0407S/N E81467H6X112258';

        $this->assertSame('ZZSCAN-0407', $this->lookup($scanned)['asset_tag'],
            'the asset is on the other side of the junk, and it was found before');
    }

    /** A set piece beats the number it is built on. */
    public function test_the_longest_matching_tag_wins(): void
    {
        $this->make('ZZSCAN-0500');
        $this->make('ZZSCAN-0500-01');

        $this->assertSame('ZZSCAN-0500-01', $this->lookup('ZZSCAN-0500-01ZZ PRINTER junk')['asset_tag']);
        $this->assertSame('ZZSCAN-0500',    $this->lookup('ZZSCAN-0500ZZ PRINTER junk')['asset_tag']);
    }

    /** Guessing is still better than guessing wrong. */
    public function test_a_tag_belonging_to_nothing_still_finds_nothing(): void
    {
        $this->make('ZZSCAN-0600');

        $this->assertNull($this->lookup('ZZNOTHING-9999 and some words'));
    }

    /**
     * The link on a new sticker ends in '#', so whatever the camera folds
     * in lands in the fragment — and a fragment never reaches the server.
     */
    public function test_the_payload_link_ends_with_a_fragment_marker(): void
    {
        $asset = $this->make('ZZSCAN-0700', ['serial_number' => 'SN-700']);
        $asset->load('category');

        $link = explode("\n", app(\App\Services\AssetTagPayload::class)->for($asset))[0];

        $this->assertStringEndsWith('#', $link,
            'without this the sticker text is swallowed by the query string');
        $this->assertStringContainsString('tag=ZZSCAN-0700', $link);
    }

    private function make(string $tag, array $attributes = []): Asset
    {
        return Asset::create(array_merge([
            'asset_tag'      => $tag,
            'category_id'    => $this->printers->id,
            'current_status' => 'in_stock',
        ], $attributes));
    }
}
