<?php

namespace App\Services\Migration;

class CategoryFingerprint
{
    /**
     * @param  array<string, mixed>  $category
     */
    public function make(array $category): string
    {
        $payload = [
            'name' => $this->resolveField($category, 'name'),
            'description' => $this->resolveField($category, 'description'),
            'meta_title' => $this->resolveField($category, 'meta_title'),
            'meta_description' => $this->resolveField($category, 'meta_description'),
            'link_rewrite' => $this->resolveField($category, 'link_rewrite'),
        ];

        $json = json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash('sha256', is_string($json) ? $json : '');
    }

    /**
     * Resolve a field using the same fallback chain as buildCollectionInput():
     *   translated.field (language-array) → field (language-array) → field (string) → ''
     */
    private function resolveField(array $category, string $name): string
    {
        $value = $this->extractLanguageValue(data_get($category, "translated.{$name}"));
        if ($value !== '') {
            return $value;
        }

        $value = $this->extractLanguageValue(data_get($category, $name));
        if ($value !== '') {
            return $value;
        }

        // For meta fields, also check the camelCase variant (metaTitle / metaDescription)
        if ($name === 'meta_title') {
            return $this->extractLanguageValue(data_get($category, 'metaTitle'));
        }
        if ($name === 'meta_description') {
            return $this->extractLanguageValue(data_get($category, 'metaDescription'));
        }

        return '';
    }

    /**
     * Mirror of ShopifyCollectionSyncService::extractLanguageValue.
     */
    private function extractLanguageValue(mixed $field): string
    {
        return \App\Services\Prestashop\PrestashopClient::extractLanguageValue($field);
    }
}
