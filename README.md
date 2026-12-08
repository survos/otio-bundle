# Survos OTIO Bundle

Symfony integration that converts OTIO documents into a Remotion browser preview.
The standalone `survos/otio` package owns OTIO classes; this bundle owns playback.

```bash
composer require survos/otio-bundle
```


The bundle ships a prebuilt ESM player containing React and Remotion. Consumers
use Symfony AssetMapper, without adding a React build to their application:

```js
import {mountOtioPlayer} from '@tacman1123/otio-player';
const player = mountOtioPlayer(document.getElementById('player'), projection);
```

The player is the npm package [`@tacman1123/otio-player`](https://github.com/tacman/otio-player):
one prebuilt ES module, loaded through the importmap, so neither the app nor its deployment
needs Node. Flex registers it from the bundle's UX metadata; otherwise:

```bash
php bin/console importmap:require @tacman1123/otio-player
```

Inject `Survos\OtioBundle\Playback\RemotionProjector` and call
`project($timeline, $resolve)`. The resolver receives an ExternalReference target
and returns `id`, `url`, `kind` (image/audio/video), and optional `credit`.
The application is responsible for authorization, source metadata and URL resolution.

## Supported preview

Flat video/audio tracks, explicit clip trims, gaps, layered visuals, images,
original audio and video, optional Ken Burns motion and lower thirds. Absolute
boundaries are rounded to output frames; source trims remain separate. Video
sound is opt-in to avoid doubling a separate audio track. Nested/trimmed
compositions, effects/retiming, transitions and unsupported references fail explicitly.
The preview uses native HTML media through Remotion for browser compatibility.
MP4 export is not implemented here.

`metadata.survos` is an optional presentation profile, version 1. Timeline fields:
`fps` (default 30), `width` (1920), `height` (1080), plus optional
`fadeInSeconds` and `fadeOutSeconds` (0–10, default 0). These apply a synchronized
picture-to-black and audio-to-silence envelope across the whole composition,
including overlays and embedded video sound; seeking recomputes it from frame time. Clip fields: `layout`
(`editorial`, `lower-third`, `title`, a centred title card over the dimmed picture,
or `credits`, rolling credits: `roll`, a list of sections `{heading, groups: [{name, items: [{when, title, by}]}], lines}`, else caption sections split by a blank line, each headed by its first line), `caption`, `eyebrow`, `gain`, `embeddedAudio`, `fadeInSeconds`/`fadeOutSeconds`
(clip-relative opacity; a fade-in on an upper track overlapping the clip below is a
crossfade), and
`motion` (`fromScale`, `toScale`, `fromX`, `toX`, `fromY`, `toY`). Motion positions
are percentages; scale is 1–3. These are custom renderer hints, not standard OTIO
features that another editor must reproduce.

The player exposes play, pause, seekTo, getCurrentFrame, setMotion, setCaptions,
and unmount; it emits otio:frame, otio:play, otio:pause and otio:captions DOM events.
The control bar has a CC button that toggles the captions (also in fullscreen), and a speed menu
(0.75x to 2x).

### Changing the player

The player's source, tests and build live in the otio-player repo. Publish a new version there,
then `php bin/console importmap:update @tacman1123/otio-player` in the app.

## Rendering to MP4

`Survos\OtioBundle\Render\RemotionRenderer` (and `bin/console otio:render <playback.json>
<out.mp4>`) render a playback projection with the same composition the browser player mounts,
through the `otio-render` CLI from the same npm package. It is optional tooling for a
workstation, not a web or deployment dependency: `npm install -g @tacman1123/otio-player`
(Node 20+), or set `OTIO_RENDER` to a checkout's `render.mjs`. `unavailable()` reports what is
missing instead of failing mid-run.

- Captions are off by default (publish them as a caption track); `--captions` burns them in.
- `--scale=1.5` turns a 1280×720 composition into 1920×1080; `--still=<file.jpg>` also renders a
  thumbnail frame.
- On macOS the installed Google Chrome is used: Remotion's downloaded headless shell crashes on
  macOS 27. Override with `--browser=<path>` or `REMOTION_BROWSER`.

## Licenses

React and Remotion retain their own licenses;
review Remotion's license for your intended usage. Our original code is MIT.
