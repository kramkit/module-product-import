<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;

final class TextInput
{
    public const CHUNK_BYTES = 65536;
    private const ENCODINGS = ['UTF-8', 'UTF-16LE', 'UTF-16BE', 'Windows-1252', 'ISO-8859-1'];

    /** @param resource $input */
    public function __construct(private $input, string $encoding)
    {
        $sample = fread($input, self::CHUNK_BYTES);
        if ($sample === false) {
            throw new InvalidArgumentException('Could not read the supplier file.');
        }
        [$bom, $offset] = self::bom($sample);
        if ($encoding === 'auto') {
            $encoding = $bom ?: $this->detect($sample);
        }
        if (!in_array($encoding, self::ENCODINGS, true) || ($bom !== '' && $encoding !== $bom)) {
            throw new InvalidArgumentException('The chosen encoding does not match the supplier file.');
        }
        $this->encoding = $encoding;
        $this->offset = $offset;
    }

    private readonly string $encoding;
    private readonly int $offset;

    /** @return iterable<string> */
    public function chunks(): iterable
    {
        if (fseek($this->input, $this->offset) !== 0) {
            throw new InvalidArgumentException('Could not rewind the supplier file.');
        }
        $utf16 = str_starts_with($this->encoding, 'UTF-16');
        $carry = '';
        while (!feof($this->input)) {
            $bytes = fread($this->input, self::CHUNK_BYTES);
            if ($bytes === false) {
                throw new InvalidArgumentException('Could not read the supplier file.');
            }
            $bytes = $carry . $bytes;
            $carry = '';
            if ($utf16 && !feof($this->input)) {
                $end = strlen($bytes) & ~1;
                if ($end >= 2) {
                    $highByte = $this->encoding === 'UTF-16LE' ? $end - 1 : $end - 2;
                    if ((ord($bytes[$highByte]) & 0xfc) === 0xd8) {
                        $end -= 2;
                    }
                }
                $carry = substr($bytes, $end);
                $bytes = substr($bytes, 0, $end);
            }
            if ($bytes !== '') {
                if ($this->encoding !== 'UTF-8') {
                    if (!mb_check_encoding($bytes, $this->encoding)) {
                        throw new InvalidArgumentException('Invalid byte sequence in the selected file encoding.');
                    }
                    $bytes = mb_convert_encoding($bytes, 'UTF-8', $this->encoding);
                }
                yield $bytes;
            }
        }
        if ($carry !== '') {
            throw new InvalidArgumentException('Incomplete byte sequence in the selected file encoding.');
        }
    }

    /** @return array{string,int} */
    private static function bom(string $sample): array
    {
        return match (true) {
            str_starts_with($sample, "\xEF\xBB\xBF") => ['UTF-8', 3],
            str_starts_with($sample, "\xFF\xFE") => ['UTF-16LE', 2],
            str_starts_with($sample, "\xFE\xFF") => ['UTF-16BE', 2],
            default => ['', 0],
        };
    }

    private function detect(string $sample): string
    {
        $even = 0;
        $odd = 0;
        $length = min(strlen($sample), 512);
        for ($i = 0; $i + 1 < $length; $i += 2) {
            $even += (int) ($sample[$i] === "\0");
            $odd += (int) ($sample[$i + 1] === "\0");
        }
        if ($odd >= 4 && $odd > 4 * $even) {
            return 'UTF-16LE';
        }
        if ($even >= 4 && $even > 4 * $odd) {
            return 'UTF-16BE';
        }

        // Carry only an incomplete UTF-8 character across input blocks.
        rewind($this->input);
        $carry = '';
        while (!feof($this->input)) {
            $chunk = fread($this->input, self::CHUNK_BYTES);
            if ($chunk === false) {
                throw new InvalidArgumentException('Could not detect the supplier file encoding.');
            }
            $chunk = $carry . $chunk;
            $carry = '';
            if ($chunk !== '' && !feof($this->input)) {
                $last = strlen($chunk) - 1;
                $start = $last;
                while ($start > 0 && $last - $start < 3 && (ord($chunk[$start]) & 0xc0) === 0x80) {
                    $start--;
                }
                $lead = ord($chunk[$start]);
                $width = match (true) {
                    $lead >= 0xf0 && $lead <= 0xf4 => 4,
                    $lead >= 0xe0 && $lead <= 0xef => 3,
                    $lead >= 0xc2 && $lead <= 0xdf => 2,
                    default => 1,
                };
                if ($width > $last - $start + 1) {
                    $carry = substr($chunk, $start);
                    $chunk = substr($chunk, 0, $start);
                }
            }
            if (!mb_check_encoding($chunk, 'UTF-8')) {
                return 'Windows-1252';
            }
        }
        return 'UTF-8';
    }
}
