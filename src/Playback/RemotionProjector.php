<?php

declare(strict_types=1);

namespace Survos\OtioBundle\Playback;

use Survos\Otio\Clip;
use Survos\Otio\ExternalReference;
use Survos\Otio\Gap;
use Survos\Otio\Node;
use Survos\Otio\Timeline;
use Survos\Otio\Track;

/** Strict, deliberately small OTIO -> viewer adapter. Never silently flattens unsupported edits. */
final class RemotionProjector
{
    public function project(Timeline $timeline, callable $resolve): array
    {
        $profile = $timeline->metadata()['survos'] ?? [];
        if (($profile['version'] ?? 1) !== 1) {
            throw new \DomainException('metadata.survos.version: expected 1');
        }
        $fps = (float) ($profile['fps'] ?? 30);
        $width = (int) ($profile['width'] ?? 1920);
        $height = (int) ($profile['height'] ?? 1080);
        if ($fps <= 0 || !is_finite($fps) || $fps > 240 || $width < 1 || $height < 1) {
            throw new \DomainException('Invalid composition dimensions or rate.');
        }
        $fades = [];
        foreach (['fadeInSeconds', 'fadeOutSeconds'] as $key) {
            $value = $profile[$key] ?? 0;
            if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > 10) {
                throw new \DomainException("metadata.survos.$key: expected 0–10 seconds");
            }
            $fades[$key] = (float) $value;
        }
        $this->check($timeline->tracks(), 'tracks', true);
        $clips = [];
        $duration = 0;
        foreach ($timeline->tracks()->children() as $layer => $track) {
            $path = "tracks.children[$layer]";
            if (!$track instanceof Track) {
                throw new \DomainException("$path: only flat Track.1 children are supported");
            }
            $this->check($track, $path, true);
            if (!in_array($track->kind(), ['Video', 'Audio'], true)) {
                throw new \DomainException("$path: unsupported track kind");
            }
            $cursor = 0.0;
            foreach ($track->children() as $index => $item) {
                $itemPath = "$path.children[$index]";
                $this->check($item, $itemPath);
                if (!$item instanceof Clip && !$item instanceof Gap) {
                    throw new \DomainException("$itemPath: unsupported {$item->schema()}");
                }
                $range = $item->sourceRange() ?? throw new \DomainException("$itemPath: explicit source_range required");
                $seconds = $range->duration->seconds();
                $start = (int) round($cursor * $fps);
                $cursor += $seconds;
                $end = (int) round($cursor * $fps);
                if ($item instanceof Gap) {
                    continue;
                }
                if ($end <= $start) {
                    throw new \DomainException("$itemPath: clip has no output frames");
                }
                $ref = $item->mediaReference();
                if (!$ref instanceof ExternalReference) {
                    throw new \DomainException("$itemPath: missing or unsupported media reference");
                }
                $media = $resolve($ref->targetUrl());
                if (!is_array($media) || !isset($media['url'], $media['kind'], $media['id']) || !in_array($media['kind'], ['image', 'audio', 'video'], true)) {
                    throw new \DomainException("$itemPath: resolver must supply id, url and explicit media kind");
                }
                if (('Audio' === $track->kind()) !== ('audio' === $media['kind'])) {
                    throw new \DomainException("$itemPath: media kind does not match track");
                }
                $trim = $range->startTime->seconds();
                if ($trim < 0 || ('image' === $media['kind'] && 0 != $trim)) {
                    throw new \DomainException("$itemPath: invalid source trim");
                }
                if (($available = $ref->availableRange()) && ($trim < $available->startTime->seconds() || $trim + $seconds > $available->endExclusive()->seconds() + 0.000001)) {
                    throw new \DomainException("$itemPath: source range exceeds available range");
                }
                $meta = $item->metadata()['survos'] ?? [];
                $motion = $meta['motion'] ?? ['fromScale' => 1, 'toScale' => 1, 'fromX' => 50, 'toX' => 50, 'fromY' => 50, 'toY' => 50];
                foreach (['fromScale', 'toScale', 'fromX', 'toX', 'fromY', 'toY'] as $key) {
                    if (!is_numeric($motion[$key] ?? null) || !is_finite((float) $motion[$key])) {
                        throw new \DomainException("$itemPath: invalid motion.$key");
                    }
                }
                if ($motion['fromScale'] < 1 || $motion['toScale'] < 1 || $motion['fromScale'] > 3 || $motion['toScale'] > 3) {
                    throw new \DomainException("$itemPath: scale outside supported range");
                }
                $clipFades = [];
                foreach (['fadeInSeconds', 'fadeOutSeconds'] as $key) {
                    $value = $meta[$key] ?? 0;
                    if (!is_numeric($value) || !is_finite((float) $value) || $value < 0 || $value > $seconds) {
                        throw new \DomainException("$itemPath: metadata.survos.$key must be between 0 and the clip duration");
                    }
                    $clipFades[$key] = (int) round((float) $value * $fps);
                }
                $gain = (float) ($meta['gain'] ?? 1);
                if (!is_finite($gain) || $gain < 0 || $gain > 1) {
                    throw new \DomainException("$itemPath: gain must be between 0 and 1");
                }
                $clips[] = [
                    'id' => "$layer-$index", 'assetId' => $media['id'], 'name' => $item->name(),
                    'kind' => $media['kind'], 'url' => $media['url'], 'layer' => $layer,
                    'startFrame' => $start, 'durationFrames' => $end - $start,
                    'sourceStartSeconds' => $trim, 'motion' => $motion, 'gain' => $gain,
                    // Embedded video sound is opt-in; audio tracks own sound by default.
                    'muted' => 'video' === $media['kind'] && !($meta['embeddedAudio'] ?? false),
                    'layout' => \in_array($meta['layout'] ?? null, ['lower-third', 'title', 'credits', 'chat', 'clipping'], true) ? $meta['layout'] : 'editorial',
                    'chat' => $meta['chat'] ?? null,
                    'clipping' => isset($meta['clipping']) ? $this->clipping($meta['clipping'], $seconds, "$itemPath.metadata.survos.clipping") : null,
                    'caption' => (string) ($meta['caption'] ?? ''), 'eyebrow' => (string) ($meta['eyebrow'] ?? ''),
                    'credit' => (string) ($media['credit'] ?? ''),
                    // A drawing made after this picture: the player dissolves from the picture to it.
                    'drawn' => 'image' === $media['kind'] && \is_string($media['drawn'] ?? null) && preg_match('#^https?://#', $media['drawn']) ? $media['drawn'] : null,
                    // Clip-relative opacity ramps; an upper layer fading in over the clip below is a crossfade.
                    'fadeInFrames' => $clipFades['fadeInSeconds'], 'fadeOutFrames' => $clipFades['fadeOutSeconds'],
                ];
                // Closed captions timed in seconds of the clip ({text, start, end}), when the story knows them.
                if (\is_array($meta['cues'] ?? null) && [] !== $meta['cues']) {
                    $clips[array_key_last($clips)]['cues'] = array_values(array_filter(array_map(
                        static fn (mixed $c): ?array => \is_array($c) && isset($c['text'], $c['start'], $c['end']) && is_numeric($c['start']) && is_numeric($c['end'])
                            ? ['text' => (string) $c['text'], 'start' => (float) $c['start'], 'end' => (float) $c['end']] : null,
                        $meta['cues'],
                    )));
                }
                // Rolling credits in sections (heading, groups of items, lines); the caption holds the same as text.
                if ('credits' === ($meta['layout'] ?? null) && \is_array($meta['roll'] ?? null)) {
                    $clips[array_key_last($clips)]['roll'] = $meta['roll'];
                }
            }
            $duration = max($duration, (int) round($cursor * $fps));
        }
        if ($duration < 1) {
            throw new \DomainException('Timeline has no duration.');
        }

