<?php

declare(strict_types=1);

namespace KramKit\ProductImport\Model\Advanced;

use InvalidArgumentException;
use KramKit\ProductImport\Model\Feed\LocalFile;
use Magento\Catalog\Api\Data\ProductAttributeMediaGalleryEntryInterfaceFactory;
use Magento\Catalog\Model\Product;
use Magento\Framework\Api\Data\ImageContentInterfaceFactory;
use Magento\Framework\App\Filesystem\DirectoryList;
use Magento\Framework\Exception\FileSystemException;
use Magento\Framework\Filesystem;

class Gallery
{
    public const ROOT = 'import/kramkit-product-import';
    public const FIELDS = ['gallery_action', 'image', 'image_label', 'small_image', 'small_image_label',
        'thumbnail', 'thumbnail_label', 'swatch_image', 'additional_images', 'additional_image_labels', 'hide_from_product_page'];
    private const ROLES = ['image', 'small_image', 'thumbnail', 'swatch_image'];
    private const MIME = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/gif' => 'gif'];
    private const MAX_BYTES = 10 * 1024 * 1024;
    private const LOCAL_PATH = '#^/?[a-zA-Z0-9][a-zA-Z0-9._-]*(?:/[a-zA-Z0-9][a-zA-Z0-9._-]*)*$#D';

    public function __construct(
        private readonly Filesystem $filesystem,
        private readonly ImageContentInterfaceFactory $contents,
        private readonly ProductAttributeMediaGalleryEntryInterfaceFactory $entries,
        private readonly ?RemoteImage $remoteImages = null
    ) {
    }

    public function inspect(array $fields, ?Product $product, int $storeId, array &$changes, array $profile = []): array
    {
        $specified = array_intersect_key($fields, array_flip(self::FIELDS));
        if (!$specified) {
            return [];
        }
        if ($storeId) {
            throw new InvalidArgumentException('Image files and roles require an admin-scope row.');
        }
        $inputs = [];
        foreach (self::ROLES as $role) {
            if (!isset($specified[$role]) && isset($specified[$role . '_label'])) {
                throw new InvalidArgumentException('Supply the image file together with its label.');
            }
            if (isset($specified[$role])) {
                $path = $specified[$role];
                $inputs[$path]['roles'][] = $role;
                if (isset($specified[$role . '_label'])) {
                    $this->setLabel($inputs[$path], Values::text($specified[$role . '_label'], $role . '_label'));
                }
            }
        }
        $images = Values::list($specified['additional_images'] ?? '');
        $labels = isset($specified['additional_image_labels']) ? $this->labels($specified['additional_image_labels']) : [];
        if ($labels && count($labels) !== count($images)) {
            throw new InvalidArgumentException('Supply one additional image label position per image.');
        }
        foreach ($images as $index => $path) {
            $inputs[$path] ??= [];
            if (($labels[$index] ?? '') !== '') {
                $this->setLabel($inputs[$path], Values::text($labels[$index], 'additional image label'));
            }
        }
        foreach (Values::list($specified['hide_from_product_page'] ?? '') as $path) {
            if (!isset($inputs[$path])) {
                throw new InvalidArgumentException('Supply images marked hidden in one of the image columns.');
            }
            $inputs[$path]['disabled'] = true;
        }

        $action = $specified['gallery_action'] ?? 'append';
        if (!in_array($action, ['append','sync'], true) || ($action === 'sync' && !$inputs)) {
            throw new InvalidArgumentException('Choose append or sync and supply at least one gallery image to synchronize.');
        }
        $plan = $digests = [];
        foreach ($inputs as $path => $input) {
            $asset = $this->read((string) $path, $profile);
            unset($asset['content']);
            $digest = $asset['digest'];
            $first = $digests[$digest] ?? $path;
            $entry = $plan[$first] ?? $asset + ['sources' => [], 'roles' => [], 'label' => null, 'disabled' => null];
            $entry['sources'][] = (string) $path;
            $entry['roles'] = array_merge($entry['roles'], $input['roles'] ?? []);
            if (isset($input['label'])) {
                $this->setLabel($entry, $input['label']);
            }
            $entry['disabled'] = $input['disabled'] ?? $entry['disabled'];
            $plan[$first] = $entry;
            $digests[$digest] = $first;
        }

        $existing = $this->existingImages($product?->getMediaGalleryEntries() ?? [], $plan);
        foreach ($plan as $path => &$entry) {
            if ($action === 'sync') {
                $entry['disabled'] ??= false;
            }
            $current = $existing[$entry['digest']] ?? null;
            $entry['id'] = $current ? (int) $current->getId() : 0;
            $before = $current ? ['file' => (string) $path,
                'roles' => array_values(array_intersect($entry['roles'], (array) $current->getTypes())),
                'label' => $entry['label'] !== null ? (string) $current->getLabel() : null,
                'disabled' => $entry['disabled'] !== null ? (bool) $current->isDisabled() : null] : null;
            $after = ['file' => (string) $path, 'roles' => $entry['roles'], 'label' => $entry['label'],
                'disabled' => $entry['disabled']];
            Values::change($changes, 'image:' . $path, $before, $after);
        }
        unset($entry);
        if ($action === 'sync') {
            $roles = array_merge(...array_values(array_column($plan, 'roles')));
            $keep = array_column($plan, 'id');
            foreach ($product?->getMediaGalleryEntries() ?? [] as $previous) {
                $id = (int)$previous->getId();
                if ($previous->getMediaType() !== 'image' || $previous->isDisabled() || in_array($id, $keep, true)) {
                    continue;
                }
                if (array_diff((array)$previous->getTypes(), $roles)) {
                    throw new InvalidArgumentException('Provide replacement files for every role on an omitted gallery image.');
                }
                $plan[array_key_first($plan)]['hide'][$id] = $previous->getFile();
                Values::change($changes, 'image:' . $previous->getFile(), 'visible', 'hidden');
            }
        }
        return $plan;
    }

