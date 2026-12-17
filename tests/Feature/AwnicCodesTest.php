<?php

namespace Tests\Feature;

use App\Insurers\InsurerManager;
use App\Models\ApiLog;
use App\Models\InsurerCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
use Tests\Unit\DinMapperTest;

/** AWNIC master data, DIN mapping and a quote request built from them (faked API, test data). */
class AwnicCodesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['insurers.providers.awnic' => array_merge(config('insurers.providers.awnic'), [
            'base_url' => 'https://awnic.test/API', 'partner_id' => 'TESTPARTNER', 'api_key' => 'test-key',
        ])]);
        $this->app->forgetInstance(InsurerManager::class);
    }

    private function dinCodes(): void
    {
        foreach ([['nationality', '101', 'Indian'], ['nationality', '511', 'India'], ['nationality', '102', 'UAE'],
            ['emirate', '01', 'Dubai'], ['emirate', '02', 'Sharjah']] as [$type, $code, $label]) {
            InsurerCode::create(['insurer' => 'din', 'type' => $type, 'code' => $code, 'label' => $label]);
        }
    }

    public function test_sync_reads_every_master_shape_and_models_per_make(): void
    {
        Http::fake(function ($request) {
            $type = $request['masterType'] ?? null;

            return Http::response(match (true) {
                str_ends_with($request->url(), 'masterList') => ['isSuccess' => 'Y', 'masterList' => [
                    ['code' => 'NATIONALITY', 'name' => 'NATIONALITY'], ['code' => 'VEHICLE_MAKE_AD', 'name' => 'VEHICLE MAKE AD'],
                    ['code' => 'VEHICLE_MODEL_AD', 'name' => 'VEHICLE MODEL AD'], ['code' => 'VEHICLE_YEAR_AD', 'name' => 'VEHICLE YEAR AD']]],
                $type === 'NATIONALITY' => ['isSuccess' => 'Y', 'masterData' => [['code' => '1060', 'name' => 'Emirati']]],
                $type === 'VEHICLE_MAKE_AD' => ['isSuccess' => 'Y', 'masterData' => [['adMakeCode' => 'BY200134', 'adMakeDesc' => 'TOYOTA']]],
                $type === 'VEHICLE_MODEL_AD' => ['isSuccess' => 'Y', 'masterData' => [['admodelCode' => 'BY300283', 'adModelDesc' => 'CAMRY']]],
                default => ['isSuccess' => 'Y', 'masterData' => []],
            });
        });

        $this->artisan('awnic:sync-masters', ['--vehicles' => true])
            ->expectsOutputToContain('VEHICLE_MAKE_AD              1 rows')
            ->expectsOutputToContain('VEHICLE_YEAR_AD              needs a parent code')
            ->expectsOutputToContain('VEHICLE_MODEL_AD             1 rows for 1 makes')
            ->assertSuccessful();

        $this->assertSame('TOYOTA', InsurerCode::where('insurer', 'awnic')->where('type', 'vehicle_make_ad')->value('label'));
        $this->assertSame('BY200134', InsurerCode::where('type', 'vehicle_model_ad')->where('code', 'BY300283')->value('parent'));
        Http::assertSent(fn ($r) => ($r['masterType'] ?? null) === 'VEHICLE_MODEL_AD' && $r['additionalParam'] === [['code' => 'MAKE_CODE', 'value' => 'BY200134']]);
    }

    public function test_map_din_links_codes_and_the_quote_uses_them(): void
    {
        $this->dinCodes();
        foreach ([['nationality', '1060', 'Emirati'], ['nationality', '1086', 'Indian'], ['nationality', '1160', 'Scottish'],
            ['registered_location', '02', 'Dubai'], ['registered_location', '05', 'Sharjah']] as [$type, $code, $label]) {
            InsurerCode::create(['insurer' => 'awnic', 'type' => $type, 'code' => $code, 'label' => $label]);
        }

        $this->artisan('awnic:map-din', ['--dry-run' => true])->assertSuccessful();
        $this->assertNull(InsurerCode::where('insurer', 'awnic')->where('code', '1086')->value('meta'));   // dry run saves nothing

        $this->artisan('awnic:map-din')->expectsOutputToContain('unmatched: 1160=Scottish')->assertSuccessful();
        $this->assertSame(['101', '511'], InsurerCode::where('insurer', 'awnic')->where('code', '1086')->first()->meta['din']);

        $t = app(InsurerManager::class)->get('awnic')->translator();
        $this->assertSame('1086', $t('nationality', '511'));   // India -> Indian
        $this->assertSame('1060', $t('nationality', '102'));
        $this->assertSame('05', $t('emirate', '02'));            // DIN 02 Sharjah -> AWNIC 05 Sharjah (AWNIC 02 is Dubai)
        $this->assertNull($t('nationality', '999'));

        Http::fake(['awnic.test/*' => Http::response(['isSuccess' => 'Y', 'quoteNo' => 'AW-TEST-1', 'premiumInfo' => [
            ['planName' => 'AWNIC Comprehensive Non Agency', 'finalPremiumAmt' => '820', 'finalPremiumVat' => '41', 'deductibleAmt' => '500', 'covers' => []],
        ]])]);
        $in = DinMapperTest::input(['nationality' => '102', 'emirate' => '02', 'extra' => ['awnic' => ['makeCode' => 'BY200134', 'modelCode' => 'BY300283', 'specDesc' => 'GLE', 'sumInsured' => 80220]]]);
        $res = app(InsurerManager::class)->get('awnic')->quote($in, 'rid-aw-1');

        $this->assertTrue($res->ok);
        $this->assertSame(861.0, $res->offers[0]->total);
        Http::assertSent(fn ($r) => $r['nationality'] === '1060' && $r['registeredLocation'] === '05' && $r->header('Partner-Id')[0] === 'TESTPARTNER');
        $this->assertSame('***', ApiLog::where('operation', 'calcPremium')->first()->request['headers']['Api-Key']);
    }

    public function test_checkout_fills_vehicle_fields_from_awnic_and_returns_the_payment_link(): void
    {
        foreach ([['nationality', '1060', ['102']], ['registered_location', '05', ['02']], ['vehicle_body_type', '360', null]] as [$type, $code, $din]) {
            InsurerCode::create(['insurer' => 'awnic', 'type' => $type, 'code' => $code, 'label' => $type === 'vehicle_body_type' ? 'Saloon' : $code, 'meta' => $din ? ['din' => $din] : null]);
        }
        Http::fake([
            'awnic.test/API/motor/motorADVechicleDescription' => Http::response(['isSuccess' => 'Y', 'vehicleDetails' => [
                ['spec' => 'LIMITED', 'specId' => 'BY401553', 'noOfCyls' => '6', 'seats' => '5', 'bodyType' => 'SEDAN'],
                ['spec' => 'GLE', 'specId' => 'BY401092', 'noOfCyls' => '4', 'seats' => '5', 'bodyType' => 'SEDAN'],
            ]]),
            'awnic.test/API/motor/initializePolicyGeneration' => Http::response(['payURL' => 'https://pay.awnic.test/p/1', 'errorList' => null, 'isSuccess' => 'Y', 'premiumAmt' => '2047.5', 'quoteRefNo' => 'AQ/QM/2026/1']),
            'awnic.test/API/motor/finalisePolicyGeneration' => Http::response(['isSuccess' => 'Y', 'motorPolicyInfo' => ['policyNo' => null]]),
        ]);
        $in = DinMapperTest::input(['nationality' => '102', 'emirate' => '02', 'year' => 2022,
            'extra' => ['awnic' => ['makeCode' => 'BY200134', 'modelCode' => 'BY300283', 'specDesc' => 'GLE', 'color' => '414', 'mileage' => '25000', 'occupation' => '210']]]);
        $offer = new \App\Insurers\Data\Offer('awnic', 'AWNIC Comprehensive Non Agency', 'AWNIC Comprehensive Non Agency', 'comprehensive', 'garage', 80220.0, 1950, 97.5, 2047.5, 500,
            [['code' => '901707', 'name' => 'TPPD', 'premium' => 0, 'type' => 'mandatory']]);

        $awnic = app(InsurerManager::class)->get('awnic');
        $res = $awnic->checkout($in, $offer, [], '4d7d52d6-f46b-4648-bcba-111945aea03d');

        $this->assertTrue($res->ok);
        $this->assertSame('https://pay.awnic.test/p/1', $res->paymentUrl);
        $this->assertSame('AQ/QM/2026/1', $res->insurerQuoteNo);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'motorADVechicleDescription') && $r['modelYearCode'] === 'BY2022');
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'initializePolicyGeneration')
            && $r['motorPolicyInfo']['quoteNo'] === 'DL4D7D52D6F46B4648BCBA111945AE'
            && $r['motorVehicleInfo']['bodyType'] === '360' && $r['motorVehicleInfo']['noOfCylinderCode'] === '104' && $r['motorVehicleInfo']['seatingCapacity'] === '5');

        $awnic->policyStatus('4d7d52d6-f46b-4648-bcba-111945aea03d', ['awnic_quote_no' => 'AQ/QM/2026/1', 'premium' => 1950]);
        Http::assertSent(fn ($r) => str_ends_with($r->url(), 'finalisePolicyGeneration') && $r['quoteNo'] === 'DL4D7D52D6F46B4648BCBA111945AE');
    }

    public function test_unmapped_code_fails_awnic_only_with_a_clear_message(): void
    {
        $res = app(InsurerManager::class)->get('awnic')->quote(
            DinMapperTest::input(['extra' => ['awnic' => ['makeCode' => 'BY200134', 'modelCode' => 'BY300283', 'specDesc' => 'GLE', 'sumInsured' => 80220]]]), 'rid-aw-2');
        $this->assertFalse($res->ok);
        $this->assertSame('MAPPING', $res->errorCode);
        $this->assertStringContainsString('No AWNIC nationality code mapped', $res->errorMessage);
    }
}
