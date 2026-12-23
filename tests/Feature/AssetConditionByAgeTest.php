<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Condition;
use App\Services\AssetConditionByAge;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The condition an asset is assumed to be in, going by its age.
 *
 *     under 6 months   NEW
 *     6 months - 3 yrs GOOD
 *     3 - 5 yrs        FAIR
 *     over 5 yrs       POOR
 *
 * The boundaries are where this goes wrong quietly, so they are pinned to
 * the day rather than tested somewhere comfortably inside each band.
 */
class AssetConditionByAgeTest extends TestCase
{
    use DatabaseTransactions;

    private AssetConditionByAge $rule;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rule = app(AssetConditionByAge::class);
    }

    public static function ages(): array
    {
        return [
            'bought today'              => [0,  'NEW'],
            'a day short of 6 months'   => [1,  'NEW'],
            'exactly 6 months'          => [2,  'GOOD'],
            'a day short of 3 years'    => [3,  'GOOD'],
            'exactly 3 years'           => [4,  'FAIR'],
            'a day short of 5 years'    => [5,  'FAIR'],
            'exactly 5 years'           => [6,  'POOR'],
            'ten years old'             => [7,  'POOR'],
        ];
    }

    #[DataProvider('ages')]
    public function test_each_age_falls_in_the_band_it_should(int $case, string $expected): void
    {
        $asOf = Carbon::parse('2026-12-23');

        $purchased = match ($case) {
            0 => $asOf->copy(),
            1 => $asOf->copy()->subMonths(6)->addDay(),
            2 => $asOf->copy()->subMonths(6),
            3 => $asOf->copy()->subYears(3)->addDay(),
            4 => $asOf->copy()->subYears(3),
            5 => $asOf->copy()->subYears(5)->addDay(),
            6 => $asOf->copy()->subYears(5),
            7 => $asOf->copy()->subYears(10),
        };

        $this->assertSame($expected, $this->rule->forPurchaseDate($purchased, $asOf));
    }

    /**
     * 199 assets have no purchase date. There is nothing to judge them by,
     * and answering "NEW" because a field is empty would invent a fact.
     */
    public function test_no_purchase_date_gives_no_answer(): void
    {
        $this->assertNull($this->rule->forPurchaseDate(null));
    }

    /** A date typed a day into the future is a typo, not an unborn device. */
    public function test_a_future_date_still_reads_as_new(): void
    {
        $asOf = Carbon::parse('2026-12-23');

        $this->assertSame('NEW', $this->rule->forPurchaseDate($asOf->copy()->addDays(3), $asOf));
    }

    /** Every band has a condition to point at, or the backfill cannot run. */
    public function test_every_band_names_a_condition_that_exists(): void
    {
        $known = Condition::pluck('name')->all();

        foreach (AssetConditionByAge::BANDS as $band) {
            $this->assertContains($band['condition'], $known,
                "the rule assigns \"{$band['condition']}\", which is not a condition in master data");
        }
    }

    // ── the backfill command ────────────────────────────────────────────

    /** Reporting is the default; writing has to be asked for. */
    public function test_the_command_writes_nothing_unless_told_to(): void
    {
        $asset = $this->oldAsset('ZZAGE-0001');

        $this->artisan('assets:backfill-conditions')->assertSuccessful();

        $this->assertNull($asset->fresh()->condition_id,
            'a dry run that writes is worse than no dry run at all');
    }

    public function test_apply_sets_the_condition_from_the_age(): void
    {
        $asset = $this->oldAsset('ZZAGE-0002');

        $this->artisan('assets:backfill-conditions', ['--apply' => true])->assertSuccessful();

        $this->assertSame('POOR', $asset->fresh()->condition?->name);
    }

    /** An asset with no purchase date is left exactly as it was. */
    public function test_an_asset_with_no_purchase_date_is_left_alone(): void
    {
        $asset = $this->make('ZZAGE-0003', ['purchase_date' => null]);

        $this->artisan('assets:backfill-conditions', ['--apply' => true])->assertSuccessful();

        $this->assertNull($asset->fresh()->condition_id);
    }

    /** --only-blank fills the gaps without touching anybody's judgement. */
    public function test_only_blank_leaves_a_recorded_condition_alone(): void
    {
        $defective = Condition::where('name', 'DEFECTIVE')->firstOrFail();
        $recorded  = $this->oldAsset('ZZAGE-0004', ['condition_id' => $defective->id]);
        $blank     = $this->oldAsset('ZZAGE-0005');

        $this->artisan('assets:backfill-conditions', ['--apply' => true, '--only-blank' => true])
            ->assertSuccessful();

        $this->assertSame('DEFECTIVE', $recorded->fresh()->condition?->name);
        $this->assertSame('POOR', $blank->fresh()->condition?->name);
    }

    /**
     * --skip-broken leaves out a device whose status already says it is
     * broken, so no row ends up reading "defective" and "GOOD" at once.
     */
    public function test_skip_broken_leaves_out_assets_already_marked_broken(): void
    {
        $defective = Condition::where('name', 'DEFECTIVE')->firstOrFail();
        $broken    = $this->make('ZZAGE-0006', [
            'purchase_date'  => now()->subYear()->toDateString(),
            'current_status' => 'for_repair',
            'condition_id'   => $defective->id,
        ]);

        $this->artisan('assets:backfill-conditions', ['--apply' => true, '--skip-broken' => true])
            ->assertSuccessful();

        $this->assertSame('DEFECTIVE', $broken->fresh()->condition?->name);
    }

    /** The sweep must not look like someone edited every asset by hand. */
    public function test_the_backfill_does_not_touch_the_edited_timestamp(): void
    {
        $asset = $this->oldAsset('ZZAGE-0007');
        $before = $asset->updated_at;

        $this->travelTo(now()->addDay());
        $this->artisan('assets:backfill-conditions', ['--apply' => true])->assertSuccessful();
        $this->travelBack();

        $this->assertEquals($before->timestamp, $asset->fresh()->updated_at->timestamp,
            'updated_at should still mean "a person last edited this"');
    }

    private function oldAsset(string $tag, array $attributes = []): Asset
    {
        return $this->make($tag, array_merge([
            'purchase_date' => now()->subYears(8)->toDateString(),
        ], $attributes));
    }

    private function make(string $tag, array $attributes = []): Asset
    {
        // Looked up each time, not cached in a static: every test rolls its
        // rows back, so a remembered id points at a category that is gone.
        $category = Category::firstOrCreate(
            ['slug' => 'zz-age-cat'],
            ['name' => 'ZZ Age Cat', 'prefix' => 'ZZA']
        );

        return Asset::create(array_merge([
            'asset_tag'      => $tag,
            'category_id'    => $category->id,
            'current_status' => 'in_stock',
        ], $attributes));
    }
}
