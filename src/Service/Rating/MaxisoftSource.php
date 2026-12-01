<?php
declare(strict_types=1);

namespace App\Service\Rating;

use App\Model\Entity\Matchday;
use Cake\Console\ConsoleIo;
use Cake\Http\Client;
use Cake\Log\Log;
use InvalidArgumentException;
use LogicException;
use RuntimeException;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;

class MaxisoftSource implements RatingSourceInterface
{
    public ?ConsoleIo $io = null;
    private const DOWNLOAD_URL = 'https://maxigames.maxisoft.it/downloads.php';

    #[\Override]
    public function setIo(?ConsoleIo $io): void
    {
        $this->io = $io;
    }

    #[\Override]
    /**
     * @return null|string
     *
     * @psalm-return non-falsy-string|null
     */
    public function getRatings(Matchday $matchday, int $offsetGazzetta = 0, bool $forceDownload = false): ?string
    {
        $year = $matchday->season->year;
        $folder = RATINGS_CSV . $year . DS;
        $number = str_pad((string) $matchday->number, 2, '0', STR_PAD_LEFT);
        $pathCsv = "{$folder}Matchday{$number}.csv";

        $filesystem = new Filesystem();

        if ($filesystem->exists($pathCsv) && filesize($pathCsv) > 0 && !$forceDownload) {
            $this->io?->out('File already exists. Download not required.');
            return $pathCsv;
        }

        $mxmFilePath = $this->downloadMxmFile($matchday->number + $offsetGazzetta, $matchday->season->year);
        if ($mxmFilePath !== null) {
            $decryptedContent = $this->decryptMXMFile($matchday, $mxmFilePath);
            $filesystem->remove($mxmFilePath);

            if ($decryptedContent !== null && strlen($decryptedContent) > 42000) {
                $this->writeCsvRatings($decryptedContent, $pathCsv);
                return $pathCsv;
            }
        }

        return null;
    }

    /**
     * Downloads the ratings file and returns the path to the un-decrypted file.
     *
     * @param int $matchday The matchday number.
     *
     * @return null|string The path to the downloaded .mxm file or null on error.
     *
     * @psalm-return non-falsy-string|null
     */
    public function downloadMxmFile(int $matchday, int $seasonYear): string|null
    {
        $filesystem = new Filesystem();
        $tempPath = TMP . $seasonYear . DS;
        $file = $tempPath . str_pad((string) $matchday, 2, '0', STR_PAD_LEFT) . '.mxm';
        if ($filesystem->exists($file)) {
            return $file;
        }
        $this->io?->out('Searching for ratings on maxigames.maxisoft.it');
        $http = new Client([
            'ssl_verify_peer' => false,
            'headers' => [
                'Connection' => 'keep-alive',
                'Accept' => '*/*',
                'Accept-Encoding' => 'gzip, deflate',
                'Cache-Control' => 'no-cache',
            ],
        ]);
        $response = $http->get(self::DOWNLOAD_URL);

        if (!$response->isOk()) {
            $this->io?->err('Error: Could not connect to maxigames.maxisoft.it');

            return null;
        }

        $crawler = new Crawler($response->getStringBody());
        $tr = $crawler->filter(".container .col-sm-9 tr:contains('Giornata {$matchday}')");

        if ($tr->count() === 0) {
            $this->io?->err('Error: Ratings not found for the specified matchday.');

            return null;
        }

        $this->io?->out('Ratings found for the matchday.');

        try {
            $link = $tr->selectLink('DOWNLOAD');
            if ($link->count()) {
                $url = $link->link()->getUri();
            } else {
                $button = $tr->selectButton('DOWNLOAD');

                /** @var array<string> $matches */
                $matches = sscanf($button->attr('onclick') ?? '', "window.open('%[^']");
                $url = $matches[0] ?? null;
            }

            if ($url === null) {
                $this->io?->err('Error: Could not find download link or button.');

                return null;
            }

            $this->io?->verbose('Downloading ' . $url);
            $response = $http->get($url);

            if (!$response->isOk()) {
                $this->io?->err('Error: File download failed.');

                return null;
            }

            $downloadUrl = $this->getDropboxUrl($response->getStringBody(), $url);

            if ($downloadUrl !== null) {
                if (!$filesystem->exists($tempPath)) {
                    $filesystem->mkdir($tempPath);
                }

                try {
                    $contentResponse = $http->get($downloadUrl);
                    if ($contentResponse->isOk()) {
                        $filesystem->dumpFile($file, $contentResponse->getStringBody());
                        $this->io?->verbose('File downloaded and saved to ' . $file);

                        return $file;
                    }
                } catch (IOException $e) {
                    $this->io?->err('Error saving file: ' . $e->getMessage());
                }
            }

            $this->io?->err('Could not get a direct download link from Dropbox.');

            return null;
        } catch (RuntimeException | InvalidArgumentException | LogicException $e) {
            Log::error('Error parsing download link: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * Gets the direct download URL from a Dropbox page.
     *
     * @param string $dropboxPage The HTML body of the Dropbox page.
     * @param string $url The original URL of the Dropbox page.
     * @return string|null The direct download URL.
     */
    private function getDropboxUrl(string $dropboxPage, string $url): ?string
    {
        $crawler = new Crawler($dropboxPage);
        try {
            $button = $crawler->filter('#default_content_download_button');
            if ($button->count()) {
                return $button->attr('href');
            }
        } catch (RuntimeException | InvalidArgumentException | LogicException $e) {
            Log::error('Error parsing download link: ' . $e->getMessage());
        }

        return str_replace('www.dropbox', 'dl.dropboxusercontent', $url);
    }

    /**
     * Decrypts a .mxm file.
     *
     * @param \App\Model\Entity\Matchday $matchday The matchday.
     * @param string $path The path to the file to decrypt.
     *
     * @return null|string The decrypted content.
     *
     * @psalm-return non-empty-string|null
     */
    private function decryptMXMFile(Matchday $matchday, string $path): string|null
    {
        $decryptKey = $matchday->season->key_gazzetta;
        if ($decryptKey === null) {
            $this->io?->err('Decoding key not available.');

            return null;
        }

        $content = file_get_contents($path);
        if ($content === false || empty($content)) {
            $this->io?->err('Could not read file content.');

            return null;
        }

        $this->io?->out('Starting file decoding.');
        $explodeXor = explode('-', $decryptKey);
        $body = '';
        $contentLength = strlen($content);
        $keyLength = count($explodeXor);

        for ($i = 0; $i < $contentLength; $i++) {
            $xor = (int) hexdec($explodeXor[$i % $keyLength]);
            $body .= chr(ord($content[$i]) ^ $xor);
        }

        return $body;
    }

    /**
     * Writes decrypted ratings into a CSV file.
     *
     * @param string $content The decrypted content.
     * @param string $path The path to the CSV file to write.
     * @return void
     */
    private function writeCsvRatings(string $content, string $path): void
    {
        $filesystem = new Filesystem();
        $lines = explode("\n", trim($content));
        $outputLines = [];

        foreach ($lines as $line) {
            $pieces = explode('|', $line);
            if (isset($pieces[4]) && $pieces[4] != '0') {
                $outputLines[] = implode(';', $pieces);
            }
        }

        $output = implode("\n", $outputLines);
        $filesystem->dumpFile($path, $output);
        $this->io?->out('CSV file created at ' . $path);
    }
}