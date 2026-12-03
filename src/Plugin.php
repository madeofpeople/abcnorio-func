<?php

namespace abcnorio\CustomFunc;
use abcnorio\CustomFunc\ContentModel\ACFFieldGroups;
use abcnorio\CustomFunc\ContentModel\InstagramMentionLinker;
use abcnorio\CustomFunc\ContentModel\PublicFormGroups;
use abcnorio\CustomFunc\ContentModel\PostTypeRegistrar;
use abcnorio\CustomFunc\ContentModel\TaxonomyRegistrar;
use abcnorio\CustomFunc\ContentModel\SidebarScopeSaveGuard;
use abcnorio\CustomFunc\AdminExperience\AdminExperience;
use abcnorio\CustomFunc\Deployment\Deployment;
use abcnorio\CustomFunc\ImageStyles\BlockImageAttributeEnricher;
use abcnorio\CustomFunc\ImageStyles\ImageStyleRegistrar;
use abcnorio\CustomFunc\Navigation\MenuRegistrar;
use abcnorio\CustomFunc\Navigation\SocialLinks;
use abcnorio\CustomFunc\RestApi\EventQueryFilters;
use abcnorio\CustomFunc\RestApi\ArticleQueryFilters;
use abcnorio\CustomFunc\RestApi\FeaturedImageField;
use abcnorio\CustomFunc\RestApi\DeploymentVersionEndpoint;
use abcnorio\CustomFunc\RestApi\NormalizeUrlsEndpoint;
use abcnorio\CustomFunc\RestApi\ContentChangeEndpoint;
use abcnorio\CustomFunc\RestApi\ContentListingEndpoint;
use abcnorio\CustomFunc\RestApi\DatePayloadNormalizer;
use abcnorio\CustomFunc\RestApi\ExcerptBreakSpacing;
use abcnorio\CustomFunc\RestApi\CalendarEndpoint;
use abcnorio\CustomFunc\RestApi\ICalEndpoint;
use abcnorio\CustomFunc\RestApi\MailchimpEndpoint;
use abcnorio\CustomFunc\RestApi\FormSubmissionEndpoint;
use abcnorio\CustomFunc\RestApi\SidebarBlocksField;
use abcnorio\CustomFunc\Events\CalendarPage;
use abcnorio\CustomFunc\Events\VenueOverlapNotice;
use abcnorio\CustomFunc\Settings\BackupRetentionSettings;
use abcnorio\CustomFunc\Settings\EventScheduleSettings;
use abcnorio\CustomFunc\Settings\NewsletterSettings;
use abcnorio\CustomFunc\Settings\PublicFormSettings;
use abcnorio\CustomFunc\Settings\SettingsPage;
use abcnorio\CustomFunc\Security\CapabilityManager;
use abcnorio\CustomFunc\Security\LoginAlias;
use abcnorio\CustomFunc\Security\TermPolicy;
use abcnorio\CustomFunc\Security\UserEnumeration;
use abcnorio\CustomFunc\Blocks\HeadingAnchorAttribute;
use abcnorio\CustomFunc\Blocks\Patterns;
use abcnorio\CustomFunc\Blocks\BlockRegistrar;
use abcnorio\CustomFunc\Dashboard\Dashboard;
use abcnorio\CustomFunc\Components\ComponentIngestor;

final class Plugin
{
    public static function activate(): void
    {
        self::registerContentModels();
        CapabilityManager::forceMigrateCapabilities();
    }

