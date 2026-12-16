<?php

namespace abcnorio\CustomFunc\Deployment;

final class DeploymentActions
{
    private const PULL_STAGING_POLL_TICKET_TTL = 3600;

    /**
     * @return array<string, mixed>
     */
    private static function orchestratorData(mixed $response): array
    {
        if (!is_array($response) || ($response['ok'] ?? false) !== true || !array_key_exists('data', $response) || !is_array($response['data'])) {
            wp_send_json_error(['message' => 'Invalid orchestrator response envelope'], 502);
        }

        return $response['data'];
    }

    /**
     * @return array<int, array{name: string, mtime: int}>
     */
    private static function fetchMediaBackups(string $env): array
    {
        return DeploymentStatus::listMediaBackups($env);
    }

    private static function validateMediaEnv(string $env): string
    {
        if ($env !== 'staging') {
            wp_die(__('Invalid media backup environment.', 'abcnorio-func'), 400);
        }

        return $env;
    }

    /**
     * @return array<int, array{name: string, mtime: int}>
     */
    private static function resolveMediaBackupFile(string $requested, string $env): string
    {
        if ($requested === '') {
            wp_die(__('Missing media backup file.', 'abcnorio-func'), 400);
        }

        $available = self::fetchMediaBackups($env);
        $names = array_map(static fn(array $entry): string => $entry['name'], $available);
        if (!in_array($requested, $names, true)) {
            wp_die(__('Media backup file not found.', 'abcnorio-func'), 404);
        }

        $archiveDir = DeploymentStatus::mediaArchiveDir();
        $archiveRealDir = realpath($archiveDir);
        if ($archiveRealDir === false) {
            wp_die(__('Media backup directory not found.', 'abcnorio-func'), 404);
        }

        $candidatePath = $archiveRealDir . '/' . $requested;
        $realFile = realpath($candidatePath);
        if ($realFile === false || strpos($realFile, $archiveRealDir . '/') !== 0 || !is_file($realFile)) {
            wp_die(__('Media backup file not found.', 'abcnorio-func'), 404);
        }

        return $realFile;
    }

    private static function validateDatabaseBackupEnv(string $env): string
    {
        if ($env !== 'staging') {
            wp_die(__('Invalid database backup environment.', 'abcnorio-func'), 400);
        }

        return $env;
    }

    private static function resolveDatabaseBackupFile(string $requested, string $env): string
    {
        $env = self::validateDatabaseBackupEnv($env);
        if (!preg_match('/^abcnorio-database-' . preg_quote($env, '/') . '-[a-zA-Z0-9_-]+\.sql$/', $requested)) {
            wp_die(__('Invalid database backup file.', 'abcnorio-func'), 400);
        }

        $archiveDir = rtrim((string) (getenv('ASTRO_BUILD_DATABASE_ARCHIVE_DIR') ?: '/app/backups/database'), '/');
        $archiveRealDir = realpath($archiveDir);
        if ($archiveRealDir === false) {
            wp_die(__('Database backup directory not found.', 'abcnorio-func'), 404);
        }

        $realFile = realpath($archiveRealDir . '/' . $requested);
        if ($realFile === false || strpos($realFile, $archiveRealDir . '/') !== 0 || !is_file($realFile)) {
            wp_die(__('Database backup file not found.', 'abcnorio-func'), 404);
        }

        return $realFile;
    }

    private static function resolveBackupFile(string $requested, string $env): string
    {
        if ($requested === '') {
            wp_die(__('Missing backup file.', 'abcnorio-func'), 400);
        }

        $available = self::fetchMediaBackups($env);
        $names = array_map(static fn(array $entry): string => $entry['name'], $available);
        if (!in_array($requested, $names, true)) {
            wp_die(__('Backup file not found.', 'abcnorio-func'), 404);
        }

        $archiveDir = rtrim((string) (getenv('ASTRO_BUILD_ARCHIVE_DIR') ?: ''), '/');
        $archiveRealDir = realpath($archiveDir);
        if ($archiveRealDir === false) {
            wp_die(__('Archive directory not found.', 'abcnorio-func'), 404);
        }

        $candidatePath = $archiveRealDir . '/' . $requested;
        $realFile = realpath($candidatePath);
        if ($realFile === false || strpos($realFile, $archiveRealDir . '/') !== 0 || !is_file($realFile)) {
            wp_die(__('Backup file not found.', 'abcnorio-func'), 404);
        }

        return $realFile;
    }

