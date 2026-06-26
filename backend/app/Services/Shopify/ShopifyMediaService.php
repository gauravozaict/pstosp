<?php

namespace App\Services\Shopify;

use App\Models\Shop;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Facades\Log;

class ShopifyMediaService
{
    private ShopifyAdminGraphqlClient $client;

    private GuzzleClient $http;

    public function __construct(ShopifyAdminGraphqlClient $client, ?GuzzleClient $http = null)
    {
        $this->client = $client;
        $this->http = $http ?? new GuzzleClient([
            'timeout' => 60,
            'connect_timeout' => 10,
            'http_errors' => false,
        ]);
    }

    /**
     * Step 1: Create staged upload targets for files.
     *
     * @param  array<int, array{filename: string, mimeType: string, fileSize: int}>  $files
     * @return array{targets?: array<int, array{url: string, resourceUrl: string, parameters: array<int, array{name: string, value: string}>}>, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function stagedUploadsCreate(Shop $shop, array $files): array
    {
        $mutation = <<<'GQL'
mutation StagedUploadsCreate($input: [StagedUploadInput!]!) {
  stagedUploadsCreate(input: $input) {
    stagedTargets {
      url
      resourceUrl
      parameters { name value }
    }
    userErrors { field message }
  }
}
GQL;

        $inputs = [];
        foreach ($files as $f) {
            $inputs[] = [
                'resource' => 'IMAGE',
                'filename' => $f['filename'],
                'mimeType' => $f['mimeType'],
                'httpMethod' => 'POST',
                'fileSize' => (string) $f['fileSize'],
            ];
        }

        if (count($inputs) === 0) {
            return ['targets' => []];
        }

        $res = $this->client->query($shop, $mutation, ['input' => $inputs]);
        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.stagedUploadsCreate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];
        if (count($userErrors) > 0) {
            return ['userErrors' => $userErrors];
        }

        $targets = data_get($res, 'data.stagedUploadsCreate.stagedTargets', []);
        $targets = is_array($targets) ? array_values($targets) : [];

        return ['targets' => $targets];
    }

    /**
     * Step 2: Upload a local file to a staged upload target.
     *
     * @param  array{url: string, parameters: array<int, array{name: string, value: string}>}  $target
     * @return array{ok?: bool, userErrors?: array<int, mixed>}
     */
    public function uploadToStagedTarget(string $filePath, string $mime, array $target): array
    {
        $uploadUrl = (string) ($target['url'] ?? '');
        $params = $target['parameters'] ?? [];
        $params = is_array($params) ? $params : [];

        if ($uploadUrl === '' || count($params) === 0) {
            return ['userErrors' => [['message' => 'Invalid staged upload target']]];
        }

        $multipart = [];
        foreach ($params as $p) {
            $name = (string) ($p['name'] ?? '');
            $value = (string) ($p['value'] ?? '');
            if ($name !== '') {
                $multipart[] = ['name' => $name, 'contents' => $value];
            }
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            return ['userErrors' => [['message' => 'Unable to open file for upload: ' . basename($filePath)]]];
        }

        $multipart[] = [
            'name' => 'file',
            'contents' => $handle,
            'filename' => basename($filePath),
            'headers' => ['Content-Type' => $mime],
        ];

        try {
            $uploadRes = $this->http->post($uploadUrl, [
                'multipart' => $multipart,
                'timeout' => 120,
                'connect_timeout' => 10,
            ]);
            $status = $uploadRes->getStatusCode();
        } catch (\Throwable $e) {
            return ['userErrors' => [['message' => 'Upload to staged target failed: ' . $e->getMessage()]]];
        } finally {
            if (is_resource($handle)) {
                fclose($handle);
            }
        }

        if ($status < 200 || $status >= 300) {
            return ['userErrors' => [['message' => 'Failed to upload to staged target (HTTP ' . $status . ')']]];
        }

        return ['ok' => true];
    }

