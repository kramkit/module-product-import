<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use PDO;

final class Groups
{
    /** Use a private temporary database so distant children never require buffering the entire feed in PHP. */
    public function pages(iterable $input, Stage $stage, callable $checkpoint): iterable
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new InvalidArgumentException('Enable pdo_sqlite to group catalog families.');
        }
        $db = new PDO('sqlite:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE membership (sku TEXT PRIMARY KEY, family INTEGER NOT NULL) WITHOUT ROWID;
            CREATE INDEX by_family ON membership(family);
            CREATE TABLE records (position INTEGER PRIMARY KEY, sku TEXT NOT NULL, body TEXT NOT NULL)');
        $add = $db->prepare('INSERT OR IGNORE INTO membership VALUES (?,?)');
        $lookup = $db->prepare('SELECT family FROM membership WHERE sku=?');
        $move = $db->prepare('UPDATE membership SET family=? WHERE family=?');
        $insert = $db->prepare('INSERT INTO records VALUES (?,?,?)');
        $db->beginTransaction();
        foreach ($input as $position => $row) {
            $sku = mb_strtolower($row['sku'] ?? '');
            if ($sku === '') {
                throw new InvalidArgumentException('Supply a SKU on every grouped record.');
            }
            $insert->execute([$position, $sku, json_encode($row, JSON_THROW_ON_ERROR)]);
            $family = $position;
            foreach ([$sku, ...$this->dependencies($row)] as $key) {
                $add->execute([$key, $family]);
                if (!$add->rowCount()) {
                    $lookup->execute([$key]);
                    $prior = (int)$lookup->fetchColumn();
                    $lookup->closeCursor();
                    if ($prior !== $family) {
                        $move->execute([min($prior, $family), max($prior, $family)]);
                        $family = min($prior, $family);
                    }
                }
            }
        }
        $db->commit();
        $page = $positions = [];
        $bytes = 0;
        $previous = 0;
        $query = $db->query('SELECT position, family, body, family_size FROM records JOIN membership USING (sku)
            JOIN (SELECT family, COUNT(*) family_size FROM records JOIN membership USING (sku) GROUP BY family) USING (family)
            ORDER BY family, position');
        foreach ($query as $entry) {
            if ($page && $entry['family'] !== $previous
                && (count($page) + $entry['family_size'] > $stage->profile['batch_size'] || $bytes >= 2097152)) {
                yield [$page, $positions];
                $checkpoint();
                $page = $positions = [];
                $bytes = 0;
            }
            $previous = $entry['family'];
            $bytes += strlen($entry['body']);
            if ($bytes > 16777216 || count($page) >= 2000) {
                throw new InvalidArgumentException('Split the linked family into at most 2,000 records and 16 MiB.');
            }
            $positions[] = (int)$entry['position'];
            $page[] = json_decode($entry['body'], true, 8, JSON_THROW_ON_ERROR);
        }
        if ($page) {
            yield [$page, $positions];
        }
    }

    private function dependencies(array $row): array
    {
        $keys = [$row['parent_sku'] ?? ''];
        foreach (['configurable_children','associated_skus','related_skus','upsell_skus','crosssell_skus'] as $field) {
            foreach (explode(',', $row[$field] ?? '') as $key) {
                $keys[] = $field === 'associated_skus' ? explode('=', $key, 2)[0] : $key;
            }
        }
        foreach (['configurable_variations','bundle_values'] as $field) {
            $raw = $row[$field] ?? '';
            if (str_starts_with(ltrim($raw), '[')) {
                foreach (json_decode($raw, true, 16, JSON_THROW_ON_ERROR) as $item) {
                    $keys[] = $item['sku'] ?? '';
                }
            } else {
                preg_match_all('/(?:^|[|,;])\s*sku\s*=\s*([^|,;]+)/i', $raw, $matches);
                array_push($keys, ...$matches[1]);
            }
        }
        return array_filter(array_unique(array_map(static fn ($key) => mb_strtolower(trim($key)), $keys)), 'strlen');
    }
}
