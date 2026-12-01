<?php

namespace abcnorio\CustomFunc\Deployment;

final class DeploymentAdminPage
{
    public static function addMenuPage(): void
    {
        add_menu_page(
            __('Deployment', 'abcnorio-func'),
            __('Deployment', 'abcnorio-func'),
            'manage_options',
            'abcnorio-deployment',
            [self::class, 'renderPage'],
            'dashicons-controls-repeat',
            3
        );
    }

    public static function renderAdminNoticeIfDeploymentPage(): void
    {
        $page = sanitize_key((string) ($_GET['page'] ?? ''));
        if ($page !== 'abcnorio-deployment') {
            return;
        }

        $noticeType = sanitize_key((string) ($_GET['deployment_notice'] ?? ''));
        $noticeMessage = sanitize_text_field((string) ($_GET['deployment_message'] ?? ''));

        if ($noticeType !== '' && $noticeMessage !== '') {
            $class = $noticeType === 'error' ? 'notice notice-error is-dismissible' : 'notice notice-success is-dismissible';
            printf(
                '<div class="%1$s"><p>%2$s</p></div>',
                esc_attr($class),
                esc_html($noticeMessage)
            );
        }

        $restored = sanitize_file_name((string) ($_GET['restored'] ?? ''));
        if ($restored !== '') {
            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html(sprintf(__('Restore completed: %s', 'abcnorio-func'), $restored))
            );
        }

