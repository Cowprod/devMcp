<?php
declare(strict_types=1);
namespace Cowprod\DevMcp\Mcp;

use Cowprod\DevMcp\Project\ProjectRegistry;
use Mcp\Exception\ToolCallException;

final class WorkspaceUploadTools {
    public function __construct(private readonly ProjectRegistry $projects) {}

    public const MAX_BYTES = 20 * 1024 * 1024;
    private const CHUNK_BYTES = 48 * 1024;

    public function import(string $project, string $path, ?array $file, ?string $url): array
    {
        if (($file === null) === ($url === null)) {
            throw new ToolCallException('Provide exactly one source: file or url');
        }
        $source = $file === null ? $url : ($file['download_url'] ?? null);
        if (!is_string($source) || ($file !== null && (!is_string($file['file_id'] ?? null) || $file['file_id'] === ''))) {
            throw new ToolCallException('Invalid file attachment');
        }
        if (!$this->validPath($path)) {
            self::reject('UPLOAD_INVALID_DESTINATION', 'Use a safe relative path in the workspace.');
        }
        $this->stagingDirectory($this->workspaceRoot($project), create: false);

        $bytes = (new WorkspaceUploadDownload())->fetch($source);
        $size = strlen($bytes);
        $sha256 = hash('sha256', $bytes);
        $upload = $this->transfer($project, 'begin', path: $path, mode: 'persistent', size: $size, sha256: $sha256);
        $id = $upload['upload_id'];
        try {
            for ($offset = 0; $offset < $size; $offset += self::CHUNK_BYTES) {
                $this->transfer($project, 'chunk', $id, data: base64_encode(substr($bytes, $offset, self::CHUNK_BYTES)));
            }
        } catch (\Throwable $error) {
            try {
                $this->transfer($project, 'abort', $id);
            } catch (\Throwable) {
                // Expired staging files are cleaned by the existing upload workflow.
            }
            throw $error;
        }
        return [
            'upload_id' => $id,
            'path' => $path,
            'size' => $size,
            'sha256' => $sha256,
            'status' => 'staged',
            'next_tool' => 'workspace_upload_commit',
        ];
    }

