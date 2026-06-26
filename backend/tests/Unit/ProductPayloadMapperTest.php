<?php

namespace Tests\Unit;

use App\Services\Migration\ProductPayloadMapper;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ProductPayloadMapperTest extends TestCase
{
    private function invokePrivate(object $object, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionClass($object);
        $callable = $reflection->getMethod($method);
        $callable->setAccessible(true);

        return $callable->invoke($object, ...$args);
    }

    public function test_description_falls_back_when_translated_empty(): void
    {
        $mapper = new ProductPayloadMapper();
        $payload = $mapper->mapParentWithVariants([
            'id' => 'p1',
            'productNumber' => 'SKU-1',
            'name' => 'Product',
            'translated' => ['description' => ''],
            'description' => '<p>Fallback description</p>',
            'active' => true,
            'weight' => 1.5,
        ], [], 'gid://shopify/Location/1');

        $this->assertSame('<p>Fallback description</p>', $payload['descriptionHtml']);
        $this->assertArrayNotHasKey('weight', $payload['variants'][0]);
        $this->assertSame('ACTIVE', $payload['status']);

        $metafields = $mapper->mapPrestashopMetafields([
            'id' => 'p1',
            'productNumber' => 'SKU-1',
            'weight' => 1.5,
        ], []);
        $this->assertContains('weight_kg', array_column($metafields, 'key'));
    }

    public function test_inactive_product_maps_to_draft(): void
    {
        $mapper = new ProductPayloadMapper();
        $payload = $mapper->mapParentWithVariants([
            'id' => 'p2',
            'productNumber' => 'SKU-2',
            'name' => 'Draft product',
            'active' => false,
        ], [], 'gid://shopify/Location/1');

        $this->assertSame('DRAFT', $payload['status']);
    }

    public function test_archived_when_available_false(): void
    {
        $mapper = new ProductPayloadMapper();
        $payload = $mapper->mapParentWithVariants([
            'id' => 'p3',
            'productNumber' => 'SKU-3',
            'name' => 'Archived product',
            'active' => true,
            'available' => false,
        ], [], 'gid://shopify/Location/1');

        $this->assertSame('ARCHIVED', $payload['status']);
    }

    public function test_map_prestashop_metafields_from_custom_fields(): void
    {
        $mapper = new ProductPayloadMapper();
        $fields = $mapper->mapPrestashopMetafields([
            'id' => 'sw-1',
            'productNumber' => 'PN-1',
            'customFields' => [
                'legacy_code' => 'LC-99',
            ],
        ], []);

        $keys = array_column($fields, 'key');
        $this->assertContains('product_id', $keys);
        $this->assertContains('product_legacy_code', $keys);
    }

    public function test_variant_metafields_are_written_for_combination_ids(): void
    {
        $mapper = new ProductPayloadMapper();
        $payload = $mapper->mapParentWithVariants([
            'id' => 'p4',
            'name' => 'Variant product',
            'active' => true,
        ], [
            [
                'id' => '11',
                'reference' => 'RED-S',
                'price' => '12.00',
                'options' => [
                    ['group' => ['name' => 'Color'], 'name' => 'Red'],
                    ['group' => ['name' => 'Size'], 'name' => 'Small'],
                ],
            ],
        ], 'gid://shopify/Location/1');

        $this->assertSame('11', $payload['variants'][0]['metafields'][0]['value']);
    }

    public function test_map_parent_with_multilingual_name(): void
    {
        $mapper = new ProductPayloadMapper();
        $payload = $mapper->mapParentWithVariants([
            'id' => 'p1',
            'productNumber' => 'SKU-1',
            'name' => [
                ['id' => '1', 'value' => 'Hummingbird printed t-shirt'],
                ['id' => '2', 'value' => 'T-shirt imprimé colibri'],
            ],
            'active' => true,
        ], [], 'gid://shopify/Location/1');

        $this->assertSame('Hummingbird printed t-shirt', $payload['title']);
    }
}
