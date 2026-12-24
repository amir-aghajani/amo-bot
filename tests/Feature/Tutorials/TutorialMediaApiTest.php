<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Modules\Bots\CurrentBot;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Exceptions\DiskFullException;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Models\TutorialPlatform;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\TutorialFiles;
use App\Modules\Tutorials\Support\Limits;
use App\Support\Validation;
use Psr\Http\Message\UploadedFileInterface;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\UploadedFile;
use Tests\HttpTestCase;

/**
 * A guide's media in the panels: files uploaded — their kind told by their bytes, held to their kind's most, an agent's
 * shop to its quota, never a script or a page — and links; captions, order, the preview with byte ranges; a file deleted
 * once its row's deletion is saved (with its guide, with its platform too); and a row whose file is gone, or names a file
 * that is no row's of its shop, shown as «فایل در دسترس نیست», never an error.
 */
final class TutorialMediaApiTest extends HttpTestCase
{
    use TutorialFolder;

    /** The first bytes of each kind, and some after them. */
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00jpeg-bytes";
    private const PNG = "\x89PNG\r\n\x1A\n\x00\x00\x00\x0DIHDRpng-bytes";
    private const GIF = 'GIF89a gif-bytes';
    private const MP4 = "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00mp4-bytes-0123456789";
    private const APK = "PK\x03\x04 an android package";

    private TutorialGuide $guide;

    protected function setUp(): void
    {
        parent::setUp();

        $this->loginAsAdmin();
        $this->guide = $this->guide('🤖 اندروید', 'v2rayNG');
    }

    public function testAFileIsKeptAsItsBytesSayAndShownWithItsPreview(): void
    {
        $photo = $this->uploaded('screen.PNG', self::PNG, ['caption' => 'صفحه <b>اول</b>']);
        self::assertSame(['photo', 'screen.PNG', 'image/png', strlen(self::PNG), true, false, null, null, 'صفحه <b>اول</b>', 1], [
            $photo['kind'], $photo['file_name'], $photo['mime'], $photo['size'], $photo['has_file'], $photo['in_telegram'], $photo['url'], $photo['label'], $photo['caption'], $photo['sort'],
        ]);
        self::assertSame(['video', 'video/mp4'], array_values(array_intersect_key($this->uploaded('how.mov', self::MP4), ['kind' => 1, 'mime' => 1])), 'an MP4 whatever its name');
        self::assertSame(['animation', 'image/gif'], array_values(array_intersect_key($this->uploaded('loop.gif', self::GIF), ['kind' => 1, 'mime' => 1])));
        $apk = $this->uploaded('v2rayNG.apk', self::APK);
        self::assertSame(['document', 'application/octet-stream', 'v2rayNG.apk'], [$apk['kind'], $apk['mime'], $apk['file_name']]);
        self::assertSame(['photo', 'image/jpeg'], array_values(array_intersect_key($this->uploaded('photo.txt', self::JPEG), ['kind' => 1, 'mime' => 1])), 'a picture whatever its name');

        // Kept under a name the shop makes, in its own sub-folder, with its kind's extension.
        $kept = TutorialMedia::query()->findOrFail($photo['id']);
        self::assertMatchesRegularExpression('~^1/[0-9a-f]{32}\.png$~', (string) $kept->path);
        self::assertMatchesRegularExpression('~^1/[0-9a-f]{32}\.apk$~', (string) TutorialMedia::query()->findOrFail($apk['id'])->path);
        self::assertSame(self::PNG, file_get_contents((string) $this->service(TutorialFiles::class)->pathOf($kept)));

        $screen = $this->decode($this->get('/api/admin/tutorials'));
        self::assertSame(['bytes' => strlen(self::PNG) + strlen(self::MP4) + strlen(self::GIF) + strlen(self::APK) + strlen(self::JPEG), 'quota' => null], $screen['usage']);
        self::assertSame(['photo', 'video', 'animation', 'document', 'photo'], array_column($screen['platforms'][0]['guides'][0]['media'], 'kind'));

        $preview = $this->get("/api/admin/tutorials/media/{$photo['id']}/file?shop=1");
        self::assertSame([200, self::PNG, 'image/png', 'private, max-age=3600', 'bytes'], [$preview->getStatusCode(), (string) $preview->getBody(), $preview->getHeaderLine('Content-Type'), $preview->getHeaderLine('Cache-Control'), $preview->getHeaderLine('Accept-Ranges')]);
        $part = $this->get("/api/admin/tutorials/media/{$this->idOf('video')}/file", ['Range' => 'bytes=4-7']);
        self::assertSame([206, 'ftyp', 'bytes 4-7/' . strlen(self::MP4)], [$part->getStatusCode(), (string) $part->getBody(), $part->getHeaderLine('Content-Range')]);
        self::assertSame(304, $this->get("/api/admin/tutorials/media/{$photo['id']}/file", ['If-None-Match' => $preview->getHeaderLine('ETag')])->getStatusCode());
        self::assertSame(416, $this->get("/api/admin/tutorials/media/{$photo['id']}/file", ['Range' => 'bytes=500-'])->getStatusCode());
        $download = $this->get("/api/admin/tutorials/media/{$apk['id']}/file");
        self::assertSame(['application/octet-stream', "attachment; filename=\"v2rayNG.apk\"; filename*=UTF-8''v2rayNG.apk", 'nosniff'], [$download->getHeaderLine('Content-Type'), $download->getHeaderLine('Content-Disposition'), $download->getHeaderLine('X-Content-Type-Options')]);

        $this->guide->forceFill(['is_active' => false])->save();
        self::assertSame(200, $this->get("/api/admin/tutorials/media/{$photo['id']}/file")->getStatusCode(), 'the panel previews a guide switched off too');
    }

