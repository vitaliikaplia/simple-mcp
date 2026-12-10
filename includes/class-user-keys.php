<?php
/**
 * Персональні MCP-ключі в профілі користувача.
 *
 * Секція «Simple MCP» на екрані профілю (свого — show_user_profile, чужого —
 * edit_user_profile для адмінів). Користувач може мати до Simple_MCP_Auth::MAX_KEYS
 * іменованих ключів (окремий для кожного пристрою/клієнта): список із датою створення,
 * автором, останнім використанням; кожен ключ відкликається окремо.
 * Генерація/відкликання — через admin-post nonce-посилання (сторінка профілю — одна велика
 * <form>, вкладені форми не можна; назву нового ключа JS додає до посилання).
 * Plaintext ключа показується РІВНО ОДИН РАЗ через короткоживучий транзієнт (окремий для
 * пари «хто дивиться — чий профіль»), разом із готовою командою підключення для Claude Code.
 * Генерація й відкликання пишуться в аудит-лог (хто, для кого, який ключ).
 */
if (!defined('ABSPATH')) exit;

class Simple_MCP_User_Keys {

    const FLASH_PREFIX = 'simple_mcp_flash_';

    static function init() {
        add_action('show_user_profile', [__CLASS__, 'render']);   // власний профіль
        add_action('edit_user_profile', [__CLASS__, 'render']);   // чужий профіль (адмін)
        add_action('admin_post_simple_mcp_user_genkey', [__CLASS__, 'handle_genkey']);
        add_action('admin_post_simple_mcp_user_revoke', [__CLASS__, 'handle_revoke']);
    }

    /** Чи може поточний користувач керувати ключем $user (свій профіль або право edit_user). */
    static function can_manage($user_id) {
        if (get_current_user_id() === (int) $user_id) return true;
        return current_user_can('edit_user', $user_id);
    }

    /** Транзієнт одноразового показу: окремий для глядача й власника профілю */
    static function flash_key($viewer_id, $target_id) {
        return self::FLASH_PREFIX . (int) $viewer_id . '_' . (int) $target_id;
    }

    /** Людські назви груп інструментів для зведення дозволів. */
    static function perm_labels() {
        return [
            'mcp'        => __('Content core (posts, ACF, media)', 'simple-mcp'),
            'blocks'     => __('Blocks', 'simple-mcp'),
            'wploc'      => __('Multilingual', 'simple-mcp'),
            'content'    => __('Content and discovery', 'simple-mcp'),
            'abilities'  => __('Plugin and theme tools', 'simple-mcp'),
            'wp_cli'     => 'wp_cli (god-mode)',
            'server_ops' => __('Server operations', 'simple-mcp'),
        ];
    }

    /** Логін користувача за id (або '—' / '#id видалено') */
    static function user_label($uid) {
        $uid = (int) $uid;
        if (!$uid) return '—';
        $u = get_userdata($uid);
        /* translators: %d: a user ID */
        return $u ? $u->user_login : sprintf(__('#%d (deleted)', 'simple-mcp'), $uid);
    }

    /** Перекладений текст із <code> / <strong> — лише ці теги */
    static function kses($s) {
        return wp_kses((string) $s, ['code' => ['style' => true], 'strong' => []]);
    }

    static function fmt_time($ts) {
        return $ts ? wp_date(get_option('date_format') . ' H:i', (int) $ts) : '';
    }

