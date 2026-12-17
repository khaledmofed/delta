<?php

namespace App\Insurers\Awnic;

use App\Insurers\Data\CheckoutResult;
use App\Insurers\Data\MotorQuoteInput;
use App\Insurers\Data\Offer;
use App\Insurers\Data\PolicyStatus;

/**
 * Pure request/response mapping for the Al Wathba (AWNIC) Insure API — Motor Aggregators (UAT Postman collection).
 * AWNIC uses its own master codes (make/model/year/trim, nationality, ...). Delta's input carries DIN codes, so
 * a translator (type, dinCode) => awnicCode is injected; missing mappings raise MappingMissing.
 */
final class AwnicMapper
{
    /**
     * Delta document type => AWNIC docCategory (DOCUMENT_LIST master, UAT 8-Dec-2026). Mandatory per AWNIC:
     * Emirates ID, driving licence, Mulkiya, and the no-claims certificate when an NCD discount is claimed.
     */
    public const DOC_CATEGORY = [
        'eid_front' => '1001', 'eid_back' => '1001',            // Emirates ID
        'licence_front' => '1002', 'licence_back' => '1002',    // Driving License
        'mulkiya_front' => '1007', 'mulkiya_back' => '1007',    // Car Mulkiya
        'ncd_certificate' => '1010',                            // NCB Document (no-claims), when ncd_years > 0
        'bank_lpo' => '1008',                                   // Others
    ];

    /** Document types AWNIC requires for a policy (+ ncd_certificate when NCD is claimed). */
    public static function requiredDocuments(MotorQuoteInput $in): array
    {
        return array_merge(['eid_front', 'licence_front', 'mulkiya_front'], $in->ncdYears > 0 ? ['ncd_certificate'] : []);
    }

    /** REGISTERED_LOCATION code of Dubai (AWNIC master: 01 Abu Dhabi, 02 Dubai, ...). */
    public const AWNIC_DUBAI = '02';

    /**
     * Body type names in motorADVechicleDescription -> label in the VEHICLE_BODY_TYPE master (UAT 1-Dec-2026:
     * the description says "SEDAN", the master calls it "Saloon"). Names not listed must match the master exactly.
     */
    public const BODY_TYPE_ALIASES = [
        'SEDAN' => 'Saloon', 'SALOON' => 'Saloon', 'SUV' => '4WD', '4X4' => '4WD', 'HATCHBACK' => 'Hatchback',
        'COUPE' => 'Coupe', 'CONVERTIBLE' => 'Convertible', 'PICKUP' => 'Pickup', 'PICK UP' => 'Pickup', 'VAN' => 'Van',
    ];

    /** PLATE_CATEGORY 001 = Private. */
    public const PLATE_PRIVATE = '001';

    /**
     * PRODUCT_CODE master (UAT 1-Dec-2026) with the value rules AWNIC confirmed (Dec-2026): 9012 is only for vehicles
     * worth AED 250,000 or more, 9018 (comprehensive) for vehicles below that, 9017 Third Party for any value.
     * calcPremium returns plan names only (no product code), so the product is picked from the plan and the value.
     *
     * @var list<array{code: string, plans: list<string>, min: ?float, below: ?float}>
     */
    public const PRODUCTS = [
        ['code' => '9012', 'plans' => ['AWNIC COMPREHENSIVE NON AGENCY', 'AWNIC COMPREHENSIVE AGENCY'], 'min' => 250000.0, 'below' => null],
        ['code' => '9018', 'plans' => ['AWNIC COMPREHENSIVE NON AGENCY', 'AWNIC COMPREHENSIVE AGENCY'], 'min' => null, 'below' => 250000.0],
        ['code' => '9017', 'plans' => ['AWNIC THIRD PARTY LIMITED'], 'min' => null, 'below' => null],
    ];

    /** Policy length AWNIC confirmed: 13 months less one day (e.g. 09-DEC-2026 to 08-JAN-2028). */
    public const POLICY_MONTHS = 13;

    /** The AWNIC product for a plan at this vehicle value, or null when no product allows it (the plan is not offered). */
    public static function productFor(string $planName, ?float $value): ?string
    {
        $plan = strtoupper(trim(preg_replace('/\s+/', ' ', $planName)));
        foreach (self::PRODUCTS as $p) {
            if (! in_array($plan, $p['plans'], true)) {
                continue;
            }
            if ($p['min'] === null && $p['below'] === null) {
                return $p['code'];
            }
            if ($value === null || $value <= 0) {
                continue;   // a value-limited product needs the vehicle value
            }
            if (($p['min'] === null || $value >= $p['min']) && ($p['below'] === null || $value < $p['below'])) {
                return $p['code'];
            }
        }

        return null;
    }

