<?php

/**
 * Plugin Name:       Redgifs Video Block
 * Plugin URI:        https://github.com/chrismccoy/redgifs-video-block
 * Description:       A Gutenberg block that imports RedGifs videos by URL and converts them into native video blocks.
 * Version:           1.0.0
 * Author:            Chris McCoy
 * Author URI:        https://github.com/chrismccoy
 * Text Domain:       redgifs-video-block
 * Requires at least: 6.0
 * Requires PHP:      8.0
 *
 * @package RedgifsBlock
 */

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Current plugin version.
 */
define('REDGIFS_BLOCK_VERSION', '1.0.0');

/**
 * Schema version for the plugin's post-meta layout.
 */
define('REDGIFS_BLOCK_DB_VERSION', '2');

/**
 * Absolute path to the main plugin file.
 */
define('REDGIFS_BLOCK_FILE', __FILE__);

/**
 * Absolute path to the plugin directory
 */
define('REDGIFS_BLOCK_DIR', plugin_dir_path(__FILE__));

/**
 * URL to the plugin directory
 */
define('REDGIFS_BLOCK_URL', plugin_dir_url(__FILE__));

// Core Files
require_once REDGIFS_BLOCK_DIR . 'includes/class-redgifs-api-client.php';
require_once REDGIFS_BLOCK_DIR . 'includes/class-redgifs-media-handler.php';
require_once REDGIFS_BLOCK_DIR . 'includes/class-redgifs-rest-controller.php';

/**
 * Registers the Gutenberg editor block with the REST API
 * controller that handles video imports.
 */
final class Redgifs_Video_Block
{
    /**
     * The single instance of this class.
     */
    private static ?self $instance = null;

    /**
     * Option storing the meta schema version already applied.
     */
    private const DB_VERSION_OPTION = 'redgifs_block_db_version';

    /**
     * Creates the singleton instance if it does not already exist.
     */
    public static function init(): void
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }
    }

    /**
     * Sets up WordPress hooks for block registration and REST routes.
     */
    private function __construct()
    {
        add_action('init', [$this, 'registerBlock']);
        add_action('enqueue_block_editor_assets', [$this, 'registerEditorScript']);
        add_action('rest_api_init', [$this, 'registerRestRoutes']);
        add_action('delete_attachment', [Redgifs_Media_Handler::class, 'onAttachmentDeleted']);
    }

    /**
     * Registers the Gutenberg block type.
     */
    public function registerBlock(): void
    {
        register_block_type('redgifs-video-block/redgifs', [
            'api_version' => 3,
        ]);
    }

    /**
     * Registers and enqueues the editor script.
     */
    public function registerEditorScript(): void
    {
        $scriptPath = REDGIFS_BLOCK_DIR . 'js/block.js';

        wp_register_script(
            'redgifs-video-block',
            REDGIFS_BLOCK_URL . 'js/block.js',
            [
                'wp-blocks',
                'wp-element',
                'wp-components',
                'wp-block-editor',
                'wp-data',
                'wp-i18n',
                'wp-api-fetch',
            ],
            file_exists($scriptPath)
                ? (string) filemtime($scriptPath)
                : REDGIFS_BLOCK_VERSION,
            true
        );

        wp_enqueue_script('redgifs-video-block');
    }

    /**
     * Registers REST routes.
     */
    public function registerRestRoutes(): void
    {
        (new Redgifs_Rest_Controller())->registerRoutes();
    }
}

Redgifs_Video_Block::init();
