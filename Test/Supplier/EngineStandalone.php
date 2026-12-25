<?php

declare(strict_types=1);

use KramKit\ProductImport\Model\Supplier\Economics;
use KramKit\ProductImport\Model\Supplier\Engine;
use KramKit\ProductImport\Model\Supplier\StockState;
use KramKit\ProductImport\Model\Supplier\Policy;

require dirname(__DIR__, 2) . '/Model/Supplier/Policy.php';
require dirname(__DIR__, 2) . '/Model/Supplier/Economics.php';
require dirname(__DIR__, 2) . '/Model/Supplier/Engine.php';
require dirname(__DIR__, 2) . '/Model/Supplier/StockState.php';

$checks = 0;
$check = static function (bool $result, string $message) use (&$checks): void {
    if (!$result) {
        throw new RuntimeException($message);
    }
    ++$checks;
};
$reject = static function (callable $operation, string $message) use ($check): void {
    try {
        $operation();
    } catch (InvalidArgumentException) {
        $check(true, $message);
        return;
    }
    throw new RuntimeException($message);
};
$now = 1800000000;
$sku = 'Café-42';
$policyNormalizer = new Policy();
$engine = new Engine($policyNormalizer, new Economics($policyNormalizer));
$policy = $policyNormalizer->normalize([
    'name' => 'Retail supply', 'website_id' => 1, 'source_code' => 'supply', 'quantity_mode' => 'sum_distinct_pools',
    'minimum_margin_percent' => '20', 'markup_percent' => '15', 'rounding_increment' => '0.05',
    'suppliers' => [
        ['code' => 'alpha', 'pool' => 'shared', 'priority' => 20, 'max_age_minutes' => 10, 'buffer' => '2', 'crosswalk' => [
            ['supplier_sku' => '001-V', 'ean' => '0021234567890', 'sku' => $sku],
        ]],
        ['code' => 'bravo', 'pool' => 'shared', 'priority' => 10, 'max_age_minutes' => 10, 'buffer' => '1', 'crosswalk' => [
            ['ean' => '0021234567890', 'sku' => $sku],
        ]],
        ['code' => 'charlie', 'pool' => 'reserve', 'priority' => 30, 'max_age_minutes' => 10, 'crosswalk' => [
            ['supplier_sku' => 'C42', 'sku' => $sku],
        ]],
    ],
]);
[$alpha, $bravo, $charlie] = $policy['suppliers'];
$alphaRow = ['supplier_sku' => '001-V', 'sku' => $sku, 'cost' => '8', 'qty' => '12', 'lead_days' => '3', 'version' => '1'];
$bravoRow = ['ean' => '0021234567890', 'cost' => '8.5', 'qty' => '10', 'lead_days' => '2', 'version' => '1'];
$charlieRow = ['supplier_sku' => 'C42', 'cost' => '9.02', 'qty' => '3.5', 'lead_days' => '1', 'version' => '1'];
$snapshots = [
    'alpha' => $engine->snapshot([$alphaRow], $alpha, 0, $now),
    'bravo' => $engine->snapshot([$bravoRow], $bravo, 1, $now),
    'charlie' => $engine->snapshot([$charlieRow], $charlie, 1, $now),
];
$decide = static fn (array $settings, ?int $at = null): array => $engine->decide($settings, $snapshots, [$sku], $at ?? $now)[0];
$decision = $decide($policy);
$check($decision['selected_supplier'] === 'alpha', 'Lowest cost selection failed.');
$check($decision['qty'] === '12.5', 'Shared pools were duplicated or buffers were misapplied.');
$check($decision['price'] === '11.3', 'Price did not cover margin and upward rounding for both pools.');
$check($decision['offers'][1]['reason'] === 'shared_pool_duplicate', 'The shared route was not explained.');
$check($decision['sku'] === $sku && $decision['source_code'] === 'supply', 'Magento SKU and source scope changed.');
$winner = $decide(['quantity_mode' => 'winner_pool'] + $policy);
$check($winner['price'] === '10' && $winner['qty'] === '9', 'Winner-pool quantity or base cost failed.');
$priority = $decide(['strategy' => 'priority'] + $policy);
$check($priority['selected_supplier'] === 'bravo', 'Supplier priority selection failed.');
$fastest = $decide(['strategy' => 'fastest'] + $policy);
$check($fastest['selected_supplier'] === 'charlie', 'Supplier speed selection failed.');
$check($decide(['markup_percent' => '50'] + $policy)['price'] === '13.55', 'Price did not honor markup.');
$check($decide($policy, $now + 600)['qty'] === '0', 'Expired snapshots still supplied inventory.');
$check($decide($policy, $now + 600)['price'] === null, 'A stockout replaced the existing price.');
$check($engine->freshness($alpha, $snapshots['alpha'], $now + 600)['status'] === 'stale', 'Overview freshness was incorrect.');
$check($engine->freshness($alpha, null, $now)['status'] === 'never_received', 'Unseen supplier snapshot was marked fresh.');
$check($engine->freshness(['version_clock' => 'unix_seconds'] + $alpha, ['version' => $now - 620] + $snapshots['alpha'], $now)['status'] === 'stale', 'Producer timestamp freshness was ignored.');
$outage = $policy;
$outage['suppliers'][0]['outage_until'] = gmdate('Y-m-d\TH:i:s\Z', $now + 300);
$check($decide($outage)['selected_supplier'] === 'bravo', 'An outage did not switch to alternate supply.');
$check($decide($outage, $now + 300)['selected_supplier'] === 'alpha', 'Availability did not recover after the outage.');
$disabled = $policy;
$disabled['suppliers'][0]['enabled'] = false;
$disabled['suppliers'][1]['max_lead_days'] = 1;
$check($decide($disabled)['qty'] === '3.5', 'Disabled supplier or over-limit lead days supplied inventory.');
$changed = $policy;
$changed['suppliers'][0]['crosswalk'][0]['sku'] = 'replacement';
$check($decide($changed)['selected_supplier'] === 'bravo', 'A changed crosswalk moved previously accepted stock.');
$withdrawn = $engine->decide($policy, [], [$sku], $now)[0];
$check($withdrawn['price'] === null && $withdrawn['qty'] === '0', 'Withdrawal did not keep the existing price and clear the source.');
$reject(fn () => $engine->snapshot([['ean' => '0021234567891'] + $alphaRow], $alpha, 1, $now), 'Alias conflict was accepted.');
$reject(fn () => $engine->snapshot([['sku' => 'different'] + $alphaRow], $alpha, 1, $now), 'Wrong Magento SKU assertion was accepted.');
$reject(fn () => $engine->snapshot([$alphaRow, ['ean' => '0021234567890'] + $alphaRow], $alpha, 1, $now), 'Duplicate crosswalk alias was accepted.');
$reject(fn () => $engine->snapshot([['version' => '2'] + $alphaRow], $alpha, 1, $now), 'Pinned version mismatch was accepted.');
$reject(fn () => $engine->snapshot([['version' => '9223372036854775808'] + $alphaRow], $alpha, 0, $now), 'Out-of-range version was accepted.');
$reject(fn () => $engine->snapshot([['cost' => '0'] + $alphaRow], $alpha, 1, $now), 'Zero supplier cost was accepted.');
$reject(fn () => $engine->snapshot([['qty' => '1e2'] + $alphaRow], $alpha, 1, $now), 'Invalid quantity notation was accepted.');
$reject(fn () => $engine->snapshot([['version' => (string) ($now + 1)] + $alphaRow], ['version_clock' => 'unix_seconds'] + $alpha, 0, $now), 'A future producer timestamp was accepted.');
$reject(fn () => $policyNormalizer->normalize(['minimum_margin_percent' => '100'] + $policy), 'Impossible gross margin was accepted.');
$check($policyNormalizer->normalize($policy) === $policy, 'Saved policy normalization was not stable.');
$shared = [
    'alpha' => $engine->snapshot([['qty' => '5'] + $alphaRow], $alpha, 1, $now - 600),
    'bravo' => $engine->snapshot([['qty' => '8'] + $bravoRow], $bravo, 1, $now),
];
$settled = $engine->decide($policy, $shared, [$sku], $now, ['caps' => [$sku => ['shared' => 30000]], 'guard' => true])[0];
$check($settled['qty'] === '3' && $settled['selected_supplier'] === 'bravo', 'An expired lower route inflated the shared pool.');
$check($settled['pools'][0]['qty'] === '3', 'The conservative shared pool ceiling was lost.');
$guardedMargin = $engine->decide($policy, $shared, [$sku], $now, [
    'caps' => [$sku => ['shared' => 30000]], 'guard' => true, 'max_landed' => [$sku => 80000],
])[0];
$check($guardedMargin['qty'] === '0', 'The automatic review offered fallback inventory at a loss against the policy margin.');
$state = StockState::reconcile(null, 0, 30000, true);
$state = StockState::reconcile($state, 20000, 70000, false);
$check($state['physical_units'] === 20000 && $state['depleted_units'] === 10000, 'A refresh or shipment resurrected physical stock.');
$state = StockState::reconcile($state, 20000, 0, false);
$state = StockState::reconcile($state, 0, 30000, true);
$check($state['physical_units'] === 20000 && $state['depleted_units'] === 10000, 'Fresh supply ignored previously depleted units.');