        $deployed = sanitize_key((string) ($_GET['deployed'] ?? ''));
        if ($deployed !== '' && $noticeMessage === '') {
            $message = $deployed === 'production'
                ? __('Backup and deployment complete.', 'abcnorio-func')
                : sprintf(
                    __('Deployment complete for %s.', 'abcnorio-func'),
                    ucfirst($deployed)
                );

            printf(
                '<div class="notice notice-success is-dismissible"><p>%s</p></div>',
                esc_html($message)
            );
        }
    }

    /**
     * @return array{statusOk: bool, statusMessage: string, targets: array<string, array{previewUrl: string, hasBuild: bool}>}
     */
    private static function deploymentTargets(): array
    {
        $status = DeploymentStatus::read();
        $targets = [];
        $stagingStatus = $status['ok'] ? ($status['status']['envs']['staging'] ?? []) : [];
        $stagingDeployment = is_array($stagingStatus) ? ($stagingStatus['stagingDeployment'] ?? []) : [];
        $stagingPluginVersion = self::stagingPluginVersion();
        $previewEnvMap = [
            'dev' => 'DEV_FRONTEND_URL',
            'staging' => 'STAGING_FRONTEND_URL',
            'production' => 'PRODUCTION_FRONTEND_URL',
            'preview' => 'PREVIEW_FRONTEND_URL',
        ];

        foreach (Deployment::envKeys() as $env) {
            $envStatus = $status['ok'] ? ($status['status']['envs'][$env] ?? []) : [];
            $currentBuild = is_array($envStatus) ? ($envStatus['currentBuild'] ?? []) : [];
            $hasBuild = $currentBuild['hasBuild'] ?? false;

            $targets[$env] = [
                'previewUrl' => (string) (getenv($previewEnvMap[$env]) ?: ''),
                'hasBuild' => $hasBuild,
            ];
        }

        $targets['staging']['deployment'] = is_array($stagingDeployment) ? $stagingDeployment : [];
        $targets['staging']['currentPluginVersion'] = $stagingPluginVersion;

        return [
            'statusOk' => $status['ok'],
            'statusMessage' => $status['message'],
            'targets' => $targets,
        ];
    }

    public static function renderReleaseBackups(string $target, bool $statusOk): void
    {
        $downloadNonce = wp_create_nonce('abcnorio_download_backup');
        $restoreNonce = wp_create_nonce('abcnorio_restore_backup');
        $backups = DeploymentStatus::listReleaseBackups($target);
        $snapshots = DeploymentStatus::listRollbackSnapshots($target);
        ?>
        <strong><?php echo esc_html(sprintf(__('Recent %s Backups', 'abcnorio-func'), ucfirst($target))); ?></strong>
        <?php if ($backups === []) : ?>
            <p style="margin: 0.5rem 0 0; color: #666; border: 12px var(--color-gray--darkest ) solid;">
                <?php esc_html_e('No backup archives found yet.', 'abcnorio-func'); ?>
            </p>
        <?php else : ?>
            <ul class="js-backup-list">
                <?php foreach ($backups as $backup) : ?>
                    <li class="backup-item">
                        <span class="backup-item-name"><?php echo esc_html($backup['name']); ?></span>
                        <span style="margin-left: 0.5rem; display: inline-flex; gap: 0.5rem;">
                        <a
                            href="<?php echo esc_url(add_query_arg([
                                'action' => 'abcnorio_download_backup',
                                'env' => $target,
                                'nonce' => $downloadNonce,
                                'file' => rawurlencode($backup['name']),
                            ], admin_url('admin-ajax.php'))); ?>"
                            class="button button-secondary button-small"
                        >
                            <?php esc_html_e('Download', 'abcnorio-func'); ?>
                        </a>
                        <a
                            href="<?php echo esc_url(add_query_arg([
                                'action' => 'abcnorio_restore_backup',
                                'env' => $target,
                                'nonce' => $restoreNonce,
                                'file' => rawurlencode($backup['name']),
                            ], admin_url('admin-ajax.php'))); ?>"
                            class="button button-small<?php echo !$statusOk ? ' disabled' : ''; ?>"
                            <?php if (!$statusOk) : ?>aria-disabled="true" onclick="return false;"<?php else : ?>
                            onclick="return confirm('<?php echo esc_js(sprintf(__('Restore this backup to %s? This replaces the current files.', 'abcnorio-func'), $target)); ?>');"
                            <?php endif; ?>
                        >
                            <?php esc_html_e('Restore', 'abcnorio-func'); ?>
                        </a>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <p style="margin: 1.5rem 0 0;"><strong><?php esc_html_e('Pre-deploy Rollback Snapshots', 'abcnorio-func'); ?></strong></p>
        <p class="description"><?php esc_html_e('Copy of this target taken just before each deploy. Download only.', 'abcnorio-func'); ?></p>
        <?php if ($snapshots === []) : ?>
            <p style="margin: 0.5rem 0 0; color: #666;">
                <?php esc_html_e('No rollback snapshots found yet.', 'abcnorio-func'); ?>
            </p>
        <?php else : ?>
            <ul>
                <?php foreach ($snapshots as $snapshot) : ?>
                    <li class="backup-item">
                        <span class="backup-item-name"><?php echo esc_html($snapshot['name']); ?></span>
                        <span style="margin-left: 0.5rem;">
                        <a
                            href="<?php echo esc_url(add_query_arg([
                                'action' => 'abcnorio_download_rollback_snapshot',
                                'nonce' => $downloadNonce,
                                'env' => $target,
                                'file' => rawurlencode($snapshot['name']),
                            ], admin_url('admin-ajax.php'))); ?>"
                            class="button button-secondary button-small"
                        >
                            <?php esc_html_e('Download', 'abcnorio-func'); ?>
                        </a>
                        </span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
        <?php
    }

    private static function devAvailable(): bool
    {
        $response = wp_remote_get(Deployment::orchestratorBaseUrl() . '/dev-tools/availability', [
            'headers' => ['Authorization' => 'Bearer ' . Deployment::orchestratorSecret()],
            'timeout' => 4,
        ]);
        if (is_wp_error($response)) {
            return false;
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);

        return !empty($body['data']['available']);
    }

    private static function stagingPluginVersion(): string
    {
        $url = trim((string) (getenv('STAGING_PLUGIN_VERSION_URL') ?: ''));
        if ($url === '') {
            return '';
        }

        $response = wp_remote_get($url, ['timeout' => 3]);
        if (is_wp_error($response) || wp_remote_retrieve_response_code($response) !== 200) {
            return '';
        }

        $body = json_decode(wp_remote_retrieve_body($response), true);
        $version = is_array($body) ? trim((string) ($body['version'] ?? '')) : '';

        return preg_match('/^\d+\.\d+\.\d+(?:[-+][0-9A-Za-z.-]+)?$/', $version) === 1
            ? $version
            : '';
    }

    public static function enqueueAssets(string $hook): void
    {
        if ($hook !== 'toplevel_page_abcnorio-deployment') {
            return;
        }

        $view = self::deploymentTargets();
        $jsUrl = plugins_url('resources/js/deployment.js', ABCNORIO_CUSTOM_FUNC_FILE);
        $scriptVersion = '1.0.9';
        wp_enqueue_script('abcnorio-deployment', $jsUrl, [], $scriptVersion, true);
        wp_localize_script('abcnorio-deployment', 'abcnorioDeployment', [
            'ajaxUrl'             => admin_url('admin-ajax.php'),
            'triggerNonce'        => wp_create_nonce('abcnorio_trigger_build'),
            'pollNonce'           => wp_create_nonce('abcnorio_poll_build_status'),
            'pushToStagingNonce'  => wp_create_nonce('abcnorio_push_to_staging'),
            'pollPushNonce'       => wp_create_nonce('abcnorio_poll_push_status'),
            'copyMediaNonce'           => wp_create_nonce('abcnorio_copy_media_to_dev'),
            'pollCopyMediaNonce'        => wp_create_nonce('abcnorio_poll_copy_media_status'),
            'pullFromStagingNonce'               => wp_create_nonce('abcnorio_pull_from_staging'),
            'pollPullFromStagingNonce'             => wp_create_nonce('abcnorio_poll_pull_from_staging_status'),
            'copyMediaToStagingNonce'              => wp_create_nonce('abcnorio_copy_media_to_staging'),
            'pollCopyMediaToStagingNonce'          => wp_create_nonce('abcnorio_poll_copy_media_to_staging_status'),
            'backupMediaDevNonce'                  => wp_create_nonce('abcnorio_backup_media_dev'),
            'pollBackupMediaDevNonce'              => wp_create_nonce('abcnorio_poll_backup_media_dev_status'),
            'backupMediaStagingNonce'              => wp_create_nonce('abcnorio_backup_media_staging'),
            'pollBackupMediaStagingNonce'          => wp_create_nonce('abcnorio_poll_backup_media_staging_status'),
            'backupDatabaseDevNonce'               => wp_create_nonce('abcnorio_backup_database_dev'),
            'pollBackupDatabaseDevNonce'           => wp_create_nonce('abcnorio_poll_backup_database_dev_status'),
            'backupDatabaseStagingNonce'           => wp_create_nonce('abcnorio_backup_database_staging'),
            'pollBackupDatabaseStagingNonce'       => wp_create_nonce('abcnorio_poll_backup_database_staging_status'),
            'listDatabaseBackupsNonce'             => wp_create_nonce('abcnorio_list_database_backups'),
            'listReleaseBackupsNonce'             => wp_create_nonce('abcnorio_list_release_backups'),
            'downloadDatabaseBackupNonce'          => wp_create_nonce('abcnorio_download_database_backup'),
            'deleteDatabaseBackupNonce'            => wp_create_nonce('abcnorio_delete_database_backup'),
            'listMediaBackupsNonce'                => wp_create_nonce('abcnorio_list_media_backups'),
            'deleteMediaBackupNonce'               => wp_create_nonce('abcnorio_delete_media_backup'),
            'downloadMediaBackupNonce'             => wp_create_nonce('abcnorio_download_media_backup'),
            'pullFromDevNonce'                     => wp_create_nonce('abcnorio_pull_from_dev'),
            'pollPullFromDevNonce'                 => wp_create_nonce('abcnorio_poll_pull_from_dev_status'),
            'targets'                  => $view['targets'],
            'statusOk'            => $view['statusOk'],
        ]);
    }

    public static function renderPage(): void
    {
        $activeTab = sanitize_key((string) ($_GET['tab'] ?? 'dev'));
        if (!Deployment::isValidEnv($activeTab)) {
            $activeTab = 'dev';
        }

        $view = self::deploymentTargets();
        $targets = $view['targets'];
        $statusOk = $view['statusOk'];
        $statusMessage = $view['statusMessage'];
        $stagingDeployment = $targets['staging']['deployment'];
        $stagingPluginVersion = $targets['staging']['currentPluginVersion'];
        $testedPluginVersion = (string) ($stagingDeployment['pluginVersion'] ?? '');
        $stagingSourceCommitSha = (string) ($stagingDeployment['sourceCommitSha'] ?? '');
        $stagingWebcomponentsSha = (string) ($stagingDeployment['webcomponentsCommitSha'] ?? '');
        $stagingPluginMatchesTested = $stagingPluginVersion !== ''
            && $testedPluginVersion !== ''
            && $stagingPluginVersion === $testedPluginVersion;
        $stagingPromotionReady = $stagingPluginMatchesTested
            && !empty($stagingDeployment['verifiedAt'])
            && preg_match('/^[a-f0-9]{40}$/i', $stagingSourceCommitSha) === 1
            && preg_match('/^[a-f0-9]{40}$/i', $stagingWebcomponentsSha) === 1;
        $showDevTab = !empty($targets['dev']['previewUrl']) && self::devAvailable();
        $lowerTabs = $showDevTab ? ['dev', 'staging'] : ['staging'];

        if (!$showDevTab && $activeTab === 'dev') {
            $activeTab = 'staging';
        }

        ?>
        <div class="wrap">
            <h1><?php esc_html_e('Deployment', 'abcnorio-func'); ?></h1>
            <?php if (!$statusOk) : ?>
                <div class="notice notice-error" style="margin: 1rem 0;">
                    <p><strong><?php esc_html_e('Deployment actions are currently blocked.', 'abcnorio-func'); ?></strong></p>
                    <p><?php echo esc_html($statusMessage); ?></p>
                    <p style="margin-bottom: 0;">
                        <?php esc_html_e('Troubleshooting: verify orchestrator is running, run one successful deploy to regenerate status, then refresh this page.', 'abcnorio-func'); ?>
                    </p>
                </div>
            <?php endif; ?>

            <nav class="nav-tab-wrapper" id="deployment-tabs">
                <?php if ($showDevTab) : ?>
                <a href="#tab-dev" class="nav-tab<?php echo $activeTab === 'dev' ? ' nav-tab-active' : ''; ?>" data-tab="dev">
                    <?php esc_html_e('Dev', 'abcnorio-func'); ?>
                </a>
                <?php endif; ?>
                <a href="#tab-staging" class="nav-tab<?php echo $activeTab === 'staging' ? ' nav-tab-active' : ''; ?>" data-tab="staging">
                    <?php esc_html_e('Staging', 'abcnorio-func'); ?>
                </a>
                <a href="#tab-production" class="nav-tab<?php echo $activeTab === 'production' ? ' nav-tab-active' : ''; ?>" data-tab="production">
                    <?php esc_html_e('Production', 'abcnorio-func'); ?>
                </a>
            </nav>

            <?php foreach ($lowerTabs as $env) : ?>
            <div
                id="tab-<?php echo esc_attr($env); ?>"
                class="deployment-tab<?php echo $activeTab !== $env ? ' hidden' : ''; ?>"
            >
                <div style="margin-top: 1.5rem;">
                    <a
                        href="<?php echo esc_url($targets[$env]['previewUrl'] ?: '#'); ?>"
                        class="button button-primary"
                        rel="noopener"
                        <?php echo empty($targets[$env]['previewUrl']) ? 'hidden' : ''; ?>
                    >
                        <?php echo esc_html(sprintf(__('View %s Site', 'abcnorio-func'), ucfirst($env))); ?>
                    </a>
                </div>
                <p style="margin: 1rem 0 0; color: #666;">
                    <em><?php esc_html_e('Dev and staging frontends update live from the CMS. Build and restore actions are production-only.', 'abcnorio-func'); ?></em>
                </p>
                <?php if ($env === 'dev') : ?>
                <div style="margin-top: 1.5rem;">
                    <span class="js-push-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-push-to-staging"
                        data-label="<?php esc_attr_e('Push Staging Branch to Staging', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Push Staging Branch to Staging', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Deploys the current site-frontend staging branch head commit to staging and reports the deployed SHA.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1.5rem;">
                    <span class="js-pull-from-dev-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-pull-from-dev"
                        data-label="<?php esc_attr_e('Push Data to Staging', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Push Data to Staging', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Copies dev database and uploads to staging. Overwrites all staging content.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1.5rem;">
                    <span class="js-copy-media-to-staging-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-copy-media-to-staging"
                        data-label="<?php esc_attr_e('Push Media to Staging', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Push Media to Staging', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Syncs dev WordPress uploads to staging. Existing staging media is overwritten.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1.5rem;">
                    <span class="js-backup-media-dev-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-backup-media-dev"
                        data-label="<?php esc_attr_e('Backup Dev Media', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Backup Dev Media', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Creates a timestamped zip archive of dev uploads in build-archives.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1rem;">
                    <strong><?php esc_html_e('Recent Dev Media Backups', 'abcnorio-func'); ?></strong>
                    <p class="js-media-backup-empty" data-env="dev" style="margin: 0.5rem 0 0; color: #666;">
                        <?php esc_html_e('No media backups found yet.', 'abcnorio-func'); ?>
                    </p>
                    <ul class="js-media-backup-list" data-env="dev" style="margin-top: 0.5rem;"></ul>
                </div>
                <div style="margin-top: 1.5rem;">
                    <span class="js-backup-database-dev-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-backup-database-dev"
                        data-label="<?php esc_attr_e('Backup Dev Database', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Backup Dev Database', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Creates a timestamped SQL archive of the Dev database with automatic retention.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1rem;">
                    <strong><?php esc_html_e('Recent Dev Database Backups', 'abcnorio-func'); ?></strong>
                    <p class="js-database-backup-empty" data-env="dev" style="margin: 0.5rem 0 0; color: #666;">
                        <?php esc_html_e('No database backups found yet.', 'abcnorio-func'); ?>
                    </p>
                    <ul class="js-database-backup-list" data-env="dev" style="margin-top: 0.5rem;"></ul>
                </div>
                <?php endif; ?>
                <?php if ($env === 'staging') : ?>
                <div style="margin-top: 1.5rem;">
                    <span class="js-pull-from-staging-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-pull-from-staging"
                        data-label="<?php esc_attr_e('Push Data to Dev', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Push Data to Dev', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Copies staging database and uploads to dev. Overwrites all dev content.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1.5rem;">
                    <span class="js-copy-media-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-copy-media-to-dev"
                        data-label="<?php esc_attr_e('Push Media to Dev', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Push Media to Dev', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Syncs staging WordPress uploads to dev. Existing dev media is overwritten.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1.5rem;">
                    <span class="js-backup-media-staging-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-backup-media-staging"
                        data-label="<?php esc_attr_e('Backup Staging Media', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Backup Staging Media', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Creates a timestamped zip archive of staging uploads in build-archives.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1rem;">
                    <strong><?php esc_html_e('Recent Staging Media Backups', 'abcnorio-func'); ?></strong>
                    <p class="js-media-backup-empty" data-env="staging" style="margin: 0.5rem 0 0; color: #666;">
                        <?php esc_html_e('No media backups found yet.', 'abcnorio-func'); ?>
                    </p>
                    <ul class="js-media-backup-list" data-env="staging" style="margin-top: 0.5rem;"></ul>
                </div>
                <div style="margin-top: 1.5rem;">
                    <span class="js-backup-database-staging-status" style="color: #666; display: block; margin-bottom: 0.5rem;"></span>
                    <button
                        class="button button-primary js-backup-database-staging"
                        data-label="<?php esc_attr_e('Backup Staging Database', 'abcnorio-func'); ?>"
                    >
                        <?php esc_html_e('Backup Staging Database', 'abcnorio-func'); ?>
                    </button>
                    <p style="margin: 0.75rem 0 0; color: #666; font-size: 0.875em;">
                        <em><?php esc_html_e('Creates a timestamped SQL archive of the staging database with automatic retention.', 'abcnorio-func'); ?></em>
                    </p>
                </div>
                <div style="margin-top: 1rem;">
                    <strong><?php esc_html_e('Recent Staging Database Backups', 'abcnorio-func'); ?></strong>
                    <p class="js-database-backup-empty" data-env="staging" style="margin: 0.5rem 0 0; color: #666;">
                        <?php esc_html_e('No database backups found yet.', 'abcnorio-func'); ?>
                    </p>
                    <ul class="js-database-backup-list" data-env="staging" style="margin-top: 0.5rem;"></ul>
                </div>
                <?php endif; ?>
            </div>
            <?php endforeach; ?>

            <div id="tab-production" class="deployment-tab<?php echo $activeTab !== 'production' ? ' hidden' : ''; ?>">
                <span class="js-build-status" style="color: #666; display: block; margin-top: 1.5rem;"></span>
                <div style="margin-top: 0.75rem;">
                    <div style="display: flex; gap: 1rem; align-items: center; flex-wrap: wrap;">
                        <button
                            class="button button-primary js-trigger-build"
                            data-target="preview"
                            data-label="<?php esc_attr_e('Generate Production Preview', 'abcnorio-func'); ?>"
                            <?php disabled(!$statusOk || !$stagingPromotionReady); ?>
                        >
                            <?php esc_html_e('Generate Production Preview', 'abcnorio-func'); ?>
                        </button>
                        <a
                            href="<?php echo esc_url($targets['preview']['previewUrl'] ?: '#'); ?>"
                            class="button button-primary js-preview-link<?php echo (empty($targets['preview']['previewUrl']) || !$targets['preview']['hasBuild']) ? ' hidden' : ''; ?>"
                            data-env="preview"
                            target="_blank"
                            rel="noopener"
                        >
                            <?php esc_html_e('Preview Build', 'abcnorio-func'); ?>
                        </a>
                    </div>

                    <p style="color: #666; margin: 1rem 0 1rem;">
                        <?php esc_html_e('Preview and production build and deploy the verified commit currently running on healthy staging.', 'abcnorio-func'); ?>
                    </p>

                    <div style="margin: 0 0 1rem; padding: 0.75rem; background: #f6f7f7;">
                        <strong><?php esc_html_e('Staging candidate for Preview and Production', 'abcnorio-func'); ?></strong>
                        <p style="margin: 0.5rem 0 0;">
                            <?php esc_html_e('Live plugin version in Staging:', 'abcnorio-func'); ?>
                            <code><?php echo esc_html($stagingPluginVersion !== '' ? $stagingPluginVersion : __('unavailable', 'abcnorio-func')); ?></code>
                        </p>
                        <p style="margin: 0.25rem 0 0;">
                            <?php esc_html_e('Plugin version tested with this Staging snapshot:', 'abcnorio-func'); ?>
                            <code><?php echo esc_html($testedPluginVersion !== '' ? $testedPluginVersion : __('not recorded', 'abcnorio-func')); ?></code>
                            <?php if ($testedPluginVersion !== '') : ?>
                                <span><?php echo $stagingPluginMatchesTested ? esc_html__('(matches)', 'abcnorio-func') : esc_html__('(changed; redeploy and verify staging)', 'abcnorio-func'); ?></span>
                            <?php endif; ?>
                        </p>
                        <p style="margin: 0.25rem 0 0;">
                            <?php esc_html_e('Frontend commit in Staging:', 'abcnorio-func'); ?>
                            <code><?php echo esc_html($stagingSourceCommitSha !== '' ? $stagingSourceCommitSha : __('not recorded', 'abcnorio-func')); ?></code>
                        </p>
                        <p style="margin: 0.25rem 0 0;">
                            <?php esc_html_e('Webcomponents commit tested with this snapshot:', 'abcnorio-func'); ?>
                            <code><?php echo esc_html($stagingWebcomponentsSha !== '' ? $stagingWebcomponentsSha : __('not recorded', 'abcnorio-func')); ?></code>
                        </p>
                    </div>

                    <div style="display: flex; gap: 1rem; align-items: center; flex-wrap: wrap;">
                        <button
                            class="button button-primary js-trigger-build"
                            data-target="production"
                            data-label="<?php esc_attr_e('Deploy Staging to Production', 'abcnorio-func'); ?>"
                            data-confirm="<?php esc_attr_e('Deploy Staging to production? This will replace the live site. Continue?', 'abcnorio-func'); ?>"
                            <?php disabled(!$statusOk || !$stagingPromotionReady); ?>
                        >
                            <?php esc_html_e('Deploy Staging to Production', 'abcnorio-func'); ?>
                        </button>
                        <a
                            href="<?php echo esc_url($targets['production']['previewUrl'] ?: '#'); ?>"
                            class="button<?php echo empty($targets['production']['previewUrl']) ? ' hidden' : ''; ?>"
                            target="_blank"
                            rel="noopener"
                        >
                            <?php esc_html_e('View Live Site', 'abcnorio-func'); ?>
                        </a>
                    </div>

                    <?php foreach (['preview', 'production'] as $releaseTarget) : ?>
                        <div class="js-release-backups" data-env="<?php echo esc_attr($releaseTarget); ?>" style="margin-top: 1rem; padding-top: 2rem;">
                            <?php self::renderReleaseBackups($releaseTarget, $statusOk); ?>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php
    }
}