        return ['version' => 1, 'title' => $timeline->name(), 'fps' => $fps, 'width' => $width, 'height' => $height, 'durationFrames' => $duration, 'fadeInFrames' => (int) round($fades['fadeInSeconds'] * $fps), 'fadeOutFrames' => (int) round($fades['fadeOutSeconds'] * $fps), 'clips' => $clips, 'diagnostics' => []];
    }

    /**
     * A newspaper clipping scene (the `clipping` layout): the image's size, headline and quote-line boxes in
     * image pixels, and clip-relative seconds for the headline, each line and the pull quote.
     *
     * @return array<string, mixed>
     */
    private function clipping(mixed $c, float $seconds, string $path): array
    {
        $box = static function (mixed $b) use ($path): array {
            if (!\is_array($b) || 4 !== \count($b) || array_filter($b, static fn ($v) => !is_numeric($v) || !is_finite((float) $v))) {
                throw new \DomainException("$path: a box is [x, y, width, height]");
            }

            return array_map('floatval', array_values($b));
        };
        $time = static function (mixed $v) use ($path, $seconds): float {
            if (!is_numeric($v) || $v < 0 || $v > $seconds + 0.000001) {
                throw new \DomainException("$path: times must fall within the clip");
            }

            return (float) $v;
        };
        if (!\is_array($c) || !is_numeric($c['width'] ?? null) || !is_numeric($c['height'] ?? null) || $c['width'] <= 0 || $c['height'] <= 0) {
            throw new \DomainException("$path: width and height are required");
        }

        return [
            'width' => (float) $c['width'], 'height' => (float) $c['height'],
            'headline' => array_map($box, $c['headline'] ?? []),
            'headlineAt' => isset($c['headlineAt']) ? $time($c['headlineAt']) : null,
            'lines' => array_map(static fn (array $l) => ['box' => $box($l['box'] ?? null), 'start' => $time($l['start'] ?? null), 'end' => $time($l['end'] ?? null)], $c['lines'] ?? []),
            'quote' => (string) ($c['quote'] ?? ''),
            'pullAt' => $time($c['pullAt'] ?? $seconds),
            'attribution' => (string) ($c['attribution'] ?? ''),
            // Someone quoted in their own voice: their words, credit and portrait replace the pull quote while they speak.
            'speaker' => \is_array($s = $c['speaker'] ?? null) ? [
                'quote' => (string) ($s['quote'] ?? ''),
                'attribution' => (string) ($s['attribution'] ?? ''),
                'portrait' => \is_string($s['portrait'] ?? null) && preg_match('#^https?://#', $s['portrait']) ? $s['portrait'] : null,
                'at' => $time($s['at'] ?? null),
                'end' => $time($s['end'] ?? null),
            ] : null,
        ];
    }

    private function check(Node $node, string $path, bool $composition = false): void
    {
        $raw = $node->jsonSerialize();
        if (!empty($raw['effects'])) {
            throw new \DomainException("$path.effects: effects/retiming are not supported by this viewer yet");
        }
        if (($raw['enabled'] ?? true) !== true) {
            throw new \DomainException("$path.enabled: disabled items are not supported yet");
        }
        if ($composition && null !== $node->sourceRange()) {
            throw new \DomainException("$path.source_range: trimmed compositions are not supported yet");
        }
    }
}
