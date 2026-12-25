<?php

declare(strict_types=1);

require dirname(__DIR__, 2) . '/Model/Fulfillment/Planner.php';
require dirname(__DIR__, 2) . '/Model/Fulfillment/Protocol.php';
require dirname(__DIR__, 2) . '/Model/Fulfillment/Settlement.php';

use KramKit\ProductImport\Model\Fulfillment\Planner;
use KramKit\ProductImport\Model\Fulfillment\Protocol;
use KramKit\ProductImport\Model\Fulfillment\Settlement;

$checks = 0;
$check = static function (bool $passed, string $message) use (&$checks): void {
    if (!$passed) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$invalid = static function (callable $call, string $message) use ($check): void {
    try {
        $call();
    } catch (InvalidArgumentException) {
        $check(true, $message);
        return;
    }
    $check(false, $message);
};

$planner = new Planner();
$offer = static fn (string $supplier, string $pool, float $qty, float $cost, float $minimum = 1): array => [
    'supplier_code' => $supplier, 'pool_key' => $pool, 'available_qty' => $qty, 'landed_cost' => $cost,
    'minimum_qty' => $minimum, 'source_code' => 'default', 'supplier_sku' => 'S-' . $supplier,
];
$offers = [$offer('charlie', 'distinct', 7.5, 5), $offer('bravo', 'shared', 3, 4), $offer('alpha', 'shared', 3, 3)];
$held = ['shared' => 0.0, 'distinct' => 0.0];
$lines = $planner->plan(5, false, $offers, $held, []);
$check(array_column($lines, 'supplier_code') === ['alpha', 'charlie'], 'Pool stock was duplicated or offers ranked incorrectly.');
$check(array_column($lines, 'quantity') === [3.0, 2.0], 'Quantities did not split by stock and landed cost.');
$next = $planner->plan(6, false, $offers, $held, []);
$check(array_column($next, 'quantity') === [5.0] && $held === ['shared' => 3.0, 'distinct' => 7.0], 'Existing holds or whole-unit rules were ignored.');
$lines = $planner->plan(1, true, [$offer('charlie', 'distinct', 8.25, 5, 0.25)], $held, ['alpha' => true]);
$check(array_column($lines, 'quantity') === [1.0], 'Decimal quantity was lost.');
$held = ['shared' => 0.0];
$lines = $planner->plan(4, false, array_slice($offers, 1), $held, ['alpha' => true]);
$check(array_column($lines, 'supplier_code') === ['bravo'], 'A previously rejecting supplier was used again.');
$held['distinct'] = 0.0;
$lines = $planner->plan(1, true, [$offer('charlie', 'distinct', 8.25, 5, 1.5)], $held, []);
$check(!$lines, 'Supplier minimum order quantity was bypassed.');

$protocol = new Protocol();
$base = ['schema' => 1, 'event_id' => 'parcel-1', 'type' => 'shipment', 'purchase_ref' => 'kk-' . str_repeat('a', 32)];
$lines = [['line_id' => 23, 'quantity' => 1.375], ['line_id' => 12, 'quantity' => 2]];
$tracks = [['title' => 'Livraison Démo', 'number' => 'TEST 73']];
$decode = static fn (array $data): array => $protocol->decode(json_encode($data, JSON_THROW_ON_ERROR));
$first = $decode($base + ['lines' => $lines, 'tracks' => $tracks]);
$second = $decode($base + ['tracks' => $tracks, 'lines' => array_reverse($lines)]);
$check($first === $second, 'Replay normalization depends on equivalent field or line ordering.');
$check($first['lines'][1]['quantity'] === 1.375, 'Decimal shipment quantity did not survive parsing.');
$invalid(fn () => $decode($base + ['lines' => [$lines[0], $lines[0]]]), 'Duplicate line IDs were accepted.');
$invalid(fn () => $decode($base + ['lines' => [['line_id' => 1, 'quantity' => 0.00001]]]), 'Excess quantity precision was accepted.');
$invalid(fn () => $decode($base + ['lines' => [['line_id' => 1, 'quantity' => '1']]]), 'String quantity was accepted.');
$invalid(fn () => $decode($base + ['lines' => $lines, 'address' => 'synthetic']), 'Unexpected customer information was accepted.');
$invalid(fn () => $decode($base + ['lines' => $lines, 'tracks' => [['title' => 'Demo', 'number' => 'https://invalid.test/']]]),
    'Untrusted tracking URL was accepted.');
$invalid(fn () => $decode(array_replace($base, ['type' => 'cancel'])), 'Cancellation confirmation lacked its exact message reference.');
$check(Settlement::amount('00010.2') === '10.2000', 'Settlement amount did not preserve exact decimal precision.');
$check(Settlement::amount('-000.05') === '-0.0500', 'Settlement credit lost its sign.');
$check(Settlement::amount('-0.0000') === '0.0000', 'Settlement retained signed zero.');
$check(Settlement::amount('99999999999999.9999') === '99999999999999.9999', 'Maximum settlement amount lost precision.');
$invalid(fn () => Settlement::amount('1.00001'), 'Overprecision in settlement amount was accepted.');
$invalid(fn () => Settlement::amount('100000000000000'), 'Overflowing settlement amount was accepted.');
$invalid(fn () => Settlement::amount('1e3'), 'Exponent notation in settlement amount was accepted.');
$invalid(fn () => Settlement::validateEvidence("reference\nbad"), 'Evidence with a newline was accepted.');
echo $checks . " fulfillment planner, response and settlement checks passed.\n";
