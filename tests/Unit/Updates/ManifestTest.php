<?php

declare(strict_types=1);

namespace Tests\Unit\Updates;

use App\Modules\Updates\Exceptions\UpdateRefusedException;
use App\Modules\Updates\Manifest;
use App\Modules\Updates\ReleaseKey;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use Tests\Support\FakeRelease;
use Tests\TestCase;

/**
 * A release's manifest is believed only once the key built into the shop signed its very bytes, and only as the release
 * asked for: another key's signature, a byte changed, no key at all, or a manifest of another version — or one that
 * would replace the shop's data (config.php, storage/) — is refused before anything in it is read.
 */
#[RequiresPhpExtension('sodium')]
final class ManifestTest extends TestCase
{
    private FakeRelease $release;

    private ReleaseKey $key;

    protected function setUp(): void
    {
        parent::setUp();

        $this->release = new FakeRelease();
        file_put_contents($file = $this->scratchDir() . '/release-key.pub', $this->release->keyFile());
        $this->key = new ReleaseKey($file);
    }

    /** The version being replaced swaps in the manifest's order: its own index.php answers until public/ has had its turn. */
    public function testAReleaseIsSwappedWithItsFrontControllerFirst(): void
    {
        $paths = FakeRelease::PATHS;
        sort($paths);

        self::assertSame(FakeRelease::PATHS, Manifest::inSwapOrder($paths));
        self::assertStringContainsString("'paths' => Manifest::inSwapOrder(", (string) file_get_contents(dirname(__DIR__, 3) . '/scripts/release.php'));
    }

    public function testASignedManifestIsTheReleasesWord(): void
    {
        $zip = 'the zip';
        $json = FakeRelease::manifest('0.2.0', $zip, ['php' => '8.3', 'extensions' => ['bcmath', 'pdo_mysql'], 'php_minimums' => null]);

        $manifest = Manifest::verified($json, $this->release->sign($json), $this->key, '0.2.0');

        self::assertSame(['0.2.0', 'amobot-0.2.0.zip', strlen($zip), hash('sha256', $zip), '8.3'], [$manifest->version, $manifest->file, $manifest->size, $manifest->sha256, $manifest->php]);
        self::assertSame(['bcmath', 'pdo_mysql'], $manifest->extensions);
        self::assertSame(FakeRelease::PATHS, $manifest->paths);
        self::assertSame([], $manifest->phpMinimums, 'a release made before 0.7.1 names none');

        $json = FakeRelease::manifest('0.2.0', $zip, ['php' => '8.3.36', 'php_minimums' => ['8.3' => '8.3.36', '8.4' => '8.4.27']]);
        self::assertSame(['8.3' => '8.3.36', '8.4' => '8.4.27'], Manifest::verified($json, $this->release->sign($json), $this->key, '0.2.0')->phpMinimums);
    }

    public function testOnlyTheKeysSignatureOverTheVeryBytesIsBelieved(): void
    {
        $json = FakeRelease::manifest('0.2.0', 'the zip');

        $this->assertRefused(Manifest::UNSIGNED, $json, (new FakeRelease())->sign($json), 'another key signed it: a hijacked account\'s');
        $this->assertRefused(Manifest::UNSIGNED, str_replace('8.3', '8.4', $json), $this->release->sign($json), 'a byte of it changed after it was signed');
        $this->assertRefused(Manifest::UNSIGNED, $json, 'bm90IGEgc2lnbmF0dXJl', 'no signature at all');
        $this->assertRefused(Manifest::UNSIGNED, $json, '', 'an empty one');
        $raw = (string) base64_decode($this->release->sign($json));
        $this->assertRefused(Manifest::UNSIGNED, $json, base64_encode(substr($raw, 0, -1)), 'one cut short');
        $this->assertRefused(Manifest::UNSIGNED, $json, base64_encode($raw . "\0"), 'one with a byte more');
        $this->assertRefused(Manifest::UNSIGNED, $json, base64_encode(str_repeat("\0", 64)), 'one of nothing but zeros');
        $this->assertRefused(Manifest::UNSIGNED, rtrim($json), $this->release->sign($json), 'the same words, a line break less');
        $this->assertRefused(Manifest::UNSIGNED, '', $this->release->sign($json), 'a manifest that never came');
    }