    public function testAScriptOrAPageIsNeverKept(): void
    {
        foreach ([['setup.php', '<?php echo 1;'], ['index.HTML', 'hello'], ['logo.svg', '<svg/>'], ['run.sh', 'echo'], ['x.phtml', 'a'], ['.htaccess', 'Deny'], ['guide.pdf', "\xEF\xBB\xBF  <!DOCTYPE html><html>"], ['notes.txt', '<script>alert(1)</script>']] as [$name, $bytes]) {
            $this->assertRefusedUnder('file', TutorialFiles::REFUSED, $this->upload($this->mediaPath(), 'file', $name, $bytes), message: $name);
        }
        $this->assertRefusedUnder('file', TutorialFiles::EMPTY, $this->upload($this->mediaPath(), 'file', 'empty.zip', ''));
        self::assertSame(0, TutorialMedia::query()->count());
        self::assertSame([], $this->keptFiles(), 'nothing was left in the folder');

        // A name a server may read as a script's past its end, or one hidden before a harmless extension: whatever is taken,
        // the shop keeps it under a name of its own that is no script's, and hands it over as a download.
        foreach (['setup.php.', 'setup.php ', "setup.php\0.zip", 'setup.php.zip', 'setup.php;.zip', 'setup.php::$DATA', '../../public/setup.php/a.zip', 'setup'] as $name) {
            $response = $this->upload($this->mediaPath(), 'file', $name, self::APK);
            if ($response->getStatusCode() === 422) {
                $this->assertRefusedUnder('file', TutorialFiles::REFUSED, $response, message: $name);

                continue;
            }
            self::assertSame(201, $response->getStatusCode(), $name);
            $kept = TutorialMedia::query()->findOrFail($this->decode($response)['media']['id']);
            self::assertMatchesRegularExpression('~^1/[0-9a-f]{32}\.(?:zip|bin)\z~', (string) $kept->path, $name);
            self::assertStringStartsWith('attachment;', $this->get("/api/admin/tutorials/media/{$kept->id}/file")->getHeaderLine('Content-Disposition'), $name);
        }
    }

    public function testEachKindHasItsMostAndPhpsOwnLimitIsSaidClearly(): void
    {
        $this->assertRefusedUnder('file', 'حجم عکس حداکثر ۱۰ مگابایت می‌تواند باشد.', $this->upload($this->mediaPath(), 'file', 'big.jpg', self::JPEG . str_repeat('x', Limits::PHOTO_BYTES)));

        $media = $this->service(GuideMedia::class);
        foreach ([UPLOAD_ERR_INI_SIZE => 'فایل بزرگ‌تر از حد مجاز سرور است.', UPLOAD_ERR_PARTIAL => 'آپلود فایل ناتمام ماند؛ دوباره تلاش کنید.', UPLOAD_ERR_NO_FILE => TutorialFiles::NO_FILE] as $error => $words) {
            try {
                $media->upload($this->guide, $this->file('big.mp4', '', 0, $error), []);
                self::fail("PHP's error {$error} was taken");
            } catch (ValidationException $e) {
                self::assertSame(['file' => [$words]], $e->errors());
            }
        }

        // A file larger than it said is cut off at its kind's most as it is copied, and nothing is kept.
        try {
            $media->upload($this->guide, $this->file('liar.jpg', self::JPEG . str_repeat('x', Limits::PHOTO_BYTES), 100), []);
            self::fail('A file past its most was kept');
        } catch (ValidationException $e) {
            self::assertSame(['file' => ['حجم عکس حداکثر ۱۰ مگابایت می‌تواند باشد.']], $e->errors());
        }
        self::assertSame([], $this->keptFiles());
        $this->assertRefusedUnder('file', TutorialFiles::NO_FILE, $this->unchecked()->upload($this->mediaPath(), 'other', 'a.jpg', self::JPEG));
    }

