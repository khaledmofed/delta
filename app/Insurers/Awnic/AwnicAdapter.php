<?php

namespace App\Insurers\Awnic;

use App\Insurers\Contracts\InsurerAdapter;
use App\Insurers\Data\CheckoutResult;
use App\Insurers\Data\MotorQuoteInput;
use App\Insurers\Data\Offer;
use App\Insurers\Data\PolicyStatus;
use App\Insurers\Data\QuoteResult;
use App\Insurers\Support\InsurerHttp;
use App\Models\InsurerCode;

/** Al Wathba — Insure API (Partner-Id + Api-Key headers, IP whitelisted). */
class AwnicAdapter implements InsurerAdapter
{
    protected InsurerHttp $http;

    public function __construct(protected array $config)
    {
        $this->http = new InsurerHttp('awnic', $config['base_url'], $config['timeout'] ?? 30);
    }

    public function code(): string
    {
        return 'awnic';
    }

    protected function headers(): array
    {
        return ['Partner-Id' => $this->config['partner_id'], 'Api-Key' => $this->config['api_key']];
    }

    public function post(string $op, string $path, array $body, ?string $requestId = null): array
    {
        return $this->http->send($op, 'POST', $path, $body, $this->headers(), $requestId)[1];
    }

    /**
     * Translate a Delta/DIN code to AWNIC: insurer_codes rows (insurer=awnic) whose meta.din is the DIN code or a list
     * containing it (one AWNIC code can stand for several DIN codes, e.g. India / Indian). Written by awnic:map-din.
     */
    public function translator(): callable
    {
        return InsurerCode::translator('awnic', self::TYPES);
    }

    /** Delta/DIN code type => AWNIC master type (as stored by awnic:sync-masters, lower case). */
    public const TYPES = ['emirate' => 'registered_location', 'plateCode' => 'plate_code', 'bank' => 'bank', 'nationality' => 'nationality'];

    public function ping(): array
    {
        $json = $this->post('masterList', '/motor/masterList', ['requestType' => 'ALL']);
        $ok = AwnicMapper::isOk($json);

        $error = implode(' ', array_filter(AwnicMapper::error($json))) ?: 'No response (is our IP whitelisted?)';

        return ['ok' => $ok, 'message' => $ok ? 'Master list received ('.count($json['masterList'] ?? []).' masters)' : $error];
    }

    /** Master data, e.g. masterData('NATIONALITY') or masterData('VEHICLE_MODEL_AD', ['MAKE_CODE' => 'BY200103']) */
    public function masterData(string $type, array $params = []): array
    {
        $body = ['masterType' => $type];
        if ($params) {
            $body['additionalParam'] = array_map(fn ($k, $v) => ['code' => $k, 'value' => $v], array_keys($params), $params);
        }

        return $this->post('masterData', '/motor/masterData', $body)['masterData'] ?? [];
    }

    public function vehicleDescriptions(array $codes): array
    {
        return $this->post('vehicleDescription', '/motor/motorADVechicleDescription', $codes)['vehicleDetails'] ?? [];
    }

    public function quote(MotorQuoteInput $input, string $requestId): QuoteResult
    {
        try {
            $payload = AwnicMapper::premiumPayload($input, $this->translator());
        } catch (MappingMissing $e) {
            return QuoteResult::fail('awnic', 'MAPPING', $e->getMessage(), $requestId);
        }
        $json = $this->post('calcPremium', '/motor/motorCalcPremiumAmwaj', $payload, $requestId);
        if (! AwnicMapper::isOk($json)) {
            [$c, $m] = AwnicMapper::error($json);

            return QuoteResult::fail('awnic', $c, $m, $requestId);
        }

        return new QuoteResult('awnic', true, AwnicMapper::offers($json, $payload['sumInsured'], $requestId, $input->coverType, $input->repair), requestId: $requestId);
    }

    public function checkout(MotorQuoteInput $input, Offer $offer, array $optionalCovers, string $requestId): CheckoutResult
    {
        $cfg = $this->config + [
            'success_url' => config('insurers.payment.success_url'),
            'fail_url' => config('insurers.payment.fail_url'),
        ];
        try {
            $payload = AwnicMapper::initializePayload($input, $offer, $optionalCovers, AwnicMapper::partnerQuoteNo($requestId), $cfg, $this->translator(), $this->vehicleDefaults($input));
        } catch (MappingMissing $e) {
            return new CheckoutResult(false, errorCode: 'MAPPING', errorMessage: $e->getMessage());
        }

        return AwnicMapper::checkout($this->post('initializePolicy', '/motor/initializePolicyGeneration', $payload, $requestId));
    }

    /**
     * Body type, cylinders and seats from AWNIC's own vehicle description of the chosen trim
     * (motorADVechicleDescription), so the customer is not asked for them. Empty when not found.
     */
    public function vehicleDefaults(MotorQuoteInput $input): array
    {
        $v = $input->extra['awnic'] ?? [];
        if (empty($v['makeCode']) || empty($v['modelCode']) || ! $input->year) {
            return [];
        }
        $rows = $this->vehicleDescriptions(['modelYearCode' => 'BY'.$input->year, 'makeCode' => $v['makeCode'], 'modelCode' => $v['modelCode'],
            'trim' => $v['specCode'] ?? '', 'isGCCYN' => $input->isGcc ? 'Y' : 'N', 'isBrandNewYN' => $input->isNew ? 'Y' : 'N']);
        $spec = strtoupper(trim((string) ($v['specDesc'] ?? '')));
        $row = collect($rows)->first(fn ($r) => strtoupper((string) ($r['spec'] ?? $r['description'] ?? '')) === $spec
            || (! empty($v['specCode']) && ($r['specId'] ?? null) === $v['specCode']));
        if (! $row) {
            return [];
        }
        $out = AwnicMapper::vehicleFromDescription($row);
        if (isset($out['bodyTypeName'])) {
            $name = AwnicMapper::BODY_TYPE_ALIASES[strtoupper(trim($out['bodyTypeName']))] ?? trim($out['bodyTypeName']);
            $code = InsurerCode::where('insurer', 'awnic')->where('type', 'vehicle_body_type')->whereNull('parent')
                ->get(['code', 'label'])->first(fn ($c) => strcasecmp(trim($c->label), $name) === 0)?->code;
            if ($code) {
                $out['bodyType'] = $code;
            }
            unset($out['bodyTypeName']);
        }

        return $out;
    }

    /** context: ['awnic_quote_no' => ..., 'premium' => ...] — called after the customer returns from payment. */
    public function policyStatus(string $requestId, array $context = []): PolicyStatus
    {
        return AwnicMapper::policy($this->post('finalisePolicy', '/motor/finalisePolicyGeneration', [
            'quoteNo' => AwnicMapper::partnerQuoteNo($requestId),
            'awnicQuoteNo' => $context['awnic_quote_no'] ?? '',
            'premium' => (string) ($context['premium'] ?? ''),
        ], $requestId));
    }

    public function downloadDocument(string $docId): array
    {
        return $this->post('downloadDocument', '/motor/motorDownloadDocument', ['docId' => $docId]);
    }

    public function uploadDocument(string $policyNo, string $category, string $name, string $base64): array
    {
        return $this->post('uploadDocument', '/motor/motorUploadDocument', ['docCategory' => $category, 'docContent' => $base64, 'docName' => $name, 'policyNo' => $policyNo]);
    }
}
