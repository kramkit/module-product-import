<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Workflow;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\Reader;
use PDO;

class Join
{
    public function __construct(private readonly Reader $reader)
    {
    }

    public function combine(iterable $primary, array $file, array $join, callable $checkpoint): iterable
    {
        if (!extension_loaded('pdo_sqlite')) {
            throw new InvalidArgumentException('Enable pdo_sqlite for secondary file joins.');
        }
        // An empty SQLite filename opens an isolated, automatically deleted on-disk database.
        $db = new PDO('sqlite:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $db->exec('CREATE TABLE items (id TEXT PRIMARY KEY, body TEXT NOT NULL) WITHOUT ROWID');
        $insert = $db->prepare('INSERT OR IGNORE INTO items VALUES (?,?)');
        $db->beginTransaction();
        $n = 0;
        foreach ($this->reader->stream($file['path'], $file['source']) as $record) {
            $key = trim($record[$join['right']] ?? '');
            if ($key === '' || strlen($key) > 256) {
                throw new InvalidArgumentException('Choose a nonempty secondary join key up to 256 bytes.');
            }
            $insert->execute([$key, json_encode($record, JSON_THROW_ON_ERROR)]);
            if (!$insert->rowCount()) {
                throw new InvalidArgumentException('The secondary file contains a duplicate key.');
            }
            if (++$n % 1000 === 0) {
                $checkpoint();
            }
        }
        $db->commit();
        $select = $db->prepare('SELECT body FROM items WHERE id = ?');
        foreach ($primary as $record) {
            $key = trim($record[$join['left']] ?? '');
            $select->execute([$key]);
            $value = $select->fetchColumn();
            if ($key === '' || (!$value && $join['required'])) {
                throw new InvalidArgumentException('Missing primary key or required secondary match.');
            }
            foreach ($value ? json_decode($value, true, 8, JSON_THROW_ON_ERROR) : [] as $column => $cell) {
                $name = $join['prefix'] . $column;
                if (array_key_exists($name, $record) || strlen($name) > 256) {
                    throw new InvalidArgumentException('Choose a distinct, shorter secondary column prefix.');
                }
                $record[$name] = $cell;
            }
            yield $record;
        }
    }
}