    /** Last day of cover: start + 13 months - 1 day, without month overflow (a 31st start is clamped to the last day of the target month first). */
    public static function policyEnd(\DateTimeImmutable $start): \DateTimeImmutable
    {
        $first = $start->modify('first day of this month')->modify('+'.self::POLICY_MONTHS.' months');
        $day = min((int) $start->format('j'), (int) $first->format('t'));

        return $first->setDate((int) $first->format('Y'), (int) $first->format('n'), $day)->modify('-1 day');
    }

    /**
     * Vehicle fields from a motorADVechicleDescription row (trim): CYLINDER code (4 -> 104), seats, and the body type
     * name, which the adapter turns into a VEHICLE_BODY_TYPE code.
     *
     * @return array{noOfCylinderCode?: string, seatingCapacity?: string, bodyTypeName?: string}
     */
    public static function vehicleFromDescription(array $row): array
    {
        $cyl = (int) ($row['noOfCyls'] ?? 0);

        return array_filter([
            'noOfCylinderCode' => $cyl > 0 ? (string) (100 + $cyl) : null,
            'seatingCapacity' => is_numeric($row['seats'] ?? null) ? (string) (int) $row['seats'] : null,
            'bodyTypeName' => isset($row['bodyType']) ? (string) $row['bodyType'] : null,
        ]);
    }

    public static function date(string $iso): string
    {
        return strtoupper((new \DateTimeImmutable($iso))->format('d-M-Y'));
    }

    /** @param callable(string $type, string $dinCode):?string $translate */
    public static function premiumPayload(MotorQuoteInput $in, callable $translate): array
    {
        $v = $in->extra['awnic'] ?? [];
        foreach (['makeCode', 'modelCode', 'specDesc'] as $k) {
            if (empty($v[$k])) {
                throw new MappingMissing("AWNIC vehicle field {$k} is required (choose the vehicle from AWNIC masters).");
            }
        }

        return [
            'makeCode' => $v['makeCode'],
            'modelCode' => $v['modelCode'],
            'specDesc' => $v['specDesc'],
            'sumInsured' => (float) ($v['sumInsured'] ?? $in->vehicleValue ?? 0),
            'mfgYear' => (string) ($in->year ?? ''),
            'isBrandNewYN' => $in->isNew ? 'Y' : 'N',
            'noClaimYear' => min(3, max(0, $in->ncdYears)),
            'insurerType' => 'I',
            'dob' => self::date($in->dob),
            'licenseDate' => self::date($in->licenseFrom),
            'nationality' => self::need($translate, 'nationality', $in->nationality),
            'usageType' => '101',
            'registeredDate' => self::date($in->registrationDate),
            'registeredLocation' => self::need($translate, 'emirate', $in->emirate),
            'isGccSpecYN' => $in->isGcc ? 'Y' : 'N',
            'tcnNo' => $in->tcfNumber,
            'chassisNo' => $in->chassis,
            'isExistAWNICCustomerYN' => 'N',
            'covers' => [],
        ];
    }

    /** @return list<Offer> */
    public static function offers(array $json, ?float $sumInsured, string $requestId, ?string $coverType = null, ?string $repair = null): array
    {
        $out = [];
        foreach ($json['premiumInfo'] ?? [] as $p) {
            $name = (string) ($p['planName'] ?? '');
            $isTpl = stripos($name, 'third party') !== false || stripos($name, 'TPL') !== false;
            $type = $isTpl ? 'third_party' : 'comprehensive';
            if ($coverType && $type !== $coverType) {
                continue;
            }
            $agency = ! $isTpl && stripos($name, 'non agency') === false && stripos($name, 'agency') !== false;
            $repairType = $isTpl ? null : ($agency ? 'agency' : 'garage');
            if ($repair && $repairType && $repairType !== $repair) {
                continue;
            }
            // Never show a plan whose product does not allow this vehicle value (AWNIC would refuse to issue it).
            $product = self::productFor($name, $isTpl ? null : $sumInsured);
            if ($product === null) {
                continue;
            }
            $premium = (float) ($p['finalPremiumAmt'] ?? $p['premiumAmt'] ?? 0);
            $vat = (float) ($p['finalPremiumVat'] ?? round($premium * 0.05, 2));
            $covers = [];
            foreach ($p['covers'] ?? [] as $c) {
                if (! $kind = self::coverKind($c)) {
                    continue;   // "N": not covered by this plan (e.g. Own Damage in Third Party) — not an add-on
                }
                $covers[] = [
                    // coverCode (e.g. 901720) is what initializePolicyGeneration expects in covers[].coverId
                    'code' => (string) ($c['coverCode'] ?? $c['coverId'] ?? ''),
                    'name' => (string) ($c['coverDesc'] ?? ''),
                    'premium' => is_numeric($c['premium'] ?? null) ? (float) $c['premium'] : 0.0,   // "-" = included
                    'type' => $kind,
                ];
            }
            $out[] = new Offer(
                insurer: 'awnic',
                planCode: $name,
                planName: $name,
                coverType: $type,
                repairType: $repairType,
                sumInsured: $isTpl ? null : $sumInsured,
                premium: $premium,
                vat: $vat,
                total: round($premium + $vat, 2),
                deductible: is_numeric($p['deductibleAmt'] ?? null) ? (float) $p['deductibleAmt'] : null,   // "" for Third Party
                covers: $covers,
                insurerRef: $json['quoteNo'] ?? $p['quoteNo'] ?? null,
                indicative: false,
                raw: ['request_id' => $requestId, 'product_code' => $product, 'plan' => array_diff_key($p, ['covers' => 1])],
            );
        }

        return $out;
    }

