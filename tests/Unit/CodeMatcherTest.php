<?php

namespace Tests\Unit;

use App\Insurers\Support\CodeMatcher;
use PHPUnit\Framework\TestCase;

class CodeMatcherTest extends TestCase
{
    private const DIN = [
        '101' => 'Indian', '511' => 'India', '102' => 'UAE', '372' => 'United Kingdom', '467' => 'Great Britain',
        '568' => 'Nigeria', '566' => 'Niger', '163' => 'Dominican Republic', '609' => 'Dominica', '454' => 'Egypt',
        '516' => 'Italy', '561' => 'Mexico', '583' => 'Pakistan', '443' => 'Germany', '526' => 'North Korea', '527' => 'South Korea',
    ];

    public function test_nationalities_match_adjectives_to_countries_without_guessing(): void
    {
        $r = CodeMatcher::nationalities(self::DIN, [
            '1060' => 'Emirati', '1086' => 'Indian', '1027' => 'British', '1136' => 'Nigerian', '1052' => 'Dominican',
            '1059' => 'Egyptian', '1092' => 'Italian', '1120' => 'Mexican', '1142' => 'Pakistani', '1072' => 'German',
            '1160' => 'Scottish', '2009' => 'Korean',
        ]);

        $this->assertSame(['102'], $r['map']['1060']);
        $this->assertSame(['101', '511'], $r['map']['1086']);          // DIN duplicates both map
        $this->assertSame(['372', '467'], $r['map']['1027']);
        $this->assertSame(['568'], $r['map']['1136']);                 // Nigeria, never Niger
        $this->assertSame(['163'], $r['map']['1052']);                 // Dominican Republic, never Dominica
        $this->assertSame(['454'], $r['map']['1059']);
        $this->assertSame(['516'], $r['map']['1092']);
        $this->assertSame(['561'], $r['map']['1120']);
        $this->assertSame(['583'], $r['map']['1142']);
        $this->assertSame(['443'], $r['map']['1072']);
        $this->assertSame(['1160', '2009'], $r['unmatched']);          // Scottish (not "UK"), Korean (north or south?)
    }

    public function test_banks_ignore_legal_forms_only(): void
    {
        $r = CodeMatcher::banks(['102' => 'ABU DHABI COMMERCIAL BANK', '1007' => 'WIO BANK PJSC', '104' => 'AL AHLI BANK OF KUWAIT', '999' => 'Emirates NBD'],
            ['108' => 'Abu Dhabi Commercial Bank', '200' => 'Wio Bank P.J.S.C', '105' => 'Al Ahli Bank of Kuwait K.S.C.', '300' => 'Emirates Islamic Bank']);
        $this->assertSame(['108' => ['102'], '200' => ['1007'], '105' => ['104']], $r['map']);
        $this->assertSame(['300'], $r['unmatched']);   // different bank: never matched by a similar name

        // Second pass and hand-checked aliases (names as in the UAT masters).
        $r = CodeMatcher::banks(['177' => 'EMIRATES NBD', '153' => 'NATIONAL BANK OF DUBAI', '50' => 'CITIBANK', '51' => 'NATIONAL BANK OF FUJAIRAH', '52' => 'NATIONAL BANK-RAS AL KHAIMAH', '53' => 'AL HILAL BANK'],
            ['323' => 'Emirates NBD Bank', '160' => 'M/s. National Bank of Dubai', '131' => 'Citi Bank', '201' => 'National Bank Of Fujarah',
                '176' => 'National Bank of Ras Al-Khaima', '255' => 'Al Hilal Islamic Bank', '901' => 'National Bank of Sharjah']);
        $this->assertSame(['323' => ['177'], '160' => ['153'], '131' => ['50'], '201' => ['51'], '176' => ['52'], '255' => ['53']], $r['map']);
        $this->assertSame(['901'], $r['unmatched']);
    }

    public function test_emirates_by_name_even_when_codes_differ(): void
    {
        // Same code, different emirate: DIN 02 = Sharjah, AWNIC 02 = Dubai.
        $r = CodeMatcher::byName(['01' => 'Dubai', '02' => 'Sharjah', '04' => 'Abu Dhabi'], ['01' => 'Abu Dhabi', '02' => 'Dubai', '05' => 'Sharjah', '09' => 'Nowhere']);
        $this->assertSame(['01' => ['04'], '02' => ['01'], '05' => ['02']], $r['map']);
        $this->assertSame(['09'], $r['unmatched']);
    }
}
