<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Feed;

use InvalidArgumentException;

final class LocalFile
{
    public const FILENAME_PATTERN = '/^[a-zA-Z0-9][a-zA-Z0-9_-]*\.(csv|tsv|xml|json|xlsx|ods|zip|gz)$/D';

    /** @return resource */
    public static function open(string $path, int $limit = Reader::MAX_INPUT_BYTES)
    {
        if ($path === '' || str_contains($path, '://') || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new InvalidArgumentException('Choose a local supplier file.');
        }
        clearstatcache(true, $path);
        $before = @lstat($path);
        if (
            $before === false || ($before['mode'] & 0170000) !== 0100000 || $before['nlink'] !== 1
            || $before['size'] < 1 || $before['size'] > $limit
        ) {
            throw new InvalidArgumentException('Provide a regular, nonempty supplier file within the size limit, without links.');
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            throw new InvalidArgumentException('Could not open the supplier file.');
        }
        $after = fstat($handle);
        if (
            $after === false || $after['dev'] !== $before['dev'] || $after['ino'] !== $before['ino']
            || $after['size'] !== $before['size'] || $after['nlink'] !== 1
        ) {
            fclose($handle);
            throw new InvalidArgumentException('The supplier file changed when opening. Publish it by atomic rename.');
        }
        return $handle;
    }

    /** @return resource */
    public static function temporary()
    {
        $handle = @tmpfile();
        if ($handle === false) {
            throw new InvalidArgumentException('Could not create a temporary supplier file.');
        }
        return $handle;
    }

    /** @param resource $handle */
    public static function write($handle, string $data): void
    {
        if (@fwrite($handle, $data) !== strlen($data)) {
            throw new InvalidArgumentException('Could not write the supplier file. Check available disk space.');
        }
    }

    /** @param resource $handle */
    public static function path($handle): string
    {
        return stream_get_meta_data($handle)['uri'];
    }
}
