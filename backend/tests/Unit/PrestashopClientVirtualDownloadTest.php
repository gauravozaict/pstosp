<?php

namespace Tests\Unit;

use App\Models\PrestashopConnection;
use App\Services\Prestashop\PrestashopClient;
use Tests\TestCase;
use ReflectionClass;

class PrestashopClientVirtualDownloadTest extends TestCase
{
    private function invokePrivate(object $object, string $method, mixed ...$args): mixed
    {
        $reflection = new ReflectionClass($object);
        $callable = $reflection->getMethod($method);
        $callable->setAccessible(true);

        return $callable->invoke($object, ...$args);
    }

    public function test_virtual_download_record_uses_display_filename_and_download_url(): void
    {
        $conn = new PrestashopConnection();
        $conn->forceFill([
            'api_url' => 'https://prestashop.example/api',
            'api_key' => 'secret',
        ]);

        $client = new PrestashopClient();

        $download = $this->invokePrivate($client, 'normalizeProductDownloadRecord', $conn, [
            'id_product_download' => '9',
            'display_filename' => 'User-manual updated.pdf',
            'filename' => 'abc123hashedfile',
            'nb_days_accessible' => '7',
            'nb_downloadable' => '3',
            'date_expiration' => '2026-05-29',
        ]);

        $this->assertSame('9', $download['id']);
        $this->assertSame('User-manual updated.pdf', $download['display_filename']);
        $this->assertSame('https://prestashop.example/ict-bridge.php?action=download&ws_key=secret&hash=abc123hashedfile', $download['file_url']);
        $this->assertContains('https://prestashop.example/upload/abc123hashedfile', $download['file_url_candidates']);
        $this->assertSame(7, $download['nb_days']);
        $this->assertSame(3, $download['nb_downloadable']);
    }

    public function test_virtual_product_detects_product_type_field(): void
    {
        $client = new PrestashopClient();

        $this->assertTrue($client->isVirtualProduct(['product_type' => 'virtual']));
        $this->assertTrue($client->isVirtualProduct(['is_virtual' => '1']));
    }

    public function test_extract_language_value_handles_multilingual_structures(): void
    {
        $client = new PrestashopClient();

        $this->assertSame('Hello', $client->extractLanguageValue('Hello'));

        $this->assertSame('Home', $client->extractLanguageValue([
            'language' => [
                ['id' => '1', 'value' => 'Home'],
                ['id' => '2', 'value' => 'Accueil'],
            ]
        ]));

        $this->assertSame('Home', $client->extractLanguageValue([
            'language' => ['id' => '1', 'value' => 'Home']
        ]));

        $this->assertSame('Home', $client->extractLanguageValue([
            'value' => 'Home'
        ]));

        $this->assertSame('Home', $client->extractLanguageValue([
            ['id' => '1', 'value' => 'Home']
        ]));
    }
}
