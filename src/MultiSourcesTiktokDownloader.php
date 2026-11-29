<?php

namespace PierreMiniggio\MultiSourcesTiktokDownloader;

use Exception;
use PierreMiniggio\AreFilesTheSame\AreFilesTheSame;
use PierreMiniggio\GithubActionRunStarterAndArtifactDownloader\GithubActionRunStarterAndArtifactDownloader;
use PierreMiniggio\GithubActionRunStarterAndArtifactDownloader\GithubActionRunStarterAndArtifactDownloaderFactory;
use PierreMiniggio\TikTokDownloader\Downloader;
use Throwable;

class MultiSourcesTiktokDownloader
{

    private string $cacheFolder;
    private GithubActionRunStarterAndArtifactDownloader $githubActionRunStarterAndArtifactDownloader;
    private ?Repository $snapTikApiRepo;

    /** @var callable[] Sources to try in order, each one is called with the TikTok url and the file to write the video to */
    private array $sources;

    /**
     * @param callable[]|null $sources Defaults to tikwm, then godownloader.com, then SnapTik
     */
    public function __construct(
        private Downloader $bashDownloader,
        ?Repository $snapTikApiRepo = null,
        ?array $sources = null,
        ?string $cacheFolder = null
    )
    {
        $this->cacheFolder = rtrim(
            $cacheFolder ?? __DIR__ . DIRECTORY_SEPARATOR . '..' . DIRECTORY_SEPARATOR . 'cache',
            '/\\'
        ) . DIRECTORY_SEPARATOR;
        $this->githubActionRunStarterAndArtifactDownloader = (new GithubActionRunStarterAndArtifactDownloaderFactory())->make();
        $this->snapTikApiRepo = $snapTikApiRepo;
        $this->sources = $sources ?? [
            'tikwm' => fn (string $url, string $file) => $this->bashDownloader->downloadWithoutWatermark($url, $file),
            'godownloader' => fn (string $url, string $file) => $this->tryGoDownloaderDotCom($url, $file, 3),
            'snaptik' => fn (string $url, string $file) => $this->trySnapTikApp($url, $file),
        ];
    }

    /**
     * @throws Exception
     */
    public function download(string $tikTokUrl): string
    {
        $cacheFolder = $this->cacheFolder;

        if (! is_dir($cacheFolder)) {
            mkdir($cacheFolder, 0777, true);
        }

        $videoFile = $cacheFolder . str_replace(['+','/','='], ['-','_',''], base64_encode($tikTokUrl)) . '.mp4';

        if (file_exists($videoFile)) {
            if ($this->isUsableVideo($videoFile)) {
                return $videoFile;
            }

            unlink($videoFile);
        }

        $errors = [];

        foreach ($this->sources as $name => $source) {
            $label = is_string($name) ? $name : 'source ' . $name;

            try {
                $source($tikTokUrl, $videoFile);
            } catch (Throwable $e) {
                $errors[] = $label . ': ' . $e->getMessage();
            }

            if ($this->isUsableVideo($videoFile)) {
                return $videoFile;
            }

            if (file_exists($videoFile)) {
                // An empty file, an error page... A source must never leave that behind
                unlink($videoFile);
                $errors[] = $label . ': not a video';
            }
        }

        throw new Exception('Download failed' . ($errors ? ': ' . implode(' | ', $errors) : ''));
    }

    /**
     * Only checks that the file starts like an MP4 (an "ftyp" or similar box after the size),
     * which is enough to tell videos from empty files and HTML error pages.
     */
    private function isUsableVideo(string $file): bool
    {
        if (! is_file($file) || filesize($file) < 12) {
            return false;
        }

        $header = (string) file_get_contents($file, false, null, 0, 12);

        return in_array(substr($header, 4, 4), ['ftyp', 'moov', 'mdat', 'free', 'wide', 'skip'], true);
    }

    public static function buildSelf(?Repository $snapTikApiRepo = null): self
    {
        return new self(new Downloader(), $snapTikApiRepo);
    }

