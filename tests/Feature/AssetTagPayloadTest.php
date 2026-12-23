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
 * string and cannot tell the two apart, so it holds both — and what it holds
 * is what the printed label has no room for: the rest of the set, who holds
 * it, and what is inside it.
 */
class AssetTagPayloadTest extends TestCase
{
    use DatabaseTransactions;

    private Category $desktops;
    private Category $monitors;
    private Employee $holder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->desktops = Category::create(['name' => 'ZZ Desktop', 'slug' => 'zz-desktop-p', 'prefix' => 'ZZD']);
        $this->monitors = Category::create(['name' => 'ZZ Monitor', 'slug' => 'zz-monitor-p', 'prefix' => 'ZZM']);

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
     * The old printed stickers listed the desktop's serial and the monitor's
     * serial together. The tag has room for one, so the code carries the set.
     */
    public function test_both_pieces_of_a_set_are_listed(): void
    {
        $desktop = $this->make('2099AIM7700-01', $this->desktops, ['serial_number' => 'DESK-123']);
        $this->make('2099AIM7700-02', $this->monitors, ['serial_number' => 'MON-456']);

        $payload = $this->payloadFor($desktop);

        $this->assertStringContainsString('SET 2099AIM7700', $payload);
        $this->assertStringContainsString('DESK-123', $payload);
        $this->assertStringContainsString('MON-456', $payload,
            'the partner serial is the whole reason the set is in the code');
    }

    /** Read from the monitor's sticker, the set reads the same way. */
    public function test_either_piece_of_a_set_shows_the_whole_set(): void
    {
        $this->make('2099AIM7710-01', $this->desktops, ['serial_number' => 'DESK-777']);
        $monitor = $this->make('2099AIM7710-02', $this->monitors, ['serial_number' => 'MON-888']);

        $payload = $this->payloadFor($monitor);

        $this->assertStringContainsString('DESK-777', $payload);
        $this->assertStringContainsString('MON-888', $payload);
    }

    /**
     * A three-digit suffix is a sequence number, not a set.
     *
     * TEMP-SV-001 through -007 are seven separate servers. Treating the
     * suffix as a set marker would glue them into one bogus seven-piece set.
     */
    public function test_a_three_digit_suffix_is_not_a_set(): void
    {
        $server = $this->make('ZZTEMP-SV-001', $this->desktops, ['serial_number' => 'SRV-1']);
        $this->make('ZZTEMP-SV-002', $this->desktops, ['serial_number' => 'SRV-2']);

        $payload = $this->payloadFor($server);

        $this->assertStringNotContainsString('SET ', $payload);
        $this->assertStringNotContainsString('SRV-2', $payload,
            'a different server is not part of this one');
        $this->assertStringContainsString('SRV-1', $payload);
    }

    /** A piece whose partner was never recorded stands on its own. */
    public function test_a_lone_piece_falls_back_to_its_own_details(): void
    {
        $lone = $this->make('2099AIM7720-02', $this->monitors, ['serial_number' => 'ONLY-1']);

        $payload = $this->payloadFor($lone);

        $this->assertStringNotContainsString('SET ', $payload);
        $this->assertStringContainsString('ONLY-1', $payload);
    }

    public function test_the_holder_and_department_are_carried(): void
    {
        $asset = $this->make('ZZP-0002', $this->desktops, [
            'serial_number'     => 'SN-2',
            'current_holder_id' => $this->holder->id,
            'current_status'    => 'assigned',
        ]);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('HOLDER Juan Dela Cruz', $payload);
        $this->assertStringContainsString('ZZ Payload', $payload);
    }

    /** Specs are shortened the way the accountability form shortens them. */
    public function test_the_specs_are_tidied_before_they_go_in(): void
    {
        $asset = $this->make('ZZP-0003', $this->desktops, [
            'serial_number'  => 'SN-3',
            'specifications' => [
                ['key' => 'Processor', 'value' => '12th Gen Intel(R) Core(TM) i5-12400'],
                ['key' => 'Ram',       'value' => '8 GB'],
                ['key' => 'Storage 1', 'value' => '512 GB SSD'],
                ['key' => 'OS Name',   'value' => 'Windows 11 Pro'],
            ],
        ]);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('SPEC Intel i5-12400 / 8GB / 512GB SSD / Win 11 Pro', $payload);
    }

