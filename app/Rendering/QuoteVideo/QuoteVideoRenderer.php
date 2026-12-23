<?php

declare(strict_types=1);

namespace App\Rendering\QuoteVideo;

use App\Enums\ContentKind;
use App\Models\MediaAsset;
use App\Models\PostDraft;
use App\Rendering\CatalogVideo\CatalogFrameRenderer;
use App\Rendering\ImageRenderer;
use App\Rendering\Scene;
use App\Rendering\TemplateData;
use App\Rendering\VideoRenderer;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Process\Process;

/**
 * A quote's video with its card in motion (resources/quote-video): the words light up one after another over drifting
 * light, then the brand's end card fades in. A still card is read and swiped past; this one is still being written.
 *
 * It is the brand's choice (`voice.quote_video = motion`) next to the slideshow, and it takes as long as the slideshow
 * does: the card is held for its reading time and the end card for its own, so only the motion differs between the two.
 * The asset is stored as a slideshow's, so it is reused, checked and published like one.
 */
final class QuoteVideoRenderer
{
    /** `voice.quote_video`: the still card (the default, so a deploy changes nothing), or the card in motion. */
    public const STYLE_STILL = 'still';

    public const STYLE_MOTION = 'motion';

    public const FPS = 30;

    /** How much of the card's time the words take to light up; the rest is for reading the whole of it. */
    private const LIGHTING_SHARE = 0.6;

    public function __construct(
        private readonly ImageRenderer $images,
        private readonly TemplateData $data,
        private readonly CatalogFrameRenderer $frames,
        private readonly VideoRenderer $video,
    ) {}

    /**
     * Whether this render is a quote in motion. Everything else stays the slideshow: a narrated video (its slides are
     * timed to the voice), one asked to be still, an explicit template and a roundup.
     *
     * @param  list<Scene>  $scenes
     */
    public static function applies(PostDraft $draft, array $scenes, bool $voiceover, bool $motion, ?string $templateKey): bool
    {
        return $motion && ! $voiceover && $templateKey === null
            && $draft->kind !== PostDraft::KIND_DIGEST
            && ($scenes[0] ?? null)?->item?->kind === ContentKind::Quote
            && data_get($draft->brand->voice, 'quote_video') === self::STYLE_MOTION;
    }

    /**
     * @param  Scene  $card  The quote's card: its template and its item.
     * @param  MediaAsset  $still  The same card as a picture, which is the video's cover.
     * @param  MediaAsset|null  $endCard  The brand's end card, already rendered.
     */
    public function render(
        PostDraft $draft,
        Scene $card,
        MediaAsset $still,
        ?MediaAsset $endCard,
        ?string $audioPath = null,
        float $secondsPerSlide = VideoRenderer::DEFAULT_SECONDS_PER_SLIDE,
    ): MediaAsset {
        if ($card->item === null) {
            throw new RuntimeException('Video citata treba stavku.');
        }

        if ($audioPath !== null && ! is_file($audioPath)) {
            throw new RuntimeException("Zvučni zapis ne postoji: {$audioPath}");
        }

        $brand = $draft->brand;
        $timeline = $this->timeline($draft, $card, $endCard !== null, $secondsPerSlide);

        $work = storage_path('app/tmp/quote-video-'.Str::uuid());
        File::ensureDirectoryExists($work);

        try {
            $html = $this->images->html($brand, $card->templateKey, $this->data->forItem($card->item, $brand));
            $this->bundle($work, $html, $timeline, $endCard?->absolutePath());
            $summary = $this->frames->frames($work, $work.'/frames');

            $output = $work.'/video.mp4';
            $this->encode($work, $timeline['duration'], $audioPath, $output);

            $binary = file_get_contents($output);

            if ($binary === false || mb_strlen($binary, '8bit') < 1024) {
                throw new RuntimeException('ffmpeg je proizveo prazan video.');
            }

            $disk = (string) config('hub.media_disk', 'public');
            $path = sprintf('media/%s/%s/%s.mp4', $brand->slug, now()->format('Y/m'), Str::uuid());
            Storage::disk($disk)->put($path, $binary, 'public');

            return MediaAsset::query()->create([
                'brand_id' => $brand->id,
                'post_draft_id' => $draft->id,
                'template_key' => VideoRenderer::TEMPLATE_KEY,
                'params' => [
                    'style' => self::STYLE_MOTION,
                    'slides' => array_values(array_filter([$still->id, $endCard?->id])),
                    'card_seconds' => $timeline['card'],
                    'transition_seconds' => $timeline['fade'],
                    'audio' => $audioPath === null ? null : basename($audioPath),
                    'motion' => true,
                    'voiceover' => null,
                    'frames' => $summary,
                ],
                'width' => VideoRenderer::WIDTH,
                'height' => VideoRenderer::HEIGHT,
                'duration_ms' => (int) round($timeline['duration'] * 1000),
                'poster_media_asset_id' => $still->id,
                'format' => 'mp4',
                'disk' => $disk,
                'path' => $path,
                'bytes' => mb_strlen($binary, '8bit'),
                'checksum' => hash('sha256', $binary),
            ]);
        } finally {
            File::deleteDirectory($work);
        }
    }

