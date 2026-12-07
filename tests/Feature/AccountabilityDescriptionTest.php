<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Services\AccountabilityDocxGenerator;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use ReflectionMethod;
use Tests\TestCase;

/**
 * How a device reads on the accountability form.
 *
 * The signed copy names what the machine is before what it runs:
 *
 *     DESKTOP - Intel i5-12400 - 16GB RAM - 500GB SSD - Windows 11 Pro
 *     MONITOR - AOPEN 22CV1Q H3bi 21.5 inch
 *
 * Someone signs for the device on this line, so it has to carry the parts
 * that identify it — the storage especially, which used to be dropped
 * entirely because the sheet stores it under "Storage 1", not "Storage".
 */
class AccountabilityDescriptionTest extends TestCase
{
    use DatabaseTransactions;

    private Location $office;

    protected function setUp(): void
    {
        parent::setUp();
        $this->office = Location::create(['name' => 'ZZ Desc Office', 'has_departments' => false]);
    }

    private function describe(array $attributes, string $categoryName, array $specs = []): string
    {
        $category = Category::firstOrCreate(
            ['name' => $categoryName],
            ['slug' => 'zz-' . strtolower(str_replace(' ', '-', $categoryName)), 'prefix' => 'ZZ']
        );

        $asset = Asset::create(array_merge([
            'asset_tag'           => 'ZZDESC-' . fake()->unique()->numerify('#####'),
            'category_id'         => $category->id,
            'current_status'      => 'in_stock',
            'current_location_id' => $this->office->id,
            'specifications'      => $specs,
        ], $attributes));

        $method = new ReflectionMethod(AccountabilityDocxGenerator::class, 'composeDescription');
        $method->setAccessible(true);

        return $method->invoke(app(AccountabilityDocxGenerator::class), $asset->fresh()->load('category', 'brand'));
    }

    private function spec(string $key, string $value): array
    {
        return ['key' => $key, 'value' => $value];
    }

    public function test_a_desktop_reads_processor_memory_storage_then_operating_system(): void
    {
        $line = $this->describe([], 'DESKTOP', [
            $this->spec('Processor', '12th Gen Intel(R) Core(TM) i5-12400'),
            $this->spec('Ram', '16 GB'),
            $this->spec('Storage 1', '500 GB SSD'),
            $this->spec('OS Name', 'Windows 11 Pro'),
        ]);

        $this->assertSame('DESKTOP - Intel i5-12400 - 16GB RAM - 500GB SSD - Windows 11 Pro', $line);
    }

    public function test_storage_is_not_dropped_when_the_key_is_numbered(): void
    {
        $line = $this->describe([], 'DESKTOP', [
            $this->spec('Processor', 'Intel i5-12400'),
            $this->spec('Storage 1', '500 GB SSD'),
            $this->spec('Storage 2', '1 TB HDD'),
        ]);

        $this->assertStringContainsString('500GB SSD', $line);
        $this->assertStringContainsString('1TB HDD', $line, 'A second drive belongs on the form too.');
        $this->assertSame('DESKTOP - Intel i5-12400 - 500GB SSD - 1TB HDD', $line);
    }

    public function test_a_generation_in_brackets_does_not_leave_empty_brackets(): void
    {
        $line = $this->describe([], 'LAPTOP', [
            $this->spec('Processor', 'Intel Core i3-1115G4 (11th Gen)'),
        ]);

        $this->assertSame('LAPTOP - Intel i3-1115G4', $line);
        $this->assertStringNotContainsString('()', $line);
    }

    public function test_a_monitor_reads_brand_model_and_screen_size(): void
    {
        $brand = Brand::firstOrCreate(['name' => 'AOPEN'], ['slug' => 'aopen', 'is_active' => true]);

        $line = $this->describe(
            ['brand_id' => $brand->id, 'model' => '22CV1Q H3bi'],
            'MONITOR',
            [$this->spec('Display Size', '21.5 inch')]
        );

        $this->assertSame('MONITOR - AOPEN 22CV1Q H3bi 21.5 inch', $line);
    }

    public function test_capitalisation_of_a_model_is_left_alone(): void
    {
        $brand = Brand::firstOrCreate(['name' => 'AOPEN'], ['slug' => 'aopen', 'is_active' => true]);

        $line = $this->describe(['brand_id' => $brand->id, 'model' => '22CV1Q H3bi'], 'MONITOR');

        $this->assertStringContainsString('H3bi', $line, 'Shouting the model makes it harder to match.');
    }

    public function test_a_device_with_no_computer_specs_is_named_by_its_make(): void
    {
        $brand = Brand::firstOrCreate(['name' => 'ZKTECO'], ['slug' => 'zkteco', 'is_active' => true]);

        $line = $this->describe(
            ['brand_id' => $brand->id, 'model' => 'TIME ATTENDANCE TERMINAL K-40'],
            'BIOMETRIC'
        );

        $this->assertSame('BIOMETRIC - ZKTECO TIME ATTENDANCE TERMINAL K-40', $line,
            'A device without a processor still has a make.');
    }

    public function test_a_spec_key_typed_with_a_trailing_colon_still_matches(): void
    {
        $line = $this->describe([], 'DESKTOP', [
            $this->spec('Processor:', 'Intel i5-12400'),
            $this->spec('Ram:', '8 GB'),
        ]);

        $this->assertSame('DESKTOP - Intel i5-12400 - 8GB RAM', $line);
    }

    /**
     * Windows reports memory as "Installed Physical Memory (RAM)", and that
     * label gets pasted into the sheet verbatim. Asking only for the key
     * "Ram" dropped the memory from the signed form without a trace.
     */
    public function test_memory_is_found_whatever_the_field_was_called(): void
    {
        foreach (['Ram', 'Memory', 'Installed Physical Memory (RAM)'] as $key) {
            $line = $this->describe([], 'DESKTOP', [
                $this->spec('Processor', 'i5-12400'),
                $this->spec($key, '16 GB DDR4'),
                $this->spec('Storage', '512 GB NVME'),
                $this->spec('OS Name', 'Windows 11 Pro'),
            ]);

            $this->assertSame(
                'DESKTOP - i5-12400 - 16GB DDR4 RAM - 512GB NVME - Windows 11 Pro',
                $line,
                "Memory filed under \"{$key}\" went missing."
            );
        }
    }

    public function test_a_plain_ram_field_wins_over_a_loosely_matching_one(): void
    {
        $line = $this->describe([], 'DESKTOP', [
            $this->spec('Memory Type', 'DDR4'),
            $this->spec('Ram', '16 GB'),
        ]);

        $this->assertSame('DESKTOP - 16GB RAM', $line,
            'The size is the useful part, not the module type.');
    }

    public function test_memory_that_already_says_ram_is_not_repeated(): void
    {
        $line = $this->describe([], 'DESKTOP', [
            $this->spec('Ram', '8 GB RAM'),
        ]);

        $this->assertSame('DESKTOP - 8GB RAM', $line);
    }
}
