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

    public function testMapScenesKeepTheirCountiesYearsAndUrls(): void
    {
        $map = ['shapes' => ['url' => '/maps/us-counties-10m.json'], 'data' => ['url' => '/maps/census/counties-51.json'], 'area' => ['51', '11'], 'fit' => ['51'],
            'counties' => [['fips' => '51157', 'perDot' => 100], ['fips' => '51107', 'side' => 'right', 'label' => 'Loudoun']], 'years' => [1950, 1980, 2020], 'from' => 2, 'to' => 99,
            'places' => [['name' => 'Washington', 'lon' => -77.04, 'lat' => 38.9], ['name' => 'nowhere']], 'palette' => ['otio-map-dot' => '#fff', 'color' => 'red']];
        $clip = $this->item('Clip.1', 0, 300, 30) + ['metadata' => ['survos' => ['layout' => 'map', 'map' => $map]]];
        $result = (new RemotionProjector())->project($this->timeline([$clip]), fn () => ['id' => 'a', 'url' => '/maps/us-counties-10m.json', 'kind' => 'image'])['clips'][0];
        self::assertSame('map', $result['layout']);
        self::assertSame(['51', '11'], $result['map']['area']);
        self::assertSame([['fips' => '51157', 'perDot' => 100.0], ['fips' => '51107', 'label' => 'Loudoun', 'side' => 'right']], $result['map']['counties']);
        self::assertSame(['density', 1000.0], [$result['map']['style'], $result['map']['perDot']], 'dot density, one per 1000 people, by default');
        self::assertSame([1950, 1980, 2020], $result['map']['years']);
        self::assertSame(['url' => '/maps/census/counties-51.json'], $result['map']['data']);
        self::assertSame([2.0, 10.0], [$result['map']['from'], $result['map']['to']], 'the counter stays within the clip');
        self::assertSame([['name' => 'Washington', 'lon' => -77.04, 'lat' => 38.9]], $result['map']['places'], 'a place without coordinates is dropped');
        self::assertSame(['otio-map-dot' => '#fff'], $result['map']['palette'], 'only map colour variables');
    }

    public function testMapYearsMustAscendAndCountiesNeedCounts(): void
    {
        $project = function (array $map): void {
            $clip = $this->item('Clip.1', 0, 300, 30) + ['metadata' => ['survos' => ['layout' => 'map', 'map' => $map]]];
            (new RemotionProjector())->project($this->timeline([$clip]), fn () => ['id' => 'a', 'url' => '/m.json', 'kind' => 'image']);
        };
        $base = ['shapes' => ['url' => '/m.json'], 'area' => ['51'], 'counties' => [['fips' => '51157', 'values' => ['1950' => 6112]]], 'years' => [1950]];
        $project($base);
        foreach ([
            'years' => ['years' => [2020, 1950]],
            'data.url' => ['counties' => [['fips' => '51157']]],
            'fips' => ['counties' => [['fips' => 'Rappahannock']]],
            'area' => ['area' => ['VA']],
        ] as $message => $bad) {
            try {
                $project($bad + $base);
                self::fail("accepted a bad $message");
            } catch (\DomainException $e) {
                self::assertStringContainsString($message, $e->getMessage());
            }
        }
    }
}
