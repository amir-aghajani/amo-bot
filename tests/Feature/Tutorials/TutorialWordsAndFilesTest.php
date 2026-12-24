<?php

declare(strict_types=1);

namespace Tests\Feature\Tutorials;

use App\Core\Exceptions\ValidationException;
use App\Modules\Telegram\Api\BotApi;
use App\Modules\Tutorials\Enums\BotOnly;
use App\Modules\Tutorials\Enums\MediaKind;
use App\Modules\Tutorials\Models\TutorialGuide;
use App\Modules\Tutorials\Models\TutorialMedia;
use App\Modules\Tutorials\Services\GuideMedia;
use App\Modules\Tutorials\Services\PublishedTutorials;
use App\Modules\Tutorials\Services\Tutorials;
use App\Modules\Tutorials\Support\FileKinds;
use App\Modules\Tutorials\Support\Words;
use GuzzleHttp\Psr7\FnStream;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Slim\Psr7\Factory\ResponseFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\UploadedFile;
use Tests\DatabaseTestCase;

/**
 * What «آموزش» takes and keeps: a button's address as strict as Telegram is with one (a public host, no name or password,
 * nothing invisible), the owner told why when saving; a document that is a script or a page by its name or its first
 * bytes refused, an iOS profile not; a long name cut before its extension; a file whose copy or download fails, or runs
 * past its most, leaves nothing behind; and a media row whose guide is not there is no file to serve.
 */
final class TutorialWordsAndFilesTest extends DatabaseTestCase
{
    private const JPEG = "\xFF\xD8\xFF\xE0\x00\x10JFIF\x00";

    public function testAButtonsAddressIsRefusedForWhatTelegramRefusesWithItsCause(): void
    {
        foreach ([
            'https://play.google.com/store/apps/details?id=com.v2ray.ang' => null,
            'https://пример.рф/' => null,
            "https://example.com/\u{0622}\u{0645}\u{0648}\u{0632}\u{0634}\u{200C}\u{0647}\u{0627}" => null,
            'https://evil.com#@good.com' => null,
            "https://example.com\u{200B}/x" => 'کاراکتر نامرئی',
            "https://example.com/\u{00A0}x" => 'کاراکتر نامرئی',
            "https://exa\u{200C}mple.com/" => 'دامنه',
            ' https://a.com' => 'فاصله',
            'https://user:pass@example.com/' => 'نام کاربری یا رمز',
            'https://user@example.com/' => 'نام کاربری یا رمز',
            'http://localhost/app.apk' => 'localhost',
            'https://shop.localhost/' => 'localhost',
            'http://127.0.0.1/x' => 'IP',
            'http://127.1/' => 'IP',
            'http://[::1]/' => 'IP',
            'https://intranet/' => 'دامنه',
            'https:evil.com' => 'https://',
            'javascript://example.com/%0Aalert(1)' => 'https://',
            'tg://resolve?domain=x' => 'https://',
        ] as $url => $refused) {
            $problem = Words::webAddressProblem($url, 'آدرس');
            if ($refused === null) {
                self::assertNull($problem, $url);
            } else {
                self::assertStringContainsString($refused, (string) $problem, $url);
            }
        }

        // The owner hears it saving: an install link, a link item.
        $guide = TutorialGuide::query()->where('title', 'Happ')->orderBy('id')->firstOrFail();
        try {
            $this->service(Tutorials::class)->updateGuide($guide, ['platform_id' => $guide->platform_id, 'title' => 'Happ', 'links' => [['label' => 'A', 'url' => 'https://user:pass@example.com/']]]);
            self::fail('A link with a password was saved');
        } catch (ValidationException $e) {
            self::assertStringContainsString('نام کاربری یا رمز', $e->errors()['links'][0]);
        }
        try {
            $this->service(GuideMedia::class)->addLink($guide, ['url' => 'http://192.168.1.10/video.mp4']);
            self::fail('A link to an IP was saved');
        } catch (ValidationException $e) {
            self::assertStringContainsString('آدرس IP', $e->errors()['url'][0]);
        }
    }

    public function testAScriptOrAPageIsToldByItsNameOrItsFirstBytesAndALongNameKeepsItsExtension(): void
    {
        foreach (['a.php', 'a.PHTML', 'a.xml', 'a.xht', 'a.xsl', 'a.hta', 'a.shtm', 'a.jspx', 'a.svg', '.htaccess'] as $name) {
            self::assertTrue(FileKinds::refusedName($name), $name);
        }
        foreach (['v2rayNG.apk', 'setup.exe', 'profile.mobileconfig', 'guide.pdf', 'app.AppImage'] as $name) {
            self::assertFalse(FileKinds::refusedName($name), $name);
        }
        foreach (['<?php echo 1;', "\xEF\xBB\xBF <script>", '<!-- a note --><script>alert(1)</script>', '<body onload=alert(1)>', '<iframe src=x>',
            '<?xml version="1.0"?><html xmlns="http://www.w3.org/1999/xhtml"><script>alert(1)</script></html>',
            "<?xml version=\"1.0\"?>\n<!-- made by hand -->\n<!DOCTYPE svg><svg>"] as $head) {
            self::assertTrue(FileKinds::isMarkup($head), $head);
        }
        foreach (["<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<!DOCTYPE plist PUBLIC \"-//Apple//DTD PLIST 1.0//EN\">\n<plist version=\"1.0\">", "PK\x03\x04", 'hello', '<abc>'] as $head) {
            self::assertFalse(FileKinds::isMarkup($head), $head);
        }

        $name = FileKinds::cleanName(str_repeat('ب', 200) . '.apk');
        self::assertSame([FileKinds::NAME_MAX, '.apk'], [mb_strlen((string) $name), mb_substr((string) $name, -4)], 'cut before its extension');
    }

