<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Fulfillment;

class Protocol
{
    public function decode(string $json): array
    {
        if (strlen($json) > 1048576) {
            throw new \InvalidArgumentException('Supplier response exceeds one MiB.');
        }
        try {
            $data = json_decode($json, true, 12, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException('Supplier response must be valid JSON.', 0, $e);
        }
        if (!is_array($data) || ($data['schema'] ?? null) !== 1
            || !$this->identifier($data['event_id'] ?? null)
            || !$this->reference($data['purchase_ref'] ?? null)
            || !in_array($data['type'] ?? '', ['ack', 'reject', 'shipment', 'cancel'], true)
        ) {
            throw new \InvalidArgumentException('Supply schema 1, a lowercase event_id, a purchase_ref, and a supported response type.');
        }
        $type = $data['type'];
        $result = ['schema' => 1, 'event_id' => $data['event_id'], 'purchase_ref' => $data['purchase_ref'], 'type' => $type];
        if ($type === 'cancel') {
            $this->keys($data, ['schema', 'event_id', 'purchase_ref', 'type', 'message_ref']);
            if (!$this->reference($data['message_ref'] ?? null)) {
                throw new \InvalidArgumentException('A cancellation confirmation needs the outbox cancellation message_ref.');
            }
            return $result + ['message_ref' => $data['message_ref']];
        }
        $allowed = ['schema', 'event_id', 'purchase_ref', 'type', 'lines'];
        if ($type === 'shipment') {
            $allowed[] = 'tracks';
        }
        $this->keys($data, $allowed);
        $lines = $data['lines'] ?? null;
        if (!is_array($lines) || !array_is_list($lines) || !$lines || count($lines) > 1000) {
            throw new \InvalidArgumentException('A response needs a list of 1 to 1,000 distinct purchase order lines.');
        }
        $normalized = [];
        foreach ($lines as $line) {
            if (!is_array($line)) {
                throw new \InvalidArgumentException('Each response line must be an object.');
            }
            $this->keys($line, $type === 'shipment' ? ['line_id', 'quantity'] : ['line_id']);
            $id = $line['line_id'] ?? null;
            if (!is_int($id) || $id < 1 || $id > 4294967295 || isset($normalized[$id])) {
                throw new \InvalidArgumentException('Each line_id must be a distinct positive purchase order line identifier.');
            }
            $normalized[$id] = ['line_id' => $id];
            if ($type === 'shipment') {
                $normalized[$id]['quantity'] = $this->quantity($line['quantity'] ?? null);
            }
        }
        ksort($normalized, SORT_NUMERIC);
        $result['lines'] = array_values($normalized);
        if ($type === 'shipment') {
            $result['tracks'] = $this->tracks($data['tracks'] ?? []);
        }
        return $result;
    }

    public function quantity(mixed $value): float
    {
        if (!(is_float($value) || is_int($value)) || !is_finite((float)$value) || $value <= 0
            || $value >= 1000000000000 || abs($value - round((float)$value, 4)) > 0.00000001
        ) {
            throw new \InvalidArgumentException('Quantity must be a positive JSON number with at most four decimal places.');
        }
        return round((float)$value, 4);
    }

    private function tracks(mixed $tracks): array
    {
        if (!is_array($tracks) || !array_is_list($tracks) || count($tracks) > 50) {
            throw new \InvalidArgumentException('Provide a list of up to 50 shipment tracking references.');
        }
        $result = [];
        foreach ($tracks as $track) {
            if (!is_array($track)) {
                throw new \InvalidArgumentException('Each tracking reference must be an object.');
            }
            $this->keys($track, ['title', 'number']);
            $title = $track['title'] ?? null;
            $number = $track['number'] ?? null;
            if (!is_string($number) || !preg_match('/^[A-Za-z0-9][A-Za-z0-9 ._-]{0,79}$/D', $number)
                || !is_string($title) || !preg_match('/^[\p{L}\p{N}][\p{L}\p{N} .&()-]{0,59}$/uD', $title)
                || isset($result[$number])
            ) {
                throw new \InvalidArgumentException('Provide a carrier title and a distinct tracking number using supported characters.');
            }
            $result[$number] = ['title' => $title, 'number' => $number];
        }
        ksort($result, SORT_STRING);
        return array_values($result);
    }

    private function keys(array $value, array $keys): void
    {
        if (array_diff(array_keys($value), $keys)) {
            throw new \InvalidArgumentException('The supplier response contains an unsupported field.');
        }
    }

    private function identifier(mixed $value): bool
    {
        return is_string($value) && preg_match('/^[a-z0-9][a-z0-9_.-]{0,63}$/D', $value) === 1;
    }

    private function reference(mixed $value): bool
    {
        return is_string($value) && preg_match('/^kk-[a-f0-9]{32}$/D', $value) === 1;
    }
}