    private static function orchestratorPost(string $nonce, string $endpoint, string $verb, array $payload = []): void
    {
        check_ajax_referer($nonce, 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $url = Deployment::orchestratorBaseUrl() . '/dev-tools' . $endpoint;
        $response = wp_remote_post($url, [
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . Deployment::orchestratorSecret(),
            ],
            'body' => wp_json_encode($payload),
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code !== 200) {
            $error = is_array($body) ? ($body['error'] ?? null) : null;
            $message = is_array($error)
                ? (string) ($error['message'] ?? '')
                : (is_string($error) ? $error : 'Operation failed');
            wp_send_json_error(['message' => $message], $code > 0 ? $code : 502);
        }

        wp_send_json_success(self::orchestratorData(['ok' => true, 'data' => $body]));
    }

    private static function orchestratorPoll(string $nonce, string $statusKey): void
    {
        check_ajax_referer($nonce, 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $pollTicket = sanitize_text_field((string) ($_POST['pollTicket'] ?? ''));
        if ($pollTicket === '') {
            wp_send_json_error(['message' => 'Missing poll ticket'], 400);
        }

        $url = Deployment::orchestratorBaseUrl() . '/dev-tools/status?pollTicket=' . rawurlencode($pollTicket);
        $response = wp_remote_get($url, [
            'headers' => ['Authorization' => 'Bearer ' . Deployment::orchestratorSecret()],
            'timeout' => 5,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if (!is_array($body) || !isset($body['ok']) || $body['ok'] !== true) {
            wp_send_json_error(['message' => 'Invalid orchestrator response'], 502);
        }

        $data = $body['data'] ?? [];
        if (isset($data[$statusKey])) {
            wp_send_json_success($data[$statusKey]);
        } else {
            wp_send_json_success(['status' => 'unknown']);
        }
    }

    public static function pushToStaging(): void
    {
        self::orchestratorPost('abcnorio_push_to_staging', '/push-to-staging', 'push', []);
    }

    public static function pollPushStatus(): void
    {
        self::orchestratorPoll('abcnorio_poll_push_status', 'pushToStaging');
    }

    public static function copyMediaToStaging(): void
    {
        self::orchestratorPost('abcnorio_copy_media_to_staging', '/copy-media-to-staging', 'copy', []);
    }

    public static function pollCopyMediaToStagingStatus(): void
    {
        self::orchestratorPoll('abcnorio_poll_copy_media_to_staging_status', 'copyMediaToStaging');
    }

    public static function backupMediaStaging(): void
    {
        self::orchestratorPost('abcnorio_backup_media_staging', '/backup-media-staging', 'backup', []);
    }

    public static function pollBackupMediaStagingStatus(): void
    {
        self::orchestratorPoll('abcnorio_poll_backup_media_staging_status', 'backupMediaStaging');
    }

    public static function backupDatabaseStaging(): void
    {
        self::orchestratorPost('abcnorio_backup_database_staging', '/backup-database-staging', 'backup', []);
    }

    public static function pollBackupDatabaseStagingStatus(): void
    {
        self::orchestratorPoll('abcnorio_poll_backup_database_staging_status', 'backupDatabaseStaging');
    }

    public static function listDatabaseBackups(): void
    {
        check_ajax_referer('abcnorio_list_database_backups', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $env = self::validateDatabaseBackupEnv(sanitize_key((string) ($_POST['env'] ?? '')));
        $response = wp_remote_get(Deployment::orchestratorBaseUrl() . '/dev-tools/database-backups?target=' . rawurlencode($env), [
            'headers' => ['Authorization' => 'Bearer ' . Deployment::orchestratorSecret()],
            'timeout' => 5,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        wp_send_json_success(self::orchestratorData($body));
    }

    public static function downloadDatabaseBackup(): void
    {
        $nonce = sanitize_text_field((string) ($_GET['nonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'abcnorio_download_database_backup')) {
            wp_die(__('Invalid request.', 'abcnorio-func'), 403);
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions.', 'abcnorio-func'), 403);
        }

        $file = sanitize_file_name((string) ($_GET['file'] ?? ''));
        $env = self::validateDatabaseBackupEnv(sanitize_key((string) ($_GET['env'] ?? '')));
        if ($file === '') {
            wp_die(__('Missing database backup file.', 'abcnorio-func'), 400);
        }

        $realFile = self::resolveDatabaseBackupFile($file, $env);
        nocache_headers();
        header('Content-Description: File Transfer');
        header('Content-Type: application/sql');
        header('Content-Disposition: attachment; filename="' . basename($realFile) . '"');
        header('Content-Length: ' . (string) filesize($realFile));
        readfile($realFile);
        exit;
    }

    public static function deleteDatabaseBackup(): void
    {
        check_ajax_referer('abcnorio_delete_database_backup', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $file = sanitize_file_name((string) ($_POST['file'] ?? ''));
        $env = self::validateDatabaseBackupEnv(sanitize_key((string) ($_POST['env'] ?? '')));
        if ($file === '') {
            wp_send_json_error(['message' => 'Missing database backup file'], 400);
        }

        $response = wp_remote_post(Deployment::orchestratorBaseUrl() . '/dev-tools/database-backups/delete', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . Deployment::orchestratorSecret(),
            ],
            'body' => wp_json_encode(['target' => $env, 'file' => $file]),
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code !== 200) {
            $error = is_array($body) ? ($body['error'] ?? null) : null;
            $message = is_array($error)
                ? (string) ($error['message'] ?? '')
                : (is_string($error) ? $error : 'Delete failed');
            wp_send_json_error(['message' => $message], $code > 0 ? $code : 502);
        }

        wp_send_json_success(['status' => 'deleted', 'env' => $env, 'file' => $file]);
    }

    public static function listMediaBackups(string $env): array
    {
        if ($env !== 'staging') {
            return [];
        }

        return DeploymentStatus::listMediaBackups($env);
    }

    public static function deleteMediaBackup(): void
    {
        check_ajax_referer('abcnorio_delete_media_backup', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $env = sanitize_key((string) ($_POST['env'] ?? ''));
        $file = sanitize_file_name((string) ($_POST['file'] ?? ''));
        if ($env === '' || $file === '') {
            wp_send_json_error(['message' => 'Missing required parameters'], 400);
        }

        $realFile = self::resolveMediaBackupFile($file, $env);
        if (!unlink($realFile)) {
            wp_send_json_error(['message' => 'Failed to delete media backup file'], 500);
        }

        wp_send_json_success(['status' => 'deleted', 'env' => $env, 'file' => $file]);
    }

    public static function downloadMediaBackup(): void
    {
        $nonce = sanitize_text_field((string) ($_GET['nonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'abcnorio_download_media_backup')) {
            wp_die(__('Invalid request.', 'abcnorio-func'), 403);
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions.', 'abcnorio-func'), 403);
        }

        $file = sanitize_file_name((string) ($_GET['file'] ?? ''));
        $env = sanitize_key((string) ($_GET['env'] ?? ''));
        if ($file === '') {
            wp_die(__('Missing media backup file.', 'abcnorio-func'), 400);
        }

        $realFile = self::resolveMediaBackupFile($file, $env);
        nocache_headers();
        header('Content-Description: File Transfer');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($realFile) . '"');
        header('Content-Length: ' . (string) filesize($realFile));
        readfile($realFile);
        exit;
    }

    public static function pullFromStaging(): void
    {
        $pollTicket = hash_hmac('sha256', 'pullFromStagingToStaging:' . (time() + self::PULL_STAGING_POLL_TICKET_TTL), wp_salt('auth'));
        $payload = ['pollTicket' => $pollTicket];
        self::orchestratorPost('abcnorio_pull_from_staging', '/pull-from-staging', 'push', $payload);
    }

    public static function pollPullFromStagingStatus(): void
    {
        self::orchestratorPoll('abcnorio_poll_pull_from_staging_status', 'pullFromStaging');
    }
}