    public function apply(Product $product, array $plan, array $profile = []): void
    {
        if (!$plan) {
            return;
        }
        $entries = $product->getMediaGalleryEntries() ?? [];
        $existing = $this->existingImages($entries, $plan);
        $position = 0;
        $hide = $plan[array_key_first($plan)]['hide'] ?? [];
        foreach ($entries as $entry) {
            $id = (int)$entry->getId();
            if (isset($hide[$id]) && $entry->getFile() === $hide[$id]) {
                $entry->setDisabled(true);
                unset($hide[$id]);
            }
            $position = max($position, (int) $entry->getPosition());
        }
        if ($hide) {
            throw new InvalidArgumentException('An image selected for hiding changed after preview.');
        }
        foreach ($plan as $path => $target) {
            $asset = $this->read((string) $path, $profile);
            if (!hash_equals($target['digest'], $asset['digest'])) {
                throw new InvalidArgumentException('An image changed after preview.');
            }
            foreach (array_slice($target['sources'], 1) as $source) {
                if (!hash_equals($target['digest'], $this->read($source, $profile)['digest'])) {
                    throw new InvalidArgumentException('An image changed after preview.');
                }
            }
            $entry = $existing[$target['digest']] ?? null;
            if ((int) $entry?->getId() !== $target['id']) {
                throw new InvalidArgumentException('An existing gallery image changed after preview.');
            }
            if (!$entry) {
                $entry = $this->entries->create()->setMediaType('image')->setPosition(++$position)->setTypes([])
                    ->setLabel('')->setDisabled(false)->setContent($this->contents->create()
                        ->setName($asset['name'])->setType($asset['mime'])->setBase64EncodedData(base64_encode($asset['content'])));
                $entries[] = $entry;
            }
            foreach ($entries as $other) {
                if ($other !== $entry && $target['roles']) {
                    $other->setTypes(array_values(array_diff((array) $other->getTypes(), $target['roles'])));
                }
            }
            $entry->setTypes(array_values(array_unique(array_merge((array) $entry->getTypes(), $target['roles']))));
            if ($target['label'] !== null) {
                $entry->setLabel($target['label']);
            }
            if ($target['disabled'] !== null) {
                $entry->setDisabled($target['disabled']);
            }
        }
        $product->setMediaGalleryEntries($entries);
    }

