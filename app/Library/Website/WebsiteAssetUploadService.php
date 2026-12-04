<?php

namespace App\Library\Website;

use App\Enums\Website\WebsiteAssetPurpose;
use App\Exceptions\Website\InvalidWebsiteAssetException;
use App\Models\Website;
use App\Models\WebsiteAsset;
use App\Rules\ValidWebsiteImageRule;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Website Generation + Hosting Slice A contract §13. Directly mirrors
 * App\Library\Branding\BrandingUploadService's security pattern: server-
 * generated, content-hashed filenames (never client-derived), magic-byte
 * MIME validation re-run independently of the FormRequest rule, real
 * image decode, write-then-verify integrity check, and a fully server-
 * built storage path with no user-controlled segment.
 */
final class WebsiteAssetUploadService
{
    /**
     * Attaches an owner-supplied, ready-made rendition (a WebP of the same picture at another width) to one of the website's own photos. The bytes
     * are validated like any upload (real WebP signature, size, dimensions) and delivered exactly as uploaded; the picture's own aspect ratio is
     * required so a rendition can never be a different photo.
     *
     * @throws InvalidWebsiteAssetException
     */
    public function attachRendition(Website $website, \App\Models\WebsiteAsset $asset, UploadedFile $file): array
    {
        if ((int) $asset->website_id !== (int) $website->id) {
            throw new InvalidWebsiteAssetException('That photo does not belong to this website.');
        }

        $contents = file_get_contents($file->getRealPath());
        if ($contents === false || $contents === '') {
            throw new InvalidWebsiteAssetException('The rendition could not be read.');
        }
        if (ValidWebsiteImageRule::detectExtension($contents) !== 'webp') {
            throw new InvalidWebsiteAssetException('A rendition must be a WebP file.');
        }
        $dimensions = @getimagesizefromstring($contents);
        if ($dimensions === false || $dimensions[0] > 4000 || $dimensions[1] > 4000) {
            throw new InvalidWebsiteAssetException('The rendition is not a readable image of at most 4000x4000 pixels.');
        }
        [$width, $height] = $dimensions;
        $original = @getimagesize(public_path($asset->path));
        if ($original === false || abs(($original[0] / max(1, $original[1])) - ($width / max(1, $height))) > 0.01) {
            throw new InvalidWebsiteAssetException('The rendition must show the same picture in the same proportions as the photo.');
        }

        // One file per width: a different height at a width already supplied is refused (an earlier published revision may still reference that file,
        // so it is never removed); the same width and height replaces the file in place with the same picture.
        foreach (app(\App\Library\Website\Media\ImageVariants::class)->supplied($asset->path) as $existing) {
            if ($existing['w'] === $width && $existing['h'] !== $height) {
                throw new InvalidWebsiteAssetException("A {$width}px rendition of this photo already exists at a different height ({$existing['h']}px).");
            }
        }

        $path = app(\App\Library\Website\Media\ImageVariants::class)->storeSupplied($asset->path, $contents, $width, $height);

        return ['w' => $width, 'h' => $height, 'path' => $path];
    }

    /**
     * @throws InvalidWebsiteAssetException
     */
    public function store(Website $website, UploadedFile $file, ?string $altText = null, WebsiteAssetPurpose $purpose = WebsiteAssetPurpose::Gallery, bool $allowAnimatedGif = false): WebsiteAsset
    {
        $contents = file_get_contents($file->getRealPath());

        if ($contents === false || $contents === '') {
            throw new InvalidWebsiteAssetException('The uploaded file could not be read.');
        }

        // Re-validated here, independent of the FormRequest's own rule —
        // this service never trusts that validation already ran upstream.
        $extension = ValidWebsiteImageRule::detectExtension($contents, $allowAnimatedGif);
        $dimensions = @getimagesizefromstring($contents);

        if ($dimensions === false) {
            throw new InvalidWebsiteAssetException('The uploaded file is not a readable image.');
        }

        $contentHash = hash('sha256', $contents);
        $safeFilename = $contentHash . '.' . $extension;
        $directory = public_path("images/websites/{$website->uid}");
        $destination = $directory . DIRECTORY_SEPARATOR . $safeFilename;
        $relativePath = "images/websites/{$website->uid}/{$safeFilename}";

        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new InvalidWebsiteAssetException('The Website asset directory could not be created.');
        }

        if (file_put_contents($destination, $contents) === false) {
            throw new InvalidWebsiteAssetException('The Website asset could not be stored.');
        }

        // Post-write integrity check — fail closed rather than persist a
        // row pointing at a file that is not confirmed correct.
        $writtenContents = file_get_contents($destination);
        if ($writtenContents === false || hash('sha256', $writtenContents) !== $contentHash) {
            @unlink($destination);
            throw new InvalidWebsiteAssetException('The Website asset failed integrity verification after storage.');
        }