    public static function boot(): void
    {
        /*  URL redirects for headless wordpress, admin UX bits */
        AdminExperience::registerHooks();
        /*  Deployment Dashboard */
        Dashboard::registerHooks();
        /*  Assembled blocks */
        Patterns::registerHooks();
        /*  Shared register for wordpress blocks */
        BlockRegistrar::registerHooks();
        /*  Deployment dashboard */
        Deployment::registerHooks();
        /*  Allows advanced querying of Events */
        EventQueryFilters::registerHooks();
        /*  Allows date-range querying of Articles */
        ArticleQueryFilters::registerHooks();
        /*  Normalize article/event custom date payloads in REST responses */
        DatePayloadNormalizer::registerHooks();
        ExcerptBreakSpacing::registerHooks();
        /*  Makes featured image accessible from REST API */
        FeaturedImageField::registerHooks();
        DeploymentVersionEndpoint::registerHooks();
        /*  Rewrites other environments' hosts in content after DB syncs */
        NormalizeUrlsEndpoint::registerHooks();
        /*  Last-change timestamp polled by staging/dev frontends to auto-reload */
        ContentChangeEndpoint::registerHooks();
        /*  Joing the different post types that get listed in ContentListing */        
        ContentListingEndpoint::registerHooks();
        /*  Outputs all events as an ics for subscribing to from cals */
        ICalEndpoint::registerHooks();
        /*  Mailchimp list config and reactive submit endpoints */
        MailchimpEndpoint::registerHooks();
        /*  Shared form submission endpoint */
        FormSubmissionEndpoint::registerHooks();
        /*  Login redirection */
        LoginAlias::registerHooks();
        /*  Hides user slugs from logged-out REST and author archive requests */
        UserEnumeration::registerHooks();
        /*  ACF Field Groups — custom post type fields */
        ACFFieldGroups::registerHooks();
        PublicFormGroups::registerHooks();
        /*  Expands @mentions to Instagram links in event content on save */
        InstagramMentionLinker::registerHooks();
        /*  Provides sidebar blocks to associated pages, and makes them accessible to REST API */
        SidebarBlocksField::registerHooks();
        /*  Keeps us from assigning multiple sidebars to a single post
        handles postType -> perInstance cascading */  
        SidebarScopeSaveGuard::registerHooks();
        /*  Image styles */
        ImageStyleRegistrar::registerHooks();
        /*  Responsive image support for block editor api endpoints */
        BlockImageAttributeEnricher::registerHooks();
        /* Registers our menus */
        MenuRegistrar::registerHooks();
        SocialLinks::registerHooks();
        NewsletterSettings::registerHooks();
        PublicFormSettings::registerHooks();
        EventScheduleSettings::registerHooks();
        BackupRetentionSettings::registerHooks();
        SettingsPage::registerHooks();
        VenueOverlapNotice::registerHooks();
        CalendarEndpoint::registerHooks();
        CalendarPage::registerHooks();
        TermPolicy::registerHooks();
        HeadingAnchorAttribute::registerHooks();

        add_filter( 'block_type_metadata', [self::class, 'disableGutenbergLayoutPanel']);

        add_action('after_setup_theme', [self::class, 'enableFeaturedImages']);
        add_action('enqueue_block_assets', [self::class, 'enqueueBlockComponentAssets']);
        add_action('enqueue_block_editor_assets', [self::class, 'enqueueEditorAssets']);
        add_action('admin_init', [CapabilityManager::class, 'maybeMigrateCapabilities'], 1);
        add_action('init', [self::class, 'registerContentModels']);
        add_action('init', [self::class, 'disableComments'], 15);
        // remove_action( 'enqueue_block_editor_assets', [self::class, 'wp_enqueue_editor_block_directory_assets'], 999);
    }

    public static function registerContentModels(): void
    {
        $postTypes = require __DIR__ . '/ContentModel/post-types.php';
        $taxonomies = require __DIR__ . '/ContentModel/taxonomies.php';
        PostTypeRegistrar::registerMany($postTypes);
        TaxonomyRegistrar::registerMany($taxonomies);
    }

    public static function enableFeaturedImages(): void
    {
        add_theme_support('post-thumbnails', ['post', 'page', 'event', 'facility', 'article']);
    }

