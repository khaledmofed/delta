<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Insurer reference data: nationality, emirate, plate codes, vehicle makes/models, ... */
class InsurerCode extends Model
{
    protected $fillable = ['insurer', 'type', 'code', 'label', 'parent', 'meta'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    /**
     * (type, DIN code) => this insurer's code. Rows whose meta.din is the DIN code or a list containing it
     * (one insurer code can stand for several DIN codes, e.g. India / Indian). $typeMap renames Delta types to the
     * insurer's master type names (AWNIC: emirate -> registered_location). Each type is loaded once per translator.
     */
    public static function translator(string $insurer, array $typeMap = []): callable
    {
        $maps = [];

        return function (string $type, string $dinCode) use ($insurer, $typeMap, &$maps): ?string {
            $t = $typeMap[$type] ?? $type;
            if (! isset($maps[$t])) {
                $maps[$t] = [];
                $rows = static::where('insurer', $insurer)->where('type', $t)->whereNotNull('meta')->orderBy('code')->get(['code', 'meta']);
                foreach ($rows as $row) {
                    foreach ((array) ($row->meta['din'] ?? []) as $din) {
                        $maps[$t][(string) $din] ??= $row->code;
                    }
                }
            }

            return $maps[$t][$dinCode] ?? null;
        };
    }

    public static function options(string $insurer, string $type, ?string $parent = null): array
    {
        return static::query()
            ->where(compact('insurer', 'type'))
            ->when($parent !== null, fn ($q) => $q->where('parent', $parent))
            ->orderBy('label')
            ->pluck('label', 'code')
            ->all();
    }
}
