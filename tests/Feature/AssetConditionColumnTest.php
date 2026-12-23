<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Condition;
use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * The asset list's condition column.
 *
 * It took the place of the warranty column, which repeated a date most
 * assets did not have — 252 of 658 were blank — while the condition is
 * recorded for nearly all of them and says something the status column
 * does not: not where the device is, but what state it is in.
 */
class AssetConditionColumnTest extends TestCase
{
    use DatabaseTransactions;

    private User $admin;
    private Category $laptops;

    protected function setUp(): void
    {
        parent::setUp();

        $this->laptops = Category::create(['name' => 'ZZCond Laptop', 'slug' => 'zzcond-laptop', 'prefix' => 'ZZC']);

        $this->admin = User::create([
            'name' => 'Cond Testzzz', 'username' => 'condtestzzz',
            'email' => 'condtestzzz@example.test',
            'password' => bcrypt('secret'), 'is_admin' => true,
        ]);
    }

    private function rows(string $query = ''): array
    {
        return $this->actingAs($this->admin)
            ->get('/assets' . $query)
            ->assertOk()
            ->viewData('page')['props']['assets']['data'];
    }

    private function rowFor(string $tag, string $query = ''): ?array
    {
        foreach ($this->rows($query) as $row) {
            if ($row['asset_tag'] === $tag) {
                return $row;
            }
        }

        return null;
    }

    public function test_the_list_carries_the_condition_and_its_colour(): void
    {
        $condition = Condition::create(['name' => 'ZZ PRISTINE', 'slug' => 'zz-pristine', 'tone' => 'emerald', 'is_active' => true]);
        $this->make('ZZCOND-0001', ['condition_id' => $condition->id]);

        $row = $this->rowFor('ZZCOND-0001');

        $this->assertNotNull($row, 'the asset should be on the first page of the newest-first list');
        $this->assertSame('ZZ PRISTINE', $row['condition']['name']);
        $this->assertSame('emerald', $row['condition']['tone'],
            'the colour is set beside the condition in master data, not hard-coded in the table');
    }

    /** 22 assets have no condition recorded; the column must not break on them. */
    public function test_an_asset_with_no_condition_is_carried_as_null(): void
    {
        $this->make('ZZCOND-0002', ['condition_id' => null]);

        $this->assertNull($this->rowFor('ZZCOND-0002')['condition']);
    }

    /**
     * Sorting by condition joins a table the list does not otherwise touch.
     *
     * A join added for one sort key is the kind of thing that works when
     * written and breaks when another filter joins the same table.
     */
    public function test_the_list_can_be_sorted_by_condition(): void
    {
        $this->actingAs($this->admin)
            ->get('/assets?sort=condition&direction=asc')
            ->assertOk();

        // Alongside a filter, which is where a stray join would surface.
        $this->actingAs($this->admin)
            ->get('/assets?sort=condition&direction=desc&status=assigned&maintained=1')
            ->assertOk();
    }

    /**
     * The warranty filter outlived its column.
     *
     * The dashboard's warranty tiles link straight into this list, so the
     * filter has to keep working even though the column it matched is gone.
     */
    public function test_the_dashboard_warranty_links_still_narrow_the_list(): void
    {
        $this->make('ZZCOND-0003', ['warranty_until' => now()->subYear()->toDateString()]);
        $this->make('ZZCOND-0004', ['warranty_until' => now()->addYears(5)->toDateString()]);

        $expired = array_column($this->rows('?warranty=expired'), 'asset_tag');

        $this->assertContains('ZZCOND-0003', $expired);
        $this->assertNotContains('ZZCOND-0004', $expired);
    }

    private function make(string $tag, array $attributes = []): Asset
    {
        return Asset::create(array_merge([
            'asset_tag'      => $tag,
            'category_id'    => $this->laptops->id,
            'current_status' => 'in_stock',
        ], $attributes));
    }
}