$commercial = $policy;
$commercial['base_currency'] = 'USD';
$commercial['region'] = 'US';
$commercial['strategy'] = 'best_value';
$commercial['history_weight_percent'] = '50';
$commercial['suppliers'][0] = array_replace($commercial['suppliers'][0], [
    'currency' => 'EUR', 'exchange_rate' => '1.25', 'unit_freight' => '0.5', 'unit_handling' => '0.5',
    'order_freight' => '4', 'minimum_qty' => '2', 'reliability_percent' => '90', 'regions' => ['US'],
]);
$calculated = $engine->decide($commercial, $snapshots, [$sku], $now, [
    'history' => [$sku => ['alpha' => ['001-V' => ['' => 100000]]]], 'safety' => [$sku => 10000],
])[0];
$alphaResult = array_column($calculated['offers'], null, 'supplier')['alpha'];
$check(
    $alphaResult['cost'] === '13.75' && $alphaResult['historical_cost'] === '16.25' && $alphaResult['rank_cost'] === '15',
    'Landed cost missed exchange, freight, order minimum, handling or historical weights.'
);
$check($alphaResult['risk_cost'] === '16.6667' && $calculated['selected_supplier'] === 'bravo', 'Reliability-adjusted ranking was incorrect.');
$check($calculated['qty'] === '11.5' && $calculated['safety_stock'] === '1', 'Demand safety stock was deducted more than once across pools.');
$check($calculated['profit']['gross_margin_percent'] >= 20 && $calculated['profit']['currency'] === 'USD', 'Profit report or margin enforcement failed.');
$outside = $engine->decide($commercial, $snapshots, [$sku], $now, ['region' => 'CA', 'max_lead_days' => 1])[0];
$check($outside['selected_supplier'] === 'charlie' && $outside['qty'] === '3.5', 'Region or ETA exclusion failed.');

