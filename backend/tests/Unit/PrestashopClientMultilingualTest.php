<?php

namespace Tests\Unit;

use App\Services\Prestashop\PrestashopClient;
use PHPUnit\Framework\TestCase;

class PrestashopClientMultilingualTest extends TestCase
{
    public function test_extract_translations_from_field_multi_language_array(): void
    {
        $field = [
            'language' => [
                ['id' => '1', 'value' => 'Product Name EN'],
                ['id' => '2', 'value' => 'Nom du Produit FR'],
            ],
        ];

        $enabledLanguages = [
            ['id' => '1', 'locale' => 'en-US', 'name' => 'English'],
            ['id' => '2', 'locale' => 'fr-FR', 'name' => 'French'],
        ];

        $extracted = PrestashopClient::extractTranslationsFromField($field, $enabledLanguages);

        $this->assertEquals([
            'en-US' => 'Product Name EN',
            'fr-FR' => 'Nom du Produit FR',
        ], $extracted);
    }

    public function test_extract_translations_from_field_single_language_object(): void
    {
        $field = [
            'language' => ['id' => '1', 'value' => 'Single Name EN'],
        ];

        $enabledLanguages = [
            ['id' => '1', 'locale' => 'en-US', 'name' => 'English'],
        ];

        $extracted = PrestashopClient::extractTranslationsFromField($field, $enabledLanguages);

        $this->assertEquals([
            'en-US' => 'Single Name EN',
        ], $extracted);
    }

    public function test_extract_translations_from_field_plain_string_fallback(): void
    {
        $field = 'Plain Name';

        $enabledLanguages = [
            ['id' => '1', 'locale' => 'en-US', 'name' => 'English'],
        ];

        $extracted = PrestashopClient::extractTranslationsFromField($field, $enabledLanguages);

        $this->assertEquals([
            'en-US' => 'Plain Name',
        ], $extracted);
    }

    public function test_extract_translations_from_entity(): void
    {
        $entity = [
            'name' => [
                'language' => [
                    ['id' => '1', 'value' => 'Name EN'],
                    ['id' => '2', 'value' => 'Name FR'],
                ],
            ],
            'description' => [
                'language' => [
                    ['id' => '1', 'value' => 'Desc EN'],
                ],
            ],
        ];

        $enabledLanguages = [
            ['id' => '1', 'locale' => 'en-US', 'name' => 'English'],
            ['id' => '2', 'locale' => 'fr-FR', 'name' => 'French'],
        ];

        $extracted = PrestashopClient::extractTranslationsFromEntity($entity, $enabledLanguages, ['name', 'description']);

        $expected = [
            'en-US' => [
                'name' => 'Name EN',
                'description' => 'Desc EN',
            ],
            'fr-FR' => [
                'name' => 'Name FR',
            ],
        ];

        $this->assertEquals($expected, $extracted);
    }
}