    /** A shop whose key file is missing, empty or no key trusts nothing — not even what the release's key did sign. */
    public function testWithoutAKeyNothingIsBelieved(): void
    {
        $json = FakeRelease::manifest('0.2.0', 'the zip');
        $folder = $this->scratchDir();
        foreach (['missing' => null, 'empty' => '', 'no key' => 'not base64!', 'cut short' => base64_encode(str_repeat('k', 31)), 'all zeros' => base64_encode(str_repeat("\0", 32))] as $case => $content) {
            $file = "{$folder}/{$case}.pub";
            if ($content !== null) {
                file_put_contents($file, $content);
            }
            $key = new ReleaseKey($file);

            self::assertSame($case === 'all zeros', $key->exists(), $case);
            self::assertFalse($key->signed($json, $this->release->sign($json)), $case);
            try {
                Manifest::verified($json, $this->release->sign($json), $key, '0.2.0');
                self::fail("Believed: {$case}.");
            } catch (UpdateRefusedException $e) {
                self::assertSame(Manifest::UNSIGNED, $e->getMessage(), $case);
            }
        }
    }

    public function testASignedManifestOfAnotherReleaseIsNoUpdate(): void
    {
        // 0.1.0, signed by the key long ago — offered as 0.2.0.
        $old = FakeRelease::manifest('0.1.0', 'the old zip');

        $this->assertRefused(Manifest::NOT_THIS_RELEASE, $old, $this->release->sign($old), 'its signed version is not the one asked for');
    }

    public function testASignedManifestThatWouldReplaceTheShopsOwnIsRefused(): void
    {
        $cases = [
            'config.php among its paths' => ['paths' => [...FakeRelease::PATHS, 'config.php']],
            'storage/ among them' => ['paths' => [...FakeRelease::PATHS, 'storage']],
            'a path climbing out' => ['paths' => [...FakeRelease::PATHS, '..']],
            'a path deeper than the top' => ['paths' => [...FakeRelease::PATHS, 'app/Core']],
            'an absolute one' => ['paths' => [...FakeRelease::PATHS, '/etc']],
            'another drive' => ['paths' => [...FakeRelease::PATHS, 'C:']],
            'a backslash' => ['paths' => [...FakeRelease::PATHS, 'app\\..\\..']],
            'one with a line break after it' => ['paths' => [...FakeRelease::PATHS, "docs\n"]],
            'an empty one' => ['paths' => [...FakeRelease::PATHS, '']],
            'one that is no text' => ['paths' => [...FakeRelease::PATHS, 7]],
            'the same path twice' => ['paths' => [...FakeRelease::PATHS, 'app']],
            'paths by name' => ['paths' => ['a' => 'app'] + FakeRelease::PATHS],
            'no paths at all' => ['paths' => null],
            'no version' => ['version' => null],
            'no size' => ['size' => null],
            'a size in words' => ['size' => '7'],
            'no sha256' => ['sha256' => null],
            'no PHP' => ['php' => null],
            'no extensions' => ['extensions' => null],
            'a hidden one' => ['paths' => [...FakeRelease::PATHS, '.git']],
            'no vendor/' => ['paths' => array_values(array_diff(FakeRelease::PATHS, ['vendor']))],
            'a zip of another name' => ['file' => 'amobot-0.2.0-patched.zip'],
            'a size no zip has' => ['size' => 0],
            'one bigger than a release is' => ['size' => Manifest::MAX_BYTES + 1],
            'a sha256 that is none' => ['sha256' => 'abc'],
            'a PHP that is no version' => ['php' => 'latest'],
            'PHP releases that are no list of them' => ['php_minimums' => 'all'],
            'a branch\'s release of another branch' => ['php_minimums' => ['8.3' => '8.4.1']],
            'a branch that is none' => ['php_minimums' => ['latest' => '8.3.1']],
            'an extension that is no name' => ['extensions' => ['bcmath; rm -rf /']],
        ];
        foreach ($cases as $why => $overrides) {
            $json = FakeRelease::manifest('0.2.0', 'the zip', $overrides);

            $this->assertRefused(Manifest::NOT_THIS_RELEASE, $json, $this->release->sign($json), $why);
        }
        foreach (['null', '[]', '"0.2.0"', '{"version": "0.2.0"', ''] as $json) {
            $this->assertRefused(Manifest::NOT_THIS_RELEASE, $json, $this->release->sign($json), "signed, but no manifest: {$json}");
        }
    }

    private function assertRefused(string $message, string $json, string $signature, string $why): void
    {
        try {
            Manifest::verified($json, $signature, $this->key, '0.2.0');
            self::fail("Believed: {$why}.");
        } catch (UpdateRefusedException $e) {
            self::assertSame([$message, 422], [$e->getMessage(), $e->status()], $why);
        }
    }
}
