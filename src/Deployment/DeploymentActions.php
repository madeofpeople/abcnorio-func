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
        if (!in_array($env, ['dev', 'staging'], true)) {
            wp_die(__('Invalid media backup environment.', 'abcnorio-func'), 400);
        }

        return $env;
    }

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
        if (!in_array($env, ['dev', 'staging'], true)) {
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

        $statusBackups = DeploymentStatus::backupNamesForEnv($env);
        if (!$statusBackups['ok']) {
            wp_die(__('Backup list unavailable from deployment status. Check status file health and retry.', 'abcnorio-func'), 503);
        }

        if (!in_array($requested, $statusBackups['names'], true)) {
            wp_die(__('Backup file not found.', 'abcnorio-func'), 404);
        }

        $archiveDir = DeploymentStatus::backupArchiveDir();
        $archiveRealDir = realpath($archiveDir);
        if ($archiveRealDir === false) {
            wp_die(__('Backup directory not found.', 'abcnorio-func'), 404);
        }

        $candidatePath = $archiveRealDir . '/' . $requested;
        $realFile = realpath($candidatePath);
        if ($realFile === false || strpos($realFile, $archiveRealDir . '/') !== 0 || !is_file($realFile)) {
            wp_die(__('Backup file not found.', 'abcnorio-func'), 404);
        }

        return $realFile;
    }

    public static function triggerBuild(): void
    {
        check_ajax_referer('abcnorio_trigger_build', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $target = sanitize_key($_POST['target'] ?? '');
        if (!Deployment::isValidEnv($target)) {
            wp_send_json_error(['message' => 'Invalid target'], 400);
        }

        if (in_array($target, ['dev', 'staging'], true)) {
            wp_send_json_error(['message' => 'Build triggers are not available for dev and staging'], 403);
        }

        $response = wp_remote_post(Deployment::orchestratorBaseUrl() . '/promote-staging', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . Deployment::orchestratorSecret(),
            ],
            'body' => wp_json_encode(['target' => $target]),
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code !== 202) {
            $orchestratorMessage = is_array($body) ? (string) ($body['error']['message'] ?? $body['message'] ?? '') : '';
            $errorMessage = $orchestratorMessage !== '' ? 'Trigger failed: ' . $orchestratorMessage : 'Trigger failed (HTTP ' . $code . ')';
            wp_send_json_error(['message' => $errorMessage, 'detail' => $body], $code);
        }

        wp_send_json_success(self::orchestratorData($body));
    }

    public static function pollBuildStatus(): void
    {
        check_ajax_referer('abcnorio_poll_build_status', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $response = wp_remote_get(Deployment::orchestratorBaseUrl() . '/status', [
            'headers' => ['Authorization' => 'Bearer ' . Deployment::orchestratorSecret()],
            'timeout' => 5,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        wp_send_json_success(self::orchestratorData($body));
    }

    public static function downloadBackup(): void
    {
        $nonce = sanitize_text_field((string) ($_GET['nonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'abcnorio_download_backup')) {
            wp_die(__('Invalid request.', 'abcnorio-func'), 403);
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions.', 'abcnorio-func'), 403);
        }

        $env = sanitize_key((string) ($_GET['env'] ?? ''));
        if (!Deployment::isValidEnv($env)) {
            wp_die(__('Invalid backup environment.', 'abcnorio-func'), 400);
        }

        $requested = sanitize_file_name((string) ($_GET['file'] ?? ''));
        $realFile = self::resolveBackupFile($requested, $env);

        nocache_headers();
        header('Content-Description: File Transfer');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($realFile) . '"');
        header('Content-Length: ' . (string) filesize($realFile));
        readfile($realFile);
        exit;
    }

    public static function downloadRollbackSnapshot(): void
    {
        $nonce = sanitize_text_field((string) ($_GET['nonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'abcnorio_download_backup')) {
            wp_die(__('Invalid request.', 'abcnorio-func'), 403);
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions.', 'abcnorio-func'), 403);
        }

        $env = sanitize_key((string) ($_GET['env'] ?? ''));
        if (!in_array($env, ['production', 'preview'], true)) {
            wp_die(__('Invalid backup environment.', 'abcnorio-func'), 400);
        }
        $requested = sanitize_file_name((string) ($_GET['file'] ?? ''));
        $names = array_column(DeploymentStatus::listRollbackSnapshots($env), 'name');
        if (!in_array($requested, $names, true)) {
            wp_die(__('Backup file not found.', 'abcnorio-func'), 404);
        }

        $realFile = DeploymentStatus::rollbackArchiveDir() . '/' . $requested;

        nocache_headers();
        header('Content-Description: File Transfer');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $requested . '"');
        header('Content-Length: ' . (string) filesize($realFile));
        readfile($realFile);
        exit;
    }

    public static function listReleaseBackups(): void
    {
        check_ajax_referer('abcnorio_list_release_backups', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $env = sanitize_key((string) ($_POST['env'] ?? ''));
        if (!in_array($env, ['production', 'preview'], true)) {
            wp_send_json_error(['message' => 'Invalid backup environment'], 400);
        }

        $status = DeploymentStatus::read();
        ob_start();
        DeploymentAdminPage::renderReleaseBackups($env, $status['ok']);
        wp_send_json_success(['html' => ob_get_clean()]);
    }

    public static function restoreBackup(): void
    {
        $nonce = sanitize_text_field((string) ($_GET['nonce'] ?? ''));
        if (!wp_verify_nonce($nonce, 'abcnorio_restore_backup')) {
            wp_die(__('Invalid request.', 'abcnorio-func'), 403);
        }

        if (!current_user_can('manage_options')) {
            wp_die(__('Insufficient permissions.', 'abcnorio-func'), 403);
        }

        $env = sanitize_key((string) ($_GET['env'] ?? ''));
        if (!Deployment::isValidEnv($env)) {
            wp_die(__('Invalid backup environment.', 'abcnorio-func'), 400);
        }

        $requested = sanitize_file_name((string) ($_GET['file'] ?? ''));
        self::resolveBackupFile($requested, $env);
        $prefix = 'abcnorio-astro-' . $env . '-';
        if (!in_array($env, ['production', 'preview'], true) || !str_starts_with($requested, $prefix) || !str_ends_with($requested, '.zip')) {
            wp_die(__('Invalid release archive.', 'abcnorio-func'), 400);
        }
        $releaseId = substr($requested, strlen($prefix), -4);

        $triggerUrl = Deployment::orchestratorBaseUrl();
        $secret = Deployment::orchestratorSecret();

        $response = wp_remote_post("{$triggerUrl}/restore", [
            'headers' => [
                'Content-Type'  => 'application/json',
                'Authorization' => "Bearer {$secret}",
            ],
            'body' => wp_json_encode([
                'target' => $env,
                'release_id' => $releaseId,
            ]),
            'timeout' => 120,
        ]);

        if (is_wp_error($response)) {
            wp_die(
                sprintf(
                    /* translators: %s: Network error details. */
                    __('Restore request failed: %s', 'abcnorio-func'),
                    $response->get_error_message()
                ),
                502
            );
        }

        $statusCode = wp_remote_retrieve_response_code($response);
        if ($statusCode < 200 || $statusCode >= 300) {
            $body = json_decode((string) wp_remote_retrieve_body($response), true);
            $message = is_array($body) ? (string) ($body['error']['message'] ?? $body['message'] ?? '') : '';
            wp_die(
                $message !== ''
                    ? sprintf(
                        /* translators: %s: Restore failure message from orchestrator. */
                        __('Restore failed: %s', 'abcnorio-func'),
                        $message
                    )
                    : __('Restore failed.', 'abcnorio-func'),
                502
            );
        }

        $redirect = add_query_arg(
            [
                'page' => 'abcnorio-deployment',
                'tab' => $env === 'preview' ? 'production' : $env,
                'restored' => rawurlencode($requested),
            ],
            admin_url('admin.php')
        );
        wp_safe_redirect($redirect);
        exit;
    }

    public static function listMediaBackups(): void
    {
        check_ajax_referer('abcnorio_list_media_backups', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $env = sanitize_key((string) ($_POST['env'] ?? ''));
        if (!in_array($env, ['dev', 'staging'], true)) {
            wp_send_json_error(['message' => 'Invalid media backup environment'], 400);
        }

        $backups = self::fetchMediaBackups($env);
        wp_send_json_success(['env' => $env, 'backups' => $backups]);
    }

    public static function deleteMediaBackup(): void
    {
        check_ajax_referer('abcnorio_delete_media_backup', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $env = sanitize_key((string) ($_POST['env'] ?? ''));
        if (!in_array($env, ['dev', 'staging'], true)) {
            wp_send_json_error(['message' => 'Invalid media backup environment'], 400);
        }

        $file = sanitize_file_name((string) ($_POST['file'] ?? ''));
        if ($file === '') {
            wp_send_json_error(['message' => 'Missing media backup file'], 400);
        }

        // Backup mount in WP containers is read-only; delegate deletion to orchestrator.
        $response = wp_remote_post(Deployment::orchestratorBaseUrl() . '/dev-tools/media-backups/delete', [
            'headers' => [
                'Content-Type' => 'application/json',
                'Authorization' => 'Bearer ' . Deployment::orchestratorSecret(),
            ],
            'body' => wp_json_encode([
                'target' => $env,
                'file' => $file,
            ]),
            'timeout' => 10,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode((string) wp_remote_retrieve_body($response), true);
        if ($code !== 200) {
            $message = is_array($body) ? (string) ($body['message'] ?? $body['error'] ?? '') : '';
            wp_send_json_error(['message' => $message !== '' ? $message : 'Delete failed'], $code > 0 ? $code : 502);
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

        $env = self::validateMediaEnv(sanitize_key((string) ($_GET['env'] ?? '')));
        $file = sanitize_file_name((string) ($_GET['file'] ?? ''));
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

    private static function devToolPost(string $nonce, string $endpoint, string $verb, array $payload = []): void
    {
        check_ajax_referer($nonce, 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $args = [
            'headers' => ['Authorization' => 'Bearer ' . Deployment::orchestratorSecret()],
            'timeout' => 10,
        ];

        if ($payload !== []) {
            $args['headers']['Content-Type'] = 'application/json';
            $args['body'] = wp_json_encode($payload);
        }

        $response = wp_remote_post(Deployment::orchestratorBaseUrl() . $endpoint, $args);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $code = wp_remote_retrieve_response_code($response);
        $body = json_decode(wp_remote_retrieve_body($response), true);

        if ($code === 409) {
            wp_send_json_error(['message' => ucfirst($verb) . ' already in progress'], 409);
        }

        if ($code !== 202) {
            $error = is_array($body) ? ($body['error'] ?? null) : null;
            $msg = is_array($error)
                ? (string) ($error['message'] ?? '')
                : (is_string($error) ? $error : (is_array($body) ? (string) ($body['message'] ?? '') : ''));
            $errorMessage = $msg !== '' ? ucfirst($verb) . ' failed: ' . $msg : ucfirst($verb) . ' failed (HTTP ' . $code . ')';
            wp_send_json_error(['message' => $errorMessage], $code);
        }

        if ($endpoint === '/dev-tools/pull-from-staging' && is_array($body)) {
            $body['pollTicket'] = self::createPullStagingPollTicket();
        }

        wp_send_json_success($body);
    }

    private static function devToolPoll(string $nonce, string $statusKey): void
    {
        if ($statusKey === 'pullFromStagingToDev' && !is_user_logged_in()) {
            $pollTicket = sanitize_text_field((string) ($_POST['pollTicket'] ?? ''));
            if (!self::isValidPullStagingPollTicket($pollTicket)) {
                wp_send_json_error(['message' => 'Invalid or expired status ticket'], 403);
            }
        } else {
            check_ajax_referer($nonce, 'nonce');

            if (!current_user_can('manage_options')) {
                wp_send_json_error(['message' => 'Insufficient permissions'], 403);
            }
        }

        $response = wp_remote_get(Deployment::orchestratorBaseUrl() . '/dev-tools/status', [
            'headers' => ['Authorization' => 'Bearer ' . Deployment::orchestratorSecret()],
            'timeout' => 5,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $statusBody = self::orchestratorData($body);
        if (!isset($statusBody[$statusKey]) || !is_array($statusBody[$statusKey])) {
            wp_send_json_error([
                'message' => sprintf('No status available for %s', $statusKey),
            ], 404);
        }

        wp_send_json_success($statusBody[$statusKey]);
    }

    private static function createPullStagingPollTicket(): string
    {
        $expires = time() + self::PULL_STAGING_POLL_TICKET_TTL;
        $signature = hash_hmac('sha256', 'pullFromStagingToDev:' . $expires, wp_salt('auth'));

        return $expires . '.' . $signature;
    }

    private static function isValidPullStagingPollTicket(string $ticket): bool
    {
        if (!preg_match('/^(\d+)\.([a-f0-9]{64})$/D', $ticket, $matches)) {
            return false;
        }

        $expires = (int) $matches[1];
        if ($expires < time() || $expires > time() + self::PULL_STAGING_POLL_TICKET_TTL) {
            return false;
        }

        $expected = hash_hmac('sha256', 'pullFromStagingToDev:' . $expires, wp_salt('auth'));

        return hash_equals($expected, $matches[2]);
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private static function verifyStagingPluginArtifactContract(): array
    {
        $pluginRoot = rtrim(plugin_dir_path(ABCNORIO_CUSTOM_FUNC_FILE), '/');
        $requiredFiles = [
            $pluginRoot . '/build/index.js',
            $pluginRoot . '/build/index.asset.php',
            $pluginRoot . '/resources/vendor/components/dist/manifest.json',
        ];

        foreach ($requiredFiles as $requiredFile) {
            if (!is_readable($requiredFile)) {
                return [
                    'ok' => false,
                    'message' => sprintf(
                        /* translators: %s: Missing required plugin artifact path. */
                        __('Staging artifact contract failed: missing %s', 'abcnorio-func'),
                        $requiredFile
                    ),
                ];
            }
        }

        return ['ok' => true, 'message' => ''];
    }

    public static function pushToStaging(): void
    {
        self::devToolPost('abcnorio_push_to_staging', '/dev-tools/push-to-staging', 'push');
    }

    public static function pollPushStatus(): void
    {
        check_ajax_referer('abcnorio_poll_push_status', 'nonce');

        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => 'Insufficient permissions'], 403);
        }

        $response = wp_remote_get(Deployment::orchestratorBaseUrl() . '/dev-tools/status', [
            'headers' => ['Authorization' => 'Bearer ' . Deployment::orchestratorSecret()],
            'timeout' => 5,
        ]);

        if (is_wp_error($response)) {
            wp_send_json_error(['message' => $response->get_error_message()], 502);
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $statusBody = self::orchestratorData($body);
        if (!isset($statusBody['push']) || !is_array($statusBody['push'])) {
            wp_send_json_error(['message' => 'No status available for push'], 404);
        }
        $pushStatus = $statusBody['push'];

        if (is_array($pushStatus) && (($pushStatus['status'] ?? '') === 'done')) {
            $artifactContract = self::verifyStagingPluginArtifactContract();
            if (!$artifactContract['ok']) {
                $pushStatus['status'] = 'failed';
                $pushStatus['message'] = $artifactContract['message'];
            }
        }

        wp_send_json_success($pushStatus);
    }

    public static function copyMediaToDev(): void
    {
        self::devToolPost('abcnorio_copy_media_to_dev', '/dev-tools/copy-media-to-dev', 'copy');
    }

    public static function pollCopyMediaStatus(): void
    {
        self::devToolPoll('abcnorio_poll_copy_media_status', 'copyMediaFromStagingToDev');
    }

    public static function pullFromStaging(): void
    {
        self::devToolPost('abcnorio_pull_from_staging', '/dev-tools/pull-from-staging', 'push');
    }

    public static function pollPullFromStagingStatus(): void
    {
        self::devToolPoll('abcnorio_poll_pull_from_staging_status', 'pullFromStagingToDev');
    }

    public static function copyMediaToStaging(): void
    {
        self::devToolPost('abcnorio_copy_media_to_staging', '/dev-tools/copy-media-to-staging', 'copy');
    }

    public static function pollCopyMediaToStagingStatus(): void
    {
        self::devToolPoll('abcnorio_poll_copy_media_to_staging_status', 'copyMediaToStagingFromDev');
    }

    public static function backupMediaDev(): void
    {
        self::devToolPost('abcnorio_backup_media_dev', '/dev-tools/backup-media-dev', 'backup');
    }

    public static function pollBackupMediaDevStatus(): void
    {
        self::devToolPoll('abcnorio_poll_backup_media_dev_status', 'backupMediaDev');
    }

    public static function backupMediaStaging(): void
    {
        self::devToolPost('abcnorio_backup_media_staging', '/dev-tools/backup-media-staging', 'backup');
    }

    public static function pollBackupMediaStagingStatus(): void
    {
        self::devToolPoll('abcnorio_poll_backup_media_staging_status', 'backupMediaStaging');
    }

    public static function backupDatabaseStaging(): void
    {
        self::devToolPost('abcnorio_backup_database_staging', '/dev-tools/backup-database-staging', 'backup');
    }

    public static function backupDatabaseDev(): void
    {
        self::devToolPost('abcnorio_backup_database_dev', '/dev-tools/backup-database-dev', 'backup');
    }

    public static function pollBackupDatabaseDevStatus(): void
    {
        self::devToolPoll('abcnorio_poll_backup_database_dev_status', 'backupDatabaseDev');
    }

    public static function pollBackupDatabaseStagingStatus(): void
    {
        self::devToolPoll('abcnorio_poll_backup_database_staging_status', 'backupDatabaseStaging');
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

    public static function pullFromDev(): void
    {
        self::devToolPost('abcnorio_pull_from_dev', '/dev-tools/pull-from-dev', 'push');
    }

    public static function pollPullFromDevStatus(): void
    {
        self::devToolPoll('abcnorio_poll_pull_from_dev_status', 'pullDBFromDevToStaging');
    }
}