    public function testAnUploadWhoseCopyFailsLeavesNothingBehind(): void
    {
        $guide = TutorialGuide::query()->where('title', 'Happ')->orderBy('id')->firstOrFail();
        $bytes = self::JPEG . str_repeat('x', 4000);
        $reads = 0;
        $stream = FnStream::decorate(Utils::streamFor($bytes), ['read' => static function (int $length) use (&$reads, $bytes): string {
            if (++$reads > 1) {
                throw new \RuntimeException('The upload was cut off.');
            }

            return substr($bytes, 0, $length);
        }, 'eof' => static fn(): bool => false]);

        try {
            $this->service(GuideMedia::class)->upload($guide, new UploadedFile($stream, 'a.jpg', null, strlen($bytes)), []);
            self::fail('A file cut off was kept');
        } catch (\RuntimeException $e) {
            self::assertSame('The upload was cut off.', $e->getMessage());
        }
        self::assertSame([], $this->filesOfTheMainShop(), 'no temporary file left');
        self::assertSame(0, TutorialMedia::query()->count());
    }

    public function testADownloadPastItsMostStopsAtItsHeadersAndOneThatFailsLeavesNothing(): void
    {
        $guide = TutorialGuide::query()->where('title', 'Happ')->orderBy('id')->firstOrFail();
        $telegram = $this->telegram();
        // Telegram says no size: the download's own headers do.
        $telegram->on('getFile', static fn(): array => ['file_path' => 'documents/file_5.apk']);
        $telegram->on('file_5.apk', static fn(): Response => new Response(200, ['Content-Length' => (string) (BotApi::MAX_DOWNLOAD + 1)], 'the start of a big file'));

        $media = $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Document, 'BQAD-big', 'big.apk', botOnly: $why);
        self::assertSame([null, BotOnly::TooBig], [$media->path, $why]);
        self::assertSame([], $this->filesOfTheMainShop(), 'stopped before its body: nothing written');

        $telegram->on('file_5.apk', static fn(): Response => new Response(404, [], 'Not Found'));
        $media = $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Document, 'BQAD-gone', 'gone.apk', botOnly: $why);
        self::assertSame([null, BotOnly::NotDownloaded], [$media->path, $why]);
        self::assertSame([], $this->filesOfTheMainShop(), 'the failed download\'s file let go of');

        $telegram->on('file_5.apk', static fn(): Response => new Response(200, [], "PK\x03\x04 the-apk"));
        $media = $this->service(GuideMedia::class)->keepFromTelegram($guide, MediaKind::Document, 'BQAD-apk', 'v2rayNG.apk', botOnly: $why);
        self::assertNull($why);
        self::assertMatchesRegularExpression('~^1/[0-9a-f]{32}\.apk$~', (string) $media->path);
        self::assertSame([basename((string) $media->path)], $this->filesOfTheMainShop(), 'the file alone, in place');
    }

    public function testAMediaRowWhoseGuideIsNotThereIsNoFileToServe(): void
    {
        $guide = TutorialGuide::query()->where('title', 'Happ')->orderBy('id')->firstOrFail();
        $media = $this->service(GuideMedia::class)->addLink($guide, ['url' => 'https://example.com/v']);
        // A row restored with its keys off: its guide is gone (checked at a commit this test never makes).
        $this->db()->statement('PRAGMA defer_foreign_keys = ON');
        TutorialMedia::query()->whereKey($media->id)->update(['guide_id' => 999_999, 'kind' => MediaKind::Photo, 'path' => '1/' . str_repeat('a', 32) . '.jpg']);

        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/file');
        foreach ([true, false] as $published) {
            self::assertNull($this->service(PublishedTutorials::class)->serve($request, (new ResponseFactory())->createResponse(), $media->id, $published));
        }
    }

    /** @return list<string> Every file of the main shop's sub-folder, its temporary ones too. */
    private function filesOfTheMainShop(): array
    {
        $folder = (string) $this->app()->container()->get('tutorials.path') . '/1';

        return is_dir($folder) ? array_values(array_diff(scandir($folder) ?: [], ['.', '..'])) : [];
    }
}
