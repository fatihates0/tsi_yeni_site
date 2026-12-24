<?php

namespace Tests\Unit;

use App\Jobs\ScanAudioTrackMetadataJob;
use PHPUnit\Framework\TestCase;

class ScanQueueRoutingTest extends TestCase
{
    public function test_routes_files_up_to_one_gb_to_kucuk_analiz_and_larger_to_buyuk_analiz(): void
    {
        $oneGb = 1024 * 1024 * 1024;

        $this->assertSame('kucuk_analiz', ScanAudioTrackMetadataJob::queueForSize(null));
        $this->assertSame('kucuk_analiz', ScanAudioTrackMetadataJob::queueForSize(500 * 1024 * 1024));
        $this->assertSame('kucuk_analiz', ScanAudioTrackMetadataJob::queueForSize($oneGb));
        $this->assertSame('buyuk_analiz', ScanAudioTrackMetadataJob::queueForSize($oneGb + 1));

        $this->assertSame(10, ScanAudioTrackMetadataJob::gatewayPriorityForSize($oneGb));
        $this->assertSame(1, ScanAudioTrackMetadataJob::gatewayPriorityForSize($oneGb + 1));
    }
}
