<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;
use XMLReader;

final class SharedStrings
{
    /** @var resource */
    private $data;
    /** @var resource */
    private $index;
    private int $count = 0;

    public function __construct(Archive $archive)
    {
        $this->data = LocalFile::temporary();
        try {
            $this->index = LocalFile::temporary();
            if ($archive->contains('xl/sharedStrings.xml')) {
                $this->load($archive);
            }
        } catch (\Throwable $exception) {
            $this->close();
            throw $exception;
        }
    }

    private function load(Archive $archive): void
    {
        $source = $archive->copy('xl/sharedStrings.xml');
        try {
            $xml = SafeXml::open(LocalFile::path($source));
            try {
                while (SafeXml::read($xml, $this->count + 1)) {
                    if ($xml->nodeType !== XMLReader::ELEMENT || $xml->localName !== 'si') {
                        continue;
                    }
                    if ($this->count >= Reader::MAX_INPUT_RECORDS * 4) {
                        throw new InvalidArgumentException('Too many workbook shared strings.');
                    }
                    $text = XlsxReader::stringItem($xml, $this->count + 1);
                    LocalFile::write($this->index, pack('JN', ftell($this->data), strlen($text)));
                    LocalFile::write($this->data, $text);
                    $this->count++;
                }
            } finally {
                $xml->close();
            }
        } finally {
            fclose($source);
        }
    }

    public function get(string $reference, int $row): string
    {
        if (!preg_match('/^(?:0|[1-9][0-9]{0,7})$/D', $reference) || (int) $reference >= $this->count) {
            throw Records::error('Invalid workbook shared string reference', $row);
        }
        if (fseek($this->index, (int) $reference * 12) !== 0) {
            throw Records::error('Could not locate a workbook shared string', $row);
        }
        $bytes = fread($this->index, 12);
        if ($bytes === false || strlen($bytes) !== 12) {
            throw Records::error('Could not read a workbook shared string', $row);
        }
        $entry = unpack('Joffset/Nsize', $bytes);
        if ($entry['size'] === 0) {
            return '';
        }
        if (fseek($this->data, $entry['offset']) !== 0) {
            throw Records::error('Could not locate a workbook shared string', $row);
        }
        $text = fread($this->data, $entry['size']);
        if ($text === false || strlen($text) !== $entry['size']) {
            throw Records::error('Could not read a workbook shared string', $row);
        }
        return $text;
    }

    public function close(): void
    {
        fclose($this->data);
        if (isset($this->index)) {
            fclose($this->index);
        }
    }
}