    static function render($user) {
        if (!self::can_manage($user->ID)) return;

        $perms    = Simple_MCP::user_perms($user);
        $has_mcp  = !empty($perms['mcp']);
        $keys     = Simple_MCP_Auth::keys_for($user->ID);
        $endpoint = home_url('/' . trim((string) Simple_MCP::opt('path', 'simple-mcp'), '/'));
        $viewer   = get_current_user_id();
        $is_self  = $viewer === (int) $user->ID;
        $max      = Simple_MCP_Auth::MAX_KEYS;

        $flash_key = self::flash_key($viewer, $user->ID);
        $flash     = get_transient($flash_key);
        if ($flash) delete_transient($flash_key);
        if (is_string($flash)) $flash = ['key' => $flash, 'name' => '']; // формат до 2.5.0

        $nonce   = wp_create_nonce('simple_mcp_user_key_' . $user->ID);
        $gen_url = add_query_arg(
            ['action' => 'simple_mcp_user_genkey', 'user_id' => $user->ID, '_wpnonce' => $nonce],
            admin_url('admin-post.php')
        );
        $revoke_url = function ($key_id) use ($user, $nonce) {
            return add_query_arg(
                ['action' => 'simple_mcp_user_revoke', 'user_id' => $user->ID, 'key_id' => $key_id, '_wpnonce' => $nonce],
                admin_url('admin-post.php')
            );
        };
        ?>
        <style>
            <?php // Вкладена таблиця в .form-table профілю: скасовуємо стилі .form-table th/td (ширина 200px, асиметричні відступи, блочні комірки на мобільному) ?>
            .form-table .simple-mcp-keys-wrap { max-width: 900px; overflow-x: auto; }
            .form-table .simple-mcp-keys { margin: 0; }
            .form-table .simple-mcp-keys th,
            .form-table .simple-mcp-keys td { display: table-cell; width: auto; padding: 10px 12px; margin: 0;
                line-height: 1.5; font-size: 13px; vertical-align: middle; text-align: left; }
            .form-table .simple-mcp-keys thead th { font-weight: 600; white-space: nowrap; }
            .form-table .simple-mcp-keys .simple-mcp-key-meta { display: block; margin-top: 2px; color: #757575; font-size: 12px; }
            .form-table .simple-mcp-keys .simple-mcp-key-meta code { font-size: 11px; padding: 1px 4px; }
            .form-table .simple-mcp-keys .simple-mcp-key-muted { color: #8c8f94; }
            .form-table .simple-mcp-keys .simple-mcp-key-actions { text-align: right; white-space: nowrap; width: 1%; }
            <?php // Мобільний: кожен ключ — картка з підписами полів (як списки WordPress), без прокрутки ?>
            @media screen and (max-width: 782px) {
                .form-table .simple-mcp-keys thead { display: none; }
                .form-table .simple-mcp-keys,
                .form-table .simple-mcp-keys tbody,
                .form-table .simple-mcp-keys tr { display: block; width: 100%; box-sizing: border-box; }
                .form-table .simple-mcp-keys tr { padding: 8px 0; border-bottom: 1px solid #c3c4c7; }
                .form-table .simple-mcp-keys tr:last-child { border-bottom: 0; }
                .form-table .simple-mcp-keys td { display: block; padding: 3px 12px; }
                .form-table .simple-mcp-keys td[data-label]::before { content: attr(data-label) ": "; font-weight: 600; color: #50575e; }
                .form-table .simple-mcp-keys .simple-mcp-key-actions { text-align: left; width: auto; padding-top: 8px; }
            }
        </style>
        <h2 id="simple-mcp"><?php esc_html_e('Simple MCP — access keys', 'simple-mcp'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('MCP access of the role', 'simple-mcp'); ?></th>
                <td>
                    <?php if ($has_mcp): ?>
                        <?php
                        $labels  = self::perm_labels();
                        $granted = [];
                        foreach (Simple_MCP::PERMS as $p) {
                            if (!empty($perms[$p])) $granted[] = $labels[$p];
                        }
                        ?>
                        <span style="color:#008a20;font-weight:600">● <?php esc_html_e('allowed', 'simple-mcp'); ?></span>
                        <p class="description"><?php
                            /* translators: %s: tool groups joined with · */
                            echo esc_html(sprintf(__('Tool groups of this user (by role): %s. Inside the groups the role\'s native WordPress capabilities apply.', 'simple-mcp'), implode(' · ', $granted))); ?></p>
                    <?php else: ?>
                        <span style="color:#b32d2e;font-weight:600">● <?php esc_html_e('denied', 'simple-mcp'); ?></span>
                        <p class="description"><?php esc_html_e('This user\'s role has no MCP access.', 'simple-mcp'); ?>
                            <?php if (current_user_can('manage_options')): ?>
                                <?php
                                /* translators: %s: link to Settings → Simple MCP → Permissions */
                                echo wp_kses(sprintf(__('Turn it on in %s.', 'simple-mcp'), '<a href="' . esc_url(admin_url('options-general.php?page=simple-mcp&tab=roles')) . '">' . esc_html__('Settings → Simple MCP → Permissions', 'simple-mcp') . '</a>'), ['a' => ['href' => true]]); ?>
                            <?php else: ?>
                                <?php esc_html_e('Ask the site administrator.', 'simple-mcp'); ?>
                            <?php endif; ?>
                        </p>
                    <?php endif; ?>
                </td>
            </tr>

            <?php if (is_array($flash) && !empty($flash['key'])): ?>
                <tr>
                    <th scope="row"><?php esc_html_e('New key', 'simple-mcp'); ?></th>
                    <td>
                        <div style="border:1px solid #dba617;background:#fcf9e8;border-radius:4px;padding:12px 16px;max-width:720px">
                            <p style="margin:0 0 6px"><strong><?php
                                /* translators: %s: the key's name */
                                echo esc_html($flash['name'] !== '' ? sprintf(__('The key “%s” is shown only once. Copy it now:', 'simple-mcp'), $flash['name']) : __('The key is shown only once. Copy it now:', 'simple-mcp')); ?></strong></p>
                            <p style="margin:0 0 10px"><code style="font-size:13px;user-select:all;background:#fff;padding:6px 10px;display:inline-block;border:1px solid #ccc;word-break:break-all"><?php echo esc_html($flash['key']); ?></code></p>
                            <p style="margin:0 0 6px"><strong><?php esc_html_e('Connecting in Claude Code:', 'simple-mcp'); ?></strong></p>
                            <p style="margin:0"><code style="font-size:12px;user-select:all;background:#fff;padding:6px 10px;display:inline-block;border:1px solid #ccc;word-break:break-all">claude mcp add --transport http simple-mcp <?php echo esc_html($endpoint); ?> --header "Authorization: Bearer <?php echo esc_html($flash['key']); ?>"</code></p>
                        </div>
                    </td>
                </tr>
            <?php endif; ?>

            <tr>
                <th scope="row"><?php esc_html_e('Keys', 'simple-mcp'); ?></th>
                <td>
                    <?php if ($keys): ?>
                        <div class="simple-mcp-keys-wrap">
                        <table class="widefat striped simple-mcp-keys">
                            <thead><tr><th scope="col"><?php esc_html_e('Name', 'simple-mcp'); ?></th><th scope="col"><?php esc_html_e('Created', 'simple-mcp'); ?></th><th scope="col"><?php esc_html_e('By', 'simple-mcp'); ?></th><th scope="col"><?php esc_html_e('Last used', 'simple-mcp'); ?></th><th scope="col" class="simple-mcp-key-actions"><span class="screen-reader-text"><?php esc_html_e('Actions', 'simple-mcp'); ?></span></th></tr></thead>
                            <tbody>
                            <?php foreach ($keys as $k): ?>
                                <tr>
                                    <td class="simple-mcp-key-name"><strong><?php echo esc_html($k['name']); ?></strong>
                                        <span class="simple-mcp-key-meta"><?php if (($k['via'] ?? '') !== ''): ?><?php echo esc_html($k['via']); ?> · <?php endif; ?>id <code><?php echo esc_html($k['id']); ?></code></span></td>
                                    <td data-label="<?php esc_attr_e('Created', 'simple-mcp'); ?>"><?php echo esc_html(self::fmt_time($k['created']) ?: '—'); ?></td>
                                    <td data-label="<?php esc_attr_e('By', 'simple-mcp'); ?>"><?php
                                        if ($k['legacy']) {
                                            echo '<span class="simple-mcp-key-muted">—</span>';
                                        } elseif ((int) $k['created_by'] === (int) $user->ID) {
                                            esc_html_e('owner', 'simple-mcp');
                                        } else {
                                            echo esc_html(self::user_label($k['created_by']));
                                        }
                                    ?></td>
                                    <td data-label="<?php esc_attr_e('Last used', 'simple-mcp'); ?>"><?php if ($k['last_used']): ?>
                                            <?php echo esc_html(self::fmt_time($k['last_used'])); ?>
                                            <?php if ($k['last_ip'] !== ''): ?><span class="simple-mcp-key-meta"><?php echo esc_html($k['last_ip']); ?></span><?php endif; ?>
                                        <?php else: ?>
                                            <span class="simple-mcp-key-muted"><?php echo $k['legacy'] ? esc_html__('not used since 2.5.0', 'simple-mcp') : esc_html__('not used yet', 'simple-mcp'); ?></span>
                                        <?php endif; ?></td>
                                    <td class="simple-mcp-key-actions">
                                        <a class="button button-link-delete" href="<?php echo esc_url($revoke_url($k['id'])); ?>"
                                           onclick="return confirm(<?php
                                               /* translators: %s: the key's name */
                                               echo esc_attr(wp_json_encode(sprintf(__('Revoke the key “%s”? Clients connected with it will stop working.', 'simple-mcp'), $k['name']))); ?>)"><?php
                                           esc_html_e('Revoke', 'simple-mcp'); ?></a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                        </div>
                        <?php if (count($keys) > 1): ?>
                            <p style="margin:8px 0 0"><a class="button-link-delete" href="<?php echo esc_url($revoke_url('')); ?>"
                                  onclick="return confirm(<?php echo esc_attr(wp_json_encode(__('Revoke ALL keys of this user?', 'simple-mcp'))); ?>)"><?php esc_html_e('Revoke all', 'simple-mcp'); ?></a></p>
                        <?php endif; ?>
                    <?php else: ?>
                        <span style="color:#b32d2e">● <?php esc_html_e('no keys', 'simple-mcp'); ?></span>
                    <?php endif; ?>

                    <?php if ($has_mcp): ?>
                        <?php if (count($keys) < $max): ?>
                            <p style="margin:12px 0 0;display:flex;gap:6px;flex-wrap:wrap;align-items:center">
                                <label for="simple-mcp-key-name" class="screen-reader-text"><?php esc_html_e('Name of the new key', 'simple-mcp'); ?></label>
                                <input type="text" id="simple-mcp-key-name" maxlength="60" class="regular-text" placeholder="<?php esc_attr_e('Name, e.g. Claude Code — laptop', 'simple-mcp'); ?>" autocomplete="off"
                                       onkeydown="if(event.key==='Enter'){event.preventDefault();document.getElementById('simple-mcp-genkey').click();}">
                                <a class="button" id="simple-mcp-genkey" href="<?php echo esc_url($gen_url); ?>" data-url="<?php echo esc_attr($gen_url); ?>"
                                   onclick="var n=document.getElementById('simple-mcp-key-name');this.href=this.getAttribute('data-url')+'&amp;name='+encodeURIComponent(n?n.value:'');return true;"><?php esc_html_e('Generate a key', 'simple-mcp'); ?></a>
                            </p>
                            <p class="description"><?php
                                /* translators: %d: the most keys a user may have */
                                echo esc_html(sprintf(_n('A new key does not cancel the existing ones. Up to %d key, one per device or client, so that you can revoke them separately.', 'A new key does not cancel the existing ones. Up to %d keys, one per device or client, so that you can revoke them separately.', $max, 'simple-mcp'), $max)); ?></p>
                        <?php else: ?>
                            <p class="description" style="margin-top:10px"><?php
                                /* translators: %d: the most keys a user may have */
                                echo esc_html(sprintf(_n('The limit of %d key is reached: revoke one you do not need to create a new one.', 'The limit of %d keys is reached: revoke one you do not need to create a new one.', $max, 'simple-mcp'), $max)); ?></p>
                        <?php endif; ?>
                        <p class="description"><?php
                            echo self::kses(sprintf($is_self
                                /* translators: %s: the user's roles */
                                ? __('Only a SHA-256 hash is stored in the database. The key acts as you, with the permissions of your role (%s).', 'simple-mcp')
                                /* translators: %s: the user's roles */
                                : __('Only a SHA-256 hash is stored in the database. The key acts as this user, with the permissions of their role (%s).', 'simple-mcp'),
                                '<code>' . esc_html(implode(', ', (array) $user->roles)) . '</code>')); ?></p>
                        <p class="description"><?php
                            /* translators: %s: the endpoint address */
                            echo self::kses(sprintf(__('Endpoint: %s', 'simple-mcp'), '<code style="user-select:all">' . esc_html($endpoint) . '</code>')); ?></p>
                        <?php if (Simple_MCP_OAuth::enabled()) self::render_oauth_hints($endpoint); ?>
                    <?php elseif ($keys): ?>
                        <p class="description" style="color:#b32d2e"><?php esc_html_e('Keys exist, but the role no longer has MCP access, so authentication is refused. We suggest revoking them.', 'simple-mcp'); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
        </table>
        <?php
    }

    /** Як підключити агента без ключа (OAuth увімкнено): адреса й кроки в кожному агенті */
    static function render_oauth_hints($endpoint) {
        $e = esc_html($endpoint);
        ?>
        <details style="margin-top:12px;max-width:720px">
            <summary style="cursor:pointer;font-weight:600"><?php esc_html_e('Connecting without a key, with OAuth (ChatGPT, Claude, Gemini, Codex, Claude Code)', 'simple-mcp'); ?></summary>
            <div style="padding:8px 0 0">
                <p class="description" style="margin:0 0 8px"><?php
                    /* translators: %s: the endpoint address */
                    echo self::kses(sprintf(__('The agent needs only the address %s. It opens the login of this site itself and asks for permission; after “Allow” the connection appears in the list above, marked “OAuth”. It acts as you, with the permissions of your role; revoke it right here.', 'simple-mcp'), '<code style="user-select:all">' . $e . '</code>')); ?></p>
                <ul style="margin:0 0 0 18px;list-style:disc">
                    <li><strong>ChatGPT</strong>: <?php esc_html_e('Settings → Plugins → Browse catalog → Personal → “Add your own MCP server”; the URL is the address above, authentication is OAuth.', 'simple-mcp'); ?></li>
                    <li><strong><?php esc_html_e('Claude (claude.ai, the app)', 'simple-mcp'); ?></strong>: <?php esc_html_e('Settings → Connectors → “Add custom connector”; only the address, no OAuth Client ID.', 'simple-mcp'); ?></li>
                    <li><strong>Gemini</strong>: <?php esc_html_e('Connected apps → “Connect to an MCP server”; the address above.', 'simple-mcp'); ?></li>
                    <li><strong>Claude Code</strong>: <?php
                        /* translators: 1: a command to add the server, 2: the command that signs in */
                        echo self::kses(sprintf(__('%1$s, then %2$s → Authenticate.', 'simple-mcp'), '<code style="user-select:all">claude mcp add --transport http simple-mcp ' . $e . '</code>', '<code>/mcp</code>')); ?></li>
                    <li><strong>Codex</strong>: <?php
                        /* translators: 1: a command to add the server, 2: the command that signs in */
                        echo self::kses(sprintf(__('%1$s, then %2$s.', 'simple-mcp'), '<code style="user-select:all">codex mcp add simple-mcp --url ' . $e . '</code>', '<code>codex mcp login simple-mcp</code>')); ?></li>
                </ul>
            </div>
        </details>
        <?php
    }

    // ── Handlers ──────────────────────────────────────────────────────────

    static function handle_genkey() {
        $uid = intval($_GET['user_id'] ?? 0);
        check_admin_referer('simple_mcp_user_key_' . $uid);
        if (!$uid || !self::can_manage($uid)) wp_die('403');

        $user = get_user_by('id', $uid);
        if (!$user) wp_die(esc_html__('User not found.', 'simple-mcp'));
        $perms = Simple_MCP::user_perms($user);
        if (empty($perms['mcp'])) {
            wp_die(esc_html__('This user\'s role has no MCP access. Turn it on first in Settings → Simple MCP.', 'simple-mcp'));
        }

        $name = sanitize_text_field(wp_unslash((string) ($_GET['name'] ?? '')));
        $res  = Simple_MCP_Auth::create_key($uid, $name, get_current_user_id());
        if (is_wp_error($res)) {
            wp_die(esc_html($res->get_error_message()), '', ['back_link' => true]);
        }
        // Показуємо plaintext рівно один раз (короткий TTL — секрет не живе в БД довго)
        set_transient(self::flash_key(get_current_user_id(), $uid), ['key' => $res['key'], 'name' => $res['name']], 5 * MINUTE_IN_SECONDS);
        self::audit('key_generate', $user, [['id' => $res['id'], 'name' => $res['name']]]);
        self::redirect_back($uid);
    }

    static function handle_revoke() {
        $uid = intval($_GET['user_id'] ?? 0);
        check_admin_referer('simple_mcp_user_key_' . $uid);
        if (!$uid || !self::can_manage($uid)) wp_die('403');

        $key_id  = sanitize_key(wp_unslash((string) ($_GET['key_id'] ?? '')));
        $removed = Simple_MCP_Auth::revoke_key_for($uid, $key_id === '' ? null : $key_id);
        delete_transient(self::flash_key(get_current_user_id(), $uid));
        $user = get_user_by('id', $uid);
        if ($removed && $user) self::audit('key_revoke', $user, $removed);
        // Відкликано з вкладки «OAuth» сторінки налаштувань — туди й повертаємось
        if (($_GET['back'] ?? '') === 'oauth' && current_user_can('manage_options') && class_exists('Simple_MCP_Admin')) {
            wp_safe_redirect(Simple_MCP_Admin::tab_url('oauth', $removed ? ['revoked' => 1] : []));
            exit;
        }
        self::redirect_back($uid);
    }

    /** Аудит дій із ключами: хто (поточний користувач — рядок логу), для кого, які ключі */
    static function audit($action, $target, array $keys) {
        $actor = wp_get_current_user();
        foreach ($keys as $k) {
            Simple_MCP_Audit::log($action, [
                'for_user_id' => (int) $target->ID,
                'for_user'    => $target->user_login,
                'key_id'      => (string) $k['id'],
                'name'        => (string) $k['name'],
            ], 'ok', [
                'key_id' => (string) $k['id'],
                'detail' => ($action === 'key_generate' ? 'Ключ створив ' : 'Ключ відкликав ')
                    . ($actor->ID ? $actor->user_login : '?')
                    . ((int) $actor->ID === (int) $target->ID ? ' (власник)' : ' для ' . $target->user_login),
            ]);
        }
    }

    static function redirect_back($uid) {
        $url = (get_current_user_id() === $uid)
            ? admin_url('profile.php')
            : admin_url('user-edit.php?user_id=' . $uid);
        wp_safe_redirect($url . '#simple-mcp');
        exit;
    }
}