    /**
     * When what happens, in seconds. The card is held as long as the slideshow holds it, and so is the end card.
     *
     * @return array{card: float, lit: float, endAt: float, fade: float, duration: float}
     */
    public function timeline(PostDraft $draft, Scene $card, bool $hasEndCard, float $secondsPerSlide): array
    {
        $seconds = max($secondsPerSlide, (float) ($card->readingSeconds() ?? 0.0));
        $fade = ! $hasEndCard || data_get($draft->brand->voice, 'video_style') === 'direct' ? 0.0 : VideoRenderer::DEFAULT_TRANSITION_SECONDS;
        $end = $hasEndCard ? max($secondsPerSlide, VideoRenderer::END_CARD_SECONDS) : 0.0;

        return [
            'card' => round($seconds, 3),
            'lit' => round($seconds * self::LIGHTING_SHARE, 3),
            'endAt' => round($hasEndCard ? $seconds - $fade : $seconds, 3),
            'fade' => $fade,
            'duration' => round($seconds + $end - $fade, 3),
        ];
    }

    /**
     * The folder Chromium draws the frames from: the still card's own page with the scene's script on it.
     *
     * @param  array{card: float, lit: float, endAt: float, fade: float, duration: float}  $timeline
     */
    public function bundle(string $dir, string $cardHtml, array $timeline, ?string $endCardPath): void
    {
        if ($endCardPath !== null) {
            File::copy($endCardPath, $dir.'/end.jpg');
        }

        File::copy(resource_path('quote-video/scene.js'), $dir.'/scene.js');
        File::put($dir.'/data.js', 'window.SCENE = '.json_encode([
            'fps' => self::FPS,
            'end' => $endCardPath === null ? null : 'end.jpg',
            'timeline' => $timeline,
        ], JSON_THROW_ON_ERROR).';'."\n");
        File::put($dir.'/index.html', Str::replaceLast('</body>', '<script src="data.js"></script><script src="scene.js"></script></body>', $cardHtml));
    }

    /**
     * The frames and the brand's track (or silence) as one MP4.
     */
    public function encode(string $work, float $duration, ?string $audioPath, string $output): void
    {
        $audio = $audioPath === null
            ? ['-f', 'lavfi', '-i', 'anullsrc=channel_layout=stereo:sample_rate=44100']
            // Loop a short track, cut a long one; either way the video decides the length.
            : ['-stream_loop', '-1', '-i', $audioPath];

        $graph = '[0:v]scale=in_range=full:out_range=tv:out_color_matrix=bt709,format=yuv420p[out]';

        if ($audioPath !== null) {
            $graph .= ';'.$this->video->audioFilter(1, $duration);
        }

        $process = new Process([
            'ffmpeg', '-y', '-hide_banner', '-loglevel', 'error',
            '-framerate', (string) self::FPS, '-i', $work.'/frames/%05d.jpg',
            ...$audio,
            '-filter_complex', $graph,
            '-map', '[out]', '-map', $audioPath === null ? '1:a' : '[aout]',
            '-t', sprintf('%.3f', $duration),
            '-c:v', 'libx264', '-preset', 'medium', '-crf', '21', '-pix_fmt', 'yuv420p', '-r', (string) self::FPS,
            '-c:a', 'aac', '-b:a', '128k', '-ar', '44100',
            '-shortest', '-movflags', '+faststart',
            $output,
        ], timeout: (int) config('hub.render.video_timeout', 300));
        $process->run();

        if (! $process->isSuccessful()) {
            throw new RuntimeException('ffmpeg nije uspio: '.mb_substr($process->getErrorOutput() ?: $process->getOutput(), 0, 500));
        }
    }
}
