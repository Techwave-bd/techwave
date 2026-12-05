<?php

namespace App\Services\Knowledge;

use DOMDocument;
use DOMXPath;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriResolver;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

class KnowledgeText
{
    public function chunks(object $source): array
    {
        $text = $source->path ? $this->document($source) : $this->website($source->url);
        $text = trim(preg_replace('/[\p{Z}\s\p{Cc}]+/u', ' ', mb_scrub($text, 'UTF-8')));
        if ($text === '') {
            throw new RuntimeException('The source has no readable text.');
        }

        $chunks = [];
        while (mb_strlen($text) > 1800) {
            $window = mb_substr($text, 0, 1800);
            $space = mb_strrpos($window, ' ');
            $end = $space !== false && $space > 1300 ? $space : 1800;
            $chunks[] = trim(mb_substr($text, 0, $end));
            $text = ltrim(mb_substr($text, $end - 180));
        }
        $chunks[] = $text;

        return $chunks;
    }

    private function document(object $source): string
    {
        $path = tempnam(sys_get_temp_dir(), 'knowledge-');
        if ($path === false) {
            throw new RuntimeException('Unable to allocate a temporary file.');
        }

        try {
            $input = Storage::disk('automation_private')->readStream($source->path);
            if (! is_resource($input)) {
                throw new RuntimeException('Document is unavailable.');
            }
            $output = fopen($path, 'wb');
            try {
                if (! $output || ! stream_copy_to_stream($input, $output, 20 * 1024 * 1024 + 1)) {
                    throw new RuntimeException('Unable to read document.');
                }
            } finally {
                fclose($input);
                if ($output) {
                    fclose($output);
                }
            }
            if (filesize($path) > 20 * 1024 * 1024) {
                throw new RuntimeException('Document exceeds the indexing size limit.');
            }

            return match (strtolower(pathinfo($source->filename, PATHINFO_EXTENSION))) {
                'pdf' => $this->pdf($path),
                'docx' => $this->docx($path),
                default => throw new RuntimeException('Unsupported document format.'),
            };
        } finally {
            unlink($path);
        }
    }

    private function pdf(string $path): string
    {
        $process = new Process([config('automation.knowledge_pdftotext'), '-enc', 'UTF-8', $path, '-']);
        $process->setTimeout(30);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('PDF extraction failed. Check pdftotext and the document format.');
        }

        return $process->getOutput();
    }

    private function docx(string $path): string
    {
        $zip = new ZipArchive;
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Invalid DOCX file.');
        }
        try {
            $entry = $zip->statName('word/document.xml');
            if (! $entry || $entry['size'] > 8 * 1024 * 1024) {
                throw new RuntimeException('DOCX contents are missing or too large.');
            }
            $xml = $zip->getFromName('word/document.xml');
        } finally {
            $zip->close();
        }
        $document = new DOMDocument;
        if (! $xml || stripos($xml, '<!DOCTYPE') !== false
            || ! $document->loadXML($xml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) {
            throw new RuntimeException('Unreadable DOCX contents.');
        }
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', $document->documentElement->namespaceURI);
        $paragraphs = [];
        foreach ($xpath->query('//w:p') as $paragraph) {
            $line = '';
            foreach ($xpath->query('.//w:t | .//w:tab | .//w:br', $paragraph) as $part) {
                $line .= $part->localName === 't' ? $part->textContent : ' ';
            }
            $paragraphs[] = $line;
        }

        return implode("\n", $paragraphs);
    }

    private function website(string $url): string
    {
        for ($hop = 0; $hop <= 4; $hop++) {
            $uri = new Uri($url);
            $host = $uri->getHost();
            $scheme = $uri->getScheme();
            $port = $scheme === 'https' ? 443 : 80;
            if (! in_array($scheme, ['http', 'https'], true) || $uri->getUserInfo() !== ''
                || ($uri->getPort() ?? $port) !== $port
                || ! preg_match('/^[a-z0-9-]+(?:\.[a-z0-9-]+)+$/iD', $host)
                || ! preg_match('/[a-z]/i', strrchr($host, '.'))) {
                throw new RuntimeException('Website must use a public HTTP or HTTPS hostname.');
            }
            $addresses = gethostbynamel($host) ?: [];
            if ($addresses === [] || array_filter($addresses, fn ($ip) => ! filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE)
                || (int) $ip >= 224)) {
                throw new RuntimeException('Website must resolve to public IPv4 addresses.');
            }

            $body = '';
            $curl = curl_init((string) $uri);
            curl_setopt_array($curl, [
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => [$host.':'.$port.':'.$addresses[0]],
                CURLOPT_PROXY => '',
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT => 15,
                CURLOPT_USERAGENT => 'Techwave Knowledge Indexer',
                CURLOPT_WRITEFUNCTION => static function ($curl, string $bytes) use (&$body): int {
                    if (strlen($body) + strlen($bytes) > 2 * 1024 * 1024) {
                        return 0;
                    }
                    $body .= $bytes;

                    return strlen($bytes);
                },
            ]);
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $redirect = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            $type = strtolower((string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE));
            if ($ok && $status >= 300 && $status < 400 && $redirect) {
                $url = (string) UriResolver::resolve($uri, new Uri($redirect));

                continue;
            }
            if (! $ok || $status < 200 || $status >= 300) {
                throw new RuntimeException('Website fetch failed or exceeded the response limit.');
            }
            if (str_starts_with($type, 'text/plain')) {
                return $body;
            }
            if (! str_starts_with($type, 'text/html') && ! str_starts_with($type, 'application/xhtml+xml')) {
                throw new RuntimeException('Unsupported website content type.');
            }
            if (trim($body) === '') {
                return '';
            }

            $document = new DOMDocument;
            $document->loadHTML('<?xml encoding="UTF-8">'.preg_replace('/<\/(?:p|div|li|h[1-6]|td|section|article)>|<br\s*\/?>/i', '$0 ', $body),
                LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
            $xpath = new DOMXPath($document);
            foreach ($xpath->query('//script|//style|//noscript|//nav|//footer|//header') as $element) {
                $element->parentNode->removeChild($element);
            }

            return $document->getElementsByTagName('body')->item(0)?->textContent ?? '';
        }

        throw new RuntimeException('Too many website redirects.');
    }
}
