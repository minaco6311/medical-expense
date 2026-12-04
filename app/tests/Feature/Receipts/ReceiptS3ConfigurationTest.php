<?php

namespace Tests\Feature\Receipts;

use Illuminate\Filesystem\AwsS3V3Adapter;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** S3 切替の設定だけを検証する（アダプタを組み立てるだけで、ネットワークには接続しない）。 */
class ReceiptS3ConfigurationTest extends TestCase
{
    public function test_private_disk_can_switch_to_s3_with_private_visibility(): void
    {
        $env = [
            'PRIVATE_STORAGE_DISK' => 's3',
            'AWS_ACCESS_KEY_ID' => 'synthetic-key',
            'AWS_SECRET_ACCESS_KEY' => 'synthetic-secret',
            'AWS_DEFAULT_REGION' => 'ap-northeast-1',
            'AWS_BUCKET' => 'synthetic-bucket',
            'AWS_ENDPOINT' => 'http://127.0.0.1:9',
            'AWS_USE_PATH_STYLE_ENDPOINT' => 'true',
            'PRIVATE_STORAGE_PREFIX' => 'synthetic-private',
        ];

        $previous = [];
        foreach ($env as $key => $value) {
            $previous[$key] = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null];
            $_SERVER[$key] = $_ENV[$key] = $value;
            putenv($key.'='.$value);
        }

        try {
            $config = (require config_path('filesystems.php'))['disks']['private'];
            $disk = Storage::build($config);
        } finally {
            foreach ($previous as $key => [$server, $envValue]) {
                $server === null ? $this->forget($key, $_SERVER) : $_SERVER[$key] = $server;
                $envValue === null ? $this->forget($key, $_ENV) : $_ENV[$key] = $envValue;
                $server === null ? putenv($key) : putenv($key.'='.$server);
            }
        }

        $this->assertSame('s3', $config['driver']);
        $this->assertSame('synthetic-bucket', $config['bucket']);
        $this->assertSame('ap-northeast-1', $config['region']);
        $this->assertSame('synthetic-private', $config['root']);
        $this->assertSame('private', $config['visibility']);
        $this->assertTrue($config['throw']);
        $this->assertArrayNotHasKey('url', $config, '公開 URL は設定しない');
        $this->assertInstanceOf(AwsS3V3Adapter::class, $disk);

        // 実行中のアプリの設定（local）は変わっていない。
        $this->assertSame('local', config('filesystems.disks.private.driver'));
        $this->assertSame('private', config('receipts.disk'));
    }

    /** @param  array<string, mixed>  $target */
    private function forget(string $key, array &$target): void
    {
        unset($target[$key]);
    }
}
