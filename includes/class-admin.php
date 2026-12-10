<?php
/**
 * Сторінка налаштувань, по вкладках (&tab=…): Підключення (ендпоінт, ключі), Права (матриця прав по ролях —
 * дзеркало WordPress-ролей), Інструменти (WordPress Abilities інших плагінів і теми), OAuth (перемикачі й
 * підключені агенти), Налаштування (deny-list, IP-allowlist + довірені проксі, rate-limit, ретенція логу,
 * шляхи до бінарників — константи wp-config мають пріоритет), Журнал (виклики з фільтром і пагінацією).
 * Форма кожної вкладки зберігає лише свої поля.
 *
 * Ключі доступу тут НЕ генеруються — вони персональні й живуть у профілі користувача
 * (див. Simple_MCP_User_Keys). Тут лише рамка-нагадування з посиланням на профіль.
 */
if (!defined('ABSPATH')) exit;

class Simple_MCP_Admin {

    const PER_PAGE = 10;

    /** Вкладки сторінки: slug => назва (перекладена); порядок = порядок вкладок, перша — типова */
    static function tabs() {
        return [
            'connection' => __('Connection', 'simple-mcp'),
            'roles'      => __('Permissions', 'simple-mcp'),
            'tools'      => __('Tools', 'simple-mcp'),
            'oauth'      => 'OAuth',
            'settings'   => __('Settings', 'simple-mcp'),
            'log'        => __('Log', 'simple-mcp'),
        ];
    }
    /** Вкладки з формою: кожна зберігає лише свої поля */
    const FORM_TABS = ['roles', 'oauth', 'settings'];
    /** Старі якорі єдиної сторінки (закладки, документація) → вкладка */
    const ANCHOR_TABS = ['simple-mcp-log' => 'log', 'simple-mcp-oauth' => 'oauth', 'simple-mcp-abilities' => 'tools'];

    /** «Автоматичне прибирання → як часто»: ключі — Simple_MCP::HOUSEKEEPING_EVERY */
    static function housekeeping_labels() {
        return [
            'hourly'     => __('hourly', 'simple-mcp'),
            'twicedaily' => __('twice a day', 'simple-mcp'),
            'daily'      => __('daily', 'simple-mcp'),
            'weekly'     => __('weekly', 'simple-mcp'),
        ];
    }

    /**
     * Перекладений текст із розміткою (<code>, <strong>, посилання на вкладки) — лише дозволені теги.
     * Переклади наші, але так помилка в .po не зламає сторінку й не протягне скрипт.
     */
    static function html($s) {
        return wp_kses((string) $s, [
            'code'   => ['style' => true],
            'strong' => [],
            'em'     => [],
            'br'     => [],
            'a'      => ['href' => true],
            'span'   => ['class' => true, 'style' => true, 'title' => true],
        ]);
    }

    /** Поточна вкладка: ?tab=…; без неї параметри журналу ведуть на «Журнал», інакше — перша */
    static function current_tab() {
        $tab = sanitize_key(wp_unslash((string) ($_GET['tab'] ?? '')));
        if (isset(self::tabs()[$tab])) return $tab;
        foreach (['log_page', 'log_from', 'log_to', 'log_cleared'] as $k) {
            if (isset($_GET[$k])) return 'log';
        }
        return 'connection';
    }

    /** Адреса вкладки сторінки налаштувань (+ додаткові параметри) */
    static function tab_url($tab, array $args = []) {
        return add_query_arg(array_merge(['page' => 'simple-mcp', 'tab' => $tab], $args), admin_url('options-general.php'));
    }

    /** Посилання на вкладку для текстів сторінки: «<a>Права</a>» (лапки — з перекладу) */
    static function tab_link($tab) {
        /* translators: %s: a tab name quoted in running text (“Permissions”) */
        $label = sprintf(_x('“%s”', 'tab name in text', 'simple-mcp'), self::tabs()[$tab]);
        return '<a href="' . esc_url(self::tab_url($tab)) . '">' . esc_html($label) . '</a>';
    }

    static function init() {
        add_action('admin_menu', [__CLASS__, 'menu']);
        add_action('admin_post_simple_mcp_save', [__CLASS__, 'handle_save']);
        add_action('admin_post_simple_mcp_clear_log', [__CLASS__, 'handle_clear_log']);
        add_filter('plugin_action_links_' . SIMPLE_MCP_BASENAME, [__CLASS__, 'action_links']);
    }

    /** Валідація дати 'Y-m-d' (інакше — порожньо). */
    static function sanitize_date($v) {
        $v = sanitize_text_field((string) $v);
        if ($v === '') return '';
        $d = DateTime::createFromFormat('Y-m-d', $v);
        return ($d && $d->format('Y-m-d') === $v) ? $v : '';
    }

    static function menu() {
        add_options_page('Simple MCP', 'Simple MCP', 'manage_options', 'simple-mcp', [__CLASS__, 'render']);
    }

    /** «Налаштування» біля Деактивувати на сторінці Плагіни — лише для адмінів. */
    static function action_links($links) {
        if (!current_user_can('manage_options')) return $links;
        $settings = '<a href="' . esc_url(admin_url('options-general.php?page=simple-mcp')) . '">' . esc_html__('Settings', 'simple-mcp') . '</a>';
        array_unshift($links, $settings);
        return $links;
    }

    /** Рядки матриці прав: perm => [назва, підпис]. Порядок = порядок рядків. */
    static function perm_rows() {
        return [
            'mcp'        => [__('MCP access (content core)', 'simple-mcp'), 'get/update_post · find_posts · set_post_terms · revision_list / revision_restore · acf_get/acf_update · upload_* · cache_flush. ' . __('Off: the role has no MCP access at all.', 'simple-mcp')],
            'blocks'     => [__('Blocks', 'simple-mcp'), 'block_get / list_block_fields / block_update / block_batch / insert / move / remove / replace'],
            'wploc'      => [__('Multilingual', 'simple-mcp'), __('wploc_get_translations / link / create; with WP-LOC 1.13.1 and “Plugin and theme tools”, wp-loc-get-translations / link / create instead. Off: no translation tools at all.', 'simple-mcp')],
            'content'    => [__('Content and discovery', 'simple-mcp'), 'create_post / render_post / safe_delete / describe_site · term_list / term_create / term_update'],
            'abilities'  => [__('Plugin and theme tools', 'simple-mcp'), __('WordPress Abilities that other plugins and the theme marked for MCP (meta.mcp.public). Each tool\'s permissions are checked by its own plugin, with native WordPress capabilities.', 'simple-mcp')],
            'wp_cli'     => ['wp_cli (god-mode)', __('Direct WP-CLI. WP-CLI does not check roles (full database access), so only for roles with manage_options.', 'simple-mcp')],
            'server_ops' => [__('Server operations', 'simple-mcp'), __('wp-config + plugin/theme install/update/delete via wp_cli. Works only together with wp_cli.', 'simple-mcp')],
        ];
    }