    /**
     * @throws Exception
     */
    protected function tryGoDownloaderDotCom(string $videoToPostUrl, string $videoFile, int $tries = 1): void
    {
        $tries = $tries - 1;

        $videoInfoCurl = curl_init(
            'https://godownloader.com/api/tiktok-no-watermark-free?url=' . $videoToPostUrl . '&key=godownloader.com'
        );

        curl_setopt_array($videoInfoCurl, [
            CURLOPT_RETURNTRANSFER => 1
        ]);

        $videoInfoCurlResponse = curl_exec($videoInfoCurl);
        curl_close($videoInfoCurl);

        if (empty($videoInfoCurlResponse)) {
            throw new Exception('Empty response');
        }

        $videoInfoCurlJsonResponse = json_decode($videoInfoCurlResponse, true);

        if (empty($videoInfoCurlJsonResponse)) {
            throw new Exception('Empty JSON response');
        }

        if (empty($videoInfoCurlJsonResponse['video_no_watermark'])) {
            throw new Exception('Missing video_no_watermark url');
        }

        $videoNoWatermarkUrl = $videoInfoCurlJsonResponse['video_no_watermark'];

        $fp = fopen($videoFile, 'w+');
        $ch = curl_init($videoNoWatermarkUrl);
        curl_setopt($ch, CURLOPT_TIMEOUT, 50);
        curl_setopt($ch, CURLOPT_FILE, $fp);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_exec($ch);
        curl_close($ch);
        fclose($fp);

        $adFolder = __DIR__ . DIRECTORY_SEPARATOR;

        if (
            AreFilesTheSame::areFilesTheSame($videoFile, $adFolder . 'pub.mp4')
            || AreFilesTheSame::areFilesTheSame($videoFile, $adFolder . 'pub2.mp4')
        ) {
            unlink($videoFile);

            if ($tries === 0) {
                throw new Exception('Downloaded file is an ad');
            }

            $this->tryGoDownloaderDotCom($videoToPostUrl, $videoFile, $tries);
        }
    }

    /**
     * @throws Exception
     */
    protected function trySnapTikApp(string $videoToPostUrl, string $videoFile): void
    {
        if ($this->snapTikApiRepo === null) {
            throw new Exception('No SnapTik repository configured');
        }

        // Try downloading the file directly
        $artifacts = $this->githubActionRunStarterAndArtifactDownloader->runActionAndGetArtifacts(
            $this->snapTikApiRepo->token,
            $this->snapTikApiRepo->owner,
            $this->snapTikApiRepo->repo,
            'get-video-file.yml',
            refreshTime: 65,
            inputs: ['link' => $videoToPostUrl],
            deleteAfterDownloading: true
        );

        if (! $artifacts) {
            // throw new Exception('No artifact');
            goto tryFileLink;
        }

        $artifact = $artifacts[0];

        if (! file_exists($artifact)) {
            //throw new Exception('Artifact missing');
            goto tryFileLink;
        }

        rename($artifact, $videoFile);
        goto checkFile;

        tryFileLink:

        // Try getting file link and downloading the file
        $artifacts = $this->githubActionRunStarterAndArtifactDownloader->runActionAndGetArtifacts(
            $this->snapTikApiRepo->token,
            $this->snapTikApiRepo->owner,
            $this->snapTikApiRepo->repo,
            'get-link.yml',
            refreshTime: 50,
            inputs: ['link' => $videoToPostUrl],
            deleteAfterDownloading: true
        );

        if (! $artifacts) {
            throw new Exception('No artifact');
        }

        $artifact = $artifacts[0];

        if (! file_exists($artifact)) {
            throw new Exception('Artifact missing');
        }

        $downloadLink = trim(file_get_contents($artifact));
        unlink($artifact);

        if (! str_starts_with($downloadLink, 'https://tikcdn.net')) {
            throw new Exception('Bad download link');
        }

        $downloadFile = function (string $videoFile, string $downloadLink): void {
            $fp = fopen($videoFile, 'w+');
            $ch = curl_init($downloadLink);
            curl_setopt($ch, CURLOPT_TIMEOUT, 300);
            curl_setopt($ch, CURLOPT_FILE, $fp);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
            curl_exec($ch);
            curl_close($ch);
            fclose($fp);
        };

        $downloadFile($videoFile, $downloadLink);

        if (! file_exists($videoFile)) {
            // Try again
            $downloadFile($videoFile, $downloadLink);
        }

        if (! file_exists($videoFile)) {
            throw new Exception('Download failed');
        }

        checkFile:

        $videoFolder = __DIR__ . DIRECTORY_SEPARATOR;

        if (AreFilesTheSame::areFilesTheSame($videoFile, $videoFolder . 'vide.mp4')) {
            unlink($videoFile);
            throw new Exception('Downloaded file is empty');
        }
    }
}
