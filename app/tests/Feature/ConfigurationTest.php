<?php

namespace Tests\Feature;

use Tests\TestCase;

class ConfigurationTest extends TestCase
{
    public function test_timezone_and_locale(): void
    {
        $this->assertSame('Asia/Tokyo', config('app.timezone'));
        $this->assertSame('Asia/Tokyo', now()->getTimezone()->getName());
        $this->assertSame('ja', config('app.locale'));
    }

    public function test_private_disk_is_not_public(): void
    {
        $disk = config('filesystems.disks.private');

        $this->assertSame('local', $disk['driver']);
        $this->assertSame('private', $disk['visibility']);
        $this->assertFalse($disk['serve']);
        $this->assertStringStartsNotWith(public_path(), $disk['root']);

        // 既定ディスク（local / public / s3）とマージされていること。
        $this->assertArrayHasKey('local', config('filesystems.disks'));
        $this->assertArrayHasKey('s3', config('filesystems.disks'));
    }

    public function test_demo_and_google_are_disabled_by_default(): void
    {
        $this->assertFalse(config('auth.demo.enabled'));
        $this->assertSame([], config('services.google.allowed_emails'));
        $this->assertSame('web', config('auth.defaults.guard'));
    }
}