    public function testAnAgentsShopKeepsNoMoreThanItsQuota(): void
    {
        $bot = $this->agentBot();
        $guide = CurrentBot::run($bot, function (): TutorialGuide {
            $platform = TutorialPlatform::query()->create(['name' => '🤖 اندروید', 'kind' => 'android']);
            $guide = TutorialGuide::query()->create(['platform_id' => $platform->id, 'title' => 'v2rayNG']);
            // Its other files take all but 10 bytes of it (as its row says; a file is there).
            TutorialMedia::query()->create(['guide_id' => $guide->id, 'kind' => MediaKind::Video, 'path' => $this->standIn('mp4'), 'size' => Limits::AGENT_QUOTA - 10]);

            return $guide;
        });
        $this->loginAsAgent($bot);

        $this->assertRefusedUnder('file', TutorialFiles::overQuotaMessage(), $this->upload("/api/agent/tutorials/guides/{$guide->id}/media", 'file', 'a.gif', self::GIF));
        self::assertSame(201, $this->upload("/api/agent/tutorials/guides/{$guide->id}/media", 'file', 'a.gif', 'GIF89a')->getStatusCode(), 'one that fits');
        self::assertSame(['bytes' => Limits::AGENT_QUOTA - 4, 'quota' => Limits::AGENT_QUOTA], $this->decode($this->get('/api/agent/tutorials'))['usage']);
        self::assertSame(404, $this->upload("/api/agent/tutorials/guides/{$this->guide->id}/media", 'file', 'a.gif', self::GIF)->getStatusCode(), 'the main shop\'s guide is no guide of theirs');
    }