    public static function disableComments (): void
    {
        add_action('admin_init', function () {
            // Redirect any user trying to access comments page
            global $pagenow;

            if ($pagenow === 'edit-comments.php') {
                wp_redirect(admin_url());
                exit;
            }

            // Remove comments metabox from dashboard
            remove_meta_box('dashboard_recent_comments', 'dashboard', 'normal');

            // Disable support for comments and trackbacks in post types
            foreach (get_post_types() as $post_type) {
                if (post_type_supports($post_type, 'comments')) {
                    remove_post_type_support($post_type, 'comments');
                    remove_post_type_support($post_type, 'trackbacks');
                }
            }
        });
        add_filter('comments_open', '__return_false', 20, 2);
        add_filter('pings_open', '__return_false', 20, 2);
        add_filter('comments_array', '__return_empty_array', 10, 2);
        add_action('admin_menu', function () {
            remove_menu_page('edit-comments.php');
        });
        add_action('init', function () {
            if (is_admin_bar_showing()) {
                remove_action('admin_bar_menu', 'wp_admin_bar_comments_menu', 60);
            }
        });        
    }

    public static function enqueueEditorAssets(): void
    {
        $buildDir = plugin_dir_path(ABCNORIO_CUSTOM_FUNC_FILE) . 'build/';
        $assetFile = $buildDir . 'index.asset.php';

        if (! file_exists($assetFile)) {
            return;
        }

        $asset = require $assetFile;

        wp_enqueue_script(
            'abcnorio-custom-func-editor',
            plugin_dir_url(ABCNORIO_CUSTOM_FUNC_FILE) . 'build/index.js',
            $asset['dependencies'],
            $asset['version'],
            false
        );

        wp_add_inline_script(
            'abcnorio-custom-func-editor',
            'window.abcnorioEditorShells = ' . wp_json_encode(
                ComponentIngestor::editorShells(),
                JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
            ) . ';',
            'before'
        );
    }

    public static function enqueueBlockComponentAssets(): void
    {
        if (is_admin()) {
            $screen = get_current_screen();
            if (! $screen instanceof \WP_Screen || ! $screen->is_block_editor()) {
                return;
            }
        }

        self::enqueueComponentRuntimeStyles();

        try {
            ComponentIngestor::enqueueEditorStyles();
            ComponentIngestor::enqueue_component_deps('event-listing');
            ComponentIngestor::enqueue_component_deps('content-listing');
        } catch (\Throwable $e) {
            self::handleComponentSystemFailure($e, 'block component deps enqueue');
        }

    }

    public static function enqueueComponentRuntimeStyles(): void
    {
        try {
            ComponentIngestor::enqueueRuntimeStyles();
        } catch (\Throwable $e) {
            self::handleComponentSystemFailure($e, 'runtime styles enqueue');
        }
    }

    private static function shouldFailLoudForComponents(): bool
    {
        return is_admin();
    }

    private static function handleComponentSystemFailure(\Throwable $error, string $context): void
    {
        if (self::shouldFailLoudForComponents()) {
            wp_die($error->getMessage(), 'Components Engine Failure', ['response' => 500]);
        }

        $message = sprintf('[abcnorio-func] Component system skipped in %s: %s', $context, $error->getMessage());
        error_log($message);
    }


    public static function disableGutenbergLayoutPanel($metadata)
    {
        if (! is_array($metadata)) {
            return $metadata;
        }

        if (($metadata['name'] ?? null) === 'core/group') {
            $metadata['supports']['color']['background'] = false;
        }

        $supports = $metadata['supports'] ?? null;
        if (! is_array($supports)) {
            return $metadata;
        }

        if (isset($supports['layout'])) {
            if (is_array($supports['layout'])) {
                $supports['layout']['allowEditing'] = false;
            } else {
                $supports['layout'] = false;
            }
        }

        // Backward compatibility for older block types.
        if (isset($supports['__experimentalLayout'])) {
            $supports['__experimentalLayout'] = false;
        }

        $metadata['supports'] = $supports;

        return $metadata;
    }

}