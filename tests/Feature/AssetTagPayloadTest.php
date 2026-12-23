<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Services\AssetTagPayload;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * What the sticker's QR code carries.
 *
 * Scanned in the warehouse with no signal, the code can only show what is
 * inside it; scanned at a desk, the link is the point. It is one fixed
 * string and cannot tell the two apart, so it holds both.
 *
 * It holds little, and that is the design. Every character put into a QR
 * code makes its printed squares finer, and a code a phone cannot read
 * carries nothing at all. These tests mostly guard the ceiling.
 */
class AssetTagPayloadTest extends TestCase
{
    use DatabaseTransactions;

    /**
     * Characters a QR code holds at each version, byte mode, error
     * correction level M — the level the sticker is drawn at.
     *
     * The version fixes the grid: version 1 is 21x21 squares and each
     * version after adds 4 to a side. This is what ties a character count
     * to a printed square size, and so to whether a phone can read it.
     */
    private const CAPACITY_AT_LEVEL_M = [
        1 => 14, 2 => 26, 3 => 42, 4 => 62, 5 => 84, 6 => 106,
        7 => 122, 8 => 152, 9 => 180, 10 => 213, 11 => 251, 12 => 287,
    ];

    /** The sticker prints 7.71 cm wide and the code takes 216 of its 600 units. */
    private const QR_WIDTH_MM = 216 / 600 * 77.1;

    /**
     * Below about this, a phone camera stops resolving the squares off a
     * print. It is the number the whole budget exists to stay above.
     */
    private const LEGIBLE_SQUARE_MM = 0.5;

    private Category $desktops;
    private Employee $holder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->desktops = Category::create(['name' => 'ZZ Desktop', 'slug' => 'zz-desktop-p', 'prefix' => 'ZZD']);

