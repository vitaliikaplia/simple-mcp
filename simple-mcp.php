<?php
/**
 * Plugin Name: Simple MCP
 * Description: A private MCP server for WordPress: its own endpoint outside the REST API, personal keys that mirror WordPress roles and capabilities, WP-CLI for administrators (with a deny-list) and safe typed tools for content, Gutenberg blocks, ACF, media and multilingual sites.
 * Version: 2.7.9
 * Author: Vitalii Kaplia
 * Author URI: https://kaplia.pro/
 * Requires at least: 6.0
 * Requires PHP: 8.1
 * Tested up to: 7.1
 * Update URI: https://github.com/vitaliikaplia/simple-mcp
 * Text Domain: simple-mcp
 * Domain Path: /languages
 * License: GPL-2.0-or-later
 *
 * Приватний плагін — не для публікації. Використовується для власних проєктів.
 */

if (!defined('ABSPATH')) exit;

// Мінімум — PHP 8.1. WordPress не активує й не оновлює плагін на старішому PHP, але якщо PHP сервера
// понизили вже після активації (або WP-CLI запущено старішим CLI-php), не валимо сайт фатальною
// помилкою: показуємо адмінам повідомлення й нічого не завантажуємо. Цей файл парситься й на PHP 7.
if (PHP_VERSION_ID < 80100) {
    $simple_mcp_old_php = function () {
        if (!current_user_can('activate_plugins')) return;
        $msg = 'Simple MCP needs PHP 8.1 or newer (now %s), so the plugin was not loaded. Update the site\'s PHP.';
        if (function_exists('__')) {
            /* translators: %s: the PHP version of the server */
            $msg = __('Simple MCP needs PHP 8.1 or newer (now %s), so the plugin was not loaded. Update the site\'s PHP.', 'simple-mcp');
        }
        echo '<div class="notice notice-error"><p>', esc_html(sprintf($msg, PHP_VERSION)), '</p></div>';
    };
    add_action('admin_notices', $simple_mcp_old_php);
    add_action('network_admin_notices', $simple_mcp_old_php);
    add_action('init', function () {
        if (function_exists('load_plugin_textdomain')) load_plugin_textdomain('simple-mcp', false, basename(__DIR__) . '/languages');
    });
    unset($simple_mcp_old_php);
    return;
}

define('SIMPLE_MCP_VERSION', '2.7.9');
define('SIMPLE_MCP_FILE', __FILE__);
define('SIMPLE_MCP_DIR', plugin_dir_path(__FILE__));
define('SIMPLE_MCP_URL', plugin_dir_url(__FILE__));
define('SIMPLE_MCP_BASENAME', plugin_basename(__FILE__));
// Гілка dev-каналу авто-оновлення (SIMPLE_MCP_UPDATE_CHANNEL = 'branch'); можна перевизначити в wp-config.php
if (!defined('SIMPLE_MCP_GITHUB_BRANCH')) define('SIMPLE_MCP_GITHUB_BRANCH', 'master');

require_once SIMPLE_MCP_DIR . 'includes/class-simple-mcp.php';
require_once SIMPLE_MCP_DIR . 'includes/class-auth.php';
require_once SIMPLE_MCP_DIR . 'includes/class-oauth.php';
require_once SIMPLE_MCP_DIR . 'includes/class-oauth-server.php';
require_once SIMPLE_MCP_DIR . 'includes/class-audit.php';
require_once SIMPLE_MCP_DIR . 'includes/class-tools.php';
require_once SIMPLE_MCP_DIR . 'includes/class-simple-mcp-cli.php';
require_once SIMPLE_MCP_DIR . 'includes/class-endpoint.php';
require_once SIMPLE_MCP_DIR . 'includes/class-admin.php';
require_once SIMPLE_MCP_DIR . 'includes/class-user-keys.php';
require_once SIMPLE_MCP_DIR . 'includes/class-simple-mcp-github-updater.php';

// Tool modules (each exposes a static defs() merged into the tool registry)
foreach (glob(SIMPLE_MCP_DIR . 'includes/tools/*.php') as $__tool_module) {
    require_once $__tool_module;
}

// Переклади того, що бачать люди (адмінка, профіль, сторінка згоди OAuth, лист, оновлення): мова-джерело — англійська,
// languages/simple-mcp-uk.mo — українська. Відповіді агентам (описи інструментів, інструкції, помилки) не перекладаються.
add_action('init', function () {
    load_plugin_textdomain('simple-mcp', false, dirname(SIMPLE_MCP_BASENAME) . '/languages');
});

register_activation_hook(__FILE__, ['Simple_MCP', 'activate']);
register_deactivation_hook(__FILE__, ['Simple_MCP', 'deactivate']);

add_action('plugins_loaded', ['Simple_MCP', 'init']);
