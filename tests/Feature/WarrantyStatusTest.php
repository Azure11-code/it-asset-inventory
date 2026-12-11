<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * What a warranty date means.
 *
 * The same three buckets are reported twice over: as a badge on each row,
 * worked out in PHP from the date, and as a figure on the dashboard that
 * links into a filtered list, worked out in SQL. Both have to say the same
 * thing about the same asset, or the list contradicts the badge on its own
 * rows — and every date has to land in exactly one bucket, or assets go
 * missing from all three.
 */
class WarrantyStatusTest extends TestCase
{
    use DatabaseTransactions;

    /** tag => [warranty_until, the bucket it belongs in] */
    private array $expected = [];

    protected function setUp(): void
    {
        parent::setUp();

        $category = Category::create(['name' => 'ZZ Warranty', 'slug' => 'zz-warranty', 'prefix' => 'ZZW']);
        $today    = Carbon::today();

        // The boundaries are the whole point: a day either side of "expired",
        // and a day either side of the 90-day horizon.
        $cases = [
            'ZZWAR-EXPIRED' => [$today->copy()->subDay(),      'expired'],
            'ZZWAR-LONGAGO' => [$today->copy()->subYears(2),   'expired'],
            'ZZWAR-TODAY'   => [$today->copy(),                'expiring_soon'],
            'ZZWAR-SOON'    => [$today->copy()->addDays(45),   'expiring_soon'],
            'ZZWAR-DAY90'   => [$today->copy()->addDays(90),   'expiring_soon'],
            'ZZWAR-DAY91'   => [$today->copy()->addDays(91),   'active'],
            'ZZWAR-ACTIVE'  => [$today->copy()->addYears(3),   'active'],
            'ZZWAR-NONE'    => [null,                          'unknown'],
        ];

        foreach ($cases as $tag => [$until, $bucket]) {
            Asset::create([
                'asset_tag'      => $tag,
                'category_id'    => $category->id,
                'current_status' => 'in_stock',
                'warranty_until' => $until?->toDateString(),
            ]);
            $this->expected[$tag] = $bucket;
        }
    }

    private ?User $admin = null;

    private function admin(): User
    {
        return $this->admin ??= User::create([
            'name' => 'Warranty Testzzz', 'username' => 'warrantytestzzz',
            'email' => 'warrantytestzzz@example.test',
            'password' => bcrypt('secret'), 'is_admin' => true,
        ]);
    }

    public function test_the_badge_reads_the_calendar(): void
    {
        foreach ($this->expected as $tag => $bucket) {
            $this->assertSame(
                $bucket,
                Asset::where('asset_tag', $tag)->first()->warranty_status,
                "{$tag} should read as \"{$bucket}\""
            );
        }
    }

    /**
     * A warranty three years out is not expiring soon. Getting this wrong
     * paints the whole fleet amber and the warning stops meaning anything.
     */
    public function test_a_warranty_years_away_is_not_expiring_soon(): void
    {
        $this->assertSame('active', Asset::where('asset_tag', 'ZZWAR-ACTIVE')->first()->warranty_status);
        $this->assertSame('active', Asset::where('asset_tag', 'ZZWAR-DAY91')->first()->warranty_status);
    }

    /** Every date belongs to one bucket — never two, never none. */
    public function test_every_warranty_date_falls_in_exactly_one_bucket(): void
    {
        foreach ($this->expected as $tag => $bucket) {
            if ($bucket === 'unknown') {
                continue;
            }

            $in = collect(['active', 'expiring_soon', 'expired'])
                ->filter(fn ($b) => Asset::warranty($b)->where('asset_tag', $tag)->exists())
                ->values()
                ->all();

            $this->assertSame([$bucket], $in,
                "{$tag} should be in exactly the \"{$bucket}\" bucket, but SQL puts it in: "
                . (implode(', ', $in) ?: 'none of them'));
        }
    }

    /**
     * The badge is worked out in PHP, the filter in SQL. A row the list hands
     * back under one bucket must not wear the badge of another.
     */
    public function test_the_badge_on_a_row_agrees_with_the_bucket_it_was_filtered_into(): void
    {
        foreach (['active', 'expiring_soon', 'expired'] as $bucket) {
            $response = $this->actingAs($this->admin())->get('/assets?' . http_build_query([
                'warranty' => $bucket,
                'search'   => 'ZZWAR-',
            ]));
            $response->assertOk();

            $rows = collect($response->viewData('page')['props']['assets']['data']);
            $this->assertTrue($rows->isNotEmpty(), "the \"{$bucket}\" filter returned no fixture rows at all");

            foreach ($rows as $row) {
                $this->assertSame($bucket, $row['warranty_status'],
                    "{$row['asset_tag']} came back under \"{$bucket}\" but its badge says \"{$row['warranty_status']}\"");
            }
        }
    }

    /** An asset with no warranty date is in no bucket, and says so. */
    public function test_an_asset_with_no_warranty_date_is_left_out(): void
    {
        $this->assertSame('unknown', Asset::where('asset_tag', 'ZZWAR-NONE')->first()->warranty_status);

        foreach (['active', 'expiring_soon', 'expired'] as $bucket) {
            $this->assertFalse(
                Asset::warranty($bucket)->where('asset_tag', 'ZZWAR-NONE')->exists(),
                "an asset with no warranty date must not count as \"{$bucket}\""
            );
        }
    }

    /** The three buckets together account for every asset that has a date. */
    public function test_the_buckets_account_for_every_asset_with_a_date(): void
    {
        $withDate = Asset::whereNotNull('warranty_until')->count();
        $bucketed = collect(['active', 'expiring_soon', 'expired'])
            ->sum(fn ($b) => Asset::warranty($b)->count());

        $this->assertSame($withDate, $bucketed,
            'the three warranty buckets should add up to every asset that has a warranty date');
    }
}
