<?php

namespace App\Services\Migration;

use App\Models\Shop;
use App\Models\ShopifyMediaMapping;
use App\Services\Shopify\ShopifyMediaService;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;

class ImageMigrationService
{
    private ShopifyMediaService $mediaService;

    private GuzzleClient $http;

    private const MAX_RETRIES = 3;

    private ?string $authUser = null;

    private ?string $authPass = null;

    private array $mimeExtMap = [
        'image/jpeg' => '.jpg',
        'image/jpg' => '.jpg',
        'image/png' => '.png',
        'image/webp' => '.webp',
        'image/gif' => '.gif',
        'image/avif' => '.avif',
    ];

    /** Common downloadable file MIME types and their extensions */
    private array $fileExtMap = [
        'application/pdf'  => '.pdf',
        'application/zip'  => '.zip',
        'application/x-zip-compressed' => '.zip',
        'application/octet-stream' => '.bin',
        'audio/mpeg'       => '.mp3',
        'audio/mp4'        => '.m4a',
        'video/mp4'        => '.mp4',
        'text/plain'       => '.txt',
        'application/epub+zip' => '.epub',
        'application/vnd.ms-excel' => '.xls',
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => '.xlsx',
        'image/jpeg'       => '.jpg',
        'image/png'        => '.png',
        'image/gif'        => '.gif',
        'image/webp'       => '.webp',
        'image/avif'       => '.avif',
    ];

    public function __construct(ShopifyMediaService $mediaService, ?GuzzleClient $http = null)
    {
        $this->mediaService = $mediaService;
        $this->http = $http ?? new GuzzleClient([
            'timeout' => 30,
            'connect_timeout' => 5,
            'http_errors' => false,
            'verify' => false,
        ]);
    }

    /**
     * Set PrestaShop API credentials for image downloads.
     */
    public function setAuth(string $user, string $pass): void
    {
        $this->authUser = $user;
        $this->authPass = $pass;
    }

