<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Distributed\Protocol;

use PDO;
use RuntimeException;

/**
 * Serves the installed devMcp release as a Git bundle, so that agents never
 * need their own access to GitHub. Callers authenticate the request first.
 */
final class SourceRelease
{
    public function __construct(private readonly string $directory = '/var/lib/devmcp-source')
    {
    }

    /** A pending invitation may read the release without being consumed. */
    public static function invitationIsValid(PDO $db, string $token): bool
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return false;
        }
        $query = $db->prepare('SELECT COUNT(*) FROM dm_enrollment_invitation INNER JOIN dm_machine '
            . 'ON dm_machine.id = dm_enrollment_invitation.machine_id '
            . 'WHERE dm_enrollment_invitation.token_hash = ? '
            . 'AND dm_enrollment_invitation.consumed_at IS NULL '
            . 'AND dm_enrollment_invitation.expires_at > UTC_TIMESTAMP(6) '
            . "AND dm_machine.status = 'pending'");
        $query->execute([hash('sha256', $token)]);
        return (int) $query->fetchColumn() === 1;
    }

    public function path(): string
    {
        $path = $this->directory . '/main.bundle';
        if (!is_file($path) || is_link($path) || !is_readable($path)) {
            throw new RuntimeException('Release bundle is not published');
        }
        return $path;
    }

    /** Remember that a machine obtained its release here; not secret. */
    public function record(string $machineId): void
    {
        $revision = trim((string) @file_get_contents($this->directory . '/revision'));
        if (preg_match('/^[a-f0-9]{32}$/D', $machineId) === 1 && preg_match('/^[a-f0-9]{40}$/D', $revision) === 1) {
            @file_put_contents($this->directory . '-served/' . $machineId . '.json', json_encode([
                'revision' => $revision, 'served_utc' => gmdate('Y-m-d\TH:i:s\Z'),
            ], JSON_THROW_ON_ERROR) . "\n", LOCK_EX);
        }
    }

    public function send(): void
    {
        $path = $this->path();
        header('Content-Type: application/x-git-bundle');
        header('Content-Length: ' . filesize($path));
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        readfile($path);
    }
}
