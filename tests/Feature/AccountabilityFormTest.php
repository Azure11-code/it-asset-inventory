<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetMovement;
use App\Models\Category;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Location;
use App\Services\AccountabilityDocxGenerator;
use DOMDocument;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use ReflectionMethod;
use Tests\TestCase;
use ZipArchive;

/**
 * The header and the unit-cost block of the accountability form.
 *
 * Two things the signed copy has to get right:
 *
 *   - the control number names the whole set. A desktop and its monitor are
 *     tagged "-01" and "-02" so the pair stays recognisable in the inventory,
 *     but the form covers both, so it is headed with the tag they share.
 *   - a device handed on from someone else carries a transfer date. Whoever
 *     signs is accountable from the handover, not from the day the machine
 *     first went out.
 */
class AccountabilityFormTest extends TestCase
{
    use DatabaseTransactions;

    private Location $office;
    private Category $desktop;
    private Department $department;

    protected function setUp(): void
    {
        parent::setUp();

        $this->department = Department::create(['code' => 'ZZAC', 'name' => 'ZZ Accounting']);
        $this->office     = Location::create(['name' => 'ZZ Form Office', 'has_departments' => false]);
        $this->desktop    = Category::firstOrCreate(
            ['name' => 'DESKTOP'],
            ['slug' => 'zz-desktop-form', 'prefix' => 'ZZF']
        );
    }

    private function employee(string $first): Employee
    {
        return Employee::create([
            'employee_no'   => 'ZZF-' . fake()->unique()->numerify('######'),
            'first_name'    => $first,
            'last_name'     => 'Former',
            'position'      => 'INVENTORY ASSOCIATE',
            'department_id' => $this->department->id,
            'status'        => 'active',
        ]);
    }

    private function asset(string $tag, ?Employee $holder = null): Asset
    {
        return Asset::create([
            'asset_tag'           => $tag,
            'category_id'         => $this->desktop->id,
            'current_location_id' => $this->office->id,
            'current_holder_id'   => $holder?->id,
            'current_status'      => $holder ? 'assigned' : 'in_stock',
            'deployment_date'     => '2025-06-09',
            'purchase_date'       => '2025-06-05',
        ]);
    }

    private function onGenerator(string $method, ...$arguments)
    {
        $reflected = new ReflectionMethod(AccountabilityDocxGenerator::class, $method);
        $reflected->setAccessible(true);

        return $reflected->invoke(app(AccountabilityDocxGenerator::class), ...$arguments);
    }

    public function test_the_control_number_drops_the_pairing_suffix(): void
    {
        $this->assertSame('2025AIM0011', $this->onGenerator('controlNumber', '2025AIM0011-02'));
        $this->assertSame('2025AIM0011', $this->onGenerator('controlNumber', '2025AIM0011-01'));
    }

    public function test_a_tag_without_a_suffix_is_left_alone(): void
    {
        $this->assertSame('2023AIM0309', $this->onGenerator('controlNumber', '2023AIM0309'));
    }

    public function test_a_suffix_inside_the_tag_is_not_stripped(): void
    {
        $this->assertSame('2024AIM0003-02A', $this->onGenerator('controlNumber', '2024AIM0003-02A'),
            'Only a trailing pair number is a pairing suffix.');
    }

    public function test_a_transferred_device_reports_the_handover_date(): void
    {
        $from  = $this->employee('Jusan');
        $to    = $this->employee('Christian');
        $asset = $this->asset('ZZF-0011-01', $to);

        AssetMovement::create([
            'asset_id'         => $asset->id,
            'type'             => 'transfer',
            'from_employee_id' => $from->id,
            'to_employee_id'   => $to->id,
            'movement_date'    => '2026-10-26',
        ]);

        $this->assertSame('10/26/2026', $this->onGenerator('transferredOn', $asset->fresh()));
    }

    public function test_the_most_recent_handover_is_the_one_that_counts(): void
    {
        $first  = $this->employee('First');
        $second = $this->employee('Second');
        $third  = $this->employee('Third');
        $asset  = $this->asset('ZZF-0012-01', $third);

        foreach ([['2026-01-10', $first, $second], ['2026-08-20', $second, $third]] as [$date, $from, $to]) {
            AssetMovement::create([
                'asset_id'         => $asset->id,
                'type'             => 'transfer',
                'from_employee_id' => $from->id,
                'to_employee_id'   => $to->id,
                'movement_date'    => $date,
            ]);
        }

        $this->assertSame('8/20/2026', $this->onGenerator('transferredOn', $asset->fresh()));
    }

    public function test_a_device_issued_new_has_no_transfer_date(): void
    {
        $holder = $this->employee('Newcomer');
        $asset  = $this->asset('ZZF-0013-01', $holder);

        AssetMovement::create([
            'asset_id'       => $asset->id,
            'type'           => 'issuance',
            'to_employee_id' => $holder->id,
            'movement_date'  => '2025-06-09',
        ]);

        $this->assertSame('', $this->onGenerator('transferredOn', $asset->fresh()),
            'An issuance is not a handover.');
    }

