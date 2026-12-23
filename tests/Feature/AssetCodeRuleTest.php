<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetCodeRule;
use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The next number a code rule hands out.
 *
 * Picking "DESKTOP (0-199)" on the new-asset form fills the tag in for you,
 * so the number it chooses has to be one nobody is using. A number that is
 * already on a printed label is the one answer it must never give.
 *
 * The fixture lives in a year and a range of its own (2099, 9500-9599) so it
 * cannot be disturbed by the real fleet, nor disturb it.
 */
class AssetCodeRuleTest extends TestCase
{
    use DatabaseTransactions;

    private const YEAR   = 2099;
    private const PREFIX = '2099AIM';

    private AssetCodeRule $rule;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = Category::create([
            'name' => 'ZZ Coded', 'slug' => 'zz-coded', 'prefix' => 'ZZC',
        ]);

        $this->rule = AssetCodeRule::create([
            'label'        => 'ZZ CODED',
            'prefix_start' => 9500,
            'prefix_end'   => 9599,
            'category_id'  => $this->category->id,
            'is_active'    => true,
            'sort_order'   => 999,
        ]);
    }

    private function adminUser(): User
    {
        return User::firstOrCreate(
            ['username' => 'codeyearzzz'],
            ['name' => 'Code Year Testzzz', 'email' => 'codeyearzzz@example.test',
             'password' => bcrypt('secret'), 'is_admin' => true]
        );
    }

    private function makeAsset(string $tag): Asset
    {
        return Asset::create([
            'asset_tag'      => $tag,
            'category_id'    => $this->category->id,
            'current_status' => 'in_stock',
        ]);
    }

    private function next(): ?string
    {
        return $this->rule->nextTag(self::YEAR)['formatted'] ?? null;
    }

    public function test_an_empty_range_starts_at_its_first_number(): void
    {
        $this->assertSame(self::PREFIX . '9500', $this->next());
    }

    /** The number follows the last one in use, the way you read them off a shelf. */
    public function test_it_carries_on_after_the_highest_number_in_use(): void
    {
        $this->makeAsset(self::PREFIX . '9500');
        $this->makeAsset(self::PREFIX . '9501');
        $this->makeAsset(self::PREFIX . '9502');

        $this->assertSame(self::PREFIX . '9503', $this->next());
    }

    /**
     * A desktop and its monitor are tagged "-01" and "-02" on one number.
     * That number is taken. Reading the tag as a plain whole number made
     * every set piece invisible, and the rule then offered a number that was
     * already printed on two labels.
     */
    public function test_a_number_used_by_a_set_is_not_offered_again(): void
    {
        $this->makeAsset(self::PREFIX . '9500-01');
        $this->makeAsset(self::PREFIX . '9500-02');

        $this->assertNotSame(self::PREFIX . '9500', $this->next(),
            'the number is already on the labels of a two-piece set');
        $this->assertSame(self::PREFIX . '9501', $this->next());
    }

    /** Mixed plain tags and set pieces still produce one running sequence. */
    public function test_it_counts_plain_tags_and_set_pieces_together(): void
    {
        $this->makeAsset(self::PREFIX . '9500');
        $this->makeAsset(self::PREFIX . '9501-01');
        $this->makeAsset(self::PREFIX . '9501-02');
        $this->makeAsset(self::PREFIX . '9502-01');

        $this->assertSame(self::PREFIX . '9503', $this->next());
    }

    /**
     * A removed asset keeps its number.
     *
     * The row stays in the table, so the form's own uniqueness check still
     * refuses the tag. Offering it would send the user round a loop they
     * cannot get out of — the form fills the tag in and then rejects it.
     */
    public function test_a_removed_asset_still_holds_its_number(): void
    {
        $this->makeAsset(self::PREFIX . '9500');
        $this->makeAsset(self::PREFIX . '9501')->delete();

        $this->assertSame(self::PREFIX . '9502', $this->next(),
            'a soft-deleted tag still blocks the unique check, so it must not be offered');
    }

    /** Numbers restart each year, which is how the fleet is actually numbered. */
    public function test_each_year_is_numbered_separately(): void
    {
        $this->makeAsset('2098AIM9500');
        $this->makeAsset('2098AIM9501');

        $this->assertSame(self::PREFIX . '9500', $this->next(),
            'last year\'s numbers do not carry over into this year');
    }

    public function test_a_range_with_nothing_left_offers_nothing(): void
    {
        $narrow = AssetCodeRule::create([
            "label" => "ZZ NARROW", "prefix_start" => 9700, "prefix_end" => 9702,
            "category_id" => $this->category->id, "is_active" => true, "sort_order" => 999,
        ]);
        foreach ([9700, 9701, 9702] as $n) {
            $this->makeAsset(self::PREFIX . $n);
        }

        $this->assertNull($narrow->nextTag(self::YEAR));
    }

    /**
     * Carrying on after the last number must not strand the rest of the
     * range. If the top number is taken early, the rule drops back to a free
     * one rather than claiming there is nothing left.
     */
    public function test_it_drops_back_to_a_free_number_when_the_top_is_taken(): void
    {
        $narrow = AssetCodeRule::create([
            "label" => "ZZ NARROW2", "prefix_start" => 9800, "prefix_end" => 9802,
            "category_id" => $this->category->id, "is_active" => true, "sort_order" => 999,
        ]);
        $this->makeAsset(self::PREFIX . "9802");

        $this->assertSame(self::PREFIX . "9800", $narrow->nextTag(self::YEAR)["formatted"],
            "most of the range is still free, so it must not report itself full");
    }

    /** Numbers outside the rule's range belong to another rule. */
    public function test_it_ignores_numbers_belonging_to_another_rule(): void
    {
        $this->makeAsset(self::PREFIX . '9600');
        $this->makeAsset(self::PREFIX . '9499');

        $this->assertSame(self::PREFIX . '9500', $this->next());
    }

    /** What the dropdown actually calls when you pick a rule. */
    public function test_the_form_endpoint_hands_back_the_same_number(): void
    {
        $this->makeAsset(self::PREFIX . '9500-01');

        $admin = User::create([
            'name' => 'Code Testzzz', 'username' => 'codetestzzz',
            'email' => 'codetestzzz@example.test',
            'password' => bcrypt('secret'), 'is_admin' => true,
        ]);

        $this->actingAs($admin)
            ->getJson("/asset-code-rules/{$this->rule->id}/next?year=" . self::YEAR)
            ->assertOk()
            ->assertJson([
                'formatted' => self::PREFIX . '9501',
                'number'    => 9501,
                'full'      => false,
            ]);
    }

    /**
     * A code is numbered in the year the asset was bought.
     *
     * An asset bought in 2021 but entered in 2024 used to be given a 2024
     * number, so the year in the code said when somebody typed it in rather
     * than when the company acquired it.
     */
    public function test_the_next_tag_can_be_asked_for_an_earlier_year(): void
    {
        $this->assertStringStartsWith('2099AIM', $this->rule->nextTag(2099)['formatted']);
        $this->assertStringStartsWith('2095AIM', $this->rule->nextTag(2095)['formatted']);
    }

    /** Each year counts on its own, so an old year starts at the range's floor. */
    public function test_an_earlier_year_is_numbered_from_the_start_of_the_range(): void
    {
        $this->makeAsset(self::PREFIX . '9500');
        $this->makeAsset(self::PREFIX . '9501');

        $this->assertSame('2099AIM9502', $this->rule->nextTag(2099)['formatted'],
            'the busy year carries on from its own last number');
        $this->assertSame('2095AIM9500', $this->rule->nextTag(2095)['formatted'],
            'an untouched year starts at the beginning of the range');
    }

    /** The year comes off a URL, so a nonsense one must not reach a tag. */
    public function test_a_nonsense_year_in_the_url_is_ignored(): void
    {
        $thisYear = (int) date('Y');

        foreach (['abc', '1', '0', '-5', '99999', '3500'] as $bad) {
            $tag = $this->actingAs($this->adminUser())
                ->getJson("/asset-code-rules/{$this->rule->id}/next?year=" . urlencode($bad))
                ->assertOk()
                ->json('formatted');

            $this->assertStringStartsWith((string) $thisYear, (string) $tag,
                "\"year={$bad}\" should fall back to this year, not mint a tag from it");
        }
    }

    /** A year that is genuinely in the past is honoured. */
    public function test_a_real_past_year_in_the_url_is_used(): void
    {
        $tag = $this->actingAs($this->adminUser())
            ->getJson("/asset-code-rules/{$this->rule->id}/next?year=2095")
            ->assertOk()
            ->json('formatted');

        $this->assertStringStartsWith('2095AIM', (string) $tag);
    }
}
