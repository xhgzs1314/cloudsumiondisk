<?php
declare(strict_types=1);

namespace Tests\Unit;

use App\Storage\LocalStorage;
use App\Storage\S3Storage;
use PHPUnit\Framework\TestCase;

final class StorageTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/csd_storage_test_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (is_dir($this->dir)) {
            $it = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->dir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $file) {
                $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
            }
            @rmdir($this->dir);
        }
    }

    public function testLocalWriteRangeMoveStreamDelete(): void
    {
        $storage = new LocalStorage($this->dir);
        $this->assertSame(5, $storage->putRange('_tmp/a/file.bin', 0, 'hello'));
        $this->assertSame(6, $storage->putRange('_tmp/a/file.bin', 5, ' world'));
        $this->assertTrue($storage->exists('_tmp/a/file.bin'));
        $this->assertSame(11, $storage->size('_tmp/a/file.bin'));
        $storage->move('_tmp/a/file.bin', 'u1/final.bin');
        $this->assertFalse($storage->exists('_tmp/a/file.bin'));
        $this->assertTrue($storage->exists('u1/final.bin'));

        $chunks = 0;
        $throttle = static function (int $bytes, int $total) use (&$chunks): void {
            $chunks++;
            if ($total > 1000) {
                throw new \RuntimeException('unexpected total');
            }
        };
        ob_start();
        $storage->streamToOutput('u1/final.bin', 4, $throttle);
        $output = ob_get_clean();
        $this->assertSame('hello world', $output);
        $this->assertGreaterThanOrEqual(3, $chunks);
        $storage->delete('u1/final.bin');
        $this->assertFalse($storage->exists('u1/final.bin'));
        $this->assertNull($storage->size('u1/final.bin'));
    }

    public function testLocalRejectsTraversalKey(): void
    {
        $storage = new LocalStorage($this->dir);
        foreach (['../evil', '/abs', 'a\\b', 'a/../b', ''] as $key) {
            try {
                $storage->putRange($key, 0, 'x');
                $this->fail('expected invalid key rejection: ' . $key);
            } catch (\RuntimeException $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
    }

    public function testS3UsesConfiguredEndpoint(): void
    {
        $storage = new S3Storage([
            'endpoint' => 'https://s3.example.test/',
            'bucket' => 'demo-bucket',
            'access_key_id' => 'AKIA_TEST',
            'access_key_secret' => 'SECRET_TEST',
            'region' => 'test-region',
        ]);
        $url = $storage->presignedUrl('folder/obj.txt', 600);
        $haystack = strtolower($url);
        $this->assertStringContainsString('s3.example.test', $haystack);
        $this->assertStringContainsString('demo-bucket', $haystack);
        $this->assertStringContainsString('x-amz-signature', $haystack);
        $this->assertStringNotContainsString('rains3.com', $haystack);
    }

    public function testS3MissingConfigThrows(): void
    {
        $storage = new S3Storage(['endpoint' => '', 'bucket' => '', 'access_key_id' => '', 'access_key_secret' => '']);
        $this->expectException(\RuntimeException::class);
        $storage->presignedUrl('x.txt');
    }

    public function testS3RangePresignedSignsRangeHeaderAndPartUrl(): void
    {
        $storage = new S3Storage([
            'endpoint' => 'https://s3.example.test/',
            'bucket' => 'demo-bucket',
            'access_key_id' => 'AKIA_TEST',
            'access_key_secret' => 'SECRET_TEST',
            'region' => 'test-region',
        ]);
        $url = $storage->presignedRangeUrl('folder/对象 name.txt', 0, 99, 300);
        $parts = parse_url($url);
        $this->assertIsArray($parts);
        parse_str((string)($parts['query'] ?? ''), $query);
        $signedHeaders = urldecode((string)($query['X-Amz-SignedHeaders'] ?? ''));
        $this->assertSame('host;range', $signedHeaders);
        $this->assertStringContainsString('demo-bucket', (string)($parts['path'] ?? ''));
        $this->assertStringContainsString(rawurlencode('对象'), (string)($parts['path'] ?? ''));
        $this->assertStringNotContainsString('Range', (string)($parts['path'] ?? ''));

        $partUrl = $storage->presignedUploadPartUrl('k.bin', 'upload-123', 3, 600);
        parse_str((string)parse_url($partUrl, PHP_URL_QUERY), $partQuery);
        $this->assertSame('upload-123', (string)($partQuery['uploadId'] ?? ''));
        $this->assertSame('3', (string)($partQuery['partNumber'] ?? ''));
    }
}
