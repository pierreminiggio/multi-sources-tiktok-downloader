<?php

namespace PierreMiniggio\MultiSourcesTiktokDownloaderTest;

use Exception;
use PHPUnit\Framework\TestCase;
use PierreMiniggio\MultiSourcesTiktokDownloader\MultiSourcesTiktokDownloader;
use PierreMiniggio\TikTokDownloader\Downloader;
use PierreMiniggio\TikTokDownloader\DownloadFailedException;
use TypeError;

class MultiSourcesTiktokDownloaderTest extends TestCase
{

    private const URL = 'https://www.tiktok.com/@pierreminiggio/video/6927183021980306693';

    private string $cacheFolder;

    protected function setUp(): void
    {
        // Not created on purpose, the downloader has to create it
        $this->cacheFolder = sys_get_temp_dir() . DIRECTORY_SEPARATOR . uniqid('multi-tiktok-', true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->cacheFolder . DIRECTORY_SEPARATOR . '*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->cacheFolder)) {
            rmdir($this->cacheFolder);
        }
    }

    private function mp4(string $marker = 'a'): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom" . str_repeat($marker, 100);
    }

    /**
     * @param callable[] $sources
     */
    private function downloader(array $sources): MultiSourcesTiktokDownloader
    {
        return new MultiSourcesTiktokDownloader(new Downloader(), null, $sources, $this->cacheFolder);
    }

    private function assertNoVideoInCache(): void
    {
        self::assertSame([], glob($this->cacheFolder . DIRECTORY_SEPARATOR . '*') ?: []);
    }

    public function testUsesTheFirstSourceThatWorks(): void
    {
        $calls = [];
        $downloader = $this->downloader([
            function (string $url, string $file) use (&$calls): void {
                $calls[] = 'first';
                file_put_contents($file, $this->mp4('1'));
            },
            function (string $url, string $file) use (&$calls): void {
                $calls[] = 'second';
                file_put_contents($file, $this->mp4('2'));
            },
        ]);

        $video = $downloader->download(self::URL);

        self::assertSame($this->mp4('1'), file_get_contents($video));
        self::assertSame(['first'], $calls);
    }

    public function testGivesTheSourcesTheUrlAndTheDestinationFile(): void
    {
        $received = [];
        $downloader = $this->downloader([
            function (string $url, string $file) use (&$received): void {
                $received = [$url, $file];
                file_put_contents($file, $this->mp4());
            },
        ]);

        $video = $downloader->download(self::URL);

        self::assertSame([self::URL, $video], $received);
        self::assertStringStartsWith($this->cacheFolder, $video);
    }

    public function testMovesToTheNextSourceWhenOneFails(): void
    {
        $downloader = $this->downloader([
            function (): void {
                throw new DownloadFailedException('first failed');
            },
            function (string $url, string $file): void {
                file_put_contents($file, $this->mp4('2'));
            },
        ]);

        self::assertSame($this->mp4('2'), file_get_contents($downloader->download(self::URL)));
    }

    public function testMovesToTheNextSourceWhenOneCrashesWithAnError(): void
    {
        $downloader = $this->downloader([
            function (): void {
                throw new TypeError('Attempt to read property "token" on null');
            },
            function (string $url, string $file): void {
                file_put_contents($file, $this->mp4('2'));
            },
        ]);

        self::assertSame($this->mp4('2'), file_get_contents($downloader->download(self::URL)));
    }

    public function testAnEmptyFileLeftByASourceIsNotASuccess(): void
    {
        $downloader = $this->downloader([
            function (string $url, string $file): void {
                touch($file);
            },
            function (string $url, string $file): void {
                file_put_contents($file, $this->mp4('2'));
            },
        ]);

        self::assertSame($this->mp4('2'), file_get_contents($downloader->download(self::URL)));
    }

    public function testAnErrorPageSavedAsAVideoIsNotASuccess(): void
    {
        $downloader = $this->downloader([
            function (string $url, string $file): void {
                file_put_contents($file, '<html><body>429 Too Many Requests</body></html>');
            },
            function (string $url, string $file): void {
                file_put_contents($file, $this->mp4('2'));
            },
        ]);

        self::assertSame($this->mp4('2'), file_get_contents($downloader->download(self::URL)));
    }

    public function testFailsAndLeavesNoFileWhenNoSourceWorks(): void
    {
        $downloader = $this->downloader([
            function (): void {
                throw new DownloadFailedException('first failed');
            },
            function (string $url, string $file): void {
                touch($file);
            },
        ]);

        try {
            $downloader->download(self::URL);
            self::fail('Expected an Exception');
        } catch (Exception $e) {
            self::assertStringStartsWith('Download failed', $e->getMessage());
            self::assertStringContainsString('first failed', $e->getMessage());
        }

        $this->assertNoVideoInCache();
    }

    public function testFailsWithoutAnySource(): void
    {
        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Download failed');

        $this->downloader([])->download(self::URL);
    }

    public function testReturnsTheCachedVideoWithoutCallingTheSources(): void
    {
        $calls = 0;
        $source = function (string $url, string $file) use (&$calls): void {
            $calls++;
            file_put_contents($file, $this->mp4());
        };

        $first = $this->downloader([$source])->download(self::URL);
        $second = $this->downloader([$source])->download(self::URL);

        self::assertSame($first, $second);
        self::assertSame(1, $calls);
    }

    public function testIgnoresAnInvalidCachedFile(): void
    {
        $downloader = $this->downloader([
            function (string $url, string $file): void {
                file_put_contents($file, $this->mp4('2'));
            },
        ]);

        mkdir($this->cacheFolder);
        $cached = $this->cacheFolder . DIRECTORY_SEPARATOR
            . str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(self::URL)) . '.mp4';
        touch($cached);

        self::assertSame($this->mp4('2'), file_get_contents($downloader->download(self::URL)));
    }

    public function testSnapTikFailsCleanlyWithoutARepository(): void
    {
        // Subclass instead of reflection: invoking a protected method through ReflectionMethod fails before PHP 8.1
        $downloader = new class (new Downloader(), null, [], $this->cacheFolder) extends MultiSourcesTiktokDownloader {
            public function snapTik(string $url, string $file): void
            {
                $this->trySnapTikApp($url, $file);
            }
        };

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('No SnapTik repository configured');

        $downloader->snapTik(self::URL, $this->cacheFolder . DIRECTORY_SEPARATOR . 'x.mp4');
    }
}
