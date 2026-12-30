<?php

declare(strict_types=1);

namespace Cowprod\DevMcp\Project;

use InvalidArgumentException;

/** Versioned project snapshots shared by the central and standalone agent. */
final class RemoteProjectPackage
{
    public const ROOT = '/srv/devmcp-projects';

    public const MAC_SSD_ROOT = '/Volumes/SSD1TO/devmcp-projects';

    public static function externalWorkspace(string $path): bool
    {
        return $path === self::MAC_SSD_ROOT.'/'.basename($path)
            && preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', basename($path)) === 1;
    }

    public static function projectId(string $id): string
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,47}$/D', $id) !== 1) {
            throw new InvalidArgumentException('Project ID must contain at most 48 lowercase letters, numbers or hyphens');
        }
        return $id;
    }

    public static function workspacePath(string $project, string $os, string $machine): string
    {
        self::projectId($project);
        if ($os === 'linux') return self::ROOT . '/' . $project;
        if ($os !== 'macos' || preg_match('/^[a-f0-9]{32}$/D', $machine) !== 1) {
            throw new InvalidArgumentException('Unsupported hosting platform');
        }
        return '/Users/Shared/devmcp-projects-' . $machine . '/' . $project;
    }

    public static function path(string $path): string
    {
        if ($path === '' || strlen($path) > 512 || str_starts_with($path, '/')
            || preg_match('/[\x00-\x1f\x7f\\\\]/', $path)
            || array_intersect(explode('/', $path), ['', '.', '..', '.git'])) {
            throw new InvalidArgumentException('Invalid relative project path');
        }
        return $path;
    }

    /** Validate the same wire contract before enqueueing and again on the agent. */
    public static function uploadBytes(array $args): string
    {
        try {
            $path=self::path($args['path']??'');
        } catch (InvalidArgumentException $e) {
            throw new InvalidArgumentException('INVALID_UPLOAD_PATH: use a relative path without traversal');
        }
        foreach (explode('/',$path) as $component) {
            if (preg_match('/^(?:\.git$|\.devmcp(?:-|$)|\.project)/iD',$component))
                throw new InvalidArgumentException('RESERVED_UPLOAD_PATH: project metadata is protected');
        }
        if (preg_match('~^releases(?:/|$)~iD',$path))
            throw new InvalidArgumentException('RESERVED_UPLOAD_PATH: managed releases are immutable');
        $offset=$args['offset']??null;
        $size=$args['size']??null;
        $encoded=$args['data']??null;
        if (!is_int($offset) || !is_int($size) || $offset<0 || $size<0 || $offset>$size || $size>20971520
            || !is_bool($args['overwrite']??false) || !is_string($args['sha256']??null)
            || !preg_match('/^[a-f0-9]{64}$/D',$args['sha256']))
            throw new InvalidArgumentException('INVALID_UPLOAD_METADATA: check offset, size, overwrite and lowercase SHA-256');
        $bytes=is_string($encoded) && strlen($encoded)<=32768 ? base64_decode($encoded,true) : false;
        if ($bytes===false || base64_encode($bytes)!==$encoded || ($bytes==='' && $size!==0)
            || $offset+strlen($bytes)>$size)
            throw new InvalidArgumentException('INVALID_UPLOAD_CHUNK: check base64, byte range and 24576-byte chunk size');
        return $bytes;
    }

    public static function validate(array $package, bool $external = false): array
    {
        self::projectId($package['project_id'] ?? '');
        if (preg_match('~^Cowprod/[A-Za-z0-9][A-Za-z0-9._-]{0,99}$~D', $package['repository'] ?? '') !== 1
            || preg_match('/^[a-f0-9]{40}$/D', $package['revision'] ?? '') !== 1) {
            throw new InvalidArgumentException('Invalid project identity');
        }
        if (isset($package['transport'])) {
            if (!$external || $package['transport'] !== 'git' || isset($package['files']))
                throw new InvalidArgumentException('Invalid Git transport for workspace');
            return $package;
        }
        if (!is_array($package['files'] ?? null) || !array_is_list($package['files']) || !$package['files'])
            throw new InvalidArgumentException('Invalid project snapshot');
        $seen = [];
        foreach ($package['files'] as $file) {
            $path = self::path($file['path'] ?? '');
            $contents = base64_decode($file['base64'] ?? '', true);
            if (isset($seen[$path]) || !is_string($contents)
                || !in_array($file['mode'] ?? null, ['100644', '100755'], true)
                || !hash_equals($file['object'] ?? '', sha1('blob ' . strlen($contents) . "\0" . $contents))) {
                throw new InvalidArgumentException('Invalid project blob');
            }
            $seen[$path] = true;
        }
        return $package;
    }
}
