<?php

namespace Tests\Unit;

use App\Insurers\Awnic\AwnicMapper;
use App\Insurers\Awnic\MappingMissing;
use PHPUnit\Framework\TestCase;

class AwnicMapperTest extends TestCase
{
    private function translate(): callable
    {
        return fn (string $type, string $code) => ['nationality' => ['102' => '1086'], 'emirate' => ['02' => '02']][$type][$code] ?? null;
    }

    public function test_premium_payload(): void
    {
        $in = DinMapperTest::input(['extra' => ['awnic' => ['makeCode' => 'BY200013', 'modelCode' => 'BY300001', 'specDesc' => '120i', 'sumInsured' => 112943]]]);
        $p = AwnicMapper::premiumPayload($in, $this->translate());
        $this->assertSame('12-APR-1986', $p['dob']);
        $this->assertSame('1086', $p['nationality']);
        $this->assertSame(2, $p['noClaimYear']);
        $this->assertSame(112943.0, $p['sumInsured']);
    }

    public function test_missing_vehicle_or_code_mapping_throws(): void
    {
        $this->expectException(MappingMissing::class);
        AwnicMapper::premiumPayload(DinMapperTest::input(), $this->translate());
    }

    public function test_offers_parsing(): void
    {
        $json = ['isSuccess' => 'Y', 'premiumInfo' => [
            ['planName' => 'AWNIC Comprehensive Agency', 'finalPremiumAmt' => '2000', 'finalPremiumVat' => '100', 'deductibleAmt' => '500', 'covers' => [['coverId' => '1_27_6', 'coverDesc' => 'PAB', 'premium' => '120', 'optedYN' => 'N']]],
            ['planName' => 'AWNIC Comprehensive Non Agency', 'finalPremiumAmt' => '1500', 'finalPremiumVat' => '75', 'deductibleAmt' => '350', 'covers' => []],
            ['planName' => 'AWNIC Third Party', 'finalPremiumAmt' => '900', 'finalPremiumVat' => '45', 'covers' => []],
        ]];
        $o = AwnicMapper::offers($json, 100000, 'q1');
        $this->assertCount(3, $o);
        $this->assertSame('agency', $o[0]->repairType);
        $this->assertSame('garage', $o[1]->repairType);
        $this->assertSame('third_party', $o[2]->coverType);
        $this->assertSame(2100.0, $o[0]->total);
        $this->assertSame('optional', $o[0]->covers[0]['type']);
        $this->assertCount(1, AwnicMapper::offers($json, 100000, 'q1', 'comprehensive', 'garage'));
    }

    /** Shape of a real UAT answer (1-Dec-2026): both plans in every answer, all covers listed with Type C / O / N. */
    public function test_uat_answer_covers_and_excess(): void
    {
        $covers = fn (string $plan) => [
            ['Type' => 'C', 'coverId' => "1_18_{$plan}", 'optedYN' => 'Y', 'premium' => '-', 'coverCode' => '901707', 'coverDesc' => 'Third Party Property Damage'],
            ['Type' => $plan === '8' ? 'C' : 'N', 'coverId' => "1_20_{$plan}", 'optedYN' => $plan === '8' ? 'Y' : 'N', 'premium' => $plan === '8' ? '-' : '', 'coverCode' => '901600', 'coverDesc' => 'Own Damage cover'],
            ['Type' => 'N', 'coverId' => "1_30_{$plan}", 'optedYN' => 'N', 'premium' => '', 'coverCode' => '901800', 'coverDesc' => 'Agency repair'],
            ['Type' => 'O', 'coverId' => "1_40_{$plan}", 'optedYN' => 'N', 'premium' => $plan === '8' ? '125' : '120', 'coverCode' => '901900', 'coverDesc' => $plan === '8' ? 'Hire Car Allowance - Upto 7 days' : 'Personal Accident Cover for Driver'],
        ];
        $json = ['isSuccess' => 'Y', 'errorList' => null, 'premiumInfo' => [
            ['planName' => 'AWNIC Comprehensive Non Agency', 'premiumAmt' => '1950', 'finalPremiumAmt' => '1950', 'finalPremiumVat' => '97.5', 'deductibleAmt' => '500', 'covers' => $covers('8')],
            ['planName' => 'AWNIC Third Party Limited', 'premiumAmt' => '750', 'finalPremiumAmt' => '750', 'finalPremiumVat' => '37.5', 'deductibleAmt' => '', 'covers' => $covers('21')],
        ]];

        [$comp] = AwnicMapper::offers($json, 80220, 'rid', 'comprehensive');
        $this->assertSame(['garage', 2047.5, 500.0], [$comp->repairType, $comp->total, $comp->deductible]);
        $this->assertSame(['Third Party Property Damage' => 'mandatory', 'Own Damage cover' => 'mandatory', 'Hire Car Allowance - Upto 7 days' => 'optional'],
            array_column($comp->covers, 'type', 'name'));   // "Agency repair" (N) is not offered as an add-on
        $this->assertSame(0.0, $comp->covers[0]['premium']);   // "-" = included

        [$tp] = AwnicMapper::offers($json, 80220, 'rid', 'third_party');
        $this->assertSame(['third_party', 787.5, null], [$tp->coverType, $tp->total, $tp->deductible]);   // "" excess = none
        $this->assertSame(['Third Party Property Damage' => 'mandatory', 'Personal Accident Cover for Driver' => 'optional'], array_column($tp->covers, 'type', 'name'));
        $this->assertSame(120.0, $tp->covers[1]['premium']);
        $this->assertNull(AwnicMapper::coverKind(['Type' => 'N', 'optedYN' => 'N']));
    }

    /** Field names seen on AWNIC UAT (1-Dec-2026): every master type names its fields differently. */
    public function test_master_rows_read_every_master_shape(): void
    {
        $this->assertSame([['1060', 'Emirati']], AwnicMapper::masterRows(['masterData' => [['code' => '1060', 'name' => 'Emirati']]]));
        $this->assertSame([['BY200134', 'TOYOTA']], AwnicMapper::masterRows([['adMakeCode' => 'BY200134', 'adMakeDesc' => 'TOYOTA']]));
        $this->assertSame([['BY300283', 'CAMRY']], AwnicMapper::masterRows([['admodelCode' => 'BY300283', 'adModelDesc' => 'CAMRY']]));
        // the AWNIC year code ("BY2022") is the code, not the plain year that also ends in "Code"
        $this->assertSame([['BY2022', '2022']], AwnicMapper::masterRows([['yearCode' => 2022, 'adYearCode' => 'BY2022']]));
        $this->assertSame([['BY401092', 'GLE']], AwnicMapper::masterRows([['vehSpecCode' => 'BY401092', 'vehSpecDesc' => 'GLE']]));
        $this->assertSame([], AwnicMapper::masterRows(['masterData' => []]));
    }
}
