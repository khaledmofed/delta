<?php

namespace App\Console\Commands;

use App\Insurers\Awnic\AwnicAdapter;
use App\Insurers\Support\CodeMatcher;
use App\Models\InsurerCode;
use Illuminate\Console\Command;

/**
 * Links AWNIC codes to DIN codes (Delta's input codes) by name: insurer_codes.meta.din = [DIN codes].
 * Emirates: exact name. Nationalities: AWNIC adjective -> DIN country (CodeMatcher). Nothing is guessed:
 * unmatched codes are listed and stay unmapped (a quote with them returns a MAPPING error for AWNIC only).
 */
class AwnicMapDin extends Command
{
    protected $signature = 'awnic:map-din {--dry-run : Show the result without saving}';

    protected $description = 'Map AWNIC nationality, emirate, bank and plate codes to DIN codes (insurer_codes.meta.din).';

    public function handle(): int
    {
        $jobs = [
            'nationality' => fn ($din, $awnic) => CodeMatcher::nationalities($din, $awnic),
            'emirate' => fn ($din, $awnic) => CodeMatcher::byName($din, $awnic),
            'bank' => fn ($din, $awnic) => CodeMatcher::banks($din, $awnic),
            'plateCode' => fn ($din, $awnic) => CodeMatcher::byName($din, $awnic),   // A, B, ..., 1, 2, WHITE
        ];
        foreach ($jobs as $dinType => $match) {
            $awnicType = AwnicAdapter::TYPES[$dinType];
            $din = InsurerCode::where('insurer', 'din')->where('type', $dinType)->pluck('label', 'code')->all();
            $rows = InsurerCode::where('insurer', 'awnic')->where('type', $awnicType)->whereNull('parent')->get();
            if (! $din || $rows->isEmpty()) {
                $this->warn("{$dinType}: nothing to map (DIN ".count($din).' codes, AWNIC '.$rows->count().' codes — run db:seed / awnic:sync-masters first).');

                continue;
            }
            $result = $match($din, $rows->pluck('label', 'code')->all());
            if (! $this->option('dry-run')) {
                foreach ($rows as $row) {
                    $meta = $row->meta ?? [];
                    if (isset($result['map'][$row->code])) {
                        $meta['din'] = $result['map'][$row->code];
                    } else {
                        unset($meta['din']);
                    }
                    $row->update(['meta' => $meta ?: null]);
                }
            }
            $covered = count(array_unique(array_merge(...array_values($result['map']) ?: [[]])));
            $this->line(sprintf('%-12s AWNIC %d/%d matched · DIN codes covered %d/%d', $dinType, count($result['map']), $rows->count(), $covered, count($din)));
            if ($result['unmatched']) {
                $this->line('             unmatched: '.$rows->whereIn('code', $result['unmatched'])->map(fn ($r) => "{$r->code}={$r->label}")->implode(', '));
            }
        }
        $this->info($this->option('dry-run') ? 'Dry run: nothing saved.' : 'Saved to insurer_codes.meta.din.');

        return self::SUCCESS;
    }
}