        // Responsive derivatives (WebP next to the original). Never fails the upload: a
        // failure just leaves the original as the only source.
        app(\App\Library\Website\Media\ImageVariants::class)->generate($relativePath, \App\Library\Website\Media\WebsiteMediaPayload::stepsFor($purpose));

        return $website->assets()->create([
            'disk' => 'public',
            'path' => $relativePath,
            'mime_type' => 'image/' . ($extension === 'jpg' ? 'jpeg' : $extension),
            'size' => strlen($contents),
            'width' => $dimensions[0],
            'height' => $dimensions[1],
            'alt_text' => $altText,
            'content_hash' => $contentHash,
            'purpose' => $purpose->value,
        ]);
    }

    /**
     * Contract §13.1 — an asset with a non-null first_published_at can
     * never be deleted in Slice A, permanently, regardless of whether it
     * is still part of the current published revision. A never-published
     * asset may be deleted only if no current draft page references it.
     *
     * @throws ValidationException
     */
    public const VIDEO_MAX_BYTES = 52428800; // 50 MB

    /**
     * Stores an uploaded MP4 in the SAME persisted directory the images use (`images/websites/{uid}`): the production
     * release switch only preserves a fixed list of public directories, and a video anywhere else would vanish on the
     * next deploy. Content-hash named, so a re-upload is a no-op.
     */
    public function storeVideo(Website $website, UploadedFile $file, ?string $altText = null): WebsiteAsset
    {
        $path = $file->getRealPath();
        $size = $path === false ? 0 : (int) filesize($path);

        if ($size < 1024) {
            throw new InvalidWebsiteAssetException('The uploaded video could not be read.');
        }
        if ($size > self::VIDEO_MAX_BYTES) {
            throw new InvalidWebsiteAssetException('Videos can be at most 50 MB.');
        }

        // An MP4 is an ISO box file: bytes 4-8 are "ftyp". Never trust the client's name or MIME type.
        $head = (string) (new \SplFileObject($path, 'rb'))->fread(12);
        if (substr($head, 4, 4) !== 'ftyp') {
            throw new InvalidWebsiteAssetException('Only MP4 videos are supported.');
        }

        $hash = hash_file('sha256', $path);
        $existing = WebsiteAsset::query()->where('website_id', $website->id)->where('content_hash', $hash)->where('purpose', WebsiteAssetPurpose::Video->value)->first();
        if ($existing !== null) {
            return $existing;
        }

        $relative = "images/websites/{$website->uid}/{$hash}.mp4";
        $directory = public_path("images/websites/{$website->uid}");
        if (! is_dir($directory) && ! mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new InvalidWebsiteAssetException('The Website asset directory could not be created.');
        }
        if (! copy($path, public_path($relative)) || hash_file('sha256', public_path($relative)) !== $hash) {
            @unlink(public_path($relative));
            throw new InvalidWebsiteAssetException('The video failed integrity verification after storage.');
        }

        return $website->assets()->create([
            'disk' => 'public', 'path' => $relative, 'mime_type' => 'video/mp4', 'size' => $size,
            'width' => null, 'height' => null, 'alt_text' => $altText, 'content_hash' => $hash,
            'purpose' => WebsiteAssetPurpose::Video->value,
        ]);
    }

    public function delete(Website $website, WebsiteAsset $asset): void
    {
        abort_unless($asset->website_id === $website->id, 404);

        if ($asset->first_published_at !== null) {
            throw ValidationException::withMessages([
                'asset' => ['This asset has been published and can never be deleted.'],
            ]);
        }

        if ($this->isReferencedByDraft($website, $asset->uid)) {
            throw ValidationException::withMessages([
                'asset' => ['This asset is referenced by a current draft page and cannot be deleted.'],
            ]);
        }

        $fullPath = public_path($asset->path);
        $path = $asset->path;

        $asset->delete();

        if (is_file($fullPath)) {
            @unlink($fullPath);
        }

        // Derivatives go with the original — unless another row (a package picture this asset
        // mirrored) still points at the same stored image.
        if (! \App\Models\WebsiteAsset::where('path', $path)->exists() && ! \App\Models\CatalogItemImage::where('path', $path)->exists()) {
            app(\App\Library\Website\Media\ImageVariants::class)->delete($path);
        }
    }

    private function isReferencedByDraft(Website $website, string $assetUid): bool
    {
        foreach ($website->pages()->pluck('sections') as $sections) {
            if ($this->sectionsReferenceAsset($sections ?? [], $assetUid)) {
                return true;
            }
        }

        return false;
    }

    private function sectionsReferenceAsset(array $sections, string $assetUid): bool
    {
        $needle = json_encode($assetUid);

        foreach ($sections as $section) {
            if (str_contains(json_encode($section['data'] ?? []), $needle)) {
                return true;
            }
        }

        return false;
    }
}