    static function handle_save() {
        if (!current_user_can('manage_options')) wp_die('403');
        check_admin_referer('simple_mcp_save');

        $in  = wp_unslash($_POST);
        $o   = Simple_MCP::options();
        // Форма кожної вкладки зберігає лише свої поля: незнятий чекбокс у POST не приходить, тож інакше збереження
        // однієї вкладки вимикало б перемикачі інших. Без tab — форма єдиної сторінки до 2.7.4 (відкрита до
        // оновлення): зберігаємо все, як тоді.
        $tab = sanitize_key((string) ($in['tab'] ?? ''));
        $all = !in_array($tab, self::FORM_TABS, true);
        $rejected = [];

        if ($all || $tab === 'settings') {
            $o['enabled']      = !empty($in['enabled']);
            $o['path']         = sanitize_title((string) ($in['path'] ?? 'simple-mcp')) ?: 'simple-mcp';
            // Порожнє поле — значення за замовчуванням (а не 0 = «без ліміту» / «зберігати вічно»)
            $num = function ($key, $default) use ($in) {
                $v = trim((string) ($in[$key] ?? ''));
                return $v === '' ? $default : intval($v);
            };
            $o['rate_limit']   = max(0, $num('rate_limit', 120));
            $o['log_retention_days'] = max(0, min(3650, $num('log_retention_days', Simple_MCP_Audit::RETENTION_DEFAULT)));
            // Автоматичне прибирання — лише коли форма мала ці поля (список постить завжди): у відкритої до оновлення
            // сторінки 2.7.5 і старіших їх немає, а відсутній чекбокс інакше вимкнув би прибирання
            if (isset($in['housekeeping_every'])) {
                $every = sanitize_key((string) $in['housekeeping_every']);
                $o['housekeeping']       = !empty($in['housekeeping']);
                $o['housekeeping_every'] = isset(Simple_MCP::HOUSEKEEPING_EVERY[$every]) ? $every : 'daily';
            }
            $o['deny_list']    = self::lines_to_array((string) ($in['deny_list'] ?? ''));
            $o['ip_allowlist'] = self::lines_to_array((string) ($in['ip_allowlist'] ?? ''));

            // Шляхи до бінарників: константа wp-config має пріоритет (поле вимкнене й не постить —
            // лишаємо збережене); невалідний шлях (не php/wp, не існує, не абсолютний) не зберігаємо.
            // Під open_basedir (хостинг) файли поза сайтом не видно — тоді перевіряє пробний запуск,
            // тож спершу php (ним же перевіряємо щойно введений wp).
            $php_new = null;
            foreach (['php' => 'php_bin', 'wp' => 'wp_bin'] as $kind => $key) {
                if (self::bin_const($kind) !== '') continue;
                $val = trim(sanitize_text_field((string) ($in[$key] ?? '')));
                if ($val !== '' && method_exists('Simple_MCP', 'bin_path_valid')
                    && !Simple_MCP::bin_path_valid($kind, $val, true, $kind === 'wp' ? $php_new : null)) {
                    $rejected[] = $key;
                    continue; // попереднє значення лишається
                }
                $o[$key] = $val;
                if ($kind === 'php' && $val !== '') $php_new = $val;
            }
        }

        if ($all || $tab === 'oauth') {
            // OAuth: вмикає адміністратор; таблиці створюємо одразу, щоб перший агент не чекав міграції
            $o['oauth_enabled']      = !empty($in['oauth_enabled']);
            $o['oauth_wp_cli']       = !empty($in['oauth_wp_cli']);
            $o['oauth_any_redirect'] = !empty($in['oauth_any_redirect']);
            if ($o['oauth_enabled']) Simple_MCP_OAuth::ensure_tables();
        }

        if ($all || $tab === 'roles') {
            $o['roles'] = self::roles_from_post(isset($in['roles']) && is_array($in['roles']) ? $in['roles'] : []);
        }

        update_option(Simple_MCP::OPTION, $o);
        Simple_MCP::sync_prune_event(); // подія WP-Cron — за щойно збереженим «Автоматичним прибиранням»
        $url = self::tab_url($all ? 'connection' : $tab, ['saved' => 1]);
        if ($rejected) $url = add_query_arg('rejected', implode(',', $rejected), $url);
        wp_safe_redirect($url);
        exit;
    }

    /**
     * Матриця прав із POST вкладки «Права». Хард-лімит wp_cli/server_ops (лише manage_options-ролі)
     * застосовується й тут — вимкнені чекбокси не приходять у POST, але й підробити їх не можна.
     */
    static function roles_from_post(array $in_roles) {
        $ml    = Simple_MCP::multilingual_system();
        $roles = [];
        foreach (array_keys(wp_roles()->roles) as $slug) {
            $row = isset($in_roles[$slug]) && is_array($in_roles[$slug]) ? $in_roles[$slug] : [];
            $p = [];
            foreach (Simple_MCP::PERMS as $perm) $p[$perm] = !empty($row[$perm]);
            // Немає системи багатомовності → чекбокс disabled і не постить: зберігаємо попередній намір
            if (!$ml) $p['wploc'] = (bool) Simple_MCP::role_perms_raw($slug)['wploc'];
            // Немає Abilities API (WordPress < 6.9) → так само
            if (!Simple_MCP_Tools_Abilities::available()) $p['abilities'] = (bool) Simple_MCP::role_perms_raw($slug)['abilities'];
            // DISALLOW_FILE_MODS блокує server ops (чекбокс disabled) — так само зберігаємо намір
            if (method_exists('Simple_MCP', 'server_ops_locked') && Simple_MCP::server_ops_locked()) {
                $p['server_ops'] = (bool) Simple_MCP::role_perms_raw($slug)['server_ops'];
            }
            if (!Simple_MCP::role_can_godmode($slug)) { $p['wp_cli'] = false; $p['server_ops'] = false; }
            $roles[$slug] = $p;
        }
        return $roles;
    }

    /** Значення константи SIMPLE_MCP_WP_BIN / SIMPLE_MCP_PHP_BIN ('' — не задана) */
    static function bin_const($kind) {
        $const = $kind === 'php' ? 'SIMPLE_MCP_PHP_BIN' : 'SIMPLE_MCP_WP_BIN';
        return (defined($const) && constant($const)) ? (string) constant($const) : '';
    }

    /** Людська назва джерела бінарника (Simple_MCP::bin_source) */
    static function bin_source_label($kind) {
        if (!method_exists('Simple_MCP', 'bin_source')) return '';
        switch (Simple_MCP::bin_source($kind)) {
            case 'constant': return __('wp-config constant', 'simple-mcp');
            case 'option':   return __('settings', 'simple-mcp');
            default:         return __('auto-detected', 'simple-mcp');
        }
    }

    static function handle_clear_log() {
        if (!current_user_can('manage_options')) wp_die('403');
        check_admin_referer('simple_mcp_clear_log');
        Simple_MCP_Audit::clear();
        wp_safe_redirect(self::tab_url('log', ['log_cleared' => 1]));
        exit;
    }

