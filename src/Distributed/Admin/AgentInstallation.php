<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Distributed\Admin;

use RuntimeException;

/** Produce the install command for the exact deployed admin revision. */
final class AgentInstallation
{
    public static function revision(string $checkout): string
    {
        $head = trim((string) @file_get_contents($checkout . '/.git/HEAD'));
        if (str_starts_with($head, 'ref: ')) {
            $ref = substr($head, 5);
            if (!preg_match('~^refs/heads/[A-Za-z0-9._/-]+$~D', $ref) || str_contains($ref, '..')) {
                throw new RuntimeException('Deployed admin Git reference is invalid');
            }
            $resolved = trim((string) @file_get_contents($checkout . '/.git/' . $ref));
            if ($resolved === '') {
                $packed = (string) @file_get_contents($checkout . '/.git/packed-refs');
                foreach (explode("\n", $packed) as $line) {
                    if (preg_match('/^([a-f0-9]{40}) ' . preg_quote($ref, '/') . '$/D', $line, $match)) {
                        $resolved = $match[1];
                        break;
                    }
                }
            }
            $head = $resolved;
        }
        if (preg_match('/^[a-f0-9]{40}$/D', $head) !== 1 || $head === str_repeat('0', 40)) {
            throw new RuntimeException('Deployed admin revision is unavailable; installation command cannot be generated');
        }
        return $head;
    }

    public static function command(string $revision, string $server, string $certificateHash, string $token, string $os = 'linux'): string
    {
        if (preg_match('/^[a-f0-9]{40}$/D', $revision) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $certificateHash) !== 1
            || preg_match('/^[a-f0-9]{64}$/D', $token) !== 1
            || preg_match('~^https://(?:[0-9]{1,3}\.){3}[0-9]{1,3}(?::[0-9]+)?$~D', $server) !== 1) {
            throw new RuntimeException('Agent install command inputs are invalid');
        }
        if (!in_array($os, ['linux', 'macos'], true)) throw new RuntimeException('Agent installation is unavailable for this OS');
        // The installer comes from the central server, over its pinned certificate:
        // the invitation token is never sent before that certificate is verified.
        $hash = $os === 'macos' ? '/usr/bin/shasum -a 256' : 'sha256sum';
        $fetch = 'd=$(mktemp -d) && curl --insecure --proto \'=https\' --fail --silent --show-error --max-time 20 '
            . escapeshellarg($server . '/devmcp-ca.crt') . ' -o "$d/ca.pem" && test "$(' . $hash
            . ' < "$d/ca.pem" | cut -d" " -f1)" = ' . escapeshellarg($certificateHash)
            . ' && printf \'{"token":"%s","want":"installer-' . $os . '"}\' ' . escapeshellarg($token)
            . ' | curl --proto \'=https\' --fail --silent --show-error --max-time 60 --cacert "$d/ca.pem"'
            . ' --header \'Content-Type: application/json\' --data-binary @- '
            . escapeshellarg($server . '/v1/enrollment/redeem') . ' -o "$d/install.sh" && ';
        if ($os === 'macos') {
            return '{ ' . $fetch . '{ printf \'%s\\n\' ' . escapeshellarg($token)
                . ' | bash "$d/install.sh" --server ' . escapeshellarg($server)
                . ' --cert-sha256 ' . escapeshellarg($certificateHash) . ' --release ' . escapeshellarg($revision)
                . ' --token-stdin; }; rc=$?; rm -rf "$d"; test "$rc" -eq 0; }';
        }
        return 'sudo -v && { ' . $fetch . '{ printf \'%s\\n\' ' . escapeshellarg($token)
            . ' | sudo -n bash "$d/install.sh" --server ' . escapeshellarg($server)
            . ' --cert-url ' . escapeshellarg($server . '/devmcp-ca.crt')
            . ' --cert-sha256 ' . escapeshellarg($certificateHash) . ' --release ' . escapeshellarg($revision)
            . ' --token-stdin; }; rc=$?; rm -rf "$d"; test "$rc" -eq 0; }';
    }
}
