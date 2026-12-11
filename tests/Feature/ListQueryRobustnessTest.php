<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * A nonsense query string is a bad request, not a broken page.
 *
 * Every list reads `sort`, `direction` and `search` straight off the URL.
 * Those arrive as whatever was typed there, and `?sort[]=x` hands the
 * controller an array where it expects a word. The list should shrug and
 * show its default order rather than fall over with a server error.
 */
class ListQueryRobustnessTest extends TestCase
{
    use DatabaseTransactions;

    private ?User $admin = null;

    private function admin(): User
    {
        return $this->admin ??= User::create([
            'name' => 'Robust Testzzz', 'username' => 'robusttestzzz',
            'email' => 'robusttestzzz@example.test',
            'password' => bcrypt('secret'), 'is_admin' => true,
        ]);
    }

    /** Every list that sorts and searches off the query string. */
    public static function listPaths(): array
    {
        return [
            'assets'         => ['/assets'],
            'asset export'   => ['/assets/export'],
            'employees'      => ['/employees'],
            'accountability' => ['/accountability'],
            'permits'        => ['/permits'],
            'search'         => ['/search'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listPaths')]
    public function test_an_array_sort_does_not_break_the_list(string $path): void
    {
        $this->actingAs($this->admin())
            ->get($path . '?sort[]=asset_tag&direction[]=desc')
            ->assertSuccessful();
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('listPaths')]
    public function test_an_array_search_does_not_break_the_list(string $path): void
    {
        $this->actingAs($this->admin())
            ->get($path . '?search[]=anything')
            ->assertSuccessful();
    }

    public function test_a_sort_column_that_does_not_exist_is_ignored(): void
    {
        $this->actingAs($this->admin())
            ->get('/assets?sort=' . urlencode('assets.id; drop table assets'))
            ->assertOk();
    }
}
