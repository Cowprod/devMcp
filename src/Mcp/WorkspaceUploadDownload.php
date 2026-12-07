<?php
declare(strict_types=1);

namespace Cowprod\DevMcp\Mcp;

use Mcp\Exception\ToolCallException;

/** Downloads a user-provided asset without reaching private network services. */
final class WorkspaceUploadDownload
{
    public function fetch(string $url): string
    {
        if (!function_exists('curl_init')) {
            throw new ToolCallException('HTTPS imports are unavailable on this host');
        }
        $deadline = microtime(true) + 20;
        for ($hop = 0; $hop <= 3; $hop++) {
            [$host, $addresses] = $this->resolvePublicHost($url);
            $remaining = (int) (($deadline - microtime(true)) * 1000);
            if ($remaining < 1) {
                throw new ToolCallException('HTTPS download timed out');
            }
            $bytes = '';
            $tooLarge = false;
            $curl = curl_init($url);
            $protocol = defined('CURLOPT_PROTOCOLS_STR')
                ? [CURLOPT_PROTOCOLS_STR => 'HTTPS']
                : [CURLOPT_PROTOCOLS => CURLPROTO_HTTPS];
            if ($curl === false || !curl_setopt_array($curl, $protocol + [
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROXY => '',
                CURLOPT_RESOLVE => [$host . ':443:' . implode(',', $addresses)],
                CURLOPT_IPRESOLVE => CURL_IPRESOLVE_V4,
                CURLOPT_CONNECTTIMEOUT_MS => min(4000, $remaining),
                CURLOPT_TIMEOUT_MS => $remaining,
                CURLOPT_MAXFILESIZE => WorkspaceUploadTools::MAX_BYTES,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$bytes, &$tooLarge): int {
                    if (strlen($bytes) + strlen($chunk) > WorkspaceUploadTools::MAX_BYTES) {
                        $tooLarge = true;
                        return 0;
                    }
                    $bytes .= $chunk;
                    return strlen($chunk);
                },
            ])) {
                throw new ToolCallException('Could not configure the HTTPS download');
            }
            $ok = curl_exec($curl);
            $status = curl_getinfo($curl, CURLINFO_RESPONSE_CODE);
            $redirect = curl_getinfo($curl, CURLINFO_REDIRECT_URL);
            if ($tooLarge || curl_errno($curl) === CURLE_FILESIZE_EXCEEDED) {
                throw new ToolCallException('HTTPS download exceeds the 20 MiB limit');
            }
            if ($ok === false) {
                throw new ToolCallException('HTTPS download failed');
            }
            if ($status === 200) {
                return $bytes;
            }
            if (!in_array($status, [301, 302, 303, 307, 308], true) || !is_string($redirect) || $redirect === '') {
                throw new ToolCallException('HTTPS source did not return a file');
            }
            $url = $redirect;
        }
        throw new ToolCallException('Too many HTTPS redirects');
    }

    /** @return array{string, list<string>} */
    private function resolvePublicHost(string $url): array
    {
        if (strlen($url) > 16384 || str_contains($url, '\\') || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new ToolCallException('Invalid HTTPS URL');
        }
        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? null) !== 'https'
            || ($parts['port'] ?? 443) !== 443
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])
            || !str_contains($host, '.')
            || filter_var($host, FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME) === false
            || !preg_match('/\.[a-z][a-z0-9-]*$/D', $host)) {
            throw new ToolCallException('Use a public HTTPS hostname on port 443');
        }
        $addresses = gethostbynamel($host);
        if ($addresses === false || $addresses === []) {
            throw new ToolCallException('HTTPS host has no public IPv4 address');
        }
        foreach ($addresses as $address) {
            if (filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_GLOBAL_RANGE) === false) {
                throw new ToolCallException('HTTPS host resolves to a non-public address');
            }
        }
        // Pin these checked addresses for every request, including redirects.
        return [$host, $addresses];
    }
}