    /**
     * Our quote number for AWNIC: the spec allows 1-30 characters of [A-Z0-9/] (a UUID request id is 36 characters
     * with dashes). Derived from the request id, so initialise and finalise always send the same value.
     */
    public static function partnerQuoteNo(string $requestId): string
    {
        return 'DL'.substr(strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $requestId)), 0, 28);
    }

    /** Vehicle / customer fields AWNIC requires to create the policy that Delta's wizard does not collect yet. */
    public const CHECKOUT_REQUIRED = ['makeCode', 'modelCode', 'specDesc', 'bodyType', 'noOfCylinderCode', 'seatingCapacity', 'color', 'mileage', 'occupation'];

    /**
     * POST motor/initializePolicyGeneration body (spec: ReqMotorBuyPolicyAmwaj).
     *
     * @param  callable(string,string):?string  $translate
     */
    public static function initializePayload(MotorQuoteInput $in, Offer $offer, array $optionalCovers, string $partnerQuoteNo, array $cfg, callable $translate, array $vehicleDefaults = []): array
    {
        // Values from the customer / wizard win over the ones looked up from AWNIC's vehicle description.
        $v = array_filter($in->extra['awnic'] ?? [], fn ($x) => $x !== null && $x !== '') + $vehicleDefaults;
        $missing = array_values(array_filter(self::CHECKOUT_REQUIRED, fn ($k) => ! isset($v[$k]) || $v[$k] === ''));
        if ($missing) {
            throw new MappingMissing('AWNIC needs these fields to create the policy: '.implode(', ', $missing).'.');
        }
        // Plate code / category / RTA transaction type are mandatory for Dubai registered vehicles (spec).
        $dubai = self::need($translate, 'emirate', $in->emirate) === self::AWNIC_DUBAI;
        $plateCode = $translate('plateCode', $in->plateCode);
        if ($dubai && ! $in->isNew && ! $plateCode) {
            throw new MappingMissing("No AWNIC plate code mapped for Delta/DIN plate code {$in->plateCode} (mandatory for Dubai).");
        }
        $mortgageBank = $in->financeBank ? self::need($translate, 'bank', $in->financeBank) : '';
        $parts = preg_split('/\s+/', trim($in->nameEn));
        $last = count($parts) > 1 ? array_pop($parts) : $parts[0];
        $start = new \DateTimeImmutable($in->policyStart);
        $product = self::productFor($offer->planName, $offer->coverType === 'third_party' ? null : $offer->sumInsured);
        if ($product === null) {
            throw new MappingMissing("AWNIC has no product for plan \"{$offer->planName}\" at a vehicle value of ".($offer->sumInsured ?? 'unknown').'.');
        }
        $covers = array_values(array_unique(array_merge(
            array_column(array_filter($offer->covers, fn ($c) => $c['type'] === 'mandatory'), 'code'),
            array_values(array_intersect($optionalCovers, array_column($offer->covers, 'code'))),
        )));

        return [
            'motorInsuredInfo' => [
                'address' => $v['address'] ?? 'UAE',
                'contactNo' => '0'.substr($in->mobile, 3),
                'customerType' => 'Individual',
                'dob' => self::date($in->dob),
                'emailId' => $in->email,
                'emiratesId' => $in->emiratesId,
                'firstName' => implode(' ', $parts),
                'insurerType' => 'I',
                'isExistAWNICCustomerYN' => 'N',
                'lastName' => $last,
                'licenseDate' => self::date($in->licenseFrom),
                'licenseNo' => $in->licenseNo,
                'nationality' => self::need($translate, 'nationality', $in->nationality),
                'occupation' => (string) $v['occupation'],
                'trnNo' => '',
            ],
            'motorPolicyInfo' => [
                'assuredCode' => (int) $cfg['customer_code'],
                'brokerCode' => (int) $cfg['customer_code'],
                'channel' => 'BROKER',
                'customerCode' => (int) $cfg['customer_code'],
                'paymentMode' => 'Online',
                'planName' => mb_substr($offer->planName, 0, 50),
                'policyStartDate' => self::date($start->format('Y-m-d')),
                'policyEndDate' => self::date(self::policyEnd($start)->format('Y-m-d')),
                // Product follows the plan and the vehicle value (9012 from AED 250,000, 9018 below, 9017 Third Party).
                'productCode' => $product,
                'quoteNo' => $partnerQuoteNo,
                'quoteProcessBy' => mb_substr((string) $cfg['quote_process_by'], 0, 20),   // spec max 20
                'paymentSuccessURL' => $cfg['success_url'],
                'paymentFailURL' => $cfg['fail_url'],
            ],
            'motorPremiumInfo' => [
                'currency' => '001',
                'currencyRate' => '1',
                'grossPremium' => $offer->premium,
                'vatAmount' => (string) $offer->vat,
            ],
            'motorVehicleInfo' => [
                'bodyType' => (string) $v['bodyType'],
                'chassisNo' => $in->chassis,
                'color' => (string) $v['color'],
                'companyCode' => '001',
                'engineNo' => (string) ($v['engineNo'] ?? ''),
                'homeCountryLicenseEffDate' => self::date($in->licenseFrom),
                'isAgencyYN' => $offer->repairType === 'agency' ? 'Y' : 'N',
                'isBrandNewYN' => $in->isNew ? 'Y' : 'N',
                'isGccSpecYN' => $in->isGcc ? 'Y' : 'N',
                'isMortgageYN' => $in->financeBank ? 'Y' : 'N',
                'isTransactionLicenseYN' => 'Y',
                'makeCode' => (string) $v['makeCode'],
                'mfgYear' => (string) ($in->year ?? ''),
                'mileage' => (string) (int) $v['mileage'],
                'modelCode' => (string) $v['modelCode'],
                'mortgageBank' => $mortgageBank,
                'noClaimYear' => (string) min(3, max(0, $in->ncdYears)),
                'noOfCylinderCode' => (string) $v['noOfCylinderCode'],
                'plateCategory' => (string) ($v['plateCategory'] ?? self::PLATE_PRIVATE),
                'plateCode' => (string) ($plateCode ?? ''),
                'plateNo' => $in->plateNumber,
                'registeredDate' => self::date($in->registrationDate),
                'registeredLocation' => self::need($translate, 'emirate', $in->emirate),
                'seatingCapacity' => (string) $v['seatingCapacity'],
                'specCode' => mb_substr((string) ($v['specCode'] ?? $v['specDesc']), 0, 30),
                'specDesc' => mb_substr((string) $v['specDesc'], 0, 150),
                'sumInsured' => $offer->coverType === 'third_party' ? '0' : (string) ($offer->sumInsured ?? ''),   // spec: TP sends 0
                'tcnNo' => $in->tcfNumber,
                'transactionType' => (string) ($v['transactionType'] ?? ($in->isNew ? 'New Vehicle Registration' : 'Vehicle Renewal')),
                'usageType' => '101',
                'covers' => array_map(fn ($c) => ['coverId' => $c], $covers),
            ],
        ];
    }

    public static function checkout(array $json): CheckoutResult
    {
        if (! self::isOk($json)) {
            [$c, $m] = self::error($json);

            return new CheckoutResult(false, errorCode: $c, errorMessage: $m, raw: $json);
        }
        $info = $json['motorPolicyInfo'] ?? [];
        // UAT answer (1-Dec-2026): {"payURL": ".../register.jsp?qNo=AQ/QM/2026/...", "quoteRefNo": "AQ/QM/2026/...", "premiumAmt": "2047.5"}
        $url = $json['payURL'] ?? $json['paymentUrl'] ?? $info['payURL'] ?? $info['paymentUrl'] ?? null;
        $quoteNo = $json['quoteRefNo'] ?? $json['awnicQuoteNo'] ?? $info['awnicQuoteNo'] ?? $info['quoteNo'] ?? null;
        if (! $url) {
            return new CheckoutResult(false, insurerQuoteNo: $quoteNo, errorCode: 'NO_PAYMENT_URL', errorMessage: 'AWNIC accepted the policy request but returned no payment link.', raw: $json);
        }
        $total = is_numeric($json['premiumAmt'] ?? null) ? round((float) $json['premiumAmt'], 2) : null;   // incl. VAT

        return new CheckoutResult(
            ok: true,
            paymentUrl: (string) $url,
            insurerQuoteNo: $quoteNo,
            premium: $total !== null ? round($total / 1.05, 2) : null,
            vat: $total !== null ? round($total - $total / 1.05, 2) : null,
            total: $total,
            raw: $json,
        );
    }

    public static function policy(array $json): PolicyStatus
    {
        if (! self::isOk($json)) {
            [$c, $m] = self::error($json);

            return new PolicyStatus(PolicyStatus::FAILED, errorCode: $c, errorMessage: $m, raw: $json);
        }
        $i = $json['motorPolicyInfo'] ?? [];
        $docs = array_filter([
            'policy' => $i['policyDocId'] ?? null,
            'tax_invoice' => $i['taxInvoiceDocId'] ?? null,
            'bank_letter' => $i['bankLetterDocId'] ?? null,
            'debit_note' => $i['debitNoteDocId'] ?? null,
            'credit_note' => $i['creditNoteDocId'] ?? null,
        ]);

        return new PolicyStatus(! empty($i['policyNo']) ? PolicyStatus::ISSUED : PolicyStatus::PENDING, policyNo: $i['policyNo'] ?? null, documents: $docs, raw: $i);
    }

    /**
     * Cover "Type" in motorCalcPremiumAmwaj (seen on UAT 1-Dec-2026, every plan lists all 24 covers):
     * C = covered / included (premium "-"), O = optional add-on with a premium, N = not covered by this plan.
     * Without a Type, fall back to optedYN (Y = included).
     */
    public static function coverKind(array $c): ?string
    {
        return match (strtoupper((string) ($c['Type'] ?? $c['type'] ?? ''))) {
            'C' => 'mandatory',
            'O' => 'optional',
            'N' => null,
            default => (($c['optedYN'] ?? 'Y') === 'Y') ? 'mandatory' : 'optional',
        };
    }

    /**
     * masterData rows -> [code, label]. Each master type names its fields differently (seen on UAT 1-Dec-2026):
     * code/name (NATIONALITY, BANK, ...), adMakeCode/adMakeDesc, admodelCode/adModelDesc,
     * adYearCode/yearCode ("BY2022" / 2022) and vehSpecCode/vehSpecDesc.
     *
     * @return list<array{0: string, 1: string}>
     */
    public static function masterRows(array $data): array
    {
        $items = $data['masterData'] ?? $data['values'] ?? $data['list'] ?? $data;
        $out = [];
        foreach ($items as $k => $v) {
            if (! is_array($v)) {
                $out[] = [(string) (is_string($k) ? $k : $v), (string) $v];

                continue;
            }
            $keys = array_keys($v);
            $find = function (array $patterns) use ($v, $keys) {
                foreach ($patterns as $p) {
                    foreach ($keys as $key) {
                        if (preg_match($p, (string) $key) && $v[$key] !== null && $v[$key] !== '') {
                            return $v[$key];
                        }
                    }
                }

                return null;
            };
            // Prefer the AWNIC code ("adYearCode": "BY2022") over a plain value that also ends in "Code" ("yearCode": 2022).
            $code = $find(['/^code$/i', '/^(ad|veh)\w*code$/i', '/^id$/i', '/^value$/i', '/code$/i']);
            $label = $find(['/^(name|desc|description|label)$/i', '/desc$/i', '/name$/i', '/^yearCode$/i']) ?? $code;
            if ($code !== null) {
                $out[] = [(string) $code, (string) $label];
            }
        }

        return $out;
    }

    public static function isOk(array $json): bool
    {
        return strtoupper((string) ($json['isSuccess'] ?? 'N')) === 'Y';
    }

    public static function error(array $json): array
    {
        $e = $json['errorList'][0] ?? [];

        return [$e['code'] ?? null, $e['desc'] ?? ($json['message'] ?? 'AWNIC request failed')];
    }

    private static function need(callable $translate, string $type, string $dinCode): string
    {
        $v = $translate($type, $dinCode);
        if ($v === null || $v === '') {
            throw new MappingMissing("No AWNIC {$type} code mapped for Delta/DIN code {$dinCode}.");
        }

        return (string) $v;
    }
}
