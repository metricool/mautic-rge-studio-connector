<?php

declare(strict_types=1);

namespace MauticPlugin\RgeStudioConnectorBundle\Import;

use Mautic\CoreBundle\Helper\PathsHelper;
use MauticPlugin\RgeStudioConnectorBundle\Settings\ConnectorSettings;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ImageImporter
{
    /**
     * Build the importer.
     *
     * @param HttpClientInterface $httpClient Client that rejects private network addresses
     * @param PathsHelper         $paths      Mautic paths
     * @param ConnectorSettings   $settings   Plugin settings
     * @param ImageFiles          $files      File operations of the image folder
     */
    public function __construct(
        private HttpClientInterface $httpClient,
        private PathsHelper $paths,
        private ConnectorSettings $settings,
        private ImageFiles $files,
    ) {
    }

    /**
     * Copy every remote image of the HTML into Mautic's media and point the HTML to the copies.
     *
     * Each address is replaced only where it was found, so a link or a personalised address that holds it stays as
     * designed. Images not copied by the deadline count as failed, and their address is emptied so the saved email
     * never points to the designer's storage.
     *
     * @param string $html     Email HTML
     * @param float  $deadline Unix time with microseconds when copying must stop
     *
     * @return ImageImportResult
     */
    public function import(string $html, float $deadline): ImageImportResult
    {
        [$references, $readable] = $this->references($html);
        $urls                    = array_values(array_unique(array_column($references, 'url')));
        $outcomes                = $this->copyAll(array_slice($urls, 0, $this->settings->maxImages()), $deadline);

        foreach (array_slice($urls, $this->settings->maxImages()) as $url) {
            $outcomes[$url] = ['error' => 'Too many images in one export.'];
        }

        $failures  = [];
        $rewritten = '';
        $offset    = 0;
        foreach ($references as $reference) {
            $outcome    = $outcomes[$reference['url']];
            $rewritten .= substr($html, $offset, $reference['start'] - $offset).($outcome['url'] ?? '');
            $offset     = $reference['start'] + $reference['length'];
            if (!isset($outcome['url'])) {
                $failures[$reference['url']] = ['url' => $reference['url'], 'reason' => $outcome['error'] ?? 'Not copied.'];
            }
        }
        $rewritten .= substr($html, $offset);

        if (!$readable) {
            $failures[] = ['url' => 'HTML', 'reason' => 'It could not be searched for images, so some may not be copied.'];
        }

        $copied = count(array_filter($outcomes, static fn (array $outcome): bool => isset($outcome['url'])));

        return new ImageImportResult($rewritten, $copied, array_merge(array_values($failures), $this->leftovers($rewritten)));
    }

    /**
     * Remote image addresses in the HTML, each with where it sits, in the order they appear.
     *
     * Covers src, background and poster attributes (quoted or not), srcset lists, CSS url() values
     * outside @import and @font-face, and any address on the designer's image storage, inside Outlook
     * conditional comments too. Links to other hosts, addresses already on this Mautic, and addresses holding
     * a Mautic token such as a personalised image, are left out with everything inside them.
     *
     * @param string $html Email HTML
     *
     * @return array{list<array{start: int, length: int, url: string}>, bool} The addresses, and whether every pattern could run
     */
    private function references(string $html): array
    {
        $links  = $this->attributeValues($html, 'href');
        $images = [$this->attributeValues($html, 'src|background|poster'), $this->srcsetAddresses($html), $this->cssAddresses($html), $this->designerAddresses($html)];

        $finds = [];
        foreach ($links ?? [] as [$link, $start]) {
            $finds[] = [$link, $start, $this->linkedDesignerImage($link)];
        }
        foreach (array_merge(...array_filter($images)) as [$image, $start]) {
            $finds[] = [$image, $start, $this->absolute($image)];
        }

        return [$this->separateReferences($finds), null !== $links && !in_array(null, $images, true)];
    }

    /**
     * Finds with a download address that are not inside another find, in the order they appear.
     *
     * Where two finds overlap, the first one is kept, and the longer one when both start at the same place. A find
     * without a download address takes part too, so nothing inside it is replaced, unless it holds a tag, because
     * then it is broken HTML and not an address.
     *
     * @param list<array{string, int, string|null}> $finds Texts found, each with its offset and download address
     *
     * @return list<array{start: int, length: int, url: string}>
     */
    private function separateReferences(array $finds): array
    {
        $candidates = [];
        foreach ($finds as [$raw, $start, $url]) {
            if (null !== $url || false === strpbrk($raw, '<>')) {
                $candidates[] = ['start' => $start + strlen($raw) - strlen(ltrim($raw)), 'length' => strlen(trim($raw)), 'url' => $url];
            }
        }

        usort($candidates, static fn (array $a, array $b): int => [$a['start'], $b['length']] <=> [$b['start'], $a['length']]);

        $references = [];
        $end        = 0;
        foreach ($candidates as $candidate) {
            if ($candidate['start'] < $end) {
                continue;
            }
            $end = $candidate['start'] + $candidate['length'];
            if (null !== $candidate['url']) {
                $references[] = $candidate;
            }
        }

        return $references;
    }

    /**
     * Texts a pattern captures, each with its byte offset in the HTML.
     *
     * For every match the first of the given groups that took part is kept.
     *
     * @param string    $pattern Regular expression
     * @param string    $subject Text to search
     * @param list<int> $groups  Groups to take, in order of preference
     * @param int       $base    Offset of the subject inside the HTML
     *
     * @return list<array{string, int}>|null Null when the pattern could not run
     */
    private function captures(string $pattern, string $subject, array $groups, int $base = 0): ?array
    {
        if (false === preg_match_all($pattern, $subject, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $found = [];
        foreach ($matches as $match) {
            foreach ($groups as $group) {
                if (isset($match[$group]) && -1 !== $match[$group][1]) {
                    $found[] = [$match[$group][0], $base + $match[$group][1]];
                    break;
                }
            }
        }

        return $found;
    }

    /**
     * Values of the given attributes, quoted or not.
     *
     * The name may have a prefix, as in data-src, and must follow a space, a quote or a slash as in <img/src, so a
     * link parameter named src is not taken for an attribute. A value that starts with an encoded quote, as in HTML
     * kept inside an attribute, is left out.
     *
     * @param string $html  Email HTML
     * @param string $names Attribute names, separated by |
     *
     * @return list<array{string, int}>|null Null when the pattern could not run
     */
    private function attributeValues(string $html, string $names): ?array
    {
        return $this->captures('/(?:(?<![^\s"\'])|<)(?:[\w:.-]{0,50}\/)?[\w:.-]{0,50}\b(?:'.$names.')\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'>&][^\s"\'>]*))/i', $html, [1, 2, 3]);
    }

    /**
     * Addresses in srcset lists, read the way browsers split them.
     *
     * @param string $html Email HTML
     *
     * @return list<array{string, int}>|null Null when a pattern could not run
     */
    private function srcsetAddresses(string $html): ?array
    {
        $lists = $this->captures('/\bsrcset\s*=\s*(["\'])(.*?)\1/is', $html, [2]);
        if (null === $lists) {
            return null;
        }

        $found = [];
        foreach ($lists as [$list, $offset]) {
            $candidates = $this->captures('/[\s,]*([^\s,](?:\S*[^\s,])?)(?:,+|\s+[^,]*)?/', $list, [1], $offset);
            if (null === $candidates) {
                return null;
            }
            array_push($found, ...$candidates);
        }

        return $found;
    }

    /**
     * Addresses in CSS url() values, outside @import rules and @font-face blocks.
     *
     * A quoted value may hold parentheses, an unquoted one may not.
     *
     * @param string $html Email HTML
     *
     * @return list<array{string, int}>|null Null when a pattern could not run
     */
    private function cssAddresses(string $html): ?array
    {
        $skipped = $this->captures('/@import[^;]*;|@font-face\s*\{[^}]*\}/i', $html, [0]);
        $quoted  = $this->captures('/url\(\s*(&quot;|&apos;|&#0*(?:34|39);|&#x0*(?:22|27);|["\'])(.+?)\1\s*\)/i', $html, [2]);
        $bare    = $this->captures('/url\(\s*([^\s"\'()&][^\s"\'()]*)\s*\)/i', $html, [1]);
        if (null === $skipped || null === $quoted || null === $bare) {
            return null;
        }

        return array_values(array_filter(
            array_merge($quoted, $bare),
            static function (array $find) use ($skipped): bool {
                foreach ($skipped as [$text, $start]) {
                    if ($find[1] >= $start && $find[1] < $start + strlen($text)) {
                        return false;
                    }
                }

                return true;
            }
        ));
    }

    /**
     * Every address on the designer's image storage that stands on its own, wherever it appears.
     *
     * It must be between two equal encoded quotes such as &quot;, or follow a CSS url( or a space, quote or tag, with
     * at most a word and an equals sign in between. Any other address is part of a longer one.
     *
     * An address may hold balanced parentheses, as in hero(1).png, and ends before an unbalanced one, as in
     * an unquoted CSS url(). An encoded quote that did not open the address is part of it. The host must be the
     * designer host or one of its subdomains, with a port or not, and without a user name before it.
     *
     * @param string $html Email HTML
     *
     * @return list<array{string, int}>|null Null when a pattern could not run
     */
    private function designerAddresses(string $html): ?array
    {
        $addressChar   = '(?!\1)[^\s"\'<>()]';
        $addressPrefix = '(?:(?<![^\s"\'<>])[^\s"\'<>/?\#&=]{0,50}?=?|url\(\s*|(&(?:quot|apos|\#0*3[49]|\#x0*2[27]);))';
        $found         = [];
        foreach ($this->settings->designerHosts() as $host) {
            $origin = '(?:https?:)?//(?![^\s"\'<>/?\#]*@)(?:[a-z0-9-]+\.)*'.$this->wholeHost($host).'(?::\d+)?';
            $finds  = $this->captures('#'.$addressPrefix.'('.$origin.'(?:[/?\#](?:'.$addressChar.'|\('.$addressChar.'*\))*)?)(?(1)(?=\1))#i', $html, [2]);
            if (null === $finds) {
                return null;
            }
            array_push($found, ...$finds);
        }

        return $found;
    }

    /**
     * Download address of a link to the designer's image storage, or null when it goes anywhere else.
     *
     * @param string $link Link as found in the HTML
     *
     * @return string|null
     */
    private function linkedDesignerImage(string $link): ?string
    {
        $url      = $this->absolute($link);
        $linkHost = (string) parse_url((string) $url, PHP_URL_HOST);
        foreach ($this->settings->designerHosts() as $host) {
            if (1 === preg_match('#^(?:[a-z0-9-]+\.)*'.$this->wholeHost($host).'#i', $linkHost)) {
                return $url;
            }
        }

        return null;
    }

    /**
     * Download every address, trying again the ones that may succeed later, within the deadline.
     *
     * @param list<string> $urls     Addresses to download
     * @param float        $deadline Unix time with microseconds when copying must stop
     *
     * @return array<string, array{url?: string, error?: string, retry?: bool}>
     */
    private function copyAll(array $urls, float $deadline): array
    {
        $outcomes = [];
        $pending  = $urls;
        for ($attempt = 1; [] !== $pending && $attempt <= $this->settings->imageAttempts(); ++$attempt) {
            $retry = [];
            foreach ($this->download($pending, $deadline) as $url => $outcome) {
                $outcomes[$url] = $outcome;
                if ($outcome['retry'] ?? false) {
                    $retry[] = $url;
                }
            }
            $pending = microtime(true) < $deadline ? $retry : [];
        }

        return $outcomes;
    }

    /**
     * Pattern for a host name that matches only the whole name, so imgdist.com does not match imgdist.com.example.org.
     *
     * @param string $host Host name
     *
     * @return string
     */
    private function wholeHost(string $host): string
    {
        return preg_quote($host, '#').'(?![a-z0-9-]|\.[a-z0-9-])';
    }

    /**
     * Designer storage addresses still in the HTML after the copies, as failures.
     *
     * A host name counts only as a whole name or a subdomain, and the HTML counts as holding it when it cannot be
     * searched.
     *
     * @param string $html Email HTML with the copies in place
     *
     * @return list<array{url: string, reason: string}>
     */
    private function leftovers(string $html): array
    {
        $failures = [];
        foreach ($this->settings->designerHosts() as $host) {
            if (0 !== preg_match('#(?<![a-z0-9-])'.$this->wholeHost($host).'#i', $html)) {
                $failures[] = ['url' => $host, 'reason' => 'An address on the designer\'s storage is still in the HTML.'];
            }
        }

        return $failures;
    }

    /**
     * Download address for a text found in the HTML, or null when it is not a remote image.
     *
     * @param string $raw Text as found in the HTML
     *
     * @return string|null
     */
    private function absolute(string $raw): ?string
    {
        $url = trim(html_entity_decode($raw, ENT_QUOTES | ENT_HTML5));
        if (str_starts_with($url, '//')) {
            $url = 'https:'.$url;
        }

        if (1 !== preg_match('#^https?://[^/\s{}]+#i', $url) || 1 === preg_match('/\{|%7B/i', $url)) {
            return null;
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || !$this->isCheckableHost($host)) {
            return null;
        }

        foreach ($this->settings->mauticBaseUrls() as $base) {
            if (0 === stripos($url, $base.'/')) {
                return null;
            }
        }

        return $url;
    }

    /**
     * Whether the guard against private networks can check the host before it connects.
     *
     * That is an IP address, or a name of two labels or more whose last label starts with a letter. Hosts such as
     * localhost, 2130706433 or 127.1 are not, because the resolver may turn them into a private address that the
     * guard of older Symfony versions only sees after connecting.
     *
     * @param string $host Host of the address
     *
     * @return bool
     */
    private function isCheckableHost(string $host): bool
    {
        $host = trim($host, '[]');

        return false !== filter_var($host, FILTER_VALIDATE_IP) || 1 === preg_match('/^(?:[a-z0-9_-]+\.)+[a-z][a-z0-9-]*\.?$/i', $host);
    }

    /**
     * Download images at the same time, each into the temporary folder and from there into the image folder.
     *
     * @param list<string> $urls     Addresses to download
     * @param float        $deadline Unix time with microseconds when downloads must stop
     *
     * @return array<string, array{url?: string, error?: string, retry?: bool}>
     */
    private function download(array $urls, float $deadline): array
    {
        $directory = $this->directory();
        $batch     = new ImageDownloadBatch($this->temporaryDirectory($directory), $this->settings->maxImageBytes(), $this->files);
        foreach ($urls as $url) {
            $this->start($batch, $url, $deadline);
        }

        while ($batch->isRunning() && microtime(true) < $deadline) {
            $idle = max(0.1, min(1.0, $deadline - microtime(true)));
            foreach ($this->httpClient->stream($batch->responses(), $idle) as $response => $chunk) {
                if ($batch->receive($response, $chunk, $deadline)) {
                    break;
                }
            }
        }
        $batch->cancelRemaining();

        $outcomes = [];
        foreach ($batch->outcomes() as $url => $outcome) {
            $outcomes[$url] = isset($outcome['path']) ? $this->store($outcome['path'], $directory, $deadline) : $outcome;
        }

        return $outcomes;
    }

    /**
     * Start one download, or record why it cannot start.
     *
     * @param ImageDownloadBatch $batch    Batch the download belongs to
     * @param string             $url      Address of the image
     * @param float              $deadline Unix time with microseconds when downloads must stop
     *
     * @return void
     */
    private function start(ImageDownloadBatch $batch, string $url, float $deadline): void
    {
        $remaining = $deadline - microtime(true);
        if ($remaining < 0.5) {
            $batch->fail($url, 'Not copied in time.', false);

            return;
        }

        try {
            $batch->add($url, $this->httpClient->request('GET', $url, [
                'timeout'       => min(10.0, $remaining),
                'max_duration'  => $remaining,
                'max_redirects' => 3,
                'headers'       => ['Accept' => 'image/*'],
                'buffer'        => false,
                'user_data'     => $url,
            ]));
        } catch (ExceptionInterface) {
            $batch->fail($url, 'The download could not start.', true);
        }
    }

    /**
     * Keep a downloaded file when it is an image, named after its content.
     *
     * @param string $temporary Downloaded file, still under its temporary name
     * @param string $directory Image folder
     * @param float  $deadline  Unix time with microseconds when waiting for another import must stop
     *
     * @return array{url?: string, error?: string}
     */
    private function store(string $temporary, string $directory, float $deadline): array
    {
        $extension = $this->extension($temporary);
        if (null === $extension) {
            $this->files->remove($temporary);

            return ['error' => 'The file is not a PNG, JPEG, GIF or WebP image.'];
        }

        $hash = hash_file('sha256', $temporary);
        if (false === $hash) {
            $this->files->remove($temporary);

            return ['error' => 'The downloaded file could not be read.'];
        }

        $name   = $hash.'.'.$extension;
        $target = $directory.'/'.$name;
        if (!$this->files->move($temporary, $target, $deadline)) {
            $this->files->remove($temporary);

            return ['error' => 'The image could not be saved in the media folder.'];
        }
        $this->files->makeReadable($target);

        return ['url' => $this->publicUrl($name)];
    }

    /**
     * File extension from the file's first bytes, or null when it is not an allowed image.
     *
     * @param string $path File to inspect
     *
     * @return string|null
     */
    private function extension(string $path): ?string
    {
        $head = (string) file_get_contents($path, false, null, 0, 16);

        if (str_starts_with($head, "\x89PNG\r\n\x1a\n")) {
            return 'png';
        }
        if (str_starts_with($head, "\xFF\xD8\xFF")) {
            return 'jpg';
        }
        if (str_starts_with($head, 'GIF87a') || str_starts_with($head, 'GIF89a')) {
            return 'gif';
        }
        if (str_starts_with($head, 'RIFF') && 'WEBP' === substr($head, 8, 4)) {
            return 'webp';
        }

        return null;
    }

    /**
     * Absolute folder that holds the copied images, created when missing.
     *
     * @return string
     */
    private function directory(): string
    {
        $directory = rtrim((string) $this->paths->getSystemPath('images', true), '/').'/'.$this->settings->imageFolder();
        $this->files->createFolder($directory);

        return $directory;
    }

    /**
     * Folder that holds the downloads until they are whole, created when missing.
     *
     * @param string $imageDirectory Folder used when no temporary folder is set
     *
     * @return string
     */
    private function temporaryDirectory(string $imageDirectory): string
    {
        $directory = $this->settings->temporaryFolder();
        if ('' === $directory) {
            return $imageDirectory;
        }
        $this->files->createFolder($directory);

        return $directory;
    }

    /**
     * Public address of a copied image, built the way Mautic's builder builds it.
     *
     * @param string $name File name inside the image folder
     *
     * @return string
     */
    private function publicUrl(string $name): string
    {
        $base     = $this->settings->mauticBaseUrls()[0] ?? '';
        $relative = trim((string) $this->paths->getSystemPath('images', false), '/');

        return $base.'/'.$relative.'/'.$this->settings->imageFolder().'/'.$name;
    }
}