    public function testALinkIsAnAddressWithItsButtonsLabel(): void
    {
        $added = $this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => 'https://www.aparat.com/v/abc', 'caption' => 'ویدیوی آموزش']);
        self::assertSame(201, $added->getStatusCode(), (string) $added->getBody());
        $link = $this->decode($added)['media'];
        self::assertSame(['link', 'https://www.aparat.com/v/abc', GuideMedia::LINK_LABEL, null, null, null, false, false], [$link['kind'], $link['url'], $link['label'], $link['file_name'], $link['mime'], $link['size'], $link['has_file'], $link['in_telegram']]);

        $this->assertRefusedUnder('url', 'آدرس لینک باید یک آدرس کامل باشد که با https:// یا http:// شروع می‌شود.', $this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => 'tg://resolve?domain=x']));
        $this->assertRefusedUnder('url', 'آدرس لینک را وارد کنید؛ مثلا آدرس ویدیو در یوتیوب یا آپارات.', $this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => '']));
        $this->assertRefusedUnder('label', Validation::tooLong('نام دکمه', 64), $this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => 'https://a.example', 'label' => str_repeat('ب', 65)]));
        $this->assertRefusedUnder('caption', Validation::tooLong('توضیح', 1024), $this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => 'https://a.example', 'caption' => str_repeat('ت', 1025)]));
        $this->assertRefusedUnder('kind', 'رسانه را به صورت فایل بفرستید، یا یک لینک با kind برابر link.', $this->unchecked()->postJson($this->mediaPath(), ['kind' => 'photo', 'url' => 'https://a.example']));

        $changed = $this->decode($this->putJson("/api/admin/tutorials/media/{$link['id']}", ['label' => '▶️ دیدن', 'url' => 'https://youtu.be/xyz']))['media'];
        self::assertSame(['▶️ دیدن', 'https://youtu.be/xyz', 'ویدیوی آموزش'], [$changed['label'], $changed['url'], $changed['caption']], 'a field left out stays');
        self::assertSame([GuideMedia::LINK_LABEL, null], array_values(array_intersect_key($this->decode($this->putJson("/api/admin/tutorials/media/{$link['id']}", ['label' => null, 'caption' => null]))['media'], ['label' => 1, 'caption' => 1])));
        self::assertSame(404, $this->get("/api/admin/tutorials/media/{$link['id']}/file")->getStatusCode(), 'a link has no file');

        $photo = $this->uploaded('a.jpg', self::JPEG);
        $this->assertRefusedUnder('url', GuideMedia::NOT_FOR_A_FILE, $this->putJson("/api/admin/tutorials/media/{$photo['id']}", ['url' => 'https://a.example']));
        self::assertSame('توضیح تازه', $this->decode($this->putJson("/api/admin/tutorials/media/{$photo['id']}", ['caption' => 'توضیح تازه', 'label' => null]))['media']['caption']);
    }

    public function testAGuideHoldsTenItemsInItsOwnOrder(): void
    {
        $ids = [];
        foreach (range(1, Limits::MEDIA) as $n) {
            $ids[] = $this->decode($this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => "https://a.example/{$n}"]))['media']['id'];
        }
        $this->assertRefusedUnder('status', 'هر آموزش حداکثر ۱۰ رسانه دارد؛ یکی را حذف کنید تا جا باز شود.', $this->postJson($this->mediaPath(), ['kind' => 'link', 'url' => 'https://a.example/11']));
        $this->assertRefusedUnder('status', 'هر آموزش حداکثر ۱۰ رسانه دارد؛ یکی را حذف کنید تا جا باز شود.', $this->upload($this->mediaPath(), 'file', 'a.jpg', self::JPEG));
        self::assertSame([], $this->keptFiles(), 'refused before a byte was kept');

        $other = $this->guide('🤖 اندروید', 'Happ');
        $theirs = $this->decode($this->postJson("/api/admin/tutorials/guides/{$other->id}/media", ['kind' => 'link', 'url' => 'https://b.example']))['media']['id'];
        $guide = $this->decode($this->postJson("/api/admin/tutorials/guides/{$this->guide->id}/media/reorder", ['ids' => [$ids[9], $theirs, $ids[0]]]))['guide'];
        self::assertSame([$ids[9], $ids[0], ...array_slice($ids, 1, 8)], array_column($guide['media'], 'id'), 'another guide\'s item is passed over');
        self::assertSame(1, TutorialMedia::query()->findOrFail($theirs)->sort, 'and keeps its own place');
    }

    public function testAFileGoesOnceItsRowIsDeletedWithItsGuideAndWithItsPlatform(): void
    {
        $files = $this->service(TutorialFiles::class);
        $photo = TutorialMedia::query()->findOrFail($this->uploaded('a.jpg', self::JPEG)['id']);
        $path = (string) $files->pathOf($photo);
        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/media/{$photo->id}")->getStatusCode());
        self::assertFileDoesNotExist($path);

        $video = TutorialMedia::query()->findOrFail($this->uploaded('a.mp4', self::MP4)['id']);
        $other = $this->guide('🤖 اندروید', 'Happ');
        $kept = TutorialMedia::query()->findOrFail($this->decode($this->upload("/api/admin/tutorials/guides/{$other->id}/media", 'file', 'b.gif', self::GIF))['media']['id']);
        $paths = [(string) $files->pathOf($video), (string) $files->pathOf($kept)];
        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/guides/{$this->guide->id}")->getStatusCode());
        self::assertFileDoesNotExist($paths[0]);
        self::assertFileExists($paths[1], 'another guide\'s stays');

        $platform = $other->platform_id;
        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/platforms/{$platform}")->getStatusCode());
        self::assertFileDoesNotExist($paths[1]);
        self::assertSame(0, TutorialMedia::query()->count());
    }

    /**
     * A phone's photo carries where it was taken (EXIF GPS): the shop keeps it written again, its pixels alone and turned
     * upright, so the public address under the store key serves no location — even one GD cannot read has its metadata cut
     * out. A GIF and a video keep their bytes.
     */
    public function testAPicturesLocationIsNeitherKeptNorServed(): void
    {
        $this->telegram();
        $website = $this->website();
        $image = imagecreatetruecolor(40, 20);
        self::assertNotFalse($image);
        ob_start();
        imagejpeg($image, null, 90);
        $jpeg = (string) ob_get_clean();
        $tiff = "MM\x00\x2A\x00\x00\x00\x08\x00\x01\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00\x00\x00\x00\x00" . 'GPSLatitude=35.6892N GPSLongitude=51.3890E';
        $phone = substr($jpeg, 0, 2) . "\xFF\xE1" . pack('n', 8 + strlen($tiff)) . "Exif\x00\x00" . $tiff . substr($jpeg, 2);

        $photo = $this->uploaded('IMG_2026.jpg', $phone);
        $served = $this->get($this->storeApi($website, "/tutorial/media/{$photo['id']}"));
        $body = (string) $served->getBody();
        self::assertSame([200, 'public, max-age=3600'], [$served->getStatusCode(), $served->getHeaderLine('Cache-Control')]);
        self::assertStringNotContainsString('GPSLatitude', $body, 'no location for anyone with the store key');
        self::assertSame([20, 40, 'image/jpeg'], [...array_slice((array) getimagesizefromstring($body), 0, 2), $photo['mime']], 'a JPEG still, turned upright');
        self::assertSame(strlen($body), $photo['size'], 'its size what is kept');

        // GD reads no picture of it: its EXIF cut out all the same.
        $exif = "Exif\x00\x00MM\x00\x2A GPSLatitude=35.6892N GPSLongitude=51.3890E Make=Samsung";
        $odd = "\xFF\xD8\xFF\xE1" . pack('n', strlen($exif) + 2) . $exif . "\xFF\xDB the-pixels \xFF\xD9";
        $broken = $this->uploaded('IMG_2027.jpg', $odd);
        self::assertSame("\xFF\xD8\xFF\xDB the-pixels \xFF\xD9", (string) $this->get($this->storeApi($website, "/tutorial/media/{$broken['id']}"))->getBody());

        self::assertSame(self::GIF, (string) $this->get($this->storeApi($website, '/tutorial/media/' . $this->uploaded('loop.gif', self::GIF)['id']))->getBody(), 'a GIF as it came');
        self::assertSame(self::MP4, (string) $this->get($this->storeApi($website, '/tutorial/media/' . $this->uploaded('how.mp4', self::MP4)['id']))->getBody(), 'a video as it came');
    }

    /**
     * While the host's disk is nearly full no file is taken — a 503, as an uploaded receipt's picture is refused then (the
     * request is fine, the host cannot take it now) —, and nothing is left on the disk.
     */
    public function testAFullDiskTakesNoFile(): void
    {
        $files = new TutorialFiles($this->tutorialsFolder(), $this->service(\App\Modules\Telegram\Api\BotApi::class), $this->service(\Psr\Log\LoggerInterface::class), room: PHP_INT_MAX);

        try {
            $files->upload($this->file('how.mp4', self::MP4, strlen(self::MP4)));
            self::fail('A file was taken on a full disk');
        } catch (DiskFullException $e) {
            self::assertSame([503, 'فضای ذخیره سرور پر شده و فعلا فایلی پذیرفته نمی‌شود؛ کمی بعد دوباره امتحان کنید.', []], [$e->status(), $e->getMessage(), $e->errors()]);
        }
        self::assertSame([], $this->keptFiles());
    }

    public function testARowWhoseFileIsGoneIsShownAsSuchNeverAnError(): void
    {
        $files = $this->service(TutorialFiles::class);
        $photo = TutorialMedia::query()->findOrFail($this->uploaded('a.jpg', self::JPEG)['id']);
        unlink((string) $files->pathOf($photo));
        // Rows a restore brought back: a file gone, another shop's file.
        $theirs = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Photo, 'path' => '7/' . str_repeat('b', 32) . '.jpg', 'mime' => 'image/jpeg', 'size' => 5]);
        @mkdir($this->tutorialsFolder() . '/7', 0o777, true);
        file_put_contents($this->tutorialsFolder() . '/7/' . str_repeat('b', 32) . '.jpg', self::JPEG);

        $media = $this->decode($this->get('/api/admin/tutorials'))['platforms'][0]['guides'][0]['media'];
        self::assertSame([false, false], array_column($media, 'has_file'));
        foreach ([$photo->id, $theirs->id] as $id) {
            self::assertSame(404, $this->get("/api/admin/tutorials/media/{$id}/file")->getStatusCode());
        }
        self::assertSame(204, $this->deleteJson("/api/admin/tutorials/media/{$theirs->id}")->getStatusCode());
        self::assertFileExists($this->tutorialsFolder() . '/7/' . str_repeat('b', 32) . '.jpg', 'another shop\'s file is never deleted through a row of this one');
    }

    /**
     * A row whose path leads out of its shop's folder — the file it leads to being there — names no file: not shown, not
     * served to the panel nor to a customer, and never deleted with its row.
     */
    public function testAPathThatLeadsOutOfTheShopsFolderNamesNoFile(): void
    {
        $this->telegram();
        $website = $this->website();
        // The folder of the shop's own is there, so every «..» of a path has somewhere to climb from.
        $this->uploaded('a.jpg', self::JPEG);
        $name = str_repeat('c', 32) . '.jpg';
        $secrets = [dirname($this->tutorialsFolder()) . "/{$name}", $this->tutorialsFolder() . "/{$name}", $this->tutorialsFolder() . '/1/notes.jpg'];
        foreach ($secrets as $secret) {
            file_put_contents($secret, 'not the guides\'');
        }
        try {
            foreach ([
                "1/../../{$name}", "1/../{$name}", "../{$name}", "/{$name}", $name, "1/..\\..\\{$name}", "1\\..\\{$name}", "1/./{$name}",
                $secrets[0], 'file://' . $secrets[0], '1/notes.jpg', "1/%2e%2e/{$name}",
            ] as $path) {
                $row = TutorialMedia::query()->create(['guide_id' => $this->guide->id, 'kind' => MediaKind::Photo, 'path' => $path, 'mime' => 'image/jpeg', 'size' => 5]);

                self::assertNull($this->service(TutorialFiles::class)->pathOf($row), $path);
                self::assertSame(404, $this->get("/api/admin/tutorials/media/{$row->id}/file")->getStatusCode(), $path);
                self::assertSame(404, $this->get($this->storeApi($website, "/tutorial/media/{$row->id}"))->getStatusCode(), $path);
                self::assertSame(204, $this->deleteJson("/api/admin/tutorials/media/{$row->id}")->getStatusCode(), $path);
                foreach ($secrets as $secret) {
                    self::assertFileExists($secret, "{$path}: never deleted with its row");
                }
            }
        } finally {
            array_map(unlink(...), array_filter($secrets, is_file(...)));
        }
    }

    /** What a row says of its file's type is held to its kind: anything else is a download, never a page of the shop's address. */
    public function testATypeItsKindHasNotIsServedAsADownload(): void
    {
        $this->telegram();
        $website = $this->website();
        foreach (['text/html', 'image/svg+xml', 'application/javascript', 'video/mp4', 'image/jpeg; charset=utf-7', 'IMAGE/HTML', ''] as $mime) {
            $photo = $this->uploaded('a.jpg', self::JPEG);
            TutorialMedia::query()->whereKey($photo['id'])->update(['mime' => $mime]);

            foreach (["/api/admin/tutorials/media/{$photo['id']}/file", $this->storeApi($website, "/tutorial/media/{$photo['id']}")] as $address) {
                $served = $this->get($address);
                self::assertSame([200, 'application/octet-stream', 'nosniff'], [$served->getStatusCode(), $served->getHeaderLine('Content-Type'), $served->getHeaderLine('X-Content-Type-Options')], "«{$mime}» at {$address}");
                self::assertStringStartsWith('attachment;', $served->getHeaderLine('Content-Disposition'), $mime);
                self::assertStringContainsString('sandbox', $served->getHeaderLine('Content-Security-Policy'), $mime);
            }
            $this->deleteJson("/api/admin/tutorials/media/{$photo['id']}");
        }
    }

    /**
     * Upload a file to the guide; its media item.
     *
     * @param array<string, string> $fields
     * @return array<string, mixed>
     */
    private function uploaded(string $name, string $bytes, array $fields = []): array
    {
        $response = $this->upload($this->mediaPath(), 'file', $name, $bytes, $fields);
        self::assertSame(201, $response->getStatusCode(), (string) $response->getBody());

        return $this->decode($response)['media'];
    }

    private function idOf(string $kind): int
    {
        return (int) TutorialMedia::query()->where('kind', $kind)->value('id');
    }

    private function mediaPath(): string
    {
        return "/api/admin/tutorials/guides/{$this->guide->id}/media";
    }

    private function file(string $name, string $bytes, int $size, int $error = UPLOAD_ERR_OK): UploadedFileInterface
    {
        return new UploadedFile((new StreamFactory())->createStream($bytes), $name, null, $size, $error);
    }

    private function guide(string $platform, string $title): TutorialGuide
    {
        return TutorialGuide::query()->where('platform_id', TutorialPlatform::query()->where('name', $platform)->value('id'))->where('title', $title)->firstOrFail();
    }
}
