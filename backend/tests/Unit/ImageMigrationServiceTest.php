<?php

namespace Tests\Unit;

use App\Services\Migration\ImageMigrationService;
use App\Services\Shopify\ShopifyMediaService;
use PHPUnit\Framework\TestCase;
use ReflectionClass;

class ImageMigrationServiceTest extends TestCase
{
    private function invokePrivate(object $object, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionClass($object);
        $callable = $reflection->getMethod($method);
        $callable->setAccessible(true);

        return $callable->invoke($object, ...$args);
    }

    public function test_collect_product_images_keeps_every_variant_assignment_for_shared_images(): void
    {
        $service = new ImageMigrationService($this->createMock(ShopifyMediaService::class));

        $images = $this->invokePrivate(
            $service,
            'collectProductImages',
            'https://prestashop.example/api',
            '10',
            [
                'id' => '10',
                'associations' => [
                    'images' => [
                        'image' => [
                            ['id' => '100'],
                        ],
                    ],
                ],
            ],
            [
                [
                    'id' => '201',
                    'associations' => [
                        'images' => [
                            'image' => [
                                ['id' => '100'],
                            ],
                        ],
                    ],
                ],
                [
                    'id' => '202',
                    'associations' => [
                        'images' => [
                            'image' => [
                                ['id' => '100'],
                            ],
                        ],
                    ],
                ],
            ],
            [
                '201' => 'gid://shopify/ProductVariant/201',
                '202' => 'gid://shopify/ProductVariant/202',
            ],
        );

        $this->assertCount(1, $images);
        $this->assertSame('product_cover', $images[0]['source_type']);
        $this->assertCount(2, $images[0]['variant_assignments']);
        $this->assertSame([
            'gid://shopify/ProductVariant/201',
            'gid://shopify/ProductVariant/202',
        ], array_column($images[0]['variant_assignments'], 'shopify_variant_gid'));
    }
}
