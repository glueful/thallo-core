<?php

declare(strict_types=1);

namespace Thallo\Core\Content\Patterns;

use Glueful\Bootstrap\ApplicationContext;
use Glueful\Database\Connection;
use Glueful\Uploader\BlobVariantRenderer;
use Glueful\Uploader\Contracts\BlobCreatedHook;
use Glueful\Uploader\Contracts\MediaProcessorInterface;
use Glueful\Uploader\FileUploader;
use Glueful\Uploader\Jobs\GenerateBlobVariantsJob;
use Psr\Log\LoggerInterface;

/**
 * A starter page of the theme, ready for the editor to insert: its pictures copied into the workspace's media
 * library through the same path as an upload, and the blocks checked by the rules of a page save. It makes no
 * entry and saves nothing of the page: the editor gives the blocks ids and inserts them, as for every pattern.
 *
 * A picture is copied once per workspace, by its content, and used again while its blob is in the library. All
 * of them are copied before anything is answered: when one cannot be, the page is not given, and the next try
 * uses what was copied already. Pictures stay in the library when the page is not saved.
 */
final class StarterPageInserter
{
    /**
     * @param ?\Closure(string $file, string $name, ?string $user): string $store a picture into the media
     *     library, by its file and its name there; answers the blob's uuid. Null: the upload path.
     */
    public function __construct(
        private readonly PatternLibrary $library,
        private readonly ThemePages $pages,
        private readonly Connection $db,
        private readonly ApplicationContext $context,
        private readonly ?\Closure $store = null,
        private readonly ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array{blocks:list<array<string,mixed>>,placeholders:list<array<string,mixed>>,without_pictures:bool}|null
     *     null where the library does not offer the page
     * @throws StarterPageNotReady when a picture cannot be copied or the page would not save
     */
    public function insert(string $slug, bool $mayUpload, ?string $user): ?array
    {
        $entry = $this->library->themePage($slug);
        if ($entry === null) {
            return null;
        }
        $media = [];
        $paths = ThemePages::pictures($entry['blocks']);
        if ($mayUpload) {
            $alts = [];
            ThemePages::withMedia($entry['blocks'], static function (string $path, string $alt) use (&$alts): ?string {
                $alts[$path] ??= $alt;
                return null;
            });
            foreach ($paths as $path) {
                $media[$path] = $this->copy($path, $alts[$path] ?? '', $user);
            }
        }
        [$blocks, $errors] = $this->pages->check(
            ThemePages::withMedia($entry['blocks'], static fn (string $path): ?string => $media[$path] ?? null),
        );
        if ($errors !== []) {
            throw new StarterPageNotReady('This starter page cannot be used on this site: '
                . implode('; ', array_map(
                    static fn (string $at, string $error): string => "{$at} {$error}",
                    array_keys($errors),
                    $errors,
                )) . '.', 422);
        }
        return [
            'blocks' => $blocks,
            'placeholders' => $entry['placeholders'],
            'without_pictures' => !$mayUpload && $paths !== [],
        ];
    }

    /** The uuid of the picture's blob in this workspace's library: the one copied before, or a new copy. */
    private function copy(string $path, string $alt, ?string $user): string
    {
        $file = $this->pages->asset($path);
        $sha = $file === null ? false : @hash_file('sha256', $file);
        if ($file === null || $sha === false) {
            throw new StarterPageNotReady("The theme has no picture {$path}.", 422);
        }
        $row = $this->db->table('theme_page_images')->where('sha256', '=', $sha)->first();
        if ($row !== null && $this->isInTheLibrary((string) $row['blob_uuid'])) {
            return (string) $row['blob_uuid'];
        }
        try {
            $uuid = ($this->store ?? $this->upload(...))($file, basename($path), $user);
        } catch (\Throwable $e) {
            $this->logger?->warning('A picture of a starter page could not be copied', [
                'picture' => $path, 'error' => $e->getMessage(),
            ]);
            throw new StarterPageNotReady(
                "The picture {$path} could not be copied into the media library. Nothing was inserted. "
                . 'Try again; pictures copied already are used again.',
                previous: $e,
            );
        }
        $this->db->table('theme_page_images')->where('sha256', '=', $sha)->delete();
        $this->db->table('theme_page_images')->insert([
            'sha256' => $sha, 'blob_uuid' => $uuid, 'created_at' => date('Y-m-d H:i:s'),
        ]);
        if ($alt !== '') {
            $this->db->table('media_meta')->insert([
                'blob_uuid' => $uuid, 'alt_text' => $alt, 'created_at' => date('Y-m-d H:i:s'),
            ]);
        }
        return $uuid;
    }

    private function isInTheLibrary(string $uuid): bool
    {
        $disk = (string) config($this->context, 'thallo.media_disk', 'local');
        return $this->db->table('blobs')->where(['uuid' => $uuid, 'status' => 'active', 'storage_type' => $disk])
            ->first() !== null;
    }

    /** As the upload route does it, on a copy of the file: its type, size and content rules, its workspace. */
    private function upload(string $file, string $name, ?string $user): string
    {
        $container = container($this->context);
        $disk = (string) config($this->context, 'uploads.disk', 'uploads');
        $media = $container->has(MediaProcessorInterface::class)
            ? $container->get(MediaProcessorInterface::class)
            : null;
        $uploader = $disk !== '' && $disk !== (string) config($this->context, 'storage.default', 'uploads')
            ? new FileUploader(storageDriver: $disk, context: $this->context, media: $media)
            : $container->get(FileUploader::class);
        $copy = tempnam(sys_get_temp_dir(), 'thallo-page');
        if ($copy === false || !@copy($file, $copy)) {
            throw new \RuntimeException('Cannot make a copy of the picture to upload.');
        }
        try {
            $result = $uploader->uploadMedia([
                'name' => $name,
                'type' => (string) (mime_content_type($copy) ?: 'application/octet-stream'),
                'tmp_name' => $copy,
                'error' => UPLOAD_ERR_OK,
                'size' => (int) filesize($copy),
            ], trim((string) config($this->context, 'uploads.path_prefix', 'uploads'), '/'), [
                'generate_thumbnail' => false,
                'save_to_blobs' => true,
                'visibility' => 'public',
            ]);
        } finally {
            @unlink($copy);
        }
        $uuid = (string) ($result['blob_uuid'] ?? '');
        if ($uuid === '') {
            throw new \RuntimeException('The media library did not keep the picture.');
        }
        if ($container->has(BlobCreatedHook::class)) {
            try {
                $container->get(BlobCreatedHook::class)->onBlobCreated($uuid, $user);
            } catch (\Throwable $e) {
                // As the upload route does: a blob that belongs to no workspace is not left in a library.
                $this->db->table('blobs')->where('uuid', '=', $uuid)
                    ->update(['status' => 'deleted', 'deleted_at' => date('Y-m-d H:i:s')]);
                throw $e;
            }
        }
        if (BlobVariantRenderer::formatFromMime((string) ($result['mime_type'] ?? '')) !== null) {
            try {
                GenerateBlobVariantsJob::dispatchFor($this->context, $uuid);
            } catch (\Throwable) {
                // The resized copies are made on the first request for them instead.
            }
        }
        return $uuid;
    }
}
