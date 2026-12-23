<?php

namespace Tests\Feature;

use App\Models\Employee;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

/**
 * How a name is written out.
 *
 * full_name is what the accountability form prints on its signature line,
 * what the asset list shows against a holder, and what the sticker's QR code
 * carries. One gap too many is visible in every one of them.
 */
class EmployeeNameTest extends TestCase
{
    use DatabaseTransactions;

    private function fullNameOf(?string $first, ?string $middle, ?string $last): string
    {
        return (new Employee([
            'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last,
        ]))->full_name;
    }

    public function test_all_three_parts_are_spaced_singly(): void
    {
        $this->assertSame('Juan Pedro Dela Cruz', $this->fullNameOf('Juan', 'Pedro', 'Dela Cruz'));
    }

    /** Over a third of the staff have no middle name recorded. */
    public function test_a_missing_middle_name_leaves_no_gap(): void
    {
        $this->assertSame('Juan Dela Cruz', $this->fullNameOf('Juan', null, 'Dela Cruz'));
        $this->assertSame('MARK JOEVEN DE LUNA', $this->fullNameOf('MARK JOEVEN', '', 'DE LUNA'));
    }

    /** A middle name typed as spaces is no middle name. */
    public function test_a_blank_middle_name_leaves_no_gap(): void
    {
        $this->assertSame('Juan Dela Cruz', $this->fullNameOf('Juan', '   ', 'Dela Cruz'));
    }

    public function test_stray_spaces_around_a_part_are_dropped(): void
    {
        $this->assertSame('Juan Dela Cruz', $this->fullNameOf('  Juan ', null, ' Dela Cruz  '));
    }

    public function test_a_name_with_only_one_part_stands_alone(): void
    {
        $this->assertSame('Madonna', $this->fullNameOf('Madonna', null, null));
    }

    /** No employee's name should carry a double space. */
    public function test_no_live_employee_name_has_a_double_space(): void
    {
        $offenders = Employee::query()
            ->get(['first_name', 'middle_name', 'last_name'])
            ->filter(fn (Employee $e) => str_contains($e->full_name, '  '))
            ->map(fn (Employee $e) => $e->full_name)
            ->values();

        $this->assertSame([], $offenders->all(),
            'these names would print with a gap: ' . $offenders->take(5)->implode(', '));
    }
}