    public function test_a_transfer_with_no_previous_holder_is_not_a_handover(): void
    {
        $holder = $this->employee('Solo');
        $asset  = $this->asset('ZZF-0014-01', $holder);

        AssetMovement::create([
            'asset_id'         => $asset->id,
            'type'             => 'transfer',
            'from_employee_id' => null,
            'to_employee_id'   => $holder->id,
            'movement_date'    => '2026-03-01',
        ]);

        $this->assertSame('', $this->onGenerator('transferredOn', $asset->fresh()),
            'Nobody handed it over, so there is no handover date.');
    }

    /**
     * A bare "TRANSFERRED DATE:" with nothing after it reads as missing
     * information rather than as "this one is new", so the line goes.
     */
    public function test_a_new_device_has_no_transferred_date_line_at_all(): void
    {
        $holder = $this->employee('Fresh');
        $this->asset('ZZF-0016-01', $holder);

        $text = $this->documentTextFor($holder);

        $this->assertStringNotContainsString('TRANSFERRED DATE', $text,
            'The empty transfer line should have been removed.');
        $this->assertStringContainsString('DEPLOYED DATE', $text,
            'Removing the transfer line must not take the deployed line with it.');
        $this->assertStringContainsString('PURCHASED DATE', $text);
    }

    public function test_only_the_empty_transfer_lines_are_removed(): void
    {
        $from   = $this->employee('Handing');
        $holder = $this->employee('Mixed');

        $transferred = $this->asset('ZZF-0017-01', $holder);
        $this->asset('ZZF-0017-02', $holder); // issued new, no movements

        AssetMovement::create([
            'asset_id'         => $transferred->id,
            'type'             => 'transfer',
            'from_employee_id' => $from->id,
            'to_employee_id'   => $holder->id,
            'movement_date'    => '2026-10-26',
        ]);

        $text = $this->documentTextFor($holder);

        $this->assertSame(1, substr_count($text, 'TRANSFERRED DATE'),
            'One device was handed over, so exactly one line belongs.');
        $this->assertSame(2, substr_count($text, 'DEPLOYED DATE'),
            'Both devices keep their deployed line.');
        $this->assertStringContainsString('10/26/2026', $text);
    }

    /** The finished document's body text, as Word would read it. */
    private function documentTextFor(Employee $employee): string
    {
        ob_start();
        app(AccountabilityDocxGenerator::class)->generate($employee->fresh())->sendContent();
        $bytes = ob_get_clean();

        $path = tempnam(sys_get_temp_dir(), 'acc');
        file_put_contents($path, $bytes);

        try {
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path) === true);
            $xml = $zip->getFromName('word/document.xml');
            $zip->close();

            libxml_use_internal_errors(true);
            libxml_clear_errors();
            $this->assertTrue((new DOMDocument())->loadXML($xml),
                'Pruning the transfer line left XML that Word would reject.');
            libxml_clear_errors();

            return strip_tags($xml);
        } finally {
            @unlink($path);
        }
    }

    public function test_the_generated_form_carries_both_values_and_still_opens(): void
    {
        $from   = $this->employee('Previous');
        $holder = $this->employee('Current');
        $asset  = $this->asset('ZZF-0015-01', $holder);

        AssetMovement::create([
            'asset_id'         => $asset->id,
            'type'             => 'transfer',
            'from_employee_id' => $from->id,
            'to_employee_id'   => $holder->id,
            'movement_date'    => '2026-10-26',
        ]);

        ob_start();
        app(AccountabilityDocxGenerator::class)->generate($holder->fresh())->sendContent();
        $bytes = ob_get_clean();

        $path = tempnam(sys_get_temp_dir(), 'acc');
        file_put_contents($path, $bytes);

        try {
            $zip = new ZipArchive();
            $this->assertTrue($zip->open($path) === true);

            $document = $zip->getFromName('word/document.xml');
            $header   = $zip->getFromName('word/header2.xml');

            foreach (['word/document.xml' => $document, 'word/header2.xml' => $header] as $name => $xml) {
                libxml_use_internal_errors(true);
                libxml_clear_errors();
                $this->assertTrue((new DOMDocument())->loadXML($xml), "Word would reject {$name}.");
                libxml_clear_errors();
            }

            $headerText = strip_tags($header);
            $bodyText   = strip_tags($document);

            // The header names the set, so it drops the suffix...
            $this->assertStringContainsString('ZZF-0015', $headerText,
                'The control number is missing.');
            $this->assertStringNotContainsString('ZZF-0015-01', $headerText,
                'The control number kept its pairing suffix.');

            // ...while the table still identifies each piece exactly.
            $this->assertStringContainsString('ZZF-0015-01', $bodyText,
                'The equipment table must still carry the full asset code.');

            $this->assertStringContainsString('TRANSFERRED DATE', $bodyText,
                'The template has no transferred date line.');
            $this->assertStringContainsString('10/26/2026', $bodyText,
                'The handover date did not reach the form.');
            $this->assertSame(0, preg_match('/\$\{[^}]*\}/', $bodyText . $headerText),
                'An unfilled placeholder was left in the document.');

            $zip->close();
        } finally {
            @unlink($path);
        }
    }
}