    /**
     * Migrate all images (cover, gallery, variant) for a product.
     *
     * Flow: download images → stagedUploadsCreate → upload → productCreateMedia (with originalSource).
     * Skips fileCreate entirely — productCreateMedia creates AND attaches media in one step.
     *
     * @param  array<string, mixed>  $parent  PrestaShop product data
     * @param  array<int, mixed>  $children  PrestaShop variant children
     * @param  array<string, string>|null  $variantIdByPrestashopId  map of PS variant ID → Shopify variant GID
     * @return array{total: int, created: int, failed: int, skipped_duplicates?: int, errors?: array<int, mixed>}
     */
    public function migrateProductImages(
        Shop $shop,
        string $productGid,
        string $prestashopBaseUrl,
        array $parent,
        array $children,
        ?array $variantIdByPrestashopId = null
    ): array {
        $prestashopBaseUrl = rtrim($prestashopBaseUrl, '/');
        $productId = (string) ($parent['id'] ?? '');
        $allErrors = [];
        $total = 0;
        $created = 0;
        $failed = 0;
        $alreadyAttached = 0;

        if ($productId === '') {
            return ['total' => 0, 'created' => 0, 'failed' => 0, 'errors' => [['message' => 'Product has no ID']]];
        }

        // Collect all images to migrate
        $imagesToMigrate = $this->collectProductImages($prestashopBaseUrl, $productId, $parent, $children, $variantIdByPrestashopId);

        Log::info('Image migration: collected product images', [
            'shop' => $shop->shop_domain,
            'product_id' => $productId,
            'product_gid' => $productGid,
            'image_count' => count($imagesToMigrate),
            'image_ids' => array_map(fn($i) => $i['image_id'], $imagesToMigrate),
        ]);

        if (count($imagesToMigrate) === 0) {
            return ['total' => 0, 'created' => 0, 'failed' => 0];
        }

        // Deduplicate against already-attached records (scoped to the current
        // shopify_product_id so that a re-created product doesn't pick up stale
        // mappings from the previous run that pointed to deleted media).
        $imagesToUpload = [];
        $mediaGidByImageId = [];
        $existingProductMediaIds = null;
        foreach ($imagesToMigrate as $img) {
            $existing = ShopifyMediaMapping::query()
                ->where('shop_id', $shop->id)
                ->where('prestashop_product_id', $productId)
                ->where('prestashop_image_id', $img['image_id'])
                ->where('source_type', $img['source_type'])
                ->where('shopify_product_id', $productGid)
                ->where('status', 'attached')
                ->whereNotNull('shopify_media_id')
                ->where('shopify_media_id', '!=', '')
                ->first();

            if ($existing) {
                $mediaId = (string) $existing->shopify_media_id;
                if ($existingProductMediaIds === null) {
                    $existingProductMediaIds = $this->fetchExistingProductMediaIds($shop, $productGid);
                }

                if (isset($existingProductMediaIds[$mediaId])) {
                    $mediaGidByImageId[$img['image_id']] = $mediaId;
                    $alreadyAttached++;
                    continue;
                }
            }

            ShopifyMediaMapping::query()->updateOrCreate([
                'shop_id' => $shop->id,
                'prestashop_product_id' => $productId,
                'prestashop_image_id' => $img['image_id'],
                'source_type' => $img['source_type'],
            ], [
                'prestashop_variant_id' => $img['prestashop_variant_id'],
                'shopify_product_id' => $productGid,
                'alt_text' => $img['alt_text'],
                'position' => $img['position'],
                'status' => 'pending',
            ]);

            $imagesToUpload[] = $img;
        }

        $total = count($imagesToMigrate);

        if (count($imagesToUpload) === 0) {
            $variantAttach = $this->appendVariantMediaAssignments($shop, $productGid, $imagesToMigrate, $mediaGidByImageId);
            if (! empty($variantAttach['errors']) || ! empty($variantAttach['userErrors'])) {
                $allErrors[] = $variantAttach;
            }

            return [
                'total' => $total,
                'created' => 0,
                'failed' => 0,
                'skipped_duplicates' => $alreadyAttached,
                'errors' => count($allErrors) > 0 ? $allErrors : null,
            ];
        }

        // Download all images to temp files
        $downloads = $this->downloadImages($prestashopBaseUrl, $imagesToUpload, $allErrors);

        Log::info('Image migration: downloads', [
            'shop' => $shop->shop_domain,
            'product_id' => $productId,
            'attempted' => count($imagesToUpload),
            'downloaded' => count($downloads),
            'errors' => count($allErrors),
        ]);

        if (count($downloads) === 0) {
            Log::warning('Image migration: all downloads failed', [
                'shop' => $shop->shop_domain,
                'product_id' => $productId,
                'errors' => $allErrors,
            ]);
            return ['total' => $total, 'created' => 0, 'failed' => count($imagesToUpload), 'errors' => $allErrors];
        }

        // Create staged upload targets
        $stagedResult = $this->mediaService->stagedUploadsCreate($shop, array_map(fn ($d) => [
            'filename' => $d['filename'],
            'mimeType' => $d['mime'],
            'fileSize' => $d['size'],
        ], $downloads));

        if (! empty($stagedResult['errors'])) {
            Log::error('Image migration: stagedUploadsCreate failed', [
                'shop' => $shop->shop_domain,
                'product_id' => $productId,
                'errors' => $stagedResult['errors'],
            ]);
            $this->cleanupDownloads($downloads);
            $this->markAllFailed($shop, $productId, 'staging_error', 'Shopify stagedUploadsCreate failed');
            return ['total' => $total, 'created' => 0, 'failed' => count($imagesToUpload), 'errors' => [$stagedResult['errors']]];
        }

        if (! empty($stagedResult['userErrors'])) {
            Log::error('Image migration: stagedUploadsCreate userErrors', [
                'shop' => $shop->shop_domain,
                'product_id' => $productId,
                'userErrors' => $stagedResult['userErrors'],
            ]);
            $this->cleanupDownloads($downloads);
            $this->markAllFailed($shop, $productId, 'staging_error', 'Shopify stagedUploadsCreate userErrors');
            return ['total' => $total, 'created' => 0, 'failed' => count($imagesToUpload), 'errors' => $stagedResult['userErrors']];
        }

        $targets = $stagedResult['targets'] ?? [];
        if (count($targets) !== count($downloads)) {
            Log::error('Image migration: target count mismatch', [
                'shop' => $shop->shop_domain,
                'product_id' => $productId,
                'targets' => count($targets),
                'downloads' => count($downloads),
            ]);
            $this->cleanupDownloads($downloads);
            $this->markAllFailed($shop, $productId, 'staging_error', 'Target count mismatch');
            return ['total' => $total, 'created' => 0, 'failed' => count($imagesToUpload), 'errors' => [['message' => 'Staged target count mismatch']]];
        }

        // Upload each file to its staged target
        $uploadedResources = [];
        foreach ($downloads as $idx => $download) {
            $target = $targets[$idx] ?? [];
            $target = is_array($target) ? $target : [];

            $this->updateStatus($shop, $productId, $download['image_id'], $download['source_type'], 'uploading');

            $uploadResult = $this->mediaService->uploadToStagedTarget($download['path'], $download['mime'], $target);
            if (! empty($uploadResult['userErrors'])) {
                $this->markFailed($shop, $productId, $download['image_id'], $download['source_type'], 'upload_failed', $uploadResult['userErrors'][0]['message'] ?? 'Upload failed');
                $failed++;
                $allErrors[] = $uploadResult['userErrors'];
                continue;
            }

            $resourceUrl = (string) ($target['resourceUrl'] ?? '');
            if ($resourceUrl === '') {
                $this->markFailed($shop, $productId, $download['image_id'], $download['source_type'], 'upload_failed', 'No resourceUrl in target');
                $failed++;
                continue;
            }

            $uploadedResources[] = [
                'image_id' => $download['image_id'],
                'source_type' => $download['source_type'],
                'originalSource' => $resourceUrl,
                'alt' => $download['alt'],
                'filename' => $download['filename'],
            ];
        }

        // Clean up temp files
        $this->cleanupDownloads($downloads);

        if (count($uploadedResources) === 0) {
            $variantAttach = $this->appendVariantMediaAssignments($shop, $productGid, $imagesToMigrate, $mediaGidByImageId);
            if (! empty($variantAttach['errors']) || ! empty($variantAttach['userErrors'])) {
                $allErrors[] = $variantAttach;
            }

            return ['total' => $total, 'created' => 0, 'failed' => $failed, 'errors' => $allErrors];
        }

        // Create media and attach directly via productCreateMedia (SKIP fileCreate)
        // This uses the fixed attachMediaToProduct which now expects originalSource
        $attachInput = [];
        foreach ($uploadedResources as $r) {
            $entry = ['originalSource' => $r['originalSource']];
            if ($r['alt'] !== '') {
                $entry['alt'] = $r['alt'];
            }
            $attachInput[] = $entry;
        }

        Log::info('Image migration: creating and attaching media via productCreateMedia', [
            'shop' => $shop->shop_domain,
            'product_id' => $productId,
            'product_gid' => $productGid,
            'media_count' => count($attachInput),
        ]);

        $attachResult = $this->mediaService->attachMediaToProduct($shop, $productGid, $attachInput);

        if (! empty($attachResult['errors'])) {
            Log::error('Image migration: productCreateMedia failed', [
                'shop' => $shop->shop_domain,
                'product_gid' => $productGid,
                'error' => $attachResult['errors'],
            ]);
            $this->markAllFailed($shop, $productId, 'attach_error', 'productCreateMedia failed');
            return ['total' => $total, 'created' => 0, 'failed' => count($uploadedResources), 'errors' => [$attachResult['errors']]];
        }

        $attachUserErrors = $attachResult['userErrors'] ?? [];
        $attachedMedia = $attachResult['media'] ?? [];

        // Map created media IDs back to our images
        foreach ($attachedMedia as $idx => $am) {
            $id = $am['id'] ?? '';
            if ($id !== '' && isset($uploadedResources[$idx])) {
                $imageId = $uploadedResources[$idx]['image_id'];
                $mediaGidByImageId[$imageId] = $id;
                $this->updateStatus($shop, $productId, $imageId, $uploadedResources[$idx]['source_type'], 'attached', $id);
                $created++;
            }
        }

        if (count($attachUserErrors) > 0) {
            Log::warning('Image migration: productCreateMedia userErrors', [
                'shop' => $shop->shop_domain,
                'product_id' => $productId,
                'product_gid' => $productGid,
                'userErrors' => $attachUserErrors,
            ]);
            foreach ($attachUserErrors as $ue) {
                $allErrors[] = $ue;
            }
        }

        // Handle variant image attachments. Existing media and newly-created
        // media are both included so re-migration refreshes variant links.
        $appendResult = $this->appendVariantMediaAssignments($shop, $productGid, $imagesToMigrate, $mediaGidByImageId);
        if (! empty($appendResult['errors']) || ! empty($appendResult['userErrors'])) {
            foreach (($appendResult['errors'] ?? []) as $err) {
                $allErrors[] = $err;
            }
            foreach (($appendResult['userErrors'] ?? []) as $err) {
                $allErrors[] = $err;
            }
        }

        return [
            'total' => $total,
            'created' => $created,
            'failed' => $failed,
            'errors' => count($allErrors) > 0 ? $allErrors : null,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $imagesToMigrate
     * @param array<string, string> $mediaGidByImageId
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function appendVariantMediaAssignments(Shop $shop, string $productGid, array $imagesToMigrate, array $mediaGidByImageId): array
    {
        $variantMediaGroups = [];
        foreach ($imagesToMigrate as $img) {
            $assignments = $img['variant_assignments'] ?? [];
            if (! is_array($assignments) || count($assignments) === 0) {
                continue;
            }
            $mediaId = $mediaGidByImageId[$img['image_id']] ?? null;
            if ($mediaId === null || $mediaId === '') {
                continue;
            }

            foreach ($assignments as $assignment) {
                if (! is_array($assignment)) {
                    continue;
                }
                $shopifyVariantId = (string) ($assignment['shopify_variant_gid'] ?? '');
                if ($shopifyVariantId === '') {
                    continue;
                }
                $variantMediaGroups[$shopifyVariantId][$mediaId] = true;
            }
        }

        if (count($variantMediaGroups) > 0) {
            $variantMediaInput = [];
            foreach ($variantMediaGroups as $varId => $mIds) {
                $variantMediaInput[] = [
                    'variantId' => $varId,
                    'mediaIds' => array_keys($mIds),
                ];
            }

            if (count($variantMediaInput) > 0) {
                return $this->appendVariantMediaWithRetry($shop, $productGid, $variantMediaInput);
            }
        }

        return ['ok' => true];
    }

    /**
     * @return array<string, true>
     */
    private function fetchExistingProductMediaIds(Shop $shop, string $productGid): array
    {
        try {
            $res = $this->mediaService->fetchProductMedia($shop, $productGid);
            $media = $res['media'] ?? [];
            $media = is_array($media) ? $media : [];

            $ids = [];
            foreach ($media as $item) {
                $id = (string) ($item['id'] ?? '');
                if ($id !== '') {
                    $ids[$id] = true;
                }
            }

            return $ids;
        } catch (\Throwable $e) {
            Log::warning('Unable to verify existing Shopify product media', [
                'shop' => $shop->shop_domain,
                'product_gid' => $productGid,
                'error' => $e->getMessage(),
            ]);

            return [];
        }
    }

    /**
     * @param  array<int, array{variantId: string, mediaIds: array<int, string>}>  $variantMediaInput
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    private function appendVariantMediaWithRetry(Shop $shop, string $productGid, array $variantMediaInput): array
    {
        $lastResult = ['ok' => true];

        for ($attempt = 1; $attempt <= self::MAX_RETRIES; $attempt++) {
            $lastResult = $this->mediaService->appendVariantMedia($shop, $productGid, $variantMediaInput);
            $errors = $lastResult['errors'] ?? [];
            $userErrors = $lastResult['userErrors'] ?? [];

            if (empty($errors) && empty($userErrors)) {
                return $lastResult;
            }

            if (! $this->shouldRetryVariantMediaAppend($lastResult) || $attempt === self::MAX_RETRIES) {
                Log::warning('variantAppendMedia failed', [
                    'shop' => $shop->shop_domain,
                    'product_gid' => $productGid,
                    'attempt' => $attempt,
                    'errors' => $errors,
                    'userErrors' => $userErrors,
                ]);

                return $lastResult;
            }

            sleep($attempt * 2);
        }

        return $lastResult;
    }

    private function shouldRetryVariantMediaAppend(array $result): bool
    {
        if (! empty($result['errors'])) {
            return true;
        }

        $userErrors = $result['userErrors'] ?? [];
        if (! is_array($userErrors)) {
            return false;
        }

        foreach ($userErrors as $error) {
            $code = strtoupper((string) data_get($error, 'code', ''));
            $message = strtolower((string) data_get($error, 'message', ''));
            if ($code === 'NON_READY_MEDIA' || str_contains($message, 'not ready') || str_contains($message, 'processing')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Collect all images to migrate from a product and its variants.
     *
     * @param  array<string, mixed>  $parent
     * @param  array<int, mixed>  $children
     * @param  array<string, string>|null  $variantIdByPrestashopId
     * @return array<int, array{image_id: string, source_type: string, alt_text: string, position: int, url: string, prestashop_variant_id: string|null, shopify_variant_gid: string|null, variant_assignments: array<int, array{prestashop_variant_id: string, shopify_variant_gid: string|null}>}>
     */
    private function collectProductImages(string $baseUrl, string $productId, array $parent, array $children, ?array $variantIdByPrestashopId): array
    {
        $images = [];
        $position = 0;
        $imageIndexById = [];

        // Collect image IDs from PrestaShop associations.images
        $assocImages = $this->extractImageIds($parent);
        $coverId = $this->extractCoverImageId($parent);

        // Build product gallery images (using PrestaShop API URL pattern)
        foreach ($assocImages as $imgId) {
            $isCover = $imgId === $coverId;
            $url = $this->buildPrestashopImageUrl($baseUrl, 'products', $productId, $imgId);

            $images[] = [
                'image_id' => $imgId,
                'source_type' => $isCover ? 'product_cover' : 'product_gallery',
                'alt_text' => '',
                'position' => $position++,
                'url' => $url,
                'prestashop_variant_id' => null,
                'shopify_variant_gid' => null,
                'variant_assignments' => [],
            ];
            $imageIndexById[$imgId] = count($images) - 1;
        }

        // Collect variant/combination images
        foreach ($children as $child) {
            $childId = (string) ($child['id'] ?? '');
            if ($childId === '') {
                continue;
            }
            $shopifyVariantGid = null;
            if ($variantIdByPrestashopId !== null && isset($variantIdByPrestashopId[$childId])) {
                $shopifyVariantGid = $variantIdByPrestashopId[$childId];
            }

            // PrestaShop combination images come from associations.images
            $variantAssocImages = $this->extractImageIds($child);

            foreach ($variantAssocImages as $vImgId) {
                $url = $this->buildPrestashopImageUrl($baseUrl, 'products', $productId, $vImgId);

                if (! isset($imageIndexById[$vImgId])) {
                    $images[] = [
                        'image_id' => $vImgId,
                        'source_type' => 'variant',
                        'alt_text' => '',
                        'position' => $position++,
                        'url' => $url,
                        'prestashop_variant_id' => $childId,
                        'shopify_variant_gid' => $shopifyVariantGid,
                        'variant_assignments' => [],
                    ];
                    $imageIndexById[$vImgId] = count($images) - 1;
                }

                $idx = $imageIndexById[$vImgId];
                $images[$idx]['variant_assignments'][] = [
                    'prestashop_variant_id' => $childId,
                    'shopify_variant_gid' => $shopifyVariantGid,
                ];
            }
        }

        return $images;
    }

    /**
     * Extract image IDs from PrestaShop product associations.
     *
     * @return list<string>
     */
    private function extractImageIds(array $data): array
    {
        $ids = [];
        $images = data_get($data, 'associations.images', []);

        if (! is_array($images)) {
            return $ids;
        }

        // Handle wrapped format: {"image": [{"id": "1"}]} or [{"id": "1"}]
        if (! array_is_list($images) && ! isset($images['id'])) {
            $inner = array_values($images)[0] ?? [];
            if (is_array($inner)) {
                $images = $inner;
            }
        }

        if (isset($images['id'])) {
            $images = [$images];
        }

        foreach ($images as $img) {
            $id = trim((string) ($img['id'] ?? ''));
            if ($id !== '') {
                $ids[] = $id;
            }
        }

        return $ids;
    }

    /**
     * Extract the cover image ID from PrestaShop product data.
     */
    private function extractCoverImageId(array $product): ?string
    {
        // In PrestaShop, the default cover is the first image in associations.images
        // If there's no explicit cover, return the first image
        $ids = $this->extractImageIds($product);
        if (count($ids) > 0) {
            // PrestaShop may not have an explicit cover marker, assume first is cover
            return $ids[0];
        }

        return null;
    }

    /**
     * Extract variant-specific image IDs.
     *
     * @return list<string>
     */
    private function extractVariantImageIds(array $variant): array
    {
        return $this->extractImageIds($variant);
    }

    /**
     * Download each virtual product file from PrestaShop, upload to Shopify Files,
     * and return the permanent Shopify CDN URLs.
     *
     * @param  array<int, array{id: string, display_filename: string, filename: string, file_url: string}>  $downloads
     * @return array{
     *   file_urls: list<string>,
     *   file_ids: list<string>,
     *   file_names: list<string>,
     *   errors: list<array{message: string, file: string}>
     * }
     */
    public function migrateVirtualProductFiles(
        Shop $shop,
        array $downloads,
        string $prestashopApiKey
    ): array {
        $cdnUrls   = [];
        $fileIds   = [];
        $fileNames = [];
        $errors    = [];

        foreach ($downloads as $download) {
            $sourceUrls = [];
            $candidateUrls = $download['file_url_candidates'] ?? [];
            if (is_array($candidateUrls)) {
                foreach ($candidateUrls as $candidateUrl) {
                    $candidateUrl = trim((string) $candidateUrl);
                    if ($candidateUrl !== '') {
                        $sourceUrls[$candidateUrl] = true;
                    }
                }
            }

            $sourceUrl = trim((string) ($download['file_url'] ?? ''));
            if ($sourceUrl !== '') {
                $sourceUrls[$sourceUrl] = true;
            }
            $sourceUrls = array_keys($sourceUrls);

            $displayName = (string) ($download['display_filename'] ?? '');
            $rawFilename = (string) ($download['filename'] ?? '');

            if (count($sourceUrls) === 0) {
                $errors[] = ['message' => 'No downloadable file URL could be built from PrestaShop data', 'file' => $displayName];
                continue;
            }

            // Download the file to a temp path
            $tmp = @tempnam(sys_get_temp_dir(), 'psvirt_');
            if ($tmp === false) {
                $errors[] = ['message' => 'Cannot create temp file', 'file' => $displayName];
                continue;
            }

            $downloaded = false;
            $downloadAttempts = [];
            foreach ($sourceUrls as $attemptUrl) {
                try {
                    $authHeader = [];
                    if ($prestashopApiKey !== '') {
                        $authHeader['Authorization'] = 'Basic ' . base64_encode($prestashopApiKey . ':');
                    }

                    $res = $this->http->get($attemptUrl, [
                        'sink'            => $tmp,
                        'timeout'         => 120,
                        'connect_timeout' => 10,
                        'headers'         => $authHeader,
                    ]);

                    if ($res->getStatusCode() >= 200 && $res->getStatusCode() < 300) {
                        $sourceUrl = $attemptUrl;
                        $downloaded = true;
                        break;
                    }

                    $downloadAttempts[] = $attemptUrl . ' (HTTP ' . $res->getStatusCode() . ')';
                } catch (\Throwable $e) {
                    $downloadAttempts[] = $attemptUrl . ' (' . $e->getMessage() . ')';
                }
            }

            if (! $downloaded) {
                @unlink($tmp);
                $errors[] = [
                    'message' => 'Download failed for all candidate URLs: ' . implode('; ', $downloadAttempts),
                    'file' => $displayName,
                ];
                continue;
            }

            $size = @filesize($tmp);
            if ($size === false || $size <= 0) {
                @unlink($tmp);
                $errors[] = ['message' => 'Downloaded file is empty', 'file' => $displayName];
                continue;
            }

            // PrestaShop bridge sometimes injects leading whitespace (newlines) due to config.inc.php.
            // This corrupts images and PDFs. Strip leading whitespace to restore the file.
            $firstBytes = @file_get_contents($tmp, false, null, 0, 1024);
            if ($firstBytes !== false) {
                $trimmed = ltrim($firstBytes);
                if (strlen($trimmed) < strlen($firstBytes)) {
                    $fullContent = @file_get_contents($tmp);
                    @file_put_contents($tmp, ltrim($fullContent));
                }
            }

            // Detect MIME and build a clean filename for Shopify
            $mime = $this->detectFileMime($tmp, $rawFilename);

            if (str_starts_with($mime, 'text/html') || str_starts_with($mime, 'text/plain')) {
                $head = (string) @file_get_contents($tmp, false, null, 0, 512);
                if (stripos($head, '<html') !== false || stripos($head, '<!DOCTYPE') !== false) {
                    @unlink($tmp);
                    $errors[] = [
                        'message' => 'Download returned an HTML page instead of a file (check PrestaShop /download path or API access)',
                        'file' => $displayName,
                    ];
                    continue;
                }
            }
            $ext  = $this->resolveFileExtension($mime, $displayName !== '' ? $displayName : $rawFilename);

            $safeBase = $displayName !== '' ? $displayName : ($rawFilename !== '' ? $rawFilename : 'download');
            $safeBase = preg_replace('/[^a-zA-Z0-9._\-]/', '_', pathinfo($safeBase, PATHINFO_FILENAME));
            $shopifyFilename = $safeBase . $ext;

            // Rename temp file so Shopify receives the correct extension
            $renamedTmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . $shopifyFilename;
            if (@rename($tmp, $renamedTmp)) {
                $tmp = $renamedTmp;
            }

            try {
                $result = $this->mediaService->uploadGenericFile($shop, $tmp, $shopifyFilename, $mime);
            } catch (\Throwable $e) {
                @unlink($tmp);
                $errors[] = ['message' => 'Upload exception: ' . $e->getMessage(), 'file' => $displayName];
                continue;
            } finally {
                @unlink($tmp);
            }

            // Distinguish fatal errors (file never uploaded) from soft errors (uploaded but URL not ready)
            $hasFatalError = !empty($result['errors']);
            $hasSoftError  = !empty($result['userErrors']) && empty($result['fileId']);
            if ($hasFatalError || $hasSoftError) {
                $errMsg = !empty($result['errors'])
                    ? (is_array($result['errors'][0]) ? ($result['errors'][0]['message'] ?? 'Upload error') : 'Upload error')
                    : ($result['userErrors'][0]['message'] ?? 'Upload userError');
                $errors[] = ['message' => $errMsg, 'file' => $displayName];

                Log::warning('Virtual product file upload failed', [
                    'shop'     => $shop->shop_domain,
                    'file'     => $displayName,
                    'source'   => $sourceUrl,
                    'error'    => $errMsg,
                ]);
                continue;
            }

            $fileId = (string) ($result['fileId'] ?? '');
            if ($fileId !== '') {
                $fileIds[] = $fileId;
            }

            $cdnUrl = (string) ($result['url'] ?? '');
            if ($cdnUrl === '') {
                // File was uploaded but CDN URL may not be ready yet. Keep the
                // file ID in a separate metafield so it can still be resolved.
                if ($fileId === '') {
                    $errors[] = ['message' => 'Upload returned no URL and no file ID', 'file' => $displayName];
                    continue;
                }
            }

            if ($cdnUrl !== '') {
                $cdnUrls[] = $cdnUrl;
            }
            $fileNames[] = $displayName !== '' ? $displayName : $shopifyFilename;

            Log::info('Virtual product file uploaded to Shopify', [
                'shop'    => $shop->shop_domain,
                'file'    => $displayName,
                'cdn_url' => $cdnUrl,
                'file_id' => $fileId,
            ]);
        }

        return [
            'file_urls'  => $cdnUrls,
            'file_ids'   => $fileIds,
            'file_names' => $fileNames,
            'errors'     => $errors,
        ];
    }

    /**
     * Detect MIME type for a generic (non-image) file.
     */
    private function detectFileMime(string $path, string $originalFilename = ''): string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = (string) finfo_file($finfo, $path);
                finfo_close($finfo);
                if ($mime !== '' && $mime !== 'application/octet-stream') {
                    return $mime;
                }
            }
        }

