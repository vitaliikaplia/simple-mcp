<?php
/**
 * Integration test (needs WordPress + ACF PRO + wp-loc with two active languages; not part of
 * tests/run.php or CI):
 *
 *   wp eval-file wp-content/plugins/simple-mcp/tests/integration/acf-wp-loc-option-slashes.php
 *
 * Checks that acf_update stores text with backslashes and quotes byte for byte on a language options
 * page ("options_{lang}"), for a plain field and for container rows (repeater, group). wp-loc writes
 * container rows of translated options itself: before 1.13.5 without wp_unslash, from 1.13.5 with it,
 * as ACF does, so acf_slash() must pick the right slashing for the installed version. Simple MCP does
 * not have to be active: the test loads it from this checkout when it is not. Every write happens
 * inside a transaction that is rolled back. Exit code 1 on any failure.
 */
if (!defined('ABSPATH')) exit;

global $wpdb;
$smcp_sl_fail = 0;
$smcp_sl_check = function ($ok, $label) use (&$smcp_sl_fail) {
    echo ($ok ? 'ok   ' : 'FAIL ') . $label . "\n";
    if (!$ok) $smcp_sl_fail++;
};

if (!function_exists('acf_add_local_field_group') || !class_exists('WP_LOC') || !class_exists('WP_LOC_Languages')) {
    echo "SKIP: needs ACF PRO and wp-loc\n";
    return;
}
if (!class_exists('Simple_MCP_Tools')) {
    require_once dirname(__DIR__, 2) . '/simple-mcp.php';
}

$smcp_sl_default = WP_LOC_Languages::get_default_language();
$smcp_sl_other   = current(array_diff(array_keys(WP_LOC_Languages::get_active_languages()), [$smcp_sl_default])) ?: null;
if (!$smcp_sl_other) {
    echo "SKIP: needs a second active language in wp-loc\n";
    return;
}
$smcp_sl_admins = get_users(['role' => 'administrator', 'fields' => 'ID', 'number' => 1]);
wp_set_current_user((int) ($smcp_sl_admins[0] ?? 0));

echo 'wp-loc ' . (defined('WP_LOC_VERSION') ? WP_LOC_VERSION : '?') . ', languages ' . $smcp_sl_default . ' + ' . $smcp_sl_other . "\n";

$smcp_sl_typed = 'He said "hi", it' . "'" . 's C:' . chr(92) . 'dir and ' . chr(92) . '"escaped' . chr(92) . '"';
$smcp_sl_page  = 'smcp-slashes-test';

$wpdb->query('START TRANSACTION');
try {
    if (function_exists('acf_add_options_page')) {
        acf_add_options_page(['page_title' => 'Simple MCP slashes', 'menu_slug' => $smcp_sl_page, 'post_id' => 'options']);
    }
    acf_add_local_field_group([
        'key'      => 'group_smcp_slashes',
        'title'    => 'Simple MCP slashes',
        'fields'   => [
            ['key' => 'field_smcp_sl_text', 'name' => 'smcp_sl_text', 'label' => 'T', 'type' => 'text', 'translation_mode' => 'translatable'],
            ['key' => 'field_smcp_sl_rep', 'name' => 'smcp_sl_rep', 'label' => 'R', 'type' => 'repeater', 'translation_mode' => 'translatable', 'sub_fields' => [
                ['key' => 'field_smcp_sl_rep_text', 'name' => 'smcp_sl_rep_text', 'label' => 'RT', 'type' => 'text', 'translation_mode' => 'translatable'],
            ]],
            ['key' => 'field_smcp_sl_grp', 'name' => 'smcp_sl_grp', 'label' => 'G', 'type' => 'group', 'translation_mode' => 'translatable', 'sub_fields' => [
                ['key' => 'field_smcp_sl_grp_text', 'name' => 'smcp_sl_grp_text', 'label' => 'GT', 'type' => 'text', 'translation_mode' => 'translatable'],
            ]],
        ],
        'location' => [[['param' => 'options_page', 'operator' => '==', 'value' => $smcp_sl_page]]],
    ]);

    $smcp_sl_write = function ($field, $value) use ($smcp_sl_other) {
        $res = Simple_MCP_Tools::tool_acf_update(['post_id' => 'option', 'lang' => $smcp_sl_other, 'field' => $field, 'value' => $value]);
        if (!empty($res['isError'])) {
            echo '     ' . ($res['content'][0]['text'] ?? 'error') . "\n";
            return null;
        }
        return (string) ($res['structuredContent']['post_id'] ?? '');
    };

    $id = $smcp_sl_write('field_smcp_sl_text', $smcp_sl_typed);
    $smcp_sl_check($id !== null && $id !== 'options', 'a plain field is written to the language storage (' . var_export($id, true) . ')');
    $raw = $id ? get_option($id . '_smcp_sl_text') : null;
    $smcp_sl_check($raw === $smcp_sl_typed, 'a plain field keeps backslashes and quotes: ' . var_export($raw, true));

    $id = $smcp_sl_write('field_smcp_sl_rep', [['smcp_sl_rep_text' => $smcp_sl_typed]]);
    $raw = $id ? get_option($id . '_smcp_sl_rep_0_smcp_sl_rep_text') : null;
    $smcp_sl_check($raw === $smcp_sl_typed, 'a repeater row keeps backslashes and quotes: ' . var_export($raw, true));

    $id = $smcp_sl_write('field_smcp_sl_grp', ['smcp_sl_grp_text' => $smcp_sl_typed]);
    $raw = $id ? get_option($id . '_smcp_sl_grp_smcp_sl_grp_text') : null;
    $smcp_sl_check($raw === $smcp_sl_typed, 'a group sub-field keeps backslashes and quotes: ' . var_export($raw, true));
} finally {
    $wpdb->query('ROLLBACK');
    wp_cache_flush();
}

echo $smcp_sl_fail ? "\nFAILED: $smcp_sl_fail\n" : "\nALL OK\n";
if ($smcp_sl_fail) {
    class_exists('WP_CLI') ? WP_CLI::halt(1) : exit(1);
}
