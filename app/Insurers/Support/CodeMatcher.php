<?php

namespace App\Insurers\Support;

/**
 * Matches another insurer's code list to the DIN code list (Delta's input codes) by name, without guessing:
 * a code is matched only when a name is equal after normalisation (or through the known aliases below).
 * Several DIN codes can match one insurer code (DIN has duplicates such as "Indian" 101 and "India" 511).
 */
final class CodeMatcher
{
    /** Nationality adjective (insurer) -> country names (DIN) where simple suffix rules do not work. */
    public const ALIASES = [
        'emirati' => ['uae', 'united arab emirates'],
        'american' => ['united states', 'usa'],
        'british' => ['united kingdom', 'great britain'],
        'dutch' => ['netherlands', 'holland'],
        'dane' => ['denmark'],
        'filipino' => ['philippines'],
        'swiss' => ['switzerland'],
        'spaniard' => ['spain'],
        'french' => ['france'],
        'greek' => ['greece', 'the hellenic repbl'],
        'turkish' => ['turkey'],
        'polish' => ['poland'],
        'swedish' => ['sweden'],
        'irish' => ['ireland'],
        'finns' => ['finland'],
        'thai' => ['thailand'],
        'kazakh' => ['kazakhstan'],
        'tajik' => ['tajikistan'],
        'uzbek' => ['uzbekistan'],
        'icelander' => ['iceland'],
        'new zealander' => ['new zealand'],
        'liechtensteiner' => ['liechtenstein'],
        'surinamer' => ['suriname'],
        'sammarinese' => ['san marino'],
        'mosotho' => ['lesotho'],
        'malagasy' => ['madagascar'],
        'ni vanuatu' => ['vanuatu', 'vanuatu islands'],
        'vanuatu' => ['vanuatu', 'vanuatu islands'],
        'comoran' => ['comoros'],
        'equatoguinean' => ['equatorial guinea'],
        'burkinabe' => ['burkina faso'],
        'ivorian' => ['ivory coast cote divoire'],
        'cape verdean' => ['cape verde'],
        'central african' => ['central african republic'],
        'east timorese' => ['east timor'],
        'saudi' => ['saudi arabia'],
        'south african' => ['south africa'],
        'south korean' => ['south korea'],
        'north korean' => ['north korea'],
        'sri lankan' => ['sri lanka'],
        'sao tomean' => ['saint tome sao tome and principe'],
        'trinidadian or tobagonian' => ['trinidad and tobago'],
        'antiguan and barbudan' => ['antigua and barbuda'],
        'bosnians and herzegovinians' => ['bosnia and herzegovina', 'bosnia herzegovina'],
        'yemenite' => ['yemen'],
        'burmese' => ['myanmar', 'republic of myanmar'],
        'maldivan' => ['maldives'],
        'seychellois' => ['seychelles'],
        'chinese' => ['china'],
        'japanese' => ['japan'],
        'lebanese' => ['lebanon'],
        'portuguese' => ['portugal'],
        'nepalese' => ['nepal'],
        'togolese' => ['togo'],
        'gabonese' => ['gabon'],
        'congolese' => ['congo', 'republic of congo'],
        'mauritius' => ['mauritius'],
        'mauritian' => ['mauritius'],
        'botswana' => ['botswana'],
        'djibouti' => ['djibouti'],
        'puerto rican' => ['puerto rico'],
        'saint kitts and nevis' => ['saint kitts and nevis', 'st kitts'],
        'saint lucian' => ['saint lucia'],
        'bermudian' => ['bermuda'],
        'aruban' => ['aruba'],
        'turkmenistan' => ['turkmenistan'],
        'argentinean' => ['argentina'],
        'bruneian' => ['brunei', 'brunei darussalam'],
        'moldovan' => ['moldova', 'moldavia'],
        'russian' => ['russia', 'russian federation'],
        'slovakian' => ['slovakia'],
        'czech' => ['czech republic'],
        'bahamian' => ['bahamas', 'the bahamas'],
        'gambian' => ['gambia', 'the gambia'],
        'guinean' => ['guinea'],
        'serbian' => ['serbia'],
        'palestinian' => ['palestine'],
        'israeli' => ['israel'],
        'afghan' => ['afghanistan'],
        'barbadian' => ['barbados'],
        'canadian' => ['canada'],
        'cypriot' => ['cyprus'],
        'german' => ['germany'],
        'grenadian' => ['grenada'],
        'honduran' => ['honduras'],
        'laotian' => ['laos'],
        'mozambican' => ['mozambique'],
        'norwegian' => ['norway'],
        'somali' => ['somalia'],
        'swazi' => ['swaziland'],
        'ukrainian' => ['ukraine'],
        'dominican' => ['dominican republic', 'dominicana'],   // not Dominica
        'peruvian' => ['peru'],
        'nigerien' => ['niger'],
        'korean' => [],                 // ambiguous (North or South): left unmapped
        'scottish' => [], 'welsh' => [], 'northern irish' => [], 'chaldean' => [], 'yugoslavian' => ['yugoslavia'],
    ];

    public static function norm(string $s): string
    {
        $s = strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s);