    public function transfer(string $project, string $operation, ?string $upload_id = null, ?string $path = null, ?string $mode = null, ?int $size = null, ?string $sha256 = null, ?string $data = null, bool $overwrite = false, ?string $commitMode = null): array {
        $root = $this->workspaceRoot($project);
        if ($operation === 'begin') {
            if (!in_array($mode, ['temporary', 'persistent'], true) || !is_int($size) || $size < 0 || $size > self::MAX_BYTES) {
                self::reject('UPLOAD_INVALID_METADATA', 'begin requires mode (temporary or persistent) and size in bytes (0 to 20 MiB).');
            }
            if (!is_string($sha256) || !preg_match('/^[a-f0-9]{64}$/D', $sha256)) {
                self::reject('UPLOAD_INVALID_SHA256', 'begin requires the SHA-256 of the entire file as 64 lowercase hexadecimal characters.');
            }
            if ($mode === 'persistent' && !$this->validPath($path)) {
                self::reject('UPLOAD_INVALID_DESTINATION', 'Persistent uploads require a safe relative path in the workspace.');
            }
            $base = $this->stagingDirectory($root, create: true);
            $this->cleanupExpired($base);
            $id = bin2hex(random_bytes(16));
            $meta = ['path'=>$path,'mode'=>$mode,'size'=>$size,'sha256'=>$sha256,'offset'=>0,'overwrite'=>$overwrite,'created'=>time()];
            $json = json_encode($meta, JSON_THROW_ON_ERROR);
            if (@file_put_contents("$base/$id.part", '', LOCK_EX) === false
                || @file_put_contents("$base/$id.json", $json, LOCK_EX) !== strlen($json)) {
                @unlink("$base/$id.part");
                @unlink("$base/$id.json");
                self::reject('UPLOAD_STAGING_FAILED', 'Could not initialize the upload in workspace staging.');
            }
            return ['upload_id'=>$id,'max_chunk_bytes'=>self::CHUNK_BYTES,'next_offset'=>0];
        }
        if (!is_string($upload_id) || !preg_match('/^[a-f0-9]{32}$/D', $upload_id)) {
            self::reject('UPLOAD_INVALID_ID', 'Use the upload_id returned by begin for this project.');
        }
        $base = $this->stagingDirectory($root, create: false);
        $metaPath = "$base/$upload_id.json"; $part = "$base/$upload_id.part";
        if (is_link($metaPath) || is_link($part) || !is_file($metaPath) || !is_file($part)) {
            self::reject('UPLOAD_NOT_FOUND', 'No active upload matches this upload_id in the selected workspace.');
        }
        $handle = @fopen($metaPath, 'r+');
        if ($handle === false) self::reject('UPLOAD_STAGING_FAILED', 'Could not open upload metadata.');
        try {
            if (!flock($handle, LOCK_EX)) self::reject('UPLOAD_STAGING_FAILED', 'Could not lock upload metadata.');
            clearstatcache(true, $part);
            if (!is_file($part)) self::reject('UPLOAD_NOT_FOUND', 'No active upload matches this upload_id in the selected workspace.');
            $meta = json_decode(stream_get_contents($handle) ?: '', true, 32);
            if (!is_array($meta) || time() - ($meta['created'] ?? 0) > 3600) {
                self::reject('UPLOAD_EXPIRED_OR_INVALID', 'The upload expired or has invalid staging metadata. Start another upload.');
            }
            if ($operation === 'status') return ['upload_id'=>$upload_id,'mode'=>$meta['mode'],'size'=>$meta['size'],'next_offset'=>$meta['offset'],'expires_at'=>$meta['created'] + 3600];
            if ($operation === 'abort') {
                unlink($part); unlink($metaPath); return ['aborted'=>true];
            }
            if ($operation === 'chunk') {
                if (!is_string($data) || $data === '' || strlen($data) > 65536 || !preg_match('/^[A-Za-z0-9+\/]*={0,2}$/D', $data)) self::reject('UPLOAD_INVALID_CHUNK', 'Send a nonempty Base64 chunk within the advertised limit.');
                $bytes = base64_decode($data, true);
                if ($bytes === false || strlen($bytes) > self::CHUNK_BYTES || ($meta['offset'] + strlen($bytes)) > $meta['size']) self::reject('UPLOAD_INVALID_CHUNK', 'The chunk is invalid or exceeds the announced upload size.');
                if (filesize($part) !== $meta['offset']) self::reject('UPLOAD_OFFSET_MISMATCH', 'The staging file and recorded offset differ. Abort and restart the upload.');
                if (@file_put_contents($part, $bytes, FILE_APPEND | LOCK_EX) !== strlen($bytes)) self::reject('UPLOAD_STAGING_FAILED', 'Could not write the chunk to workspace staging.');
                $meta['offset'] += strlen($bytes);
                ftruncate($handle, 0); rewind($handle); fwrite($handle, json_encode($meta, JSON_THROW_ON_ERROR)); fflush($handle);
                return ['next_offset'=>$meta['offset'],'size'=>$meta['size']];
            }
            if ($operation !== 'commit') self::reject('UPLOAD_INVALID_OPERATION', 'Unknown upload operation.');
            if ($commitMode !== null && $meta['mode'] !== $commitMode) {
                throw new ToolCallException('Use the commit tool for the initialized upload mode');
            }
            if (filesize($part) !== $meta['size'] || hash_file('sha256', $part) !== $meta['sha256']) throw new ToolCallException('Size or SHA256 mismatch');
            if ($meta['mode'] === 'temporary') {
                $target = "$base/$upload_id.ready";
            } else {
                if (!$this->validPath($meta['path'])) self::reject('UPLOAD_INVALID_DESTINATION', 'Use a safe relative path in the workspace.');
                $target = $root . '/' . $meta['path'];
                $parent = dirname($target);
                if (realpath($parent) !== $parent || !is_dir($parent)) self::reject('UPLOAD_INVALID_DESTINATION', 'The destination directory must exist in the workspace and must not use a symbolic link.');
                if (!is_writable($parent)) self::reject('WORKSPACE_READ_ONLY', 'The MCP process cannot write to the destination directory.');
                if (is_link($target) || (file_exists($target) && (!$meta['overwrite'] || !is_file($target)))) throw new ToolCallException('Destination exists or is unsafe');
            }
            if ($meta['mode'] === 'persistent' && !$meta['overwrite']) {
                // link is atomic and fails if another writer creates the destination first.
                if (!@link($part, $target)) throw new ToolCallException('Destination exists or publication failed');
                unlink($part);
            } elseif (!@rename($part, $target)) {
                self::reject('UPLOAD_PUBLICATION_FAILED', 'Could not publish the staged file.');
            }
            unlink($metaPath);
            return ['committed'=>true,'mode'=>$meta['mode'],'path'=>$meta['mode'] === 'temporary' ? '.devmcp-uploads/' . $upload_id . '.ready' : $meta['path'],'sha256'=>$meta['sha256']];
        } finally { flock($handle, LOCK_UN); fclose($handle); }
    }