    /** Блок «Інструменти плагінів і теми»: які WordPress Abilities бачить агент і чому інші приховані */
    static function render_abilities() {
        ?>
        <h2 id="simple-mcp-abilities"><?php esc_html_e('Plugin and theme tools', 'simple-mcp'); ?></h2>
        <?php if (!Simple_MCP_Tools_Abilities::available()): ?>
            <p class="description"><?php esc_html_e('The Abilities API arrived in WordPress 6.9. This site does not have it, so the agent sees no tools of other plugins.', 'simple-mcp'); ?></p>
            <?php return; endif;
        $scan = Simple_MCP_Tools_Abilities::scan();
        if (Simple_MCP::opt('abilities_default_off')):
            $on = [];
            foreach (array_keys(wp_roles()->roles) as $slug) {
                if (!empty(Simple_MCP::role_perms($slug)['abilities'])) $on[] = translate_user_role(wp_roles()->roles[$slug]['name']);
            }
            if (!$on): ?>
                <div class="notice notice-info inline" style="max-width:820px"><p><?php
                    /* translators: 1: a plugin version (2.7.1), 2: link to the Permissions tab */
                    echo self::html(sprintf(__('This site was updated from a version before %1$s, so plugin and theme tools are off for every role here: the agent sees exactly what it saw before the update. To show them, turn on the “Plugin and theme tools” row on the %2$s tab.', 'simple-mcp'),
                        esc_html(Simple_MCP::ABILITIES_SINCE), self::tab_link('roles'))); ?></p></div>
            <?php endif;
        endif;
        ?>
        <p class="description" style="max-width:820px"><?php
            /* translators: 1: <code>'meta' => ['mcp' => ['public' => true]]</code>, 2: <code>'public' => true</code>, 3: link to the Permissions tab */
            echo self::html(sprintf(__('Other plugins and the theme give the agent their tools as <strong>WordPress Abilities</strong> (<code>wp_register_ability</code>) marked %1$s (or %2$s), the same way as for the official WordPress MCP Adapter. The agent sees them if the role has “Plugin and theme tools” on the %3$s tab; the plugin itself checks the permissions of every call, Simple MCP keeps the log and the limits.', 'simple-mcp'),
                "<code>'meta' =&gt; ['mcp' =&gt; ['public' =&gt; true]]</code>", "<code>'public' =&gt; true</code>", self::tab_link('roles'))); ?></p>
        <?php if ($scan['tools']): ?>
            <table class="widefat striped" style="max-width:980px">
                <thead><tr><th><?php esc_html_e('Agent tool', 'simple-mcp'); ?></th><th>Ability</th><th><?php esc_html_e('What it does', 'simple-mcp'); ?></th><th><?php esc_html_e('Kind', 'simple-mcp'); ?></th></tr></thead>
                <tbody>
                <?php foreach ($scan['tools'] as $tool => $ability):
                    $ann  = Simple_MCP_Tools_Abilities::annotations((array) $ability->get_meta());
                    $kind = $ann['readOnlyHint'] ? __('read-only', 'simple-mcp') : ($ann['destructiveHint'] ? __('changes data (may delete)', 'simple-mcp') : __('changes data', 'simple-mcp'));
                ?>
                    <tr>
                        <td><code><?php echo esc_html($tool); ?></code></td>
                        <td><code><?php echo esc_html($ability->get_name()); ?></code></td>
                        <td><?php echo esc_html($ability->get_label()); ?><?php
                            $need = Simple_MCP_Tools_Abilities::required_perm($ability->get_name());
                            $rows = self::perm_rows();
                            if ($need !== null && isset($rows[$need])): ?><br><span class="description"><?php
                                /* translators: %s: a row of the permissions matrix (Multilingual) */
                                echo esc_html(sprintf(__('also needs the “%s” row', 'simple-mcp'), $rows[$need][0])); ?></span><?php endif; ?></td>
                        <td><?php echo esc_html($kind); ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        <?php else: ?>
            <p class="description"><?php esc_html_e('No plugin or theme has marked its abilities for MCP yet.', 'simple-mcp'); ?></p>
        <?php endif; ?>
        <?php if ($scan['hidden']): ?>
            <details style="margin-top:8px;max-width:980px">
                <summary style="cursor:pointer"><?php
                    /* translators: %d: number of abilities */
                    echo esc_html(sprintf(__('Not shown to the agent: %d', 'simple-mcp'), count($scan['hidden']))); ?></summary>
                <ul style="margin:6px 0 0 18px;list-style:disc">
                    <?php foreach ($scan['hidden'] as $name => $why): ?>
                        <li><code><?php echo esc_html($name); ?></code> — <?php echo esc_html($why); ?></li>
                    <?php endforeach; ?>
                </ul>
            </details>
        <?php endif;
    }

