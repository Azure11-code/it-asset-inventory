<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Services\AssetXlsxImporter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx as XlsxWriter;
use Tests\TestCase;

/**
 * One bad row must not take the import down with it.
 *
 * The importer reports per row — "created" or "skipped, and why" — which is
 * what makes a messy spreadsheet workable: you fix the rows it names and
 * import again. A row the database itself refuses has to be reported the
 * same way. Letting it throw instead loses the whole report, and leaves the
 * rows already written behind with no record of what happened.
 */
class AssetImportTest extends TestCase
{
    use DatabaseTransactions;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->category = Category::create([
            'name' => 'ZZ Importable', 'slug' => 'zz-importable', 'prefix' => 'ZZI',
        ]);
    }

    /** Builds a real .xlsx from rows of [tag, category, description]. */
    private function sheet(array $rows): UploadedFile
    {
        $book  = new Spreadsheet();
        $sheet = $book->getActiveSheet();
        $sheet->setTitle('Assets');
        $sheet->fromArray(['Asset Tag', 'Category', 'Description', 'Serial No.'], null, 'A1');
        $sheet->fromArray($rows, null, 'A2');

        $path = tempnam(sys_get_temp_dir(), 'zzimport') . '.xlsx';
        (new XlsxWriter($book))->save($path);

        return new UploadedFile($path, 'import.xlsx', null, null, true);
    }

    private function import(array $rows): array
    {
        return app(AssetXlsxImporter::class)->import($this->sheet($rows));
    }

    public function test_it_imports_the_good_rows(): void
    {
        $result = $this->import([
            ['ZZI-0001', 'ZZ Importable', 'A tidy desktop', 'SN-1'],
            ['ZZI-0002', 'ZZ Importable', 'Another one',    'SN-2'],
        ]);

        $this->assertSame(2, $result['created']);
        $this->assertSame(0, $result['skipped']);
        $this->assertTrue(Asset::where('asset_tag', 'ZZI-0001')->exists());
    }

    /**
     * A description longer than the column holds is a cell to fix, not a
     * crash. The row is named in the report and the rest of the sheet still
     * imports.
     */
    public function test_a_value_too_long_for_its_column_skips_only_that_row(): void
    {
        $result = $this->import([
            ['ZZI-0010', 'ZZ Importable', 'Fine',                   'SN-10'],
            ['ZZI-0011', 'ZZ Importable', str_repeat('Very long ', 40), 'SN-11'],
            ['ZZI-0012', 'ZZ Importable', 'Also fine',              'SN-12'],
        ]);

        $this->assertSame(2, $result['created'], 'the two good rows should still be created');
        $this->assertSame(1, $result['skipped']);

        $this->assertTrue(Asset::where('asset_tag', 'ZZI-0010')->exists());
        $this->assertFalse(Asset::where('asset_tag', 'ZZI-0011')->exists());
        $this->assertTrue(Asset::where('asset_tag', 'ZZI-0012')->exists(),
            'a bad row must not stop the rows after it');

        $skip = collect($result['rows'])->firstWhere('tag', 'ZZI-0011');
        $this->assertSame('skipped', $skip['status']);
        $this->assertNotEmpty($skip['reason']);
        $this->assertStringContainsStringIgnoringCase('description', $skip['reason'],
            'the reason should name the column to fix');
    }

    /** The report tells the user which row to look at. */
    public function test_a_rejected_row_is_reported_with_its_row_number(): void
    {
        $result = $this->import([
            ['ZZI-0020', 'ZZ Importable', str_repeat('x', 400), 'SN-20'],
        ]);

        $skip = collect($result['rows'])->firstWhere('tag', 'ZZI-0020');
        $this->assertSame(2, $skip['row'], 'the first data row of the sheet is row 2');
    }

    /** The reason is for a person reading a flash message, not a stack trace. */
    public function test_the_reason_does_not_leak_sql(): void
    {
        $result = $this->import([
            ['ZZI-0030', 'ZZ Importable', str_repeat('x', 400), 'SN-30'],
        ]);

        $reason = collect($result['rows'])->firstWhere('tag', 'ZZI-0030')['reason'];

        $this->assertStringNotContainsStringIgnoringCase('insert into', $reason);
        $this->assertStringNotContainsStringIgnoringCase('sqlstate', $reason);
    }
}