    private function workspaceRoot(string $project): string
    {
        $definition = $this->projects->all()[$project] ?? null;
        if ($definition === null) {
            self::reject('UPLOAD_PROJECT_UNAVAILABLE', 'Select a registered local workspace for this upload.');
        }
        return $definition->root;
    }

    private function stagingDirectory(string $root, bool $create): string
    {
        $base = $root . '/.devmcp-uploads';
        clearstatcache(true, $base);
        if (is_link($base) || (file_exists($base) && !is_dir($base))) {
            self::reject('UPLOAD_UNSAFE_STAGING', 'The workspace staging directory is unsafe.');
        }
        $exists = is_dir($base);
        if (!is_writable($exists ? $base : $root)) {
            self::reject('WORKSPACE_READ_ONLY', 'The MCP process cannot write to workspace staging. Use a writable project workspace. For devMCP server changes, use the approved Git deployment workflow.');
        }
        if ($create && !$exists && !@mkdir($base, 0700) && !is_dir($base)) {
            self::reject('UPLOAD_STAGING_FAILED', 'Could not create workspace staging.');
        }
        if (is_link($base) || (($create || $exists) && realpath($base) !== $base)) {
            self::reject('UPLOAD_UNSAFE_STAGING', 'The workspace staging directory is unsafe.');
        }
        return $base;
    }

    private static function reject(string $code, string $message): never
    {
        throw new ToolCallException(json_encode(['code' => $code, 'message' => $message], JSON_THROW_ON_ERROR));
    }
    private function cleanupExpired(string $base): void {
        $now = time();
        foreach (glob($base . '/*.json') ?: [] as $metaPath) {
            if (is_link($metaPath) || !is_file($metaPath)) continue;
            $id = basename($metaPath, '.json');
            if (!preg_match('/^[a-f0-9]{32}$/D', $id)) continue;
            $handle = @fopen($metaPath, 'r+');
            if (!is_resource($handle)) continue;
            if (!flock($handle, LOCK_EX | LOCK_NB)) { fclose($handle); continue; }
            try {
                $meta = json_decode(stream_get_contents($handle) ?: '', true);
                if (!is_array($meta) || $now - (int) ($meta['created'] ?? 0) <= 3600) continue;
                $part = $base . '/' . $id . '.part';
                if (is_file($part) && !is_link($part)) unlink($part);
                unlink($metaPath);
            } finally { flock($handle, LOCK_UN); fclose($handle); }
        }
        foreach (glob($base . '/*.ready') ?: [] as $ready) {
            if (is_link($ready) || !is_file($ready) || !preg_match('/^[a-f0-9]{32}\\.ready$/D', basename($ready))) continue;
            if ($now - filemtime($ready) > 86400) unlink($ready);
        }
    }
    private function validPath(?string $path): bool {
        return is_string($path) && strlen($path) <= 240 && preg_match('~^(?!/)(?!.*(?:^|/)\.\.(?:/|$))[a-zA-Z0-9_./-]+$~D', $path) === 1 && !str_contains($path, '//') && !str_starts_with($path, '.devmcp-uploads/') && !str_starts_with($path, '.git/') && $path !== '.git' && $path !== '.devmcp-uploads' && !str_starts_with($path, './') && !str_contains($path, '/./') && !str_ends_with($path, '/.') && !str_ends_with($path, '/');
    }
}