        return trim(preg_replace('/\s+/', ' ', preg_replace('/[^a-z ]+/', ' ', $s)));
    }

    /**
     * Exact name match (e.g. emirates).
     *
     * @param  array<string,string>  $din  code => label
     * @param  array<string,string>  $other  code => label
     * @return array{map: array<string, list<string>>, unmatched: list<string>} other code => DIN codes
     */
    public static function byName(array $din, array $other): array
    {
        $index = [];
        foreach ($din as $code => $label) {
            $index[self::norm($label)][] = (string) $code;
        }
        $map = $unmatched = [];
        foreach ($other as $code => $label) {
            if ($hits = $index[self::norm($label)] ?? []) {
                $map[(string) $code] = $hits;
            } else {
                $unmatched[] = (string) $code;
            }
        }

        return ['map' => $map, 'unmatched' => $unmatched];
    }

    /** Bank name without legal form / punctuation: "Commercial Bank of Dubai P.S.C" = "COMMERCIAL BANK OF DUBAI". */
    public static function bankName(string $s): string
    {
        $n = ' '.self::norm(preg_replace('/\b([A-Z])\.(?=[A-Z]\.)/i', '$1', str_replace('.', ' ', $s))).' ';
        $n = preg_replace('/\s(p s c|pjsc|psc|p j s c|k s c|ksc|p l c|plc|ltd|llc|limited|the|company|co|ag|uae)(?=\s)/', ' ', $n);

        return trim(preg_replace('/\s+/', ' ', $n));
    }

    /** Second-pass key: also without "M/s." and the words bank / banking / the ("Emirates NBD Bank" = "EMIRATES NBD"). */
    public static function bankKey(string $s): string
    {
        return trim(preg_replace(['/^m s /', '/\b(bank|banking|the)\b/', '/\s+/'], ['', '', ' '], self::bankName($s)));
    }

    /**
     * UAE banks spelt differently by the insurer (checked by hand, UAT masters 1-Dec-2026):
     * insurer bank key => DIN bank key.
     */
    public const BANK_ALIASES = [
        'citi' => 'citibank',
        'national of fujarah' => 'national of fujairah',               // insurer typo
        'national of ras al khaima' => 'national ras al khaimah',
        'national of ras al khaimah' => 'national ras al khaimah',
        'al hilal islamic' => 'al hilal',
        'mashreq islamic' => 'mashreq alislami',
    ];

    /**
     * Banks by name: legal forms ignored (P.S.C, PJSC, K.S.C., PLC, ...), then a second pass without "M/s." and the
     * word "bank", then the hand-checked aliases. Different banks with similar names never match.
     *
     * @return array{map: array<string, list<string>>, unmatched: list<string>}
     */
    public static function banks(array $din, array $other): array
    {
        $exact = $loose = [];
        foreach ($din as $code => $label) {
            $exact[self::bankName($label)][] = (string) $code;
            $loose[self::bankKey($label)][] = (string) $code;
        }
        $map = $unmatched = [];
        foreach ($other as $code => $label) {
            $key = self::bankKey($label);
            $hits = $exact[self::bankName($label)] ?? ($key !== '' ? ($loose[$key] ?? $loose[self::BANK_ALIASES[$key] ?? "\0"] ?? []) : []);
            if ($hits) {
                $map[(string) $code] = $hits;
            } else {
                $unmatched[] = (string) $code;
            }
        }

        return ['map' => $map, 'unmatched' => $unmatched];
    }

    /** Country names a nationality adjective may correspond to. */
    public static function countryCandidates(string $adjective): array
    {
        $d = self::norm($adjective);
        if (array_key_exists($d, self::ALIASES)) {
            return array_values(array_unique([$d, ...self::ALIASES[$d]]));
        }
        $c = [$d];
        $rules = [
            '/ian$/' => ['ia', '', 'y', 'ium'],   // australian, egyptian, italian, belgian
            '/ean$/' => ['e', 'a', ''],           // chilean, korean
            '/an$/' => ['a', 'o', ''],            // kenyan, mexican, cuban
            '/ese$/' => ['', 'a', 'on'],          // sudanese
            '/i$/' => [''],                       // pakistani, iraqi, kuwaiti, omani, qatari
            '/ish$/' => ['', 'ey'],
            '/er$/' => [''],
        ];
        foreach ($rules as $re => $repls) {
            if (preg_match($re, $d)) {
                foreach ($repls as $r) {
                    $c[] = preg_replace($re, $r, $d);
                }
            }
        }

        return array_values(array_unique(array_filter($c, fn ($x) => strlen($x) >= 3)));
    }

    /**
     * Nationality adjectives (insurer) -> DIN country codes.
     *
     * @return array{map: array<string, list<string>>, unmatched: list<string>}
     */
    public static function nationalities(array $din, array $other): array
    {
        $index = [];
        foreach ($din as $code => $label) {
            $index[self::norm($label)][] = (string) $code;
        }
        $map = $unmatched = [];
        foreach ($other as $code => $label) {
            $d = self::norm($label);
            if (array_key_exists($d, self::ALIASES)) {
                // Known aliases: every listed name counts (DIN duplicates such as UK / Great Britain).
                $hits = [];
                foreach (self::countryCandidates($label) as $cand) {
                    array_push($hits, ...($index[$cand] ?? []));
                }
            } else {
                // Exact name (DIN also has some adjectives, e.g. "Indian") + only the FIRST derived country name
                // that exists, so "Nigerian" stops at Nigeria and never reaches Niger.
                $hits = $index[$d] ?? [];
                foreach (array_slice(self::countryCandidates($label), 1) as $cand) {
                    if (isset($index[$cand])) {
                        array_push($hits, ...$index[$cand]);
                        break;
                    }
                }
            }
            if ($hits) {
                $map[(string) $code] = array_values(array_unique($hits));
            } else {
                $unmatched[] = (string) $code;
            }
        }

        return ['map' => $map, 'unmatched' => $unmatched];
    }
}