    /**
     * Upload a generic (non-image) file to Shopify Files and return its permanent CDN URL.
     *
     * Flow: stagedUploadsCreate (FILE resource) → uploadToStagedTarget → fileCreate → poll until READY.
     *
     * @return array{url?: string, fileId?: string, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function uploadGenericFile(Shop $shop, string $filePath, string $filename, string $mime): array
    {
        $size = @filesize($filePath);
        if ($size === false || $size <= 0) {
            return ['userErrors' => [['message' => 'File is empty or unreadable: ' . $filename]]];
        }

        $isImage = str_starts_with(strtolower($mime), 'image/');
        $resourceType = $isImage ? 'IMAGE' : 'FILE';

        // Step 1: Create staged upload target
        $stageMutation = <<<'GQL'
mutation StagedUploadsCreate($input: [StagedUploadInput!]!) {
  stagedUploadsCreate(input: $input) {
    stagedTargets {
      url
      resourceUrl
      parameters { name value }
    }
    userErrors { field message }
  }
}
GQL;

        $res = $this->client->query($shop, $stageMutation, [
            'input' => [[
                'resource'   => $resourceType,
                'filename'   => $filename,
                'mimeType'   => $mime,
                'httpMethod' => 'POST',
                'fileSize'   => (string) $size,
            ]],
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $stageUserErrors = data_get($res, 'data.stagedUploadsCreate.userErrors', []);
        if (is_array($stageUserErrors) && count($stageUserErrors) > 0) {
            return ['userErrors' => $stageUserErrors];
        }

        $target = data_get($res, 'data.stagedUploadsCreate.stagedTargets.0');
        if (!is_array($target) || empty($target['url'])) {
            return ['userErrors' => [['message' => 'No staged upload target returned for file: ' . $filename]]];
        }

        // Step 2: Upload the file bytes to the staged target
        $uploadResult = $this->uploadToStagedTarget($filePath, $mime, $target);
        if (!empty($uploadResult['userErrors'])) {
            return $uploadResult;
        }

        $resourceUrl = (string) ($target['resourceUrl'] ?? '');
        if ($resourceUrl === '') {
            return ['userErrors' => [['message' => 'No resourceUrl in staged target for file: ' . $filename]]];
        }

        // Step 3: Register the file in Shopify Files via fileCreate
        $createMutation = <<<'GQL'
mutation FileCreate($files: [FileCreateInput!]!) {
  fileCreate(files: $files) {
    files {
      id
      fileStatus
      ... on GenericFile {
        url
      }
      ... on MediaImage {
        image { url }
      }
    }
    userErrors { field message }
  }
}
GQL;

        $createRes = $this->client->query($shop, $createMutation, [
            'files' => [[
                'originalSource' => $resourceUrl,
                'contentType'    => $resourceType,
            ]],
        ]);

        if (isset($createRes['errors'])) {
            return ['errors' => $createRes['errors']];
        }

        $createUserErrors = data_get($createRes, 'data.fileCreate.userErrors', []);
        if (is_array($createUserErrors) && count($createUserErrors) > 0) {
            return ['userErrors' => $createUserErrors];
        }

        $fileId = (string) data_get($createRes, 'data.fileCreate.files.0.id', '');
        if ($fileId === '') {
            return ['userErrors' => [['message' => 'fileCreate did not return a file id for: ' . $filename]]];
        }

        // Step 4: Poll until the file is READY and has a URL (max ~60s, 12 attempts x 5s)
        $cdnUrl = $this->pollFileUntilReady($shop, $fileId, 12, 5);
        if ($cdnUrl === null) {
            // Return the fileId even without URL — caller stores it and can resolve later
            return ['fileId' => $fileId, 'userErrors' => [['message' => 'File uploaded but CDN URL not ready yet for: ' . $filename]]];
        }

        return ['url' => $cdnUrl, 'fileId' => $fileId];
    }

    /**
     * Poll Shopify Files API until a GenericFile reaches READY status and has a URL.
     * Returns the CDN URL or null if it times out.
     */
    private function pollFileUntilReady(Shop $shop, string $fileId, int $maxAttempts, int $sleepSeconds): ?string
    {
        $query = <<<'GQL'
query GetFile($id: ID!) {
  node(id: $id) {
    ... on GenericFile {
      url
      fileStatus
    }
    ... on MediaImage {
      image { url }
      fileStatus
    }
  }
}
GQL;

        for ($i = 0; $i < $maxAttempts; $i++) {
            if ($i > 0) {
                sleep($sleepSeconds);
            }

            $res = $this->client->query($shop, $query, ['id' => $fileId]);
            if (isset($res['errors'])) {
                break;
            }

            $status = (string) data_get($res, 'data.node.fileStatus', '');
            $url    = (string) data_get($res, 'data.node.url', '');
            if ($url === '') {
                $url = (string) data_get($res, 'data.node.image.url', '');
            }

            if ($status === 'READY' && $url !== '') {
                return $url;
            }

            if ($status === 'FAILED') {
                break;
            }
        }

        return null;
    }

