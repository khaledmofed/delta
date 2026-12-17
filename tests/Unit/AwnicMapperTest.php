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
            ['planName' => 'AWNIC Third Party Limited', 'finalPremiumAmt' => '900', 'finalPremiumVat' => '45', 'covers' => []],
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

    private function checkoutTranslate(): callable
    {
        return fn (string $type, string $code) => ['nationality' => ['102' => '1060'], 'emirate' => ['02' => '05', '01' => '02'],
            'plateCode' => ['A' => '001'], 'bank' => ['102' => '108']][$type][$code] ?? null;
    }

    private function offer(string $plan = 'AWNIC Comprehensive Non Agency', string $type = 'comprehensive'): \App\Insurers\Data\Offer
    {
        return new \App\Insurers\Data\Offer('awnic', $plan, $plan, $type, $type === 'third_party' ? null : 'garage', $type === 'third_party' ? null : 80220.0,
            1950, 97.5, 2047.5, 500, [
                ['code' => '901707', 'name' => 'Third Party Property Damage', 'premium' => 0, 'type' => 'mandatory'],
                ['code' => '901950', 'name' => 'Natural Perils', 'premium' => 50, 'type' => 'optional'],
                ['code' => '901960', 'name' => 'Hire Car', 'premium' => 125, 'type' => 'optional'],
            ]);
    }

    private const CFG = ['customer_code' => '150056', 'product_code' => '9018', 'quote_process_by' => 'Delta Insurance Services Long Name',
        'success_url' => 'https://delta.test/ok', 'fail_url' => 'https://delta.test/fail'];

    private const VEHICLE = ['makeCode' => 'BY200134', 'modelCode' => 'BY300283', 'specDesc' => 'GLE', 'color' => '414', 'mileage' => '25000', 'occupation' => '210'];

    public function test_partner_quote_no_fits_the_spec(): void
    {
        $q = AwnicMapper::partnerQuoteNo('4d7d52d6-f46b-4648-bcba-111945aea03d');
        $this->assertMatchesRegularExpression('#^[A-Z0-9/]{1,30}$#', $q);   // spec: max 30, [A-Z0-9/]
        $this->assertSame('DL4D7D52D6F46B4648BCBA111945AE', $q);
        $this->assertSame($q, AwnicMapper::partnerQuoteNo('4d7d52d6-f46b-4648-bcba-111945aea03d'));   // stable for finalise
    }

    public function test_initialize_payload_follows_the_spec(): void
    {
        $in = DinMapperTest::input(['nationality' => '102', 'emirate' => '02', 'year' => 2022, 'extra' => ['awnic' => self::VEHICLE]]);
        $p = AwnicMapper::initializePayload($in, $this->offer(), ['901960', 'NOT-OFFERED'], 'DLTEST0001', self::CFG, $this->checkoutTranslate(),
            ['bodyType' => '360', 'noOfCylinderCode' => '104', 'seatingCapacity' => '5']);

        $this->assertSame('DLTEST0001', $p['motorPolicyInfo']['quoteNo']);
        $this->assertSame('9018', $p['motorPolicyInfo']['productCode']);                 // comprehensive, value below 250,000
        $this->assertSame('Delta Insurance Serv', $p['motorPolicyInfo']['quoteProcessBy']); // max 20
        $this->assertSame('210', $p['motorInsuredInfo']['occupation']);
        $this->assertMatchesRegularExpression('/^0\d{8,9}$/', $p['motorInsuredInfo']['contactNo']);
        $this->assertSame('1060', $p['motorInsuredInfo']['nationality']);
        $vi = $p['motorVehicleInfo'];
        $this->assertSame(['360', '414', '25000', '104', '5', '05', '80220'], [$vi['bodyType'], $vi['color'], $vi['mileage'], $vi['noOfCylinderCode'], $vi['seatingCapacity'], $vi['registeredLocation'], $vi['sumInsured']]);
        $this->assertSame([['coverId' => '901707'], ['coverId' => '901960']], $vi['covers']);   // included + chosen add-on, by cover code
        $this->assertSame('001', $vi['plateCategory']);
        $this->assertSame(['N', ''], [$vi['isMortgageYN'], $vi['mortgageBank']]);
        $this->assertSame('1950', (string) $p['motorPremiumInfo']['grossPremium']);      // excluding VAT
    }

    public function test_product_follows_plan_and_vehicle_value(): void
    {
        $this->assertSame('9018', AwnicMapper::productFor('AWNIC Comprehensive Non Agency', 80220));
        $this->assertSame('9018', AwnicMapper::productFor('AWNIC Comprehensive Agency', 249999.99));
        $this->assertSame('9012', AwnicMapper::productFor('AWNIC Comprehensive Non Agency', 250000));   // 250,000 and above
        $this->assertSame('9012', AwnicMapper::productFor('awnic  comprehensive agency', 400000));
        $this->assertSame('9017', AwnicMapper::productFor('AWNIC Third Party Limited', null));          // any value
        $this->assertNull(AwnicMapper::productFor('AWNIC Comprehensive Non Agency', null));             // no value: not offered
        $this->assertNull(AwnicMapper::productFor('AWNIC Unknown Plan', 80220));
    }

    public function test_offers_skip_plans_without_a_product_and_keep_the_product(): void
    {
        $json = ['quoteNo' => 'AQ/1', 'premiumInfo' => [
            ['planName' => 'AWNIC Comprehensive Non Agency', 'finalPremiumAmt' => '1950', 'finalPremiumVat' => '97.5', 'deductibleAmt' => '500', 'covers' => []],
            ['planName' => 'AWNIC Gold Plan', 'finalPremiumAmt' => '2500', 'finalPremiumVat' => '125', 'deductibleAmt' => '500', 'covers' => []],
            ['planName' => 'AWNIC Third Party Limited', 'finalPremiumAmt' => '750', 'finalPremiumVat' => '37.5', 'deductibleAmt' => '', 'covers' => []],
        ]];
        $low = AwnicMapper::offers($json, 80220, 'rid');
        $this->assertSame(['AWNIC Comprehensive Non Agency' => '9018', 'AWNIC Third Party Limited' => '9017'],
            array_combine(array_map(fn ($o) => $o->planName, $low), array_map(fn ($o) => $o->raw['product_code'], $low)));

        $high = AwnicMapper::offers($json, 300000, 'rid', 'comprehensive');
        $this->assertSame(['9012'], array_map(fn ($o) => $o->raw['product_code'], $high));
    }

    public function test_policy_runs_13_months_less_a_day(): void
    {
        $end = fn (string $d) => AwnicMapper::date(AwnicMapper::policyEnd(new \DateTimeImmutable($d))->format('Y-m-d'));
        $this->assertSame('08-JAN-2028', $end('2026-12-09'));   // AWNIC's example
        $this->assertSame('10-JAN-2028', $end('2026-12-11'));
        $this->assertSame('28-FEB-2028', $end('2027-01-31'));   // no overflow into March
        $this->assertSame('30-JAN-2028', $end('2026-12-31'));

        $in = DinMapperTest::input(['nationality' => '102', 'emirate' => '02', 'policy_start' => '2026-12-09', 'extra' => ['awnic' => self::VEHICLE]]);
        $p = AwnicMapper::initializePayload($in, $this->offer(), [], 'DLTEST0004', self::CFG, $this->checkoutTranslate(),
            ['bodyType' => '360', 'noOfCylinderCode' => '104', 'seatingCapacity' => '5']);
        $this->assertSame(['09-DEC-2026', '08-JAN-2028'], [$p['motorPolicyInfo']['policyStartDate'], $p['motorPolicyInfo']['policyEndDate']]);
    }

    public function test_initialize_refuses_a_plan_with_no_product_for_the_value(): void
    {
        $in = DinMapperTest::input(['nationality' => '102', 'emirate' => '02', 'extra' => ['awnic' => self::VEHICLE]]);
        $this->expectException(MappingMissing::class);
        AwnicMapper::initializePayload($in, $this->offer('AWNIC Gold Plan'), [], 'DLTEST0005', self::CFG, $this->checkoutTranslate(),
            ['bodyType' => '360', 'noOfCylinderCode' => '104', 'seatingCapacity' => '5']);
    }

    public function test_initialize_third_party_bank_and_dubai_plate(): void
    {
        $in = DinMapperTest::input(['emirate' => '01', 'nationality' => '102', 'plate_code' => 'A', 'finance_bank' => '102', 'extra' => ['awnic' => self::VEHICLE]]);
        $p = AwnicMapper::initializePayload($in, $this->offer('AWNIC Third Party Limited', 'third_party'), [], 'DLTEST0002', self::CFG, $this->checkoutTranslate(),
            ['bodyType' => '360', 'noOfCylinderCode' => '104', 'seatingCapacity' => '5']);
        $this->assertSame('9017', $p['motorPolicyInfo']['productCode']);
        $this->assertSame('0', $p['motorVehicleInfo']['sumInsured']);                     // spec: TP sends 0
        $this->assertSame(['02', '001', 'Y', '108'], [$p['motorVehicleInfo']['registeredLocation'], $p['motorVehicleInfo']['plateCode'], $p['motorVehicleInfo']['isMortgageYN'], $p['motorVehicleInfo']['mortgageBank']]);

        try {   // Dubai car with an unmapped plate code: stop, plate code is mandatory there
            AwnicMapper::initializePayload(DinMapperTest::input(['emirate' => '01', 'plate_code' => 'ZZ', 'extra' => ['awnic' => self::VEHICLE]]),
                $this->offer(), [], 'DLTEST0003', self::CFG, $this->checkoutTranslate(), ['bodyType' => '360', 'noOfCylinderCode' => '104', 'seatingCapacity' => '5']);
            $this->fail('MappingMissing expected');
        } catch (MappingMissing $e) {
            $this->assertStringContainsString('plate code', $e->getMessage());
        }
    }

    public function test_initialize_lists_every_missing_field(): void
    {
        $this->expectException(MappingMissing::class);
        $this->expectExceptionMessage('AWNIC needs these fields to create the policy: bodyType, noOfCylinderCode, seatingCapacity, color, mileage, occupation.');
        AwnicMapper::initializePayload(DinMapperTest::input(['extra' => ['awnic' => ['makeCode' => 'BY200134', 'modelCode' => 'BY300283', 'specDesc' => 'GLE']]]),
            $this->offer(), [], 'DLTEST0004', self::CFG, $this->checkoutTranslate());
    }

    /** Real UAT answer of initializePolicyGeneration (1-Dec-2026). */
    public function test_checkout_reads_the_uat_answer(): void
    {
        $res = AwnicMapper::checkout(['payURL' => 'https://mobile-uat.awnic.test/PG/register.jsp?qNo=AQ/QM/2026/1', 'errorList' => null,
            'isSuccess' => 'Y', 'premiumAmt' => '2047.5', 'quoteRefNo' => 'AQ/QM/2026/1']);
        $this->assertTrue($res->ok);
        $this->assertSame('https://mobile-uat.awnic.test/PG/register.jsp?qNo=AQ/QM/2026/1', $res->paymentUrl);
        $this->assertSame('AQ/QM/2026/1', $res->insurerQuoteNo);
        $this->assertSame([1950.0, 97.5, 2047.5], [$res->premium, $res->vat, $res->total]);

        $noLink = AwnicMapper::checkout(['isSuccess' => 'Y', 'quoteRefNo' => 'AQ/QM/2026/2']);   // success without a link is not a success
        $this->assertFalse($noLink->ok);
        $this->assertSame('NO_PAYMENT_URL', $noLink->errorCode);
    }

    public function test_document_categories_follow_awnic_document_list(): void
    {
        $this->assertSame(['1001', '1002', '1007', '1010'], [AwnicMapper::DOC_CATEGORY['eid_front'], AwnicMapper::DOC_CATEGORY['licence_front'],
            AwnicMapper::DOC_CATEGORY['mulkiya_front'], AwnicMapper::DOC_CATEGORY['ncd_certificate']]);
        $this->assertSame(['eid_front', 'licence_front', 'mulkiya_front', 'ncd_certificate'], AwnicMapper::requiredDocuments(DinMapperTest::input(['ncd_years' => 2])));
        $this->assertSame(['eid_front', 'licence_front', 'mulkiya_front'], AwnicMapper::requiredDocuments(DinMapperTest::input(['ncd_years' => 0])));
    }

    public function test_vehicle_fields_from_awnic_description(): void
    {
        $this->assertSame(['noOfCylinderCode' => '104', 'seatingCapacity' => '5', 'bodyTypeName' => 'SEDAN'],
            AwnicMapper::vehicleFromDescription(['spec' => 'GLE', 'noOfCyls' => '4', 'seats' => '5', 'bodyType' => 'SEDAN']));
        $this->assertSame([], AwnicMapper::vehicleFromDescription(['noOfCyls' => null, 'seats' => null]));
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