    private function existingImages(array $entries, array $plan): array
    {
        if (!$entries || !$plan) {
            return [];
        }
        $directory = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $sizes = array_flip(array_column($plan, 'size'));
        $wanted = array_flip(array_column($plan, 'digest'));
        $matches = [];
        foreach ($entries as $entry) {
            $file = (string) $entry->getFile();
            if ($entry->getMediaType() !== 'image' || !preg_match(self::LOCAL_PATH, $file)) {
                continue;
            }
            $path = 'catalog/product/' . ltrim($file, '/');
            try {
                if (!$directory->isFile($path) || !isset($sizes[$directory->stat($path)['size'] ?? 0])) {
                    continue;
                }
                $stream = $directory->openFile($path);
                try {
                    $content = $stream->read(self::MAX_BYTES + 1);
                } finally {
                    $stream->close();
                }
            } catch (FileSystemException) {
                continue;
            }
            $digest = hash('sha256', $content);
            if (isset($wanted[$digest])) {
                $matches[$digest] = $entry;
                unset($wanted[$digest]);
                if (!$wanted) {
                    break;
                }
            }
        }
        return $matches;
    }

    private function read(string $path, array $profile): array
    {
        if (str_starts_with($path, 'https://')) {
            if ($this->remoteImages === null) {
                throw new InvalidArgumentException('The remote image service is unavailable.');
            }
            $content = $this->remoteImages->fetch($path, $profile['media_connection'] ?? '', self::MAX_BYTES);
            $filename = (string) parse_url($path, PHP_URL_PATH);
        } else {
            $content = $this->readLocal($path);
            $filename = $path;
        }
        $image = @getimagesizefromstring($content);
        $mime = $image['mime'] ?? '';
        if (!isset(self::MIME[$mime]) || $image[0] < 1 || $image[1] < 1 || $image[0] * $image[1] > 25000000) {
            throw new InvalidArgumentException('Supply JPEG, PNG or GIF images up to 25 million pixels.');
        }
        $inputExtension = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
        if ($inputExtension !== self::MIME[$mime] && !($mime === 'image/jpeg' && $inputExtension === 'jpeg')) {
            throw new InvalidArgumentException('The image filename extension must match its content.');
        }
        if (@imagecreatefromstring($content) === false) {
            throw new InvalidArgumentException('The staged image cannot be fully decoded.');
        }
        $digest = hash('sha256', $content);
        return ['content' => $content, 'size' => strlen($content), 'digest' => $digest, 'mime' => $mime,
            'name' => 'kramkit-' . $digest . '.' . self::MIME[$mime]];
    }

    private function readLocal(string $path): string
    {
        if (!preg_match(self::LOCAL_PATH, $path) || strlen($path) > 240) {
            throw new InvalidArgumentException('Use a staged catalog image path or an allowed HTTPS image URL.');
        }
        $dir = $this->filesystem->getDirectoryRead(DirectoryList::MEDIA);
        $root = realpath($dir->getAbsolutePath(self::ROOT));
        $mediaRoot = realpath($dir->getAbsolutePath());
        if ($mediaRoot === false || $root !== $mediaRoot . DIRECTORY_SEPARATOR . self::ROOT) {
            throw new InvalidArgumentException('Create the catalog media import directory before importing images.');
        }
        $candidate = $root . DIRECTORY_SEPARATOR . ltrim($path, '/');
        if (realpath($candidate) !== $candidate) {
            throw new InvalidArgumentException('An import image is missing or uses a symbolic link.');
        }
        $stream = LocalFile::open($candidate, self::MAX_BYTES);
        try {
            $content = stream_get_contents($stream, self::MAX_BYTES + 1);
        } finally {
            fclose($stream);
        }
        if ($content === false || $content === '' || strlen($content) > self::MAX_BYTES) {
            throw new InvalidArgumentException('Import images must be readable and at most 10 MiB.');
        }
        return $content;
    }

    private function setLabel(array &$entry, string $label): void
    {
        if (isset($entry['label']) && $entry['label'] !== $label) {
            throw new InvalidArgumentException('Use the same label for image sources with identical content.');
        }
        $entry['label'] = $label;
    }

    private function labels(string $text): array
    {
        return array_map('trim', explode(',', $text));
    }
}