    /**
     * Step 3: Create file objects from staged uploads via the fileCreate API.
     *
     * @param  array<int, array{originalSource: string, alt?: string, contentType?: string}>  $files
     * @return array{files?: array<int, array{id: string, alt?: string}>, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function fileCreate(Shop $shop, array $files): array
    {
        $mutation = <<<'GQL'
mutation FileCreate($files: [FileCreateInput!]!) {
  fileCreate(files: $files) {
    files {
      id
      alt
      ... on MediaImage {
        id
        image { url }
      }
      fileStatus
    }
    userErrors {
      field
      message
    }
  }
}
GQL;

        $inputs = [];
        foreach ($files as $f) {
            $input = [
                'originalSource' => $f['originalSource'],
                'contentType' => $f['contentType'] ?? 'IMAGE',
            ];
            if (! empty($f['alt'])) {
                $input['alt'] = $f['alt'];
            }
            $inputs[] = $input;
        }

        if (count($inputs) === 0) {
            return ['files' => []];
        }

        $res = $this->client->query($shop, $mutation, ['files' => $inputs]);
        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.fileCreate.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        $createdFiles = data_get($res, 'data.fileCreate.files', []);
        $createdFiles = is_array($createdFiles) ? $createdFiles : [];

        $out = [];
        foreach ($createdFiles as $cf) {
            $id = (string) ($cf['id'] ?? '');
            if ($id !== '') {
                $out[] = [
                    'id' => $id,
                    'alt' => (string) ($cf['alt'] ?? ''),
                    'status' => (string) ($cf['fileStatus'] ?? ''),
                ];
            }
        }

        return ['files' => $out, 'userErrors' => $userErrors];
    }

    /**
     * Step 3/4: Create media from staged uploads and attach directly to a product.
     *
     * Uses productCreateMedia with originalSource (resourceUrl from stagedUploadsCreate).
     * This creates the MediaImage AND attaches it to the product in a single mutation,
     * eliminating the need for a separate fileCreate + attach step.
     *
     * @param  array<int, array{originalSource: string, alt?: string}>  $media
     * @return array{media?: array<int, array{id: string}>, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function attachMediaToProduct(Shop $shop, string $productGid, array $media): array
    {
        $mutation = <<<'GQL'
mutation ProductCreateMedia($productId: ID!, $media: [CreateMediaInput!]!) {
  productCreateMedia(productId: $productId, media: $media) {
    media {
      __typename
      ... on MediaImage {
        id
      }
    }
    mediaUserErrors {
      field
      message
    }
  }
}
GQL;

        $inputs = [];
        foreach ($media as $m) {
            $input = [
                'mediaContentType' => 'IMAGE',
                'originalSource' => $m['originalSource'],
            ];
            if (! empty($m['alt'])) {
                $input['alt'] = $m['alt'];
            }
            $inputs[] = $input;
        }

        if (count($inputs) === 0) {
            return ['media' => []];
        }

        $res = $this->client->query($shop, $mutation, [
            'productId' => $productGid,
            'media' => $inputs,
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.productCreateMedia.mediaUserErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        $createdMedia = data_get($res, 'data.productCreateMedia.media', []);
        $createdMedia = is_array($createdMedia) ? $createdMedia : [];

        $out = [];
        foreach ($createdMedia as $cm) {
            $id = (string) ($cm['id'] ?? '');
            if ($id !== '') {
                $out[] = ['id' => $id];
            }
        }

        return ['media' => $out, 'userErrors' => $userErrors];
    }

    /**
     * Append media to variants via productVariantAppendMedia.
     *
     * @param  array<int, array{variantId: string, mediaIds: array<int, string>}>  $variantMedia
     * @return array{ok?: bool, userErrors?: array<int, mixed>, errors?: mixed}
     */
    public function appendVariantMedia(Shop $shop, string $productGid, array $variantMedia): array
    {
        $mutation = <<<'GQL'
mutation AppendVariantMedia($productId: ID!, $variantMedia: [ProductVariantAppendMediaInput!]!) {
  productVariantAppendMedia(productId: $productId, variantMedia: $variantMedia) {
    userErrors { code field message }
  }
}
GQL;

        $res = $this->client->query($shop, $mutation, [
            'productId' => $productGid,
            'variantMedia' => $variantMedia,
        ]);

        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $userErrors = data_get($res, 'data.productVariantAppendMedia.userErrors', []);
        $userErrors = is_array($userErrors) ? $userErrors : [];

        return ['ok' => count($userErrors) === 0, 'userErrors' => $userErrors];
    }

    /**
     * Fetch existing media on a product to avoid duplicates.
     *
     * @return array{media?: array<int, array{id: string, alt: string}>, errors?: mixed}
     */
    public function fetchProductMedia(Shop $shop, string $productGid): array
    {
        $query = <<<'GQL'
query ProductMedia($id: ID!) {
  product(id: $id) {
    media(first: 100) {
      nodes {
        __typename
        ... on MediaImage {
          id
          alt
        }
      }
    }
  }
}
GQL;

        $res = $this->client->query($shop, $query, ['id' => $productGid]);
        if (isset($res['errors'])) {
            return ['errors' => $res['errors']];
        }

        $nodes = data_get($res, 'data.product.media.nodes', []);
        $nodes = is_array($nodes) ? $nodes : [];

        $out = [];
        foreach ($nodes as $n) {
            $id = (string) ($n['id'] ?? '');
            if ($id !== '') {
                $out[] = [
                    'id' => $id,
                    'alt' => (string) ($n['alt'] ?? ''),
                ];
            }
        }

        return ['media' => $out];
    }
}