        // Fallback: guess from original filename extension
        $ext = strtolower(pathinfo($originalFilename, PATHINFO_EXTENSION));
        return match ($ext) {
            'pdf'  => 'application/pdf',
            'zip'  => 'application/zip',
            'mp3'  => 'audio/mpeg',
            'mp4'  => 'video/mp4',
            'epub' => 'application/epub+zip',
            'txt'  => 'text/plain',
            'xls'  => 'application/vnd.ms-excel',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/octet-stream',
        };
    }

    /**
     * Resolve the best file extension for a given MIME type and original filename.
     */
    private function resolveFileExtension(string $mime, string $originalFilename): string
    {
        // Prefer the original extension if it exists
        $origExt = pathinfo($originalFilename, PATHINFO_EXTENSION);
        if ($origExt !== '') {
            return '.' . strtolower($origExt);
        }

        return $this->fileExtMap[$mime] ?? '.bin';
    }

    /**
     * Migrate a single category image.
     * Returns the staged upload resourceUrl to use as image.src in the collection,
     * or null on failure.
     *
     * Flow: download → stagedUploadsCreate → upload → return resourceUrl.
     * Skips fileCreate entirely — the resourceUrl is passed as the src in
     * CollectionInput.image.src, which Shopify uses to download the image.
     */
    public function migrateCategoryImage(Shop $shop, string $baseUrl, string $categoryId): ?string
    {
        $baseUrl = rtrim($baseUrl, '/');
        if (str_ends_with($baseUrl, '/api')) {
            $baseUrl = substr($baseUrl, 0, -4);
        }

        // Check if the image file actually exists on the PrestaShop server.
        $imgUrl = $baseUrl . '/img/c/' . $categoryId . '.jpg';
        try {
            $res = $this->http->head($imgUrl, [
                'timeout'         => 5,
                'connect_timeout' => 3,
            ]);
            if ($res->getStatusCode() < 200 || $res->getStatusCode() >= 300) {
                return null;
            }
        } catch (\Throwable) {
            return null;
        }

        // Return the publicly accessible PrestaShop image URL for collection.image.src.
        // Shopify fetches and processes this URL directly — no staging/fileCreate needed.
        return $imgUrl;
    }

    /**
     * Build a PrestaShop image URL.
     */
    private function buildPrestashopImageUrl(string $baseUrl, string $type, string $id, string $imageId): string
    {
        $base = rtrim($baseUrl, '/');
        if (str_ends_with($base, '/api')) {
            $base = substr($base, 0, -4);
        }

        return $base . '/api/images/' . $type . '/' . $id . '/' . $imageId;
    }

    /**
     * Download all images, returning successfully downloaded ones.
     *
     * @param  array<int, array{image_id: string, source_type: string, url: string, alt_text: string, position: int}>  $images
     * @param  array<int, mixed>  $errors
     * @return array<int, array{path: string, filename: string, mime: string, size: int, image_id: string, source_type: string, alt: string}>
     */
    private function downloadImages(string $baseUrl, array $images, array &$errors): array
    {
        $downloads = [];

        foreach ($images as $img) {
            $url = $img['url'];

            // Download (no HEAD pre-check — some PrestaShop versions don't support HEAD on image endpoint)
            $tmp = @tempnam(sys_get_temp_dir(), 'psimg_');
            if ($tmp === false) {
                Log::warning('Image download: cannot create temp file', ['url' => $url]);
                $errors[] = ['message' => 'Cannot create temp file', 'url' => $url];
                continue;
            }

            try {
                $res = $this->http->get($url, [
                    'sink' => $tmp,
                    'timeout' => 30,
                    'connect_timeout' => 5,
                    'headers' => $this->getAuthHeader($baseUrl),
                ]);

                if ($res->getStatusCode() < 200 || $res->getStatusCode() >= 300) {
                    @unlink($tmp);
                    Log::warning('Image download failed', ['url' => $url, 'status' => $res->getStatusCode()]);
                    $errors[] = ['message' => 'Download failed (HTTP ' . $res->getStatusCode() . ')', 'url' => $url];
                    continue;
                }
            } catch (\Throwable $e) {
                @unlink($tmp);
                Log::warning('Image download exception', ['url' => $url, 'error' => $e->getMessage()]);
                $errors[] = ['message' => 'Download exception: ' . $e->getMessage(), 'url' => $url];
                continue;
            }

            $size = @filesize($tmp);
            if ($size === false || $size <= 0) {
                @unlink($tmp);
                $errors[] = ['message' => 'Downloaded file is empty', 'url' => $url];
                continue;
            }

            $mime = $this->detectMime($tmp);
            $ext = $this->mimeExtMap[$mime] ?? '';
            if ($ext !== '') {
                $renamed = $tmp . $ext;
                if (@rename($tmp, $renamed)) {
                    $tmp = $renamed;
                }
            }

            $downloads[] = [
                'path' => $tmp,
                'filename' => basename($tmp),
                'mime' => $mime,
                'size' => $size,
                'image_id' => $img['image_id'],
                'source_type' => $img['source_type'],
                'alt' => $img['alt_text'],
            ];
        }

        return $downloads;
    }

    /**
     * Build auth header for PrestaShop image requests.
     */
    private function getAuthHeader(string $baseUrl): array
    {
        if ($this->authUser !== null) {
            $encoded = base64_encode($this->authUser . ':' . ($this->authPass ?? ''));
            return ['Authorization' => 'Basic ' . $encoded];
        }

        return [];
    }

    private function detectMime(string $path): string
    {
        if (function_exists('finfo_open')) {
            $finfo = finfo_open(FILEINFO_MIME_TYPE);
            if ($finfo) {
                $mime = (string) finfo_file($finfo, $path);
                finfo_close($finfo);
                if ($mime !== '') {
                    return $mime;
                }
            }
        }

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        return match ($ext) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'avif' => 'image/avif',
            default => 'application/octet-stream',
        };
    }

    private function updateStatus(Shop $shop, string $productId, string $imageId, string $sourceType, string $status, ?string $shopifyMediaId = null): void
    {
        $update = ['status' => $status, 'last_attempt_at' => now()];
        if ($shopifyMediaId !== null) {
            $update['shopify_media_id'] = $shopifyMediaId;
        }

        ShopifyMediaMapping::query()
            ->where('shop_id', $shop->id)
            ->where('prestashop_product_id', $productId)
            ->where('prestashop_image_id', $imageId)
            ->where('source_type', $sourceType)
            ->update($update);
    }

    private function markFailed(Shop $shop, string $productId, string $imageId, string $sourceType, string $errorStage, string $message): void
    {
        ShopifyMediaMapping::query()
            ->where('shop_id', $shop->id)
            ->where('prestashop_product_id', $productId)
            ->where('prestashop_image_id', $imageId)
            ->where('source_type', $sourceType)
            ->update([
                'status' => 'failed',
                'error_message' => $errorStage . ': ' . $message,
                'last_attempt_at' => now(),
            ]);
    }

    private function markAllFailed(Shop $shop, string $productId, string $errorStage, string $message): void
    {
        ShopifyMediaMapping::query()
            ->where('shop_id', $shop->id)
            ->where('prestashop_product_id', $productId)
            ->where('status', 'pending')
            ->update([
                'status' => 'failed',
                'error_message' => $errorStage . ': ' . $message,
                'last_attempt_at' => now(),
            ]);
    }

    /**
     * @param  array<int, array{path?: string}>  $downloads
     */
    private function cleanupDownloads(array $downloads): void
    {
        foreach ($downloads as $d) {
            $path = $d['path'] ?? '';
            if ($path !== '' && file_exists($path)) {
                @unlink($path);
            }
        }
    }
}
