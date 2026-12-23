<?php

declare(strict_types=1);

namespace Tests\Feature\Rendering;

use App\Actions\CreateDraft;
use App\Enums\ContentKind;
use App\Enums\DraftStatus;
use App\Enums\Platform;
use App\Models\Brand;
use App\Models\ContentItem;
use App\Models\MediaAsset;
use App\Models\PostDraft;
use App\Models\SocialAccount;
use App\Models\Source;
use App\Rendering\QuoteVideo\QuoteVideoRenderer;
use App\Rendering\ScenePlanner;
use App\Rendering\VideoRenderer;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\Process;
use Tests\TestCase;

/**
 * A quote's card in motion, without Chromium: who gets it, how long it takes, what Chromium is given and that the
 * frames it draws become a video. The frames themselves come from a stand-in for the Node script.
 */
final class QuoteMotionVideoTest extends TestCase
{
    use RefreshDatabase;

    private const VERSE = 'Jer Bog je tako ljubio svijet da je dao svoga jedinorođenog Sina da nijedan koji u njega vjeruje ne propadne, nego da ima život vječni.';

    private ?string $fakeNode = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::fake('local');
        config()->set('hub.media_disk', 'public');
        Http::fake(['*' => Http::response('', 404)]);
    }

    protected function tearDown(): void
    {
        if ($this->fakeNode !== null) {
            File::delete($this->fakeNode);
        }

        parent::tearDown();
    }

    public function test_only_a_brand_that_asks_for_it_gets_its_quote_in_motion(): void
    {
        $asking = $this->draft(['quote_video' => 'motion']);
        $scenes = app(ScenePlanner::class)->forDraft($asking);

        $this->assertTrue(QuoteVideoRenderer::applies($asking, $scenes, voiceover: false, motion: true, templateKey: null));

        // A narrated video, one asked to be still and an explicit template are the slideshow they were.
        $this->assertFalse(QuoteVideoRenderer::applies($asking, $scenes, voiceover: true, motion: true, templateKey: null));
        $this->assertFalse(QuoteVideoRenderer::applies($asking, $scenes, voiceover: false, motion: false, templateKey: null));
        $this->assertFalse(QuoteVideoRenderer::applies($asking, $scenes, voiceover: false, motion: true, templateKey: 'kinds/quote-story'));

        $other = $this->draft([], 'drugi');

        $this->assertFalse(QuoteVideoRenderer::applies($other, app(ScenePlanner::class)->forDraft($other), voiceover: false, motion: true, templateKey: null));
    }

    public function test_it_takes_as_long_as_the_slideshow_does(): void
    {
        $draft = $this->draft(['quote_video' => 'motion']);
        [$card] = app(ScenePlanner::class)->forDraft($draft);

        $timeline = app(QuoteVideoRenderer::class)->timeline($draft, $card, true, VideoRenderer::DEFAULT_SECONDS_PER_SLIDE);

        // What QuoteVideoTest measures for the same words as still slides: 9.33 s of card, 3.5 s of end card, one fade.
        $this->assertEqualsWithDelta(9.33, $timeline['card'], 0.01);
        $this->assertEqualsWithDelta(12.48, $timeline['duration'], 0.01);
        $this->assertEqualsWithDelta(8.98, $timeline['endAt'], 0.01);
        $this->assertLessThan($timeline['endAt'], $timeline['lit'], 'the words are all lit while the card is still up');
    }

    public function test_chromium_is_given_the_still_cards_page_with_the_scene_on_it(): void
    {
        $dir = storage_path('app/tmp/test-'.Str::uuid());
        File::ensureDirectoryExists($dir);
        $end = $dir.'/source-end.jpg';
        File::put($end, 'jpg');

        try {
            app(QuoteVideoRenderer::class)->bundle($dir, '<html><body><div class="quote">x</div></body></html>', ['card' => 4.0, 'lit' => 2.4, 'endAt' => 3.65, 'fade' => 0.35, 'duration' => 7.15], $end);

            $this->assertStringContainsString('<div class="quote">x</div><script src="data.js"></script><script src="scene.js"></script></body>', File::get($dir.'/index.html'));
            $this->assertStringContainsString('"fps":30,"end":"end.jpg"', File::get($dir.'/data.js'));
            $this->assertFileExists($dir.'/scene.js');
            $this->assertFileExists($dir.'/end.jpg');
        } finally {
            File::deleteDirectory($dir);
        }
    }

    public function test_the_drawn_frames_become_a_video_that_is_kept_like_a_slideshow(): void
    {
        $this->standInForChromium();

        $draft = $this->draft(['quote_video' => 'motion'], title: 'Isus zaplaka.');
        [$card] = app(ScenePlanner::class)->forDraft($draft);

        $asset = app(QuoteVideoRenderer::class)->render($draft, $card, $this->picture($draft), $this->picture($draft));

        $this->assertSame(VideoRenderer::TEMPLATE_KEY, $asset->template_key);
        $this->assertSame('motion', $asset->params['style']);
        $this->assertEqualsWithDelta(7.15, (float) $asset->durationSeconds(), 0.01);
        $this->assertSame($asset->params['slides'][0], $asset->poster_media_asset_id);
        $this->assertGreaterThan(1024, $asset->bytes);
    }

    /**
     * Writes one-colour frames where catalog-frames.mjs would write the drawn ones.
     */
    private function standInForChromium(): void
    {
        $this->fakeNode = storage_path('app/fake-node-'.Str::uuid().'.sh');
        File::put($this->fakeNode, <<<'SH'
#!/bin/sh
# $1 script, $2 bundle, $3 --out, $4 frames dir
mkdir -p "$4"
ffmpeg -loglevel error -f lavfi -i color=c=navy:s=1080x1920:r=30 -frames:v 215 -start_number 0 "$4/%05d.jpg"
echo '{"frames":215,"unique":1,"seconds":0,"duration":7.15}'
SH);
        chmod($this->fakeNode, 0755);
        config()->set('hub.render.node_binary', $this->fakeNode);
    }

    private function picture(PostDraft $draft): MediaAsset
    {
        $path = 'media/test/'.Str::uuid().'.jpg';
        Storage::disk('public')->makeDirectory('media/test');
        (new Process(['ffmpeg', '-loglevel', 'error', '-f', 'lavfi', '-i', 'color=c=gold:s=1080x1920', '-frames:v', '1', Storage::disk('public')->path($path)]))->mustRun();

        return MediaAsset::query()->create([
            'brand_id' => $draft->brand_id,
            'post_draft_id' => $draft->id,
            'template_key' => 'kinds/quote-story',
            'params' => [],
            'width' => 1080,
            'height' => 1920,
            'format' => 'jpg',
            'disk' => 'public',
            'path' => $path,
        ]);
    }

    /**
     * @param  array<string, string>  $voice
     */
    private function draft(array $voice, string $slug = 'rijec', string $title = self::VERSE): PostDraft
    {
        $brand = Brand::factory()->create(['slug' => $slug, 'site_url' => 'https://rijec.test', 'voice' => $voice]);

        $item = ContentItem::factory()->for(Source::factory()->for($brand))->for($brand)->create([
            'kind' => ContentKind::Quote,
            'title' => $title,
            'subtitle' => 'Iv 3,16',
            'facts' => [],
            'badges' => [],
            'price' => null,
            'images' => [],
            'expires_at' => '2026-12-31T23:59:59Z',
        ]);

        return app(CreateDraft::class)->execute(
            $item,
            [SocialAccount::factory()->for($brand)->create(['platform' => Platform::TikTok])],
            status: DraftStatus::PendingApproval,
            render: false,
        )->load(['brand', 'contentItems']);
    }
}
