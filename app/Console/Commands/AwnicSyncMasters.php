<?php

namespace App\Console\Commands;

use App\Insurers\Awnic\AwnicAdapter;
use App\Insurers\Awnic\AwnicMapper;
use App\Insurers\InsurerManager;
use App\Models\InsurerCode;
use Illuminate\Console\Command;

class AwnicSyncMasters extends Command
{
    protected $signature = 'awnic:sync-masters
        {--type=* : Master types to sync (default: everything listed by masterList)}
        {--vehicles : Also sync the models of every make (VEHICLE_MODEL_AD, parent = make code)}
        {--dump : Print the raw masterList response}';

    protected $description = 'Download AWNIC master data (nationality, emirates, vehicle makes, ...) into insurer_codes.';

    /** Need a parent code: synced with --vehicles (models) or looked up live (years, trims). */
    protected const DEPENDENT = ['VEHICLE_MODEL_AD', 'VEHICLE_YEAR_AD', 'VEHICLE_AD_SPEC_DESC'];

    public function handle(InsurerManager $insurers): int
    {
        /** @var AwnicAdapter $awnic */
        $awnic = $insurers->get('awnic');
        $types = $this->option('type');
        if (! $types) {
            $list = $awnic->post('masterList', '/motor/masterList', ['requestType' => 'ALL']);
            if ($this->option('dump')) {
                $this->line(json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
            }
            $types = $this->typesFrom($list['masterList'] ?? []);
        }
        $total = 0;
        foreach ($types as $type) {
            if (in_array($type, self::DEPENDENT, true)) {
                $this->line(sprintf('%-28s needs a parent code (models: --vehicles; years/trims are looked up live)', $type));

                continue;
            }
            $n = $this->store(strtolower($type), AwnicMapper::masterRows($awnic->masterData($type)));
            $total += $n;
            $this->line(sprintf('%-28s %d rows', $type, $n));
        }

        if ($this->option('vehicles')) {
            $makes = InsurerCode::where('insurer', 'awnic')->where('type', 'vehicle_make_ad')->pluck('code');
            $models = 0;
            foreach ($makes as $make) {
                $models += $this->store('vehicle_model_ad', AwnicMapper::masterRows($awnic->masterData('VEHICLE_MODEL_AD', ['MAKE_CODE' => $make])), $make);
            }
            $total += $models;
            $this->line(sprintf('%-28s %d rows for %d makes', 'VEHICLE_MODEL_AD', $models, $makes->count()));
        }

        $this->info("Done: {$total} codes. Map them to DIN codes with: php artisan awnic:map-din");

        return self::SUCCESS;
    }

    /** @param list<array{0:string,1:string}> $rows */
    protected function store(string $type, array $rows, ?string $parent = null): int
    {
        foreach ($rows as [$code, $label]) {
            InsurerCode::updateOrCreate(['insurer' => 'awnic', 'type' => $type, 'code' => $code, 'parent' => $parent], ['label' => $label]);
        }

        return count($rows);
    }

    /** The response shape is not documented — accept the common shapes. */
    protected function typesFrom(array $list): array
    {
        $types = [];
        foreach ($list as $k => $v) {
            $types[] = is_string($k) ? $k : ($v['masterType'] ?? $v['code'] ?? $v);
        }

        return array_values(array_filter($types, 'is_string'));
    }
}
