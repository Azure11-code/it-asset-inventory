<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\Signatory;
use PhpOffice\PhpWord\Settings;
use PhpOffice\PhpWord\TemplateProcessor;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Generates an Accountability Agreement Form (.docx) by filling values into a Word template
 * (resources/templates/accountability.docx). The template controls the entire visual design;
 * this service just injects the dynamic data.
 *
 * To adjust layout / fonts / borders → edit the template directly in Word. Placeholder tags
 * `${xxx}` inside the template are what map to `setValue()` calls here.
 */
class AccountabilityDocxGenerator
{
    private const TEMPLATE_PATH = 'resources/templates/accountability.docx';

    /**
     * @param  int[]|null  $assetIds  when given, only these assets are included; otherwise all held assets.
     */
    public function generate(Employee $employee, ?array $assetIds = null): StreamedResponse
    {
        // Without this, setValue() drops the replacement text into the
        // template's XML verbatim, so an "&" in a name or an asset description
        // corrupts the file and Word reports an "Xml parsing error".
        Settings::setOutputEscapingEnabled(true);

        $employee->load(['department']);
        $query = $employee->heldAssets()
            ->with(['brand:id,name', 'category:id,name'])
            ->orderBy('asset_tag');
        if ($assetIds !== null && count($assetIds) > 0) {
            $query->whereIn('assets.id', $assetIds);
        }
        $assets = $query->get();

        $tpl = new TemplateProcessor(base_path(self::TEMPLATE_PATH));

        $this->fillHeaderMeta($tpl, $employee, $assets);
        $this->fillEquipmentTable($tpl, $assets);
        $this->fillUnitCost($tpl, $assets);
        $this->fillSignatories($tpl, $employee);

        $safeName = preg_replace('/[^A-Za-z0-9_-]+/', '_', $employee->full_name);
        $filename = date('Y-m-d') . "_ACCOUNTABILITY_{$safeName}.docx";

        // A device issued new has no transfer date, and a bare "TRANSFERRED
        // DATE:" with nothing after it only invites someone to wonder what is
        // missing. The line is written by the template, so it is taken out
        // after the fact, once the values are in.
        $path = $tpl->save();
        $this->dropEmptyTransferLines($path);

        return response()->streamDownload(function () use ($path) {
            readfile($path);
            @unlink($path);
        }, $filename, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        ]);
    }

    /**
     * Removes any "TRANSFERRED DATE:" paragraph that ended up with no date.
     *
     * Works on the finished document rather than the template, because
     * whether the line belongs is known only per asset, after the unit-cost
     * block has been cloned once for each one.
     */
    private function dropEmptyTransferLines(string $path): void
    {
        $zip = new \ZipArchive();
        if ($zip->open($path) !== true) {
            return;
        }

        $xml = $zip->getFromName('word/document.xml');
        if ($xml === false) {
            $zip->close();

            return;
        }

        // `(?<!\/)>` keeps an empty self-closing <w:p/> from starting a match
        // and swallowing the paragraph after it.
        $pruned = preg_replace_callback(
            '/<w:p\b[^>]*(?<!\/)>.*?<\/w:p>/s',
            function (array $match): string {
                if (!str_contains($match[0], 'TRANSFERRED DATE')) {
                    return $match[0];
                }

                $text = strip_tags($match[0]);

                return preg_match('/TRANSFERRED DATE:\s*\S/', $text) ? $match[0] : '';
            },
            $xml
        );

        // Never hand Word XML that will not parse: leave the document alone
        // rather than break it.
        libxml_use_internal_errors(true);
        libxml_clear_errors();
        $valid = $pruned !== null && (new \DOMDocument())->loadXML($pruned);
        libxml_clear_errors();

        if ($valid) {
            $zip->addFromString('word/document.xml', $pruned);
        }

        $zip->close();
    }

    // ─── Section I: header meta ───
    private function fillHeaderMeta(TemplateProcessor $tpl, Employee $employee, $assets): void
    {
        $controlNo = $assets->last()?->asset_tag ?: $employee->employee_no;
        $tpl->setValue('control_no',    $this->s($this->controlNumber($controlNo)));
        $tpl->setValue('employee_name', $this->s(strtoupper($employee->full_name)));
        $tpl->setValue('employee_id',   $this->s($employee->employee_no));
        $tpl->setValue('position',      $this->s(strtoupper((string) $employee->position)));
        $tpl->setValue('department',    $this->s(strtoupper((string) $employee->department?->name)));
    }

    // ─── Section II: equipment table (cloneRow per asset) ───
    private function fillEquipmentTable(TemplateProcessor $tpl, $assets): void
    {
        if ($assets->isEmpty()) {
            $tpl->setValue('qty',           '');
            $tpl->setValue('description',   '');
            $tpl->setValue('serial_number', '');
            $tpl->setValue('asset_code',    '');
            return;
        }
        $tpl->cloneRow('qty', $assets->count());
        foreach ($assets->values() as $i => $a) {
            $n = $i + 1;
            $tpl->setValue("qty#{$n}",           '1');
            $tpl->setValue("description#{$n}",   $this->s($this->composeDescription($a)));
            $tpl->setValue("serial_number#{$n}", $this->s($a->serial_number ?: ''));
            $tpl->setValue("asset_code#{$n}",    $this->s($a->asset_tag));
        }
    }

    // ─── Section III: unit cost (one block per asset via cloneBlock) ───
    private function fillUnitCost(TemplateProcessor $tpl, $assets): void
    {
        if ($assets->isEmpty()) {
            $tpl->cloneBlock('block_unit', 0, true, false);
            $tpl->setValue('total', 'PHP 0.00');
            return;
        }

        // cloneBlock duplicates the block N times and suffixes vars with #1, #2, ...
        $tpl->cloneBlock('block_unit', $assets->count(), true, true);

        foreach ($assets->values() as $i => $a) {
            $n = $i + 1;
            $lifespan = (int) ($a->expected_lifespan_years ?: 5);
            $tpl->setValue("unit_type#{$n}",      $this->s('COMPUTER ' . strtoupper($a->category?->name ?: 'DEVICE') . ' UNIT'));
            $tpl->setValue("vendor#{$n}",         $this->s(strtoupper((string) ($a->vendor ?: ''))));
            $tpl->setValue("purchased_date#{$n}", $this->s($a->purchase_date?->format('n/d/Y') ?: ''));
            $tpl->setValue("deployed_date#{$n}",  $this->s($a->deployment_date?->format('n/d/Y') ?: ''));
            $tpl->setValue("transferred_date#{$n}", $this->s($this->transferredOn($a)));
            $tpl->setValue("life_span#{$n}",      $this->s($this->numberWord($lifespan) . " ({$lifespan}) YEARS"));
        }

        $total = $assets->sum(fn ($a) => (float) ($a->purchase_cost ?? 0));
        $tpl->setValue('total', 'PHP ' . number_format($total, 2));
    }

    // ─── Section VII: signatories from master data ───
    private function fillSignatories(TemplateProcessor $tpl, Employee $employee): void
    {
        $sigs = Signatory::where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')
            ->get()
            ->groupBy('role');

        // Checked and Issued By — up to 3 slots
        $checked = $sigs->get('checked_by') ?? collect();
        for ($i = 1; $i <= 3; $i++) {
            $p = $checked->get($i - 1);
            $tpl->setValue("checked_{$i}_name",  $this->s($p ? strtoupper($p->name) : ''));
            $tpl->setValue("checked_{$i}_title", $this->s($p?->title ?: ''));
        }

        // Reviewed By — 1 slot
        $reviewed = $sigs->get('reviewed_by')?->first();
        $tpl->setValue('reviewed_name',  $this->s($reviewed ? strtoupper($reviewed->name) : ''));
        $tpl->setValue('reviewed_title', $this->s($reviewed?->title ?: ''));

        // Approved By — 1 slot
        $approved = $sigs->get('approved_by')?->first();
        $tpl->setValue('approved_name',  $this->s($approved ? strtoupper($approved->name) : ''));
        $tpl->setValue('approved_title', $this->s($approved?->title ?: ''));

        // Conforme = the assignee
        $tpl->setValue('conforme_name', $this->s(strtoupper($employee->full_name)));

        // Dates: Checked & Reviewed = today; Approved & Conforme = blank
        $today = date('n/d/Y');
        $tpl->setValue('date_checked',   $today);
        $tpl->setValue('date_reviewed',  $today);
        $tpl->setValue('date_approved',  '');
        $tpl->setValue('date_conforme',  '');
        $tpl->setValue('date_returned',  '');
        $tpl->setValue('date_received',  '');
    }

    private function s(?string $value): string
    {
        return (string) $value;
    }

    /**
     * The control number names the set, not one piece of it.
     *
     * A desktop and the monitor that came with it are tagged "-01" and "-02"
     * so the pair stays recognisable in the inventory. The form covers the
     * whole set, so it is headed with the tag they share.
     */
    private function controlNumber(string $assetTag): string
    {
        return preg_replace('/-\d+$/', '', $assetTag);
    }

    /**
     * When this device was handed on from its previous holder, if it was.
     *
     * A machine that came second-hand carries a date the deployment date does
     * not: whoever signs for it is accountable from the handover, not from
     * the day the device first went out years ago. Blank for a device issued
     * new, which is the usual case.
     */
    private function transferredOn($asset): string
    {
        $transfer = $asset->movements()
            ->where('type', 'transfer')
            ->whereNotNull('from_employee_id')
            ->latest('movement_date')
            ->latest('id')
            ->first();

        return $transfer?->movement_date?->format('n/d/Y') ?: '';
    }

    /**
     * The one line that describes a device on the form, in the order the
     * signed copy reads:
     *
     *     DESKTOP - Intel i5-12400 - 8GB RAM - 500GB SSD - Windows 11 Pro
     *     MONITOR - AOPEN 22CV1Q H3bi 21.5 inch
     *
     * Processor first, then memory, then storage, then the operating system —
     * what the machine is before what it runs. Values keep the capitalisation
     * they were entered with, so a model like "H3bi" survives.
     */
    private function composeDescription($asset): string
    {
        $type  = strtoupper($asset->category?->name ?: $asset->description ?: 'DEVICE');
        $specs = $this->specifications($asset);

        $peripheralTypes = ['MONITOR', 'PRINTER', 'KEYBOARD', 'MOUSE', 'SCANNER', 'ROUTER', 'SWITCH', 'UPS'];
        if (in_array($type, $peripheralTypes, true)) {
            return $this->describeByMake($type, $asset, $specs);
        }

        $bits = array_filter(array_merge(
            [
                $this->tidyProcessor($specs->get('processor')),
                $this->tidyMemory($this->memory($specs)),
            ],
            $this->storage($specs),
            [$specs->get('os name')]
        ), fn ($v) => (bool) $v);

        // A device with no computer specs at all — a UPS, a biometric
        // terminal — is still worth naming by its make rather than being
        // reduced to its category.
        return $bits
            ? "{$type} - " . implode(' - ', $bits)
            : $this->describeByMake($type, $asset, $specs);
    }

    /**
     * Brand and model name the device; the screen size is what tells two
     * otherwise identical monitors apart.
     */
    private function describeByMake(string $type, $asset, \Illuminate\Support\Collection $specs): string
    {
        $bits = array_filter([
            $asset->brand?->name,
            $asset->model,
            $specs->get('display size'),
        ], fn ($v) => (bool) $v);

        return $bits ? "{$type} - " . implode(' ', $bits) : $type;
    }

    /**
     * The asset's Specifications JSON as key => value.
     *
     * Keys are matched loosely because they were typed by hand: some arrived
     * with a trailing colon ("Processor:"), some with odd capitalisation.
     */
    private function specifications($asset): \Illuminate\Support\Collection
    {
        return collect($asset->specifications ?? [])
            ->mapWithKeys(function ($s) {
                if (!is_array($s)) {
                    return [];
                }
                $key = rtrim(trim(strtolower((string) ($s['key'] ?? ''))), ':');

                return [$key => trim((string) ($s['value'] ?? ''))];
            })
            ->filter();
    }

    /**
     * "12th Gen Intel(R) Core(TM) i5-12400" reads as "Intel i5-12400".
     *
     * The generation prefix and the registered-trademark furniture come from
     * Windows' own reporting and say nothing a reader of the form needs.
     */
    private function tidyProcessor(?string $value): string
    {
        if (!$value) {
            return '';
        }

        $value = preg_replace('/\(\s*[rR]\s*\)|\(\s*[tT][mM]\s*\)/', '', $value);
        $value = preg_replace('/\b\d+(st|nd|rd|th)\s+Gen(eration)?\b/i', '', $value);
        $value = preg_replace('/\bCore\b/i', '', $value);
        // "Intel Core i3-1115G4 (11th Gen)" loses its generation and would
        // otherwise keep the brackets it sat in.
        $value = preg_replace('/\(\s*\)/', '', $value);

        return trim(preg_replace('/\s{2,}/', ' ', $value));
    }

    /**
     * The memory spec, whatever it was filed under.
     *
     * Whoever fills these in copies the label off whatever they are looking
     * at, so the same field arrives as "Ram", as "Memory", or as Windows'
     * own "Installed Physical Memory (RAM)". Asking for one exact key means
     * the machine's memory silently vanishes from the signed form.
     *
     * The plain keys are preferred over the loose match, so a stray
     * "Memory Type" or "RAM Slots" cannot win over a real "Ram".
     */
    private function memory(\Illuminate\Support\Collection $specs): string
    {
        foreach (['ram', 'memory'] as $key) {
            if ($value = $specs->get($key)) {
                return $value;
            }
        }

        return (string) $specs->first(
            fn ($value, $key) => (bool) preg_match('/\b(ram|memory)\b/i', $key)
        );
    }

    /** "8 GB" reads as "8GB RAM" — a size on its own does not say what of. */
    private function tidyMemory(?string $value): string
    {
        if (!$value) {
            return '';
        }

        $value = $this->tidyCapacity($value);

        return preg_match('/\bRAM\b/i', $value) ? $value : "{$value} RAM";
    }

    /** Every drive the machine has, largest label first as entered. */
    private function storage(\Illuminate\Support\Collection $specs): array
    {
        return $specs
            ->filter(fn ($v, $k) => str_starts_with($k, 'storage'))
            ->sortKeys()
            ->map(fn ($v) => $this->tidyCapacity($v))
            ->filter()
            ->values()
            ->all();
    }

    /** "500 GB SSD" reads as "500GB SSD": a size is one word, not two. */
    private function tidyCapacity(string $value): string
    {
        return trim(preg_replace('/(\d+)\s+(GB|TB|MB)\b/i', '$1$2', $value));
    }

    private function numberWord(int $n): string
    {
        $words = [1 => 'ONE', 2 => 'TWO', 3 => 'THREE', 4 => 'FOUR', 5 => 'FIVE',
                  6 => 'SIX', 7 => 'SEVEN', 8 => 'EIGHT', 9 => 'NINE', 10 => 'TEN'];
        return $words[$n] ?? (string) $n;
    }
}