    /**
     * The code must never get so dense it stops scanning.
     *
     * Past the budget the perishable lines go first — specs, then the holder
     * — because the link still answers for those and stays current.
     */
    public function test_an_overlong_payload_is_trimmed_rather_than_left_to_get_denser(): void
    {
        $asset = $this->make('2099AIM7730-01', $this->desktops, [
            'serial_number'     => str_repeat('S', 40),
            'current_holder_id' => $this->holder->id,
            'specifications'    => [
                ['key' => 'Processor', 'value' => str_repeat('P', 90)],
                ['key' => 'Storage 1', 'value' => str_repeat('D', 90)],
            ],
        ]);
        $this->make('2099AIM7730-02', $this->monitors, ['serial_number' => str_repeat('M', 40)]);

        $payload = $this->payloadFor($asset);

        $this->assertLessThanOrEqual(AssetTagPayload::BUDGET, mb_strlen($payload),
            'a code denser than the budget stops scanning off a printed label');
        $this->assertStringNotContainsString('SPEC ', $payload, 'the specs go first');
        $this->assertStringContainsString('/scan/lookup', $payload, 'the link always survives');
    }

    /** Whatever else is dropped, the link is never dropped. */
    public function test_the_link_survives_even_an_absurd_asset(): void
    {
        $asset = $this->make('ZZP-0004', $this->desktops, [
            'serial_number' => str_repeat('X', 240),
            'specifications' => [['key' => 'Processor', 'value' => str_repeat('Y', 240)]],
        ]);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('/scan/lookup', $payload);
        $this->assertLessThanOrEqual(AssetTagPayload::BUDGET, mb_strlen($payload));
    }

    /** A missing date is said plainly rather than left blank. */
    public function test_missing_dates_read_as_not_available(): void
    {
        $asset = $this->make('ZZP-0005', $this->desktops, ['serial_number' => 'SN-5']);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('PURCHASED N/A', $payload);
        $this->assertStringContainsString('DEPLOYED  N/A', $payload);
    }

    /** The asset page ships the payload, which is what the sticker renders. */
    public function test_the_asset_page_ships_the_payload_for_the_sticker(): void
    {
        $asset = $this->make('2099AIM7740-01', $this->desktops, ['serial_number' => 'PAGE-1']);
        $this->make('2099AIM7740-02', $this->monitors, ['serial_number' => 'PAGE-2']);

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
        $this->assertStringContainsString('PAGE-2', $payload,
            'the sticker needs the partner serial the label has no room for');
    }

    /**
     * Month, then day, then year — never the machine ordering.
     *
     * A date that leads with the year is unreadable at a glance on a sticker,
     * and one that leads with the day is worse: 06/05 is read as June 5 here,
     * so the wrong order is not obviously wrong, it is quietly wrong.
     */
    public function test_dates_lead_with_the_month(): void
    {
        $asset = $this->make('ZZP-0006', $this->desktops, [
            'serial_number'   => 'SN-6',
            'purchase_date'   => '2025-06-05',
            'deployment_date' => '2026-10-21',
        ]);

        $payload = $this->payloadFor($asset);

        $this->assertStringContainsString('PURCHASED 06/05/2025', $payload);
        $this->assertStringContainsString('DEPLOYED  10/21/2026', $payload);
        $this->assertStringNotContainsString('2025-06-05', $payload,
            'the year must not lead the date');
    }

    /** Writing the date month-first must not cost the code any detail. */
    public function test_the_readable_date_is_no_longer_than_the_machine_one(): void
    {
        $this->assertSame(
            strlen('2026-10-21'),
            strlen(date(\App\Services\AssetTagPayload::DATE_FORMAT, mktime(0, 0, 0, 10, 21, 2026))),
            'a longer date would push the specs out of the code'
        );
    }
}
