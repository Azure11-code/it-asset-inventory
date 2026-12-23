<?php

namespace App\Console\Commands;

use App\Models\Asset;
use App\Models\Condition;
use App\Services\AssetConditionByAge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Sets every asset's condition from its age.
 *
 * Reports by default and writes nothing. Writing takes --apply, because
 * this touches hundreds of rows at once and the thing it overwrites —
 * somebody's judgement that a device is broken — is not recoverable from
 * anywhere else in the database.
 */
class BackfillAssetConditions extends Command
{
    protected $signature = 'assets:backfill-conditions
                            {--apply : Actually write. Without this the command only reports.}
                            {--only-blank : Leave every asset that already has a condition alone.}
                            {--skip-broken : Leave assets whose status already says they are broken.}';

    protected $description = "Set each asset's condition from how old it is";

    public function handle(AssetConditionByAge $rule): int
    {
        $conditions = Condition::pluck('id', 'name');

        foreach (AssetConditionByAge::BANDS as $band) {
            if (! $conditions->has($band['condition'])) {
                $this->error("There is no condition named \"{$band['condition']}\" to assign. Nothing was written.");

                return self::FAILURE;
            }
        }

        $apply     = (bool) $this->option('apply');
        $onlyBlank = (bool) $this->option('only-blank');
        $skipBroken = (bool) $this->option('skip-broken');

        // A device sent for repair or taken out of service is not described
        // by how old it is. Leaving these out keeps a row from reading
        // "status: defective, condition: GOOD" at the same time.
        $brokenStatuses = ['for_repair', 'defective', 'retired', 'replaced'];

        $changes = [];
        $skipped = 0;
        $noDate  = 0;
        $same    = 0;
        $losses  = [];

        Asset::with('condition')->chunkById(200, function ($assets) use (
            $rule, $conditions, $onlyBlank, $skipBroken, $brokenStatuses, &$changes, &$noDate, &$same, &$losses, &$skipped
        ) {
            foreach ($assets as $asset) {
                $was = $asset->condition?->name;

                if ($onlyBlank && $was !== null) {
                    continue;
                }
                if ($skipBroken && in_array($asset->current_status, $brokenStatuses, true)) {
                    $skipped++;
                    continue;
                }

                $now = $rule->forPurchaseDate($asset->purchase_date);

                if ($now === null) {
                    $noDate++;
                    continue;
                }
                if ($now === $was) {
                    $same++;
                    continue;
                }

                $changes[] = ['asset' => $asset, 'was' => $was, 'now' => $now, 'id' => $conditions[$now]];

                // What a person recorded about a broken device, which age
                // cannot see and nothing else in the row remembers.
                if (in_array($was, ['DEFECTIVE', 'POOR'], true) && $now !== $was) {
                    $losses[] = sprintf(
                        '%-16s %-16s %4.1f yrs   %s -> %s',
                        $asset->asset_tag,
                        $asset->category?->name ?: '-',
                        $rule->ageInMonths($asset->purchase_date) / 12,
                        $was,
                        $now
                    );
                }
            }
        });

        $this->summarise($changes, $same, $noDate, $losses, $skipped);

        if ($changes === []) {
            $this->info('Nothing to change.');

            return self::SUCCESS;
        }

        if (! $apply) {
            $this->newLine();
            $this->warn('Nothing was written. Re-run with --apply to write these changes.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($changes) {
            foreach ($changes as $change) {
                // Timestamps off, not just events off: saveQuietly() silences
                // the model's events but still stamps updated_at, and a
                // sweep over hundreds of rows would make every asset look
                // as though a person had just edited it.
                $change['asset']->timestamps    = false;
                $change['asset']->condition_id  = $change['id'];
                $change['asset']->saveQuietly();
            }
        });

        $this->newLine();
        $this->info(count($changes) . ' assets updated.');

        return self::SUCCESS;
    }

    private function summarise(array $changes, int $same, int $noDate, array $losses, int $skipped): void
    {
        $tally = [];
        foreach ($changes as $c) {
            $key = ($c['was'] ?? '(blank)') . ' -> ' . $c['now'];
            $tally[$key] = ($tally[$key] ?? 0) + 1;
        }
        arsort($tally);

        $this->newLine();
        $this->line(sprintf('  already agree      %5d', $same));
        $this->line(sprintf('  would change       %5d', count($changes)));
        $this->line(sprintf('  no purchase date   %5d  (left alone — nothing to judge by)', $noDate));
        if ($skipped > 0) {
            $this->line(sprintf('  broken, skipped    %5d', $skipped));
        }

        if ($tally !== []) {
            $this->newLine();
            $this->line('  WHAT CHANGES');
            foreach ($tally as $key => $count) {
                $this->line(sprintf('    %-24s %5d', $key, $count));
            }
        }

        if ($losses !== []) {
            $this->newLine();
            $this->warn('  THESE LOSE A JUDGEMENT NOTHING ELSE RECORDS:');
            foreach ($losses as $line) {
                $this->line('    ' . $line);
            }
        }
    }
}
