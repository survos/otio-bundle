<?php

declare(strict_types=1);

namespace Survos\OtioBundle\Render;

use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Renders a playback projection (RemotionProjector output) to MP4, using the same composition as
 * the browser player, through the `otio-render` CLI of the npm package @tacman1123/otio-player.
 *
 * Optional workstation tooling, never a deployment dependency: install it with
 * `npm install -g @tacman1123/otio-player`, or point OTIO_RENDER at a checkout's render.mjs.
 * When it is missing, unavailable() says what to install and render() refuses before starting.
 */
final class RemotionRenderer
{
    public const string PACKAGE = '@tacman1123/otio-player';

    public function __construct(
        private readonly Filesystem $files = new Filesystem(),
        private readonly ?string $renderScript = null,
    ) {
    }

    /** Why rendering cannot run here, or null when it can. */
    public function unavailable(): ?string
    {
        if (null === $this->command()) {
            return \sprintf('MP4 rendering needs the otio-render CLI: npm install -g %s (Node 20+), or set OTIO_RENDER to its render.mjs.', self::PACKAGE);
        }

        return null;
    }

    /**
     * @param array<string, mixed>              $projection RemotionProjector::project() output
     * @param callable(int $percent): void|null $progress
     */
    public function render(array $projection, string $output, bool $captions = false, ?string $still = null, float $scale = 1.0, ?callable $progress = null): void
    {
        if (null !== $reason = $this->unavailable()) {
            throw new \RuntimeException($reason);
        }
        $input = $this->files->tempnam(sys_get_temp_dir(), 'otio-playback', '.json');
        $this->files->dumpFile($input, json_encode($projection, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES));
        $this->files->mkdir(\dirname($output));

        $command = [...$this->command(), $input, $output, '--scale='.$scale];
        if ($captions) {
            $command[] = '--captions';
        }
        if (null !== $still) {
            $command[] = '--still='.$still;
        }
        $process = new Process($command, timeout: null);
        try {
            $process->mustRun(static function (string $type, string $buffer) use ($progress): void {
                if (null !== $progress && preg_match_all('/^progress (\d+)$/m', $buffer, $m)) {
                    foreach ($m[1] as $percent) {
                        $progress((int) $percent);
                    }
                }
            });
        } finally {
            $this->files->remove($input);
        }
    }

    /** @return list<string>|null */
    private function command(): ?array
    {
        $finder = new ExecutableFinder();
        $script = $this->renderScript ?? ($_SERVER['OTIO_RENDER'] ?? getenv('OTIO_RENDER') ?: null);
        if (\is_string($script) && '' !== $script) {
            $node = $finder->find('node');

            return null !== $node && is_file($script) ? [$node, $script] : null;
        }
        $cli = $finder->find('otio-render');

        return null !== $cli ? [$cli] : null;
    }
}