    /** Вкладка «OAuth»: перемикачі (власна форма) + список підключених агентів */
    static function render_oauth(array $o, $endpoint) {
        $on    = !empty($o['oauth_enabled']);
        $known = [];
        foreach (Simple_MCP_OAuth::known_hosts() as $host => $info) {
            $known[] = is_array($info) && !empty($info[1])
                /* translators: 1: an agent (ChatGPT), 2: its host (chatgpt.com) */
                ? sprintf(__('%1$s (%2$s and subdomains)', 'simple-mcp'), $info[0], $host)
                : (is_array($info) ? $info[0] : $info) . ' (' . $host . ')';
        }
        $conns = $on ? Simple_MCP_OAuth::connections() : [];
        ?>
        <h2 id="simple-mcp-oauth"><?php esc_html_e('Connecting agents with OAuth', 'simple-mcp'); ?></h2>
        <p class="description" style="max-width:820px"><?php
            /* translators: %s: link to the Permissions tab */
            echo self::html(sprintf(__('ChatGPT, Claude, Gemini, Codex or Claude Code connect <strong>without a key</strong>: the agent gets only the endpoint address, opens the WordPress login itself, and the person clicks “Allow”. The connection becomes a named key of that user (marked “OAuth”) and has exactly the permissions of their role (%s tab); revoke it below or in the profile. Personal keys keep working regardless of this switch.', 'simple-mcp'), self::tab_link('roles'))); ?></p>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
        <?php wp_nonce_field('simple_mcp_save'); ?>
        <input type="hidden" name="action" value="simple_mcp_save">
        <input type="hidden" name="tab" value="oauth">
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row">OAuth</th>
                <td><label><input type="checkbox" name="oauth_enabled" value="1" <?php checked($on); ?>> <?php esc_html_e('allow agents to connect with OAuth', 'simple-mcp'); ?></label>
                    <p class="description"><?php esc_html_e('Off: the OAuth addresses answer like ordinary missing pages, and OAuth tokens already issued stop working (connections and keys stay).', 'simple-mcp'); ?></p>
                    <?php if ($on): ?>
                        <p class="description"><?php
                            /* translators: 1: the endpoint address, 2 and 3: OAuth metadata addresses */
                            echo self::html(sprintf(__('Address for the agent: %1$s · metadata: %2$s, %3$s', 'simple-mcp'),
                                '<code style="user-select:all">' . esc_html($endpoint) . '</code>',
                                '<code>' . esc_html(Simple_MCP_OAuth::resource_metadata_url()) . '</code>',
                                '<code>' . esc_html(home_url('/.well-known/oauth-authorization-server')) . '</code>')); ?></p>
                    <?php endif; ?>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('WP-CLI for OAuth', 'simple-mcp'); ?></th>
                <td><label><input type="checkbox" name="oauth_wp_cli" value="1" <?php checked(!empty($o['oauth_wp_cli'])); ?>> <?php echo self::html(__('OAuth connections get <code>wp_cli</code> (and server operations) if the user\'s role allows them', 'simple-mcp')); ?></label>
                    <p class="description"><?php
                        /* translators: %s: link to the Permissions tab */
                        echo self::html(sprintf(__('WP-CLI follows the role (only roles with <code>manage_options</code>, %s tab). Untick it so that no OAuth connection has WP-CLI; keys are not affected.', 'simple-mcp'), self::tab_link('roles'))); ?></p></td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Redirect addresses', 'simple-mcp'); ?></th>
                <td><label><input type="checkbox" name="oauth_any_redirect" value="1" <?php checked(!empty($o['oauth_any_redirect'])); ?>> <?php esc_html_e('allow any address (not only known agents)', 'simple-mcp'); ?></label>
                    <p class="description"><?php
                        /* translators: %s: list of known agents with their hosts */
                        echo self::html(sprintf(__('By default the consent code goes only to known agents: %s, and to apps on the person\'s computer (loopback <code>http://127.0.0.1:port</code> for Codex and Claude Code; custom schemes such as <code>cursor://</code>). Any address is for other clients; the consent screen shows the person where the answer goes.', 'simple-mcp'), esc_html(implode(', ', $known)))); ?></p></td>
            </tr>
        </table>
        <?php submit_button(__('Save', 'simple-mcp')); ?>
        </form>
        <?php if ($on): ?>
            <h3 style="margin-top:4px"><?php esc_html_e('Connected agents', 'simple-mcp'); ?></h3>
            <?php if (!$conns): ?>
                <p class="description"><?php esc_html_e('No agent is connected yet.', 'simple-mcp'); ?></p>
            <?php else: ?>
                <table class="widefat striped" style="max-width:980px">
                    <thead><tr><th><?php esc_html_e('Agent', 'simple-mcp'); ?></th><th><?php esc_html_e('User', 'simple-mcp'); ?></th><th><?php esc_html_e('Answers to', 'simple-mcp'); ?></th><th><?php esc_html_e('Connected', 'simple-mcp'); ?></th><th><?php esc_html_e('Last call', 'simple-mcp'); ?></th><th></th></tr></thead>
                    <tbody>
                    <?php foreach ($conns as $c):
                        $revoke = add_query_arg([
                            'action'   => 'simple_mcp_user_revoke',
                            'user_id'  => $c['user_id'],
                            'key_id'   => $c['key_id'],
                            'back'     => 'oauth',
                            '_wpnonce' => wp_create_nonce('simple_mcp_user_key_' . $c['user_id']),
                        ], admin_url('admin-post.php'));
                        $edit = get_edit_user_link($c['user_id']);
                    ?>
                        <tr>
                            <td><strong><?php echo esc_html($c['name']); ?></strong><?php if ($c['client'] !== '' && $c['client'] !== $c['name']): ?><br><span class="description"><?php echo esc_html($c['client']); ?></span><?php endif; ?></td>
                            <td><?php $login = Simple_MCP_User_Keys::user_label($c['user_id']);
                                echo $edit ? '<a href="' . esc_url($edit . '#simple-mcp') . '">' . esc_html($login) . '</a>' : esc_html($login); ?></td>
                            <td><code><?php echo esc_html($c['host'] ?: '—'); ?></code></td>
                            <td><?php echo esc_html(Simple_MCP_User_Keys::fmt_time($c['created']) ?: '—'); ?></td>
                            <td><?php echo $c['last_used'] ? esc_html(Simple_MCP_User_Keys::fmt_time($c['last_used'])) . ($c['last_ip'] !== '' ? '<br><span class="description">' . esc_html($c['last_ip']) . '</span>' : '') : '<span class="description">' . esc_html__('not yet', 'simple-mcp') . '</span>'; ?></td>
                            <td style="text-align:right"><a class="button button-link-delete" href="<?php echo esc_url($revoke); ?>"
                                   onclick="return confirm(<?php
                                       /* translators: %s: name of an agent connection */
                                       echo esc_attr(wp_json_encode(sprintf(__('Revoke the connection “%s”? The agent loses access at once.', 'simple-mcp'), $c['name']))); ?>)"><?php
                                   esc_html_e('Revoke', 'simple-mcp'); ?></a></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
            <p class="description" style="max-width:820px"><?php
                /* translators: %s: link to the Log tab */
                echo self::html(sprintf(__('If a cloud agent says “Couldn\'t reach” or gets 429 while the %s tab has no refusal row, check the hosting protection: blocking the User-Agent <code>Claude-User</code> / <code>ClaudeBot</code> (403) and the JS/Captcha check of “suspicious IPs” (429) must be off for this site.', 'simple-mcp'), self::tab_link('log'))); ?></p>
        <?php endif;
    }

    static function lines_to_array($text) {
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $out = [];
        foreach ($lines as $l) {
            $l = trim($l);
            if ($l !== '') $out[] = $l;
        }
        return array_values(array_unique($out));
    }

    static function render() {
        if (!current_user_can('manage_options')) return;
        $o        = Simple_MCP::options();
        $endpoint = home_url('/' . trim((string) $o['path'], '/'));
        $tab      = self::current_tab();
        $rejected = array_intersect(explode(',', sanitize_text_field(wp_unslash((string) ($_GET['rejected'] ?? '')))), ['wp_bin', 'php_bin']);

        // Автоматичне прибирання і без WP-Cron (DISABLE_WP_CRON): спільна позначка з cron і запитами агентів
        Simple_MCP::housekeeping();
        ?>
        <div class="wrap">
            <h1>Simple MCP</h1>

            <?php if (isset($_GET['saved'])): ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Saved.', 'simple-mcp'); ?></p></div>
            <?php endif; ?>
            <?php if (isset($_GET['revoked'])): ?>
                <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Connection revoked: the agent no longer has access.', 'simple-mcp'); ?></p></div>
            <?php endif; ?>
            <?php if ($rejected): ?>
                <div class="notice notice-error is-dismissible"><p><?php
                    /* translators: %s: the rejected settings (wp, php (CLI)) */
                    echo esc_html(sprintf(__('An invalid path was not saved: %s. It needs an absolute path to a file named php/php8.x (CLI PHP) or wp/wp-cli.phar (WP-CLI) that exists and runs as the web server user; the previous value stays.', 'simple-mcp'),
                        implode(', ', array_map(function ($k) { return $k === 'php_bin' ? 'php (CLI)' : 'wp'; }, $rejected)))); ?></p></div>
            <?php endif; ?>

            <nav class="nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e('Simple MCP sections', 'simple-mcp'); ?>" style="margin-bottom:12px">
                <?php foreach (self::tabs() as $slug => $label): ?>
                    <a href="<?php echo esc_url(self::tab_url($slug)); ?>" class="nav-tab<?php echo $slug === $tab ? ' nav-tab-active' : ''; ?>"<?php echo $slug === $tab ? ' aria-current="page"' : ''; ?>><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </nav>
            <?php if (!isset($_GET['tab'])): ?>
                <script>
                    <?php // Старі посилання на якорі єдиної сторінки (…&page=simple-mcp#simple-mcp-log) → відповідна вкладка ?>
                    (function () {
                        var map = <?php echo wp_json_encode(self::ANCHOR_TABS); ?>, tab = map[location.hash.replace('#', '')];
                        if (tab) location.replace(<?php echo wp_json_encode(self::tab_url('__TAB__')); ?>.replace('__TAB__', tab));
                    })();
                </script>
            <?php endif; ?>

            <?php
            switch ($tab) {
                case 'roles':    self::render_roles(); break;
                case 'tools':    self::render_abilities(); break;
                case 'oauth':    self::render_oauth($o, $endpoint); break;
                case 'settings': self::render_settings($o); break;
                case 'log':      self::render_log(); break;
                default:         self::render_connection($endpoint);
            }
            ?>
        </div>
        <?php
    }

    /** Вкладка «Підключення»: адреса ендпоінта й де брати ключі */
    static function render_connection($endpoint) {
        $insecure = defined('SIMPLE_MCP_ALLOW_INSECURE') && SIMPLE_MCP_ALLOW_INSECURE;
        ?>
        <h2><?php esc_html_e('Connection', 'simple-mcp'); ?></h2>
        <table class="form-table" role="presentation">
            <tr>
                <th scope="row"><?php esc_html_e('Endpoint', 'simple-mcp'); ?></th>
                <td><code style="user-select:all"><?php echo esc_html($endpoint); ?></code>
                    <?php if ($insecure): ?>
                        <p style="color:#b32d2e">⚠ <?php echo self::html(__('The HTTPS check is off with the <code>SIMPLE_MCP_ALLOW_INSECURE</code> constant: keys may travel in plain text. For local development only, never in production.', 'simple-mcp')); ?></p>
                    <?php elseif (!Simple_MCP_Auth::request_is_https()): ?>
                        <p style="color:#b32d2e">⚠ <?php echo self::html(__('This request did not come over HTTPS, so the endpoint will refuse such requests (HTTPS required). Behind a TLS proxy (Cloudflare, a load balancer) add its addresses to the <code>SIMPLE_MCP_TRUSTED_PROXIES</code> constant (then <code>X-Forwarded-Proto</code> counts); <code>SIMPLE_MCP_ALLOW_INSECURE</code> is for local development only.', 'simple-mcp')); ?></p>
                    <?php endif; ?>
                    <p class="description"><?php
                        /* translators: 1: link to the Settings tab, 2: link to the OAuth tab */
                        echo self::html(sprintf(__('Transport: Streamable HTTP, POST only (GET → 405, no SSE). Connection check: JSON-RPC <code>ping</code>. The path is changed on the %1$s tab, connecting without a key on the %2$s tab.', 'simple-mcp'), self::tab_link('settings'), self::tab_link('oauth'))); ?></p>
                </td>
            </tr>
            <tr>
                <th scope="row"><?php esc_html_e('Access key', 'simple-mcp'); ?></th>
                <td>
                    <div style="border:1px solid #72aee6;background:#f0f6fc;border-radius:4px;padding:12px 16px;max-width:640px">
                        <p style="margin:0 0 8px"><strong>🔑 <?php esc_html_e('Access keys are personal.', 'simple-mcp'); ?></strong>
                            <?php
                            /* translators: %d: the most keys a user may have */
                            echo esc_html(sprintf(_n('A key to manage WordPress over MCP belongs to one user and their role. Keys are generated in the profile settings: up to %d named key per user (one per device or client), each revoked separately.',
                                'A key to manage WordPress over MCP belongs to one user and their role. Keys are generated in the profile settings: up to %d named keys per user (one per device or client), each revoked separately.',
                                Simple_MCP_Auth::MAX_KEYS, 'simple-mcp'), Simple_MCP_Auth::MAX_KEYS)); ?></p>
                        <p style="margin:0 0 8px">
                            <a class="button button-primary" href="<?php echo esc_url(admin_url('profile.php') . '#simple-mcp'); ?>"><?php esc_html_e('My profile → MCP key', 'simple-mcp'); ?></a>
                            <a class="button" style="margin-left:6px" href="<?php echo esc_url(admin_url('users.php')); ?>"><?php esc_html_e('Users (other people\'s keys)', 'simple-mcp'); ?></a>
                        </p>
                        <p class="description" style="margin:0"><?php
                            /* translators: 1: link to the Log tab, 2: link to the Permissions tab */
                            echo self::html(sprintf(__('An administrator can generate or revoke any user\'s key on that user\'s edit screen: the key records who created it, and generating and revoking are written to the %1$s tab. What a key can do is set by the user\'s role and the %2$s tab.', 'simple-mcp'), self::tab_link('log'), self::tab_link('roles'))); ?></p>
                    </div>
                </td>
            </tr>
        </table>
        <?php
    }

    /** Вкладка «Права»: матриця прав по ролях (власна форма) */
    static function render_roles() {
        $ml       = Simple_MCP::multilingual_system();
        $wp_roles = wp_roles()->roles; // slug => ['name' =>, 'capabilities' =>]
        $ops_lock = method_exists('Simple_MCP', 'server_ops_locked') && Simple_MCP::server_ops_locked();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('simple_mcp_save'); ?>
            <input type="hidden" name="action" value="simple_mcp_save">
            <input type="hidden" name="tab" value="roles">

            <h2><?php esc_html_e('Role permissions', 'simple-mcp'); ?></h2>
            <p class="description" style="max-width:820px">
                <?php echo self::html(__('Each personal key works within its user\'s role: the tool groups allowed here decide what shows in <code>tools/list</code>, and inside, every call also checks <strong>native WordPress capabilities</strong> (an author cannot edit someone else\'s post, publishing needs <code>publish_posts</code>, options need <code>manage_options</code>, and so on). <code>wp_cli</code> and server operations are available only to roles with <code>manage_options</code>: WP-CLI does not check roles, so for others it would be privilege escalation.', 'simple-mcp')); ?>
                <?php if ($ml): ?>
                    <span style="margin-left:4px;padding:2px 9px;border-radius:10px;background:#e6f4ea;color:#137333;font-weight:600;font-size:12px">● <?php
                        /* translators: %s: the multilingual plugin (WP-LOC, WPML) */
                        echo esc_html(sprintf(__('Multilingual: %s', 'simple-mcp'), $ml === 'wp-loc' ? 'WP-LOC' : 'WPML')); ?></span>
                <?php else: ?>
                    <span style="margin-left:4px;padding:2px 9px;border-radius:10px;background:#fce8e6;color:#c5221f;font-weight:600;font-size:12px">● <?php esc_html_e('No multilingual plugin found: the group is hidden for everyone', 'simple-mcp'); ?></span>
                <?php endif; ?>
            </p>
            <table class="widefat striped" style="max-width:980px">
                <thead>
                    <tr>
                        <th style="width:34%"><?php esc_html_e('Permission', 'simple-mcp'); ?></th>
                        <?php foreach ($wp_roles as $slug => $info): ?>
                            <th style="text-align:center">
                                <?php echo esc_html(translate_user_role($info['name'])); ?><br>
                                <span style="font-weight:400;color:#777;font-size:11px"><code><?php echo esc_html($slug); ?></code></span>
                            </th>
                        <?php endforeach; ?>
                    </tr>
                </thead>
                <tbody>
                <?php foreach (self::perm_rows() as $perm => [$label, $hint]): ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($label); ?></strong>
                            <p class="description" style="margin:2px 0 0;font-size:12px"><?php echo esc_html($hint); ?></p>
                            <?php if ($perm === 'abilities'): ?>
                                <p class="description" style="margin:2px 0 0;font-size:12px"><?php
                                    /* translators: %s: link to the Tools tab */
                                    echo self::html(sprintf(__('Which ones: see the %s tab.', 'simple-mcp'), self::tab_link('tools'))); ?></p>
                            <?php endif; ?>
                        </td>
                        <?php foreach ($wp_roles as $slug => $info):
                            $raw      = Simple_MCP::role_perms_raw($slug);
                            $godmode  = Simple_MCP::role_can_godmode($slug);
                            $disabled = false;
                            $title    = '';
                            if (in_array($perm, ['wp_cli', 'server_ops'], true) && !$godmode) {
                                $disabled = true;
                                $title    = __('Unavailable: the role lacks manage_options (protection against privilege escalation)', 'simple-mcp');
                            }
                            if ($perm === 'wploc' && !$ml) {
                                $disabled = true;
                                $title    = __('No active multilingual plugin (WP-LOC / WPML)', 'simple-mcp');
                            }
                            if ($perm === 'abilities' && !Simple_MCP_Tools_Abilities::available()) {
                                $disabled = true;
                                $title    = __('The Abilities API arrived in WordPress 6.9. This site does not have it.', 'simple-mcp');
                            }
                            if ($perm === 'server_ops' && $ops_lock && !$disabled) {
                                $disabled = true;
                                $title    = __('Locked: DISALLOW_FILE_MODS is set in wp-config', 'simple-mcp');
                            }
                            $checked = !$disabled && !empty($raw[$perm]);
                            if ($perm === 'wploc' && !$ml) $checked = false; // приховано — не показуємо як активне
                        ?>
                            <td style="text-align:center" <?php echo $title ? 'title="' . esc_attr($title) . '"' : ''; ?>>
                                <input type="checkbox"
                                       name="roles[<?php echo esc_attr($slug); ?>][<?php echo esc_attr($perm); ?>]"
                                       value="1"
                                       <?php checked($checked); ?>
                                       <?php disabled($disabled); ?>>
                            </td>
                        <?php endforeach; ?>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
            <p class="description"><?php esc_html_e('Custom roles appear automatically. A new role has no MCP access by default: turn it on deliberately. If a user has several roles, their permissions are the union of those roles\' permissions.', 'simple-mcp'); ?></p>
            <?php submit_button(__('Save', 'simple-mcp')); ?>
        </form>
        <?php
    }

    /** Вкладка «Налаштування»: сервер, шлях, обмеження, журнал, бінарники (власна форма) */
    static function render_settings(array $o) {
        $proxies = Simple_MCP_Auth::trusted_proxies();
        ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
            <?php wp_nonce_field('simple_mcp_save'); ?>
            <input type="hidden" name="action" value="simple_mcp_save">
            <input type="hidden" name="tab" value="settings">

            <h2><?php esc_html_e('Settings', 'simple-mcp'); ?></h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><?php esc_html_e('Enabled', 'simple-mcp'); ?></th>
                    <td><label><input type="checkbox" name="enabled" value="1" <?php checked($o['enabled']); ?>> <?php esc_html_e('the MCP server is active', 'simple-mcp'); ?></label></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Endpoint path', 'simple-mcp'); ?></th>
                    <td><input type="text" name="path" value="<?php echo esc_attr($o['path']); ?>" class="regular-text">
                        <p class="description"><?php echo self::html(__('The part of the URL after the domain. Default: <code>simple-mcp</code>.', 'simple-mcp')); ?></p></td>
                </tr>
                <tr>
                    <th scope="row">Deny-list</th>
                    <td><textarea name="deny_list" rows="5" class="large-text code"><?php echo esc_textarea(implode("\n", (array) $o['deny_list'])); ?></textarea>
                        <p class="description"><?php echo self::html(__('One command prefix per line. A command that starts with one is blocked. Applies to <code>wp_cli</code> (all keys, administrators\' included).', 'simple-mcp')); ?></p></td>
                </tr>
                <tr>
                    <th scope="row">IP-allowlist</th>
                    <td><textarea name="ip_allowlist" rows="3" class="large-text code"><?php echo esc_textarea(implode("\n", (array) $o['ip_allowlist'])); ?></textarea>
                        <p class="description"><?php echo self::html(__('Empty = any IP. Exact IPv4/IPv6 addresses (in any notation, compared normalized) or CIDR of both versions (e.g. <code>203.0.113.0/24</code>, <code>2001:db8::/32</code>). The client IP is <code>REMOTE_ADDR</code>, or the one from <code>X-Forwarded-For</code> only when the request came from a trusted proxy.', 'simple-mcp')); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Trusted proxies', 'simple-mcp'); ?></th>
                    <td>
                        <?php if ($proxies): ?>
                            <code><?php echo esc_html(implode(', ', $proxies)); ?></code>
                        <?php else: ?>
                            <span class="description"><?php echo self::html(__('not set: <code>X-Forwarded-For</code> / <code>X-Forwarded-Proto</code> are ignored', 'simple-mcp')); ?></span>
                        <?php endif; ?>
                        <p class="description"><?php
                            /* translators: %s: an example line for wp-config.php */
                            echo self::html(sprintf(__('View only: set in wp-config, e.g. %s From these addresses (IP or CIDR) <code>X-Forwarded-For</code> (the rightmost untrusted address) and <code>X-Forwarded-Proto</code> are taken into account.', 'simple-mcp'),
                                "<code>define('SIMPLE_MCP_TRUSTED_PROXIES', '173.245.48.0/20, 10.0.0.1');</code>")); ?></p>
                        <p class="description"><?php
                            /* translators: 1: client IP, 2: REMOTE_ADDR, 3: yes or no */
                            echo self::html(sprintf(__('This request: client IP %1$s (REMOTE_ADDR %2$s), HTTPS: %3$s.', 'simple-mcp'),
                                '<code>' . esc_html(Simple_MCP_Auth::client_ip()) . '</code>',
                                '<code>' . esc_html((string) ($_SERVER['REMOTE_ADDR'] ?? '')) . '</code>',
                                Simple_MCP_Auth::request_is_https() ? esc_html__('yes', 'simple-mcp') : esc_html__('no', 'simple-mcp'))); ?></p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Rate limit', 'simple-mcp'); ?></th>
                    <td><input type="number" name="rate_limit" value="<?php echo esc_attr($o['rate_limit']); ?>" min="0" class="small-text"> <?php esc_html_e('/ min per user', 'simple-mcp'); ?> <span class="description"><?php esc_html_e('(0 = no limit)', 'simple-mcp'); ?></span>
                        <p class="description"><?php
                            /* translators: 1: messages in a batch, 2: failed attempts, 3: minutes */
                            echo esc_html(sprintf(__('Every HTTP request; in a JSON-RPC batch (protocol 2025-03-26, up to %1$d messages) also every tools/call. After %2$d failed authentication attempts within %3$d min an IP gets 429 until the window ends.', 'simple-mcp'),
                                Simple_MCP_Endpoint::BATCH_MAX, Simple_MCP_Auth::LOCKOUT_MAX, intdiv(Simple_MCP_Auth::LOCKOUT_WINDOW, 60))); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Keep the log', 'simple-mcp'); ?></th>
                    <td><input type="number" name="log_retention_days" value="<?php echo esc_attr((string) Simple_MCP_Audit::retention_days()); ?>" min="0" max="3650" class="small-text"> <?php esc_html_e('days', 'simple-mcp'); ?> <span class="description"><?php esc_html_e('(0 = never delete)', 'simple-mcp'); ?></span>
                        <p class="description"><?php esc_html_e('Older entries are deleted by the automatic cleanup (below) while it is on.', 'simple-mcp'); ?></p></td>
                </tr>
                <tr>
                    <th scope="row"><?php esc_html_e('Automatic cleanup', 'simple-mcp'); ?></th>
                    <td><label><input type="checkbox" name="housekeeping" value="1" <?php checked(Simple_MCP::housekeeping_enabled()); ?>> <?php esc_html_e('on', 'simple-mcp'); ?></label>,
                        <select name="housekeeping_every" aria-label="<?php esc_attr_e('How often to clean up', 'simple-mcp'); ?>">
                            <?php foreach (self::housekeeping_labels() as $every => $label): ?>
                                <option value="<?php echo esc_attr($every); ?>" <?php selected(Simple_MCP::housekeeping_every(), $every); ?>><?php echo esc_html($label); ?></option>
                            <?php endforeach; ?>
                        </select>
                        <p class="description"><?php
                            /* translators: %s: link to the Log tab */
                            echo self::html(sprintf(__('Deletes log entries older than “Keep the log”, expired OAuth codes and tokens, connections of revoked keys, OAuth clients without connections older than 30 days, and abandoned chunked uploads. Run by the WP-Cron event <code>simple_mcp_prune</code>, and where WP-Cron is off (<code>DISABLE_WP_CRON</code>) by the plugin itself after agent requests and when this page is opened, no more often than the chosen interval. Off: none of this is cleaned up by itself; the log can be cleared by hand on the %s tab.', 'simple-mcp'), self::tab_link('log'))); ?></p>
                        <?php $pruned = Simple_MCP::last_housekeeping(); ?>
                        <p class="description"><?php
                            /* translators: %s: date and time, or "never" */
                            echo esc_html(sprintf(__('Last run: %s.', 'simple-mcp'), $pruned ? wp_date('d.m.Y H:i', $pruned) : __('never', 'simple-mcp'))); ?></p></td>
                </tr>
                <?php
                $cli_info = method_exists('Simple_MCP', 'cli_info') ? Simple_MCP::cli_info() : [];
                foreach (['wp' => ['wp_bin', __('Path to wp', 'simple-mcp'), __('auto (e.g. /opt/homebrew/bin/wp)', 'simple-mcp'), 'SIMPLE_MCP_WP_BIN', __('Empty = auto-detect. Fill it in if wp is not in the web server\'s PATH.', 'simple-mcp')],
                          'php' => ['php_bin', __('Path to php (CLI)', 'simple-mcp'), __('auto (e.g. /opt/homebrew/bin/php)', 'simple-mcp'), 'SIMPLE_MCP_PHP_BIN', __('CLI PHP for wp-cli. Empty = auto-detect (php of the same major.minor version as the site).', 'simple-mcp')]]
                         as $kind => [$key, $label, $ph, $const, $hint]):
                    $locked = self::bin_const($kind);
                ?>
                <tr>
                    <th scope="row"><?php echo esc_html($label); ?></th>
                    <td><input type="text" name="<?php echo esc_attr($key); ?>" value="<?php echo esc_attr($locked !== '' ? $locked : (string) $o[$key]); ?>" class="regular-text" placeholder="<?php echo esc_attr($ph); ?>" <?php disabled($locked !== ''); ?>>
                        <?php if ($locked !== ''): ?>
                            <p class="description"><?php
                                /* translators: %s: a constant name (SIMPLE_MCP_WP_BIN) */
                                echo self::html(sprintf(__('Set by the %s constant in wp-config: it takes priority and cannot be changed here.', 'simple-mcp'), '<code>' . esc_html($const) . '</code>')); ?></p>
                        <?php else: ?>
                            <p class="description"><?php
                                /* translators: 1: a hint sentence, 2: file names (wp/wp-cli.phar), 3: a constant name */
                                echo self::html(sprintf(__('%1$s A path from the settings is accepted only if it is absolute and leads to a %2$s file that exists and runs (under open_basedir it is checked with a test run); the %3$s constant in wp-config takes priority.', 'simple-mcp'),
                                    esc_html($hint), $kind === 'php' ? 'php/php8.x (CLI-php)' : 'wp/wp-cli.phar (WP-CLI)', '<code>' . esc_html($const) . '</code>')); ?></p>
                        <?php endif; ?>
                        <?php if (!empty($cli_info[$kind])): ?>
                            <p class="description"><?php
                                /* translators: 1: a path, 2: where it comes from (settings, auto-detected), with the PHP version */
                                echo self::html(sprintf(__('Now: %1$s (%2$s)', 'simple-mcp'), '<code>' . esc_html((string) $cli_info[$kind]) . '</code>',
                                    esc_html(self::bin_source_label($kind) . ($kind === 'php' && !empty($cli_info['php_version']) ? ', PHP ' . $cli_info['php_version'] : '')))); ?></p>
                            <?php if ($kind === 'php' && isset($cli_info['php_matches']) && $cli_info['php_matches'] === false): ?>
                                <p class="description" style="color:#b32d2e"><?php
                                    /* translators: 1: the site's PHP version (8.3), 2: the version found, in brackets, or nothing */
                                    echo self::html(sprintf(__('Warning: CLI PHP %1$s (the site\'s version) was not found, so wp-cli will run with another version%2$s, and theme or composer platform checks may fail. Set the path by hand or the <code>SIMPLE_MCP_PHP_BIN</code> constant.', 'simple-mcp'),
                                        esc_html(PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION), !empty($cli_info['php_version']) ? ' (' . esc_html((string) $cli_info['php_version']) . ')' : '')); ?></p>
                            <?php endif; ?>
                        <?php endif; ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </table>
            <?php submit_button(__('Save', 'simple-mcp')); ?>
        </form>
        <?php
    }

    /** Вкладка «Журнал»: виклики з фільтром за датами, пагінацією й очищенням */
    static function render_log() {
        $from  = self::sanitize_date($_GET['log_from'] ?? '');
        $to    = self::sanitize_date($_GET['log_to'] ?? '');
        $per   = self::PER_PAGE;
        $total = Simple_MCP_Audit::count($from, $to);
        $pages = max(1, (int) ceil($total / $per));
        $paged = min($pages, max(1, intval($_GET['log_page'] ?? 1)));
        $offset = ($paged - 1) * $per;
        $rows   = Simple_MCP_Audit::query($from, $to, $per, $offset);
        $from_c = $total ? ($offset + 1) : 0;
        $to_c   = $offset + count($rows);
        ?>
        <h2 id="simple-mcp-log"><?php esc_html_e('Recent calls', 'simple-mcp'); ?></h2>

        <?php if (isset($_GET['log_cleared'])): ?>
            <div class="notice notice-success is-dismissible"><p><?php esc_html_e('Log cleared.', 'simple-mcp'); ?></p></div>
        <?php endif; ?>

        <div style="display:flex;flex-wrap:wrap;gap:12px;align-items:flex-end;justify-content:space-between;margin:8px 0 12px">
            <form method="get" action="<?php echo esc_url(admin_url('options-general.php')); ?>" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;margin:0">
                <input type="hidden" name="page" value="simple-mcp">
                <input type="hidden" name="tab" value="log">
                <label style="display:flex;flex-direction:column;font-size:12px;color:#555"><?php esc_html_e('From', 'simple-mcp'); ?>
                    <input type="date" name="log_from" value="<?php echo esc_attr($from); ?>" max="<?php echo esc_attr($to ?: ''); ?>"></label>
                <label style="display:flex;flex-direction:column;font-size:12px;color:#555"><?php esc_html_e('To', 'simple-mcp'); ?>
                    <input type="date" name="log_to" value="<?php echo esc_attr($to); ?>" min="<?php echo esc_attr($from ?: ''); ?>"></label>
                <button class="button"><?php esc_html_e('Filter', 'simple-mcp'); ?></button>
                <?php if ($from !== '' || $to !== ''): ?>
                    <a class="button button-link" href="<?php echo esc_url(self::tab_url('log')); ?>"><?php esc_html_e('Reset', 'simple-mcp'); ?></a>
                <?php endif; ?>
            </form>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" style="margin:0"
                  onsubmit="return confirm(<?php echo esc_attr(wp_json_encode(__('Clear the whole call log? This cannot be undone.', 'simple-mcp'))); ?>)">
                <?php wp_nonce_field('simple_mcp_clear_log'); ?>
                <input type="hidden" name="action" value="simple_mcp_clear_log">
                <button class="button button-link-delete"<?php disabled($total, 0); ?>><?php esc_html_e('Clear log', 'simple-mcp'); ?></button>
            </form>
        </div>

        <table class="widefat striped">
            <thead><tr><th style="width:150px"><?php esc_html_e('Time', 'simple-mcp'); ?></th><th><?php esc_html_e('User', 'simple-mcp'); ?></th><th>IP</th><th><?php esc_html_e('Tool', 'simple-mcp'); ?></th><th><?php esc_html_e('Status', 'simple-mcp'); ?></th><th style="width:70px"><?php esc_html_e('Duration', 'simple-mcp'); ?></th><th><?php esc_html_e('Arguments / details', 'simple-mcp'); ?></th></tr></thead>
            <tbody>
            <?php if (!$rows): ?>
                <tr><td colspan="7" style="color:#777;padding:14px"><?php echo ($from !== '' || $to !== '') ? esc_html__('No calls in the chosen period.', 'simple-mcp') : esc_html__('No calls yet.', 'simple-mcp'); ?></td></tr>
            <?php else: foreach ($rows as $row): ?>
                <tr>
                    <td><?php echo esc_html($row->created_at); ?></td>
                    <td><?php
                        $login = isset($row->user_login) ? (string) $row->user_login : '';
                        $uid   = isset($row->user_id) ? (int) $row->user_id : 0;
                        $edit  = $uid ? get_edit_user_link($uid) : '';
                        if ($login !== '' && $edit) {
                            echo '<a href="' . esc_url($edit) . '">' . esc_html($login) . '</a>';
                        } elseif ($login !== '') {
                            // користувача видалено (або немає права редагувати) — просто текст
                            echo esc_html($login) . ' <span style="color:#999" title="' . esc_attr__('the user no longer exists', 'simple-mcp') . '">⚑</span>';
                        } else {
                            echo '<span style="color:#999">—</span>';
                        }
                        if (!empty($row->key_id)) {
                            echo '<br><span style="color:#777;font-size:11px" title="' . esc_attr__('key id', 'simple-mcp') . '">🔑 ' . esc_html((string) $row->key_id) . '</span>';
                        }
                    ?></td>
                    <td><?php echo esc_html($row->ip); ?></td>
                    <td><code><?php echo esc_html($row->tool); ?></code></td>
                    <td><?php echo $row->status === 'ok' ? '✅' : '⚠️'; ?> <?php echo esc_html($row->status); ?></td>
                    <td><?php echo (isset($row->duration_ms) && $row->duration_ms !== null && $row->duration_ms !== '') ? esc_html(sprintf(
                        /* translators: %s: a duration in milliseconds */
                        __('%s ms', 'simple-mcp'), number_format_i18n((int) $row->duration_ms))) : '<span style="color:#999">—</span>'; ?></td>
                    <td style="max-width:420px;overflow:hidden"><code style="font-size:11px"><?php echo esc_html(mb_substr((string) $row->args, 0, 200)); ?></code>
                        <?php if (!empty($row->detail)): ?>
                            <div style="margin-top:3px;font-size:11px;color:#555"><?php echo esc_html(mb_substr((string) $row->detail, 0, 300)); ?></div>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
            </tbody>
        </table>

        <?php if ($total): ?>
            <div class="tablenav" style="display:flex;justify-content:space-between;align-items:center;margin-top:8px">
                <span class="displaying-num"><?php
                    /* translators: 1: first row, 2: last row, 3: all rows */
                    echo esc_html(sprintf(__('%1$d–%2$d of %3$d', 'simple-mcp'), $from_c, $to_c, $total)); ?></span>
                <?php if ($pages > 1):
                    $links = paginate_links([
                        'base'      => add_query_arg(['log_page' => '%#%'], self::tab_url('log')),
                        'format'    => '',
                        'prev_text' => '‹',
                        'next_text' => '›',
                        'total'     => $pages,
                        'current'   => $paged,
                        'add_args'  => array_filter(['log_from' => $from, 'log_to' => $to]),
                    ]);
                    if ($links) echo '<span class="pagination-links">' . $links . '</span>';
                endif; ?>
            </div>
        <?php endif;
    }
}
