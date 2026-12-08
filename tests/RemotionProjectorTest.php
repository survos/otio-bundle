<?php

declare(strict_types=1);

namespace Survos\OtioBundle\Tests;

use PHPUnit\Framework\TestCase;
use Survos\Otio\Timeline;
use Survos\OtioBundle\Playback\RemotionProjector;

final class RemotionProjectorTest extends TestCase
{
    private function timeline(array $children): Timeline
    {
        return new Timeline(['OTIO_SCHEMA' => 'Timeline.1', 'tracks' => ['OTIO_SCHEMA' => 'Stack.1', 'children' => [['OTIO_SCHEMA' => 'Track.1', 'kind' => 'Video', 'children' => $children]]]]);
    }

    private function item(string $schema, float $start, float $duration, float $rate): array
    {
        return ['OTIO_SCHEMA' => $schema, 'source_range' => ['OTIO_SCHEMA' => 'TimeRange.1', 'start_time' => ['OTIO_SCHEMA' => 'RationalTime.1', 'value' => $start, 'rate' => $rate], 'duration' => ['OTIO_SCHEMA' => 'RationalTime.1', 'value' => $duration, 'rate' => $rate]], 'media_reference' => ['OTIO_SCHEMA' => 'ExternalReference.1', 'target_url' => 'asset:test']];
    }

    private function resolve(string $id): array
    {
        return ['id' => $id, 'url' => '/test.mp4', 'kind' => 'video'];
    }

    public function testGapAndSourceTrimRemainSeparate(): void
    {
        $timeline = $this->timeline([$this->item('Clip.1', 120, 48, 24), $this->item('Gap.1', 0, 15, 30), $this->item('Clip.1', 60, 60, 30)]);
        $result = (new RemotionProjector())->project($timeline, $this->resolve(...));
        self::assertSame([0, 75], array_column($result['clips'], 'startFrame'));
        self::assertSame([60, 60], array_column($result['clips'], 'durationFrames'));
        self::assertSame([5.0, 2.0], array_column($result['clips'], 'sourceStartSeconds'));
        self::assertSame(135, $result['durationFrames']);
        self::assertTrue($result['clips'][0]['muted']);
    }

    public function testAbsoluteRoundingDoesNotAccumulateDrift(): void
    {
        $timeline = $this->timeline(array_fill(0, 24, $this->item('Clip.1', 0, 1, 24)));
        $result = (new RemotionProjector())->project($timeline, $this->resolve(...));
        self::assertSame(30, $result['durationFrames']);
        self::assertSame(30, array_sum(array_column($result['clips'], 'durationFrames')));
    }

    public function testClipFadesAreProjectedInFrames(): void
    {
        $clip = $this->item('Clip.1', 0, 90, 30) + ['metadata' => ['survos' => ['fadeInSeconds' => 1, 'fadeOutSeconds' => 0.5]]];
        $result = (new RemotionProjector())->project($this->timeline([$clip]), $this->resolve(...));
        self::assertSame(30, $result['clips'][0]['fadeInFrames']);
        self::assertSame(15, $result['clips'][0]['fadeOutFrames']);
    }

    public function testClipFadeLongerThanClipIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('fadeInSeconds');
        $clip = $this->item('Clip.1', 0, 30, 30) + ['metadata' => ['survos' => ['fadeInSeconds' => 2]]];
        (new RemotionProjector())->project($this->timeline([$clip]), $this->resolve(...));
    }

    public function testUnsupportedTransitionIsNotFlattened(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('unsupported Transition.1');
        (new RemotionProjector())->project($this->timeline([['OTIO_SCHEMA' => 'Transition.1']]), $this->resolve(...));
    }

    public function testClippingScenesKeepTheirBoxesAndCues(): void
    {
        $clipping = ['width' => 947, 'height' => 853, 'headline' => [[80, 48, 848, 50]], 'headlineAt' => 5.9,
            'lines' => [['box' => [510, 493, 404, 49], 'start' => 14.4, 'end' => 15.6]], 'quote' => 'Two boats already', 'pullAt' => 16, 'attribution' => 'Des Moines Courier'];
        $clip = $this->item('Clip.1', 0, 600, 30) + ['metadata' => ['survos' => ['layout' => 'clipping', 'clipping' => $clipping]]];
        $result = (new RemotionProjector())->project($this->timeline([$clip]), fn () => ['id' => 'a', 'url' => '/a.jpg', 'kind' => 'image']);
        self::assertSame('clipping', $result['clips'][0]['layout']);
        self::assertSame([510.0, 493.0, 404.0, 49.0], $result['clips'][0]['clipping']['lines'][0]['box']);
        self::assertSame(5.9, $result['clips'][0]['clipping']['headlineAt']);
    }

    public function testClippingSpeakerKeepsTheirWordsPortraitAndTimes(): void
    {
        $clipping = ['width' => 900, 'height' => 800, 'lines' => [['box' => [0, 0, 10, 10], 'start' => 1, 'end' => 2]], 'pullAt' => 3,
            'speaker' => ['quote' => 'In my judgment', 'attribution' => 'Gov. William M. Stone, January 14, 1868', 'portrait' => 'javascript:alert(1)', 'at' => 3, 'end' => 7]];
        $clip = $this->item('Clip.1', 0, 300, 30) + ['metadata' => ['survos' => ['layout' => 'clipping', 'clipping' => $clipping]]];
        $speaker = (new RemotionProjector())->project($this->timeline([$clip]), fn () => ['id' => 'a', 'url' => '/a.jpg', 'kind' => 'image'])['clips'][0]['clipping']['speaker'];
        self::assertSame('In my judgment', $speaker['quote']);
        self::assertNull($speaker['portrait'], 'only http(s) portraits are passed to the player');
        self::assertSame([3.0, 7.0], [$speaker['at'], $speaker['end']]);
    }

    public function testClippingCueAfterTheClipIsRejected(): void
    {
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('within the clip');
        $clipping = ['width' => 900, 'height' => 800, 'lines' => [['box' => [0, 0, 10, 10], 'start' => 1, 'end' => 30]]];
        $clip = $this->item('Clip.1', 0, 300, 30) + ['metadata' => ['survos' => ['layout' => 'clipping', 'clipping' => $clipping]]];
        (new RemotionProjector())->project($this->timeline([$clip]), fn () => ['id' => 'a', 'url' => '/a.jpg', 'kind' => 'image']);
    }
}