        $department   = Department::create(['code' => 'ZZPY', 'name' => 'ZZ Payload']);
        $this->holder = Employee::create([
            'employee_no' => 'ZZP-001', 'first_name' => 'Juan', 'last_name' => 'Dela Cruz',
            'department_id' => $department->id, 'status' => 'active',
        ]);
    }

    private function make(string $tag, Category $category, array $attributes = []): Asset
    {
        return Asset::create(array_merge([
            'asset_tag'      => $tag,
            'category_id'    => $category->id,
            'current_status' => 'in_stock',
        ], $attributes));
    }

    private function payloadFor(Asset $asset): string
    {
        $asset->load(['category', 'currentHolder.department']);

        return app(AssetTagPayload::class)->for($asset);
    }

    /** Squares to a side for a payload of this length. */
    private function squaresPerSide(int $length): int
    {
        foreach (self::CAPACITY_AT_LEVEL_M as $version => $capacity) {
            if ($length <= $capacity) {
                return 17 + 4 * $version;
            }
        }

        $this->fail("A payload of {$length} characters does not fit a code this sticker can print.");
    }

    public function test_the_link_comes_first_so_a_scanner_offers_it(): void
    {
        $asset = $this->make('ZZP-0001', $this->desktops, ['serial_number' => 'SN-1']);

        $first = explode("\n", $this->payloadFor($asset))[0];

        $this->assertStringContainsString('/scan/lookup', $first);
        $this->assertStringContainsString('ZZP-0001', $first);
        $this->assertStringStartsWith('http', $first,
            'a scanner only offers to open the link when it leads');
    }

    /**
     * The one thing the code must say offline: which device this is.
     *
     * Read with no signal, the link is just text. What makes the scan worth
     * anything out in a warehouse is the type, the code and the serial.
     */
    public function test_the_device_is_identified_in_plain_text(): void
    {
        $asset = $this->make('ZZP-0002', $this->desktops, ['serial_number' => 'SN-2']);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('ZZ DESKTOP ZZP-0002', $payload);
        $this->assertStringContainsString('S/N SN-2', $payload);
    }

    /** A missing serial is said plainly rather than left out. */
    public function test_a_missing_serial_is_said_rather_than_omitted(): void
    {
        $asset = $this->make('ZZP-0003', $this->desktops);

        $this->assertStringContainsString('S/N N/A', $this->payloadFor($asset),
            'left out, a reader cannot tell whether the code dropped it');
    }

    public function test_the_holder_and_department_are_carried_when_they_fit(): void
    {
        $asset = $this->make('ZZP-4', $this->desktops, [
            'serial_number'     => 'SN-4',
            'current_holder_id' => $this->holder->id,
            'current_status'    => 'assigned',
        ]);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('Juan Dela Cruz', $payload);
        $this->assertStringContainsString('ZZ Payload', $payload);
    }

    /**
     * The holder is the first line dropped when the code runs out of room.
     *
     * It is also the line that stops being true on its own: the sticker
     * stays on the device when the device changes hands. The link answers
     * the question correctly for as long as the sticker lasts.
     */
    public function test_the_holder_gives_way_before_the_code_gets_denser(): void
    {
        $asset = $this->make('ZZP-0005', $this->desktops, [
            'serial_number'     => str_repeat('S', 60),
            'current_holder_id' => $this->holder->id,
            'current_status'    => 'assigned',
        ]);

        $payload = $this->payloadFor($asset);

        $this->assertLessThanOrEqual(AssetTagPayload::BUDGET, mb_strlen($payload));
        $this->assertStringNotContainsString('Juan Dela Cruz', $payload);
        $this->assertStringContainsString('/scan/lookup', $payload, 'the link always survives');
    }

    /** Whatever else is dropped, the link is never dropped. */
    public function test_the_link_survives_even_an_absurd_asset(): void
    {
        $asset = $this->make('ZZP-0006', $this->desktops, [
            'serial_number' => str_repeat('X', 240),
        ]);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('/scan/lookup', $payload);
        $this->assertLessThanOrEqual(AssetTagPayload::BUDGET, mb_strlen($payload));
    }

    /**
     * The budget has to keep the printed squares big enough to scan.
     *
     * This is the test that explains the number. Raising BUDGET past the
     * point where the squares fall under half a millimetre brings back
     * exactly the failure it was lowered to fix: a sticker that looks
     * right and that no phone will read.
     */
    public function test_the_budget_keeps_the_printed_squares_legible(): void
    {
        $squares = $this->squaresPerSide(AssetTagPayload::BUDGET);
        $perSquare = self::QR_WIDTH_MM / $squares;

        $this->assertGreaterThanOrEqual(self::LEGIBLE_SQUARE_MM, $perSquare, sprintf(
            'at %d characters the code is %dx%d squares, %.2f mm each — too fine to scan off a print',
            AssetTagPayload::BUDGET, $squares, $squares, $perSquare
        ));
    }

    /** And every real asset has to stay inside that budget, not just the ceiling. */
    public function test_a_fully_loaded_asset_still_prints_a_legible_code(): void
    {
        $asset = $this->make('2099AIM7799-01', $this->desktops, [
            'serial_number'     => 'T3M0PH0150938ND',
            'current_holder_id' => $this->holder->id,
            'current_status'    => 'assigned',
            'purchase_date'     => '2025-06-05',
            'deployment_date'   => '2026-10-21',
            'specifications'    => [
                ['key' => 'Processor', 'value' => '12th Gen Intel(R) Core(TM) i5-12400'],
                ['key' => 'OS Name',   'value' => 'Windows 11 Pro'],
            ],
        ]);

        $squares = $this->squaresPerSide(mb_strlen($this->payloadFor($asset)));

        $this->assertGreaterThanOrEqual(
            self::LEGIBLE_SQUARE_MM,
            self::QR_WIDTH_MM / $squares,
            'a real asset with everything filled in must still scan'
        );
    }

    /** The asset page ships the payload, which is what the sticker renders. */
    public function test_the_asset_page_ships_the_payload_for_the_sticker(): void
    {
        $asset = $this->make('2099AIM7740-01', $this->desktops, ['serial_number' => 'PAGE-1']);

        $admin = \App\Models\User::create([
            'name' => 'Tag Testzzz', 'username' => 'tagtestzzz',
            'email' => 'tagtestzzz@example.test',
            'password' => bcrypt('secret'), 'is_admin' => true,
        ]);

        $payload = $this->actingAs($admin)
            ->get("/assets/{$asset->id}")
            ->assertOk()
            ->viewData('page')['props']['asset']['tag_payload'];

        $this->assertStringContainsString('/scan/lookup', $payload);
        $this->assertStringContainsString('PAGE-1', $payload);
    }
}