$many = $policy;
$many['suppliers'] = [['code' => 'alpha', 'crosswalk' => []]];
for ($i = 1; $i <= 5501; ++$i) {
    $many['suppliers'][0]['crosswalk'][] = ['sku' => 'SKU-' . $i, 'supplier_sku' => 'SUP-' . $i];
}
$many = $policyNormalizer->normalize($many);
$input = static function (): Generator {
    for ($i = 1; $i <= 5501; ++$i) {
        yield ['supplier_sku' => 'SUP-' . $i, 'cost' => '2', 'qty' => '3', 'lead_days' => '1', 'version' => '1'];
    }
};
$large = $engine->snapshot($input(), $many['suppliers'][0], 0, $now);
$check(count($large['offers']) === 5501, 'A generator delivery above the prior supplier row limit lost records.');
$check($large['hash'] === hash('sha256', json_encode($large['offers'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)), 'The canonical snapshot fingerprint changed.');

$secondSku = 'Reserve-42';
$routed = $policyNormalizer->normalize([
    'source_routes' => [['sku' => $secondSku, 'source_code' => 'backup-supply']],
    'suppliers' => [array_replace($alpha, ['snapshot_mode' => 'incremental', 'crosswalk' => [
        ['supplier_sku' => '001-V', 'ean' => '0021234567890', 'sku' => $sku],
        ['supplier_sku' => 'R42', 'sku' => $secondSku],
    ]])],
] + $policy);
[$incremental] = $routed['suppliers'];
$original = $engine->snapshot([$alphaRow], $alpha, 1, $now);
$secondRow = ['supplier_sku' => 'R42', 'cost' => '10', 'qty' => '7', 'lead_days' => '0', 'version' => '3', 'base_version' => '1'];
$change = $engine->snapshot([$secondRow], $incremental, 0, $now + 100);
$merged = $engine->merge($change, $original, $incremental);
$bySku = array_column($merged['offers'], null, 'sku');
$check($bySku[$sku]['observed_version'] === 1 && $bySku[$sku]['observed_at'] === $now,
    'A carried legacy offer refreshed its observation.');
$check($bySku[$secondSku]['observed_version'] === 3 && $bySku[$secondSku]['observed_at'] === $now + 100,
    'The incremental upsert lost its observation.');
$check($engine->snapshot([$secondRow], $incremental, 0, $now + 300)['hash'] === $change['hash'],
    'An identical delta produced a different fingerprint on replay.');
$check($engine->snapshot([['base_version' => '2'] + $secondRow], $incremental, 0, $now + 100)['hash'] !== $change['hash'],
    'The digest failed to seal the incremental base.');
$reject(fn () => $engine->merge($change, null, $incremental), 'A delta crossed a missing predecessor.');
$reject(fn () => $engine->snapshot([array_diff_key($secondRow, ['base_version' => true])], $incremental, 0, $now),
    'A delta without a predecessor was accepted.');
$reject(fn () => $engine->snapshot([['operation' => 'withdraw'] + $secondRow], $incremental, 0, $now),
    'A withdrawal with a positive reported quantity was accepted.');
$reject(fn () => $engine->snapshot([['operation' => 'updert'] + $secondRow], $incremental, 0, $now),
    'An unknown incremental operation was accepted.');
$reject(fn () => $engine->snapshot([['version' => '3', 'base_version' => '0'] + $alphaRow, $secondRow], $incremental, 0, $now),
    'Different base versions were accepted in one incremental delivery.');
$reject(fn () => $engine->snapshot([['operation' => 'withdraw'] + $alphaRow], $alpha, 0, $now),
    'A complete snapshot accepted an incremental operation.');
$routes = array_column($engine->decide($routed, ['alpha' => $merged], [$sku, $secondSku], $now + 500, ['incoming' => 'alpha']), null, 'sku');
$check($routes[$sku]['source_code'] === 'supply' && $routes[$secondSku]['source_code'] === 'backup-supply',
    'The managed quantity did not use the configured source for each SKU.');
$check(!$routes[$sku]['offers'][0]['incoming'] && $routes[$secondSku]['offers'][0]['incoming'],
    'An omitted offer qualified as incoming stock evidence.');
$aged = array_column($engine->decide($routed, ['alpha' => $merged], [$sku, $secondSku], $now + 600), null, 'sku');
$check($aged[$sku]['qty'] === '0' && $aged[$sku]['offers'][0]['reason'] === 'stale' && $aged[$secondSku]['qty'] === '5',
    'Carried offers did not expire independently of new offers in the same delivery.');
$heldCap = $engine->decide($routed, ['alpha' => $merged], [$sku], $now + 500, [
    'caps' => [$sku => ['shared' => 30000]], 'guard' => true, 'incoming' => 'alpha',
])[0];
$check($heldCap['qty'] === '3', 'An unrelated delta raised an accepted physical pool cap.');
$withdrawal = $engine->snapshot([['ean' => '0021234567890', 'operation' => 'withdraw', 'version' => '4', 'base_version' => '3']],
    $incremental, 0, $now + 200);
$check(array_column($engine->merge($withdrawal, $merged, $incremental)['offers'], 'sku') === [$secondSku],
    'An EAN withdrawal did not remove the matching supplier SKU or removed unrelated offers.');
$correction = iterator_to_array($engine->correctionChanges($original['offers'], $merged['offers'], $incremental));
$check(array_column($correction, 'operation') === ['upsert', 'withdraw'] && $correction[1]['sku'] === $secondSku,
    'An incremental correction did not explicitly withdraw offers added after the historical version.');
$unix = ['version_clock' => 'unix_seconds'] + $incremental;
$oldUnix = $engine->snapshot([['version' => (string) ($now - 550), 'base_version' => '0'] + $alphaRow], $unix, 0, $now);
$oldUnix = $engine->merge($oldUnix, null, $unix);
$newUnix = $engine->snapshot([['version' => (string) $now, 'base_version' => (string) ($now - 550)] + $secondRow], $unix, 0, $now);
$newUnix = $engine->merge($newUnix, $oldUnix, $unix);
$unixDecision = $engine->decide(['suppliers' => [$unix]] + $routed, ['alpha' => $newUnix], [$sku], $now + 50)[0];
$check($unixDecision['qty'] === '0' && $unixDecision['offers'][0]['version'] === $now - 550,
    'Incremental expiry used acceptance time instead of the original producer timestamp.');
$reject(fn () => $policyNormalizer->normalize(['source_routes' => [
    ['sku' => $secondSku, 'source_code' => 'backup-supply'], ['sku' => strtolower($secondSku), 'source_code' => 'supply'],
]] + $routed), 'Case variants could be mapped to different physical sources.');

$observed = ['current_source_qty' => 10.0, 'current_source_in_stock' => true];
StockState::assertObserved($observed, ['qty' => '10', 'is_in_stock' => '1']);
StockState::assertObserved(['current_source_in_stock' => null], ['qty' => null, 'is_in_stock' => null]);
foreach ([['qty' => '9','is_in_stock' => '1'], ['qty' => '10','is_in_stock' => '0'], ['qty' => null,'is_in_stock' => null]] as $before) {
    try {
        StockState::assertObserved($observed, $before);
        throw new RuntimeException('Concurrent inventory edit became a restock.');
    } catch (InvalidArgumentException) {
        $check(true, 'Rejected changed source observation.');
    }
}
echo $checks . " supplier engine checks passed.\n";
