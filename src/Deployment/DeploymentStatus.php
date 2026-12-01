<?php

namespace abcnorio\CustomFunc\Deployment;

use abcnorio\CustomFunc\Settings\BackupRetentionSettings;

final class DeploymentStatus
{
    public static function baseArchiveDir(): string
    {
        $configured = trim((string) (getenv('ASTRO_BUILD_ARCHIVE_DIR') ?: ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        $workspaceRoot = dirname(ABCNORIO_CUSTOM_FUNC_FILE, 4);
        return rtrim($workspaceRoot, '/') . '/astro/site/build-archives';
    }

    /**
     * @return array<int, array{name: string, mtime: int}>
     */
    private static function listArchives(string $dir, string $pattern, int $limit): array
    {
        if (!is_dir($dir) || !is_readable($dir)) {
            return [];
        }

        $out = [];
        foreach (scandir($dir) as $name) {
            if (!preg_match($pattern, $name) || !is_file($dir . '/' . $name)) {
                continue;
            }

            $out[] = ['name' => $name, 'mtime' => (int) filemtime($dir . '/' . $name)];
        }

        usort($out, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return array_slice($out, 0, $limit);
    }

    /**
     * @return array<int, array{name: string, mtime: int}>
     */
    public static function listReleaseBackups(string $target): array
    {
        if (!in_array($target, ['production', 'preview'], true)) {
            return [];
        }
        return self::listArchives(
            self::backupArchiveDir(),
            '/^abcnorio-astro-' . preg_quote($target, '/') . '-(?!candidate-).+\\.zip$/',
            BackupRetentionSettings::productionArchives()
        );
    }

    /**
     * @return array<int, array{name: string, mtime: int}>
     */
    public static function listRollbackSnapshots(string $target): array
    {
        if (!in_array($target, ['production', 'preview'], true)) {
            return [];
        }
        return self::listArchives(
            self::rollbackArchiveDir(),
            '/^abcnorio-rollback-' . preg_quote($target, '/') . '-.+\\.zip$/',
            BackupRetentionSettings::rollbackSnapshots()
        );
    }

    public static function rollbackArchiveDir(): string
    {
        if (is_dir('/app/backups/rollback-snapshots')) {
            return '/app/backups/rollback-snapshots';
        }

        return self::baseArchiveDir() . '/rollback-snapshots';
    }

    public static function backupArchiveDir(): string
    {
        $configured = trim((string) (getenv('ASTRO_BUILD_STATIC_ARCHIVE_DIR') ?: ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        if (is_dir('/app/backups/static-backup')) {
            return '/app/backups/static-backup';
        }

        return self::baseArchiveDir() . '/static-backup';
    }

    public static function mediaArchiveDir(): string
    {
        $configured = trim((string) (getenv('ASTRO_BUILD_MEDIA_ARCHIVE_DIR') ?: ''));
        if ($configured !== '') {
            return rtrim($configured, '/');
        }

        if (is_dir('/app/backups/media')) {
            return '/app/backups/media';
        }

        return self::baseArchiveDir() . '/media';
    }

    public static function deploymentStatusPath(): string
    {
        return self::baseArchiveDir() . '/deployment-status.json';
    }

    /**
     * @return array{ok: bool, message: string, status: array<string, mixed>}
     */
    public static function read(): array
    {
        $path = self::deploymentStatusPath();

        if (!is_file($path)) {
            return [
                'ok'      => false,
                'message' => sprintf(__('Deployment status file not found: %s', 'abcnorio-func'), $path),
                'status'  => [],
            ];
        }

        if (!is_readable($path)) {
            return [
                'ok'      => false,
                'message' => sprintf(__('Deployment status file is not readable: %s', 'abcnorio-func'), $path),
                'status'  => [],
            ];
        }

        $raw = file_get_contents($path);
        if (!is_string($raw) || trim($raw) === '') {
            return [
                'ok'      => false,
                'message' => __('Deployment status file is empty.', 'abcnorio-func'),
                'status'  => [],
            ];
        }

        $decoded = json_decode($raw, true);
        if (!is_array($decoded) || !isset($decoded['envs']) || !is_array($decoded['envs'])) {
            return [
                'ok'      => false,
                'message' => __('Deployment status file is invalid or missing envs.', 'abcnorio-func'),
                'status'  => [],
            ];
        }

        return ['ok' => true, 'message' => '', 'status' => $decoded];
    }

    /**
     * @return array{ok: bool, message: string, names: array<int, string>}
     */
    public static function backupNamesForEnv(string $env): array
    {
        if (in_array($env, ['production', 'preview'], true)) {
            $fallback = self::listReleaseBackups($env);
            return [
                'ok' => true,
                'message' => '',
                'names' => array_map(static fn(array $entry): string => $entry['name'], $fallback),
            ];
        }

        $status = self::read();
        if (!$status['ok']) {
            return ['ok' => false, 'message' => $status['message'], 'names' => []];
        }

        $envStatus = $status['ok'] ? ($status['status']['envs'][$env] ?? null) : null;
        $backups = (is_array($envStatus) && isset($envStatus['backups']) && is_array($envStatus['backups']))
            ? $envStatus['backups']
            : [];

        if ($backups === []) {
            return [
                'ok'      => false,
                'message' => __('Backup metadata is missing for selected environment.', 'abcnorio-func'),
                'names'   => [],
            ];
        }

        $names = [];
        foreach ($backups as $entry) {
            $name = trim($entry['name']);
            if ($name !== '') {
                $names[] = $name;
            }
        }

        return ['ok' => true, 'message' => '', 'names' => array_values(array_unique($names))];
    }

    /**
     * @return array<int, array{name: string, mtime: int}>
     */
    public static function listMediaBackups(string $env): array
    {
        if (!in_array($env, ['dev', 'staging'], true)) {
            return [];
        }

        $archiveDir = self::mediaArchiveDir();
        if (!is_dir($archiveDir) || !is_readable($archiveDir)) {
            return [];
        }

        $entries = scandir($archiveDir);
        if (!is_array($entries)) {
            return [];
        }

        $pattern = '/^abcnorio-media-' . preg_quote($env, '/') . '-.+\\.zip$/';
        $out = [];
        foreach ($entries as $name) {
            if (!is_string($name) || $name === '' || $name === '.' || $name === '..') {
                continue;
            }
            if (!preg_match($pattern, $name)) {
                continue;
            }

            $fullPath = $archiveDir . '/' . $name;
            if (!is_file($fullPath)) {
                continue;
            }

            $mtime = filemtime($fullPath);
            $out[] = ['name' => $name, 'mtime' => is_int($mtime) ? $mtime : 0];
        }

        usort($out, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
        return $out;
    }
}
