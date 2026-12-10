<?php
/**
 * Переклади інтерфейсу (2.7.9): усе, що бачать люди, — через функції перекладу з доменом simple-mcp, мова-джерело
 * англійська, languages/simple-mcp-uk.po — українська. Тут без WordPress: рядки з коду (токенізатор PHP) проти .po,
 * .mo проти .po, .pot проти коду. Що WordPress справді завантажує переклад — tests/integration/admin-tabs.php.
 *
 * Новий рядок інтерфейсу → __('English', 'simple-mcp'), потім:
 *   wp i18n make-pot . languages/simple-mcp.pot --slug=simple-mcp --domain=simple-mcp --exclude=tests,bin,.github,languages --skip-js
 *   wp i18n update-po languages/simple-mcp.pot languages/   → переклад у languages/simple-mcp-uk.po
 *   wp i18n make-mo languages/ languages/
 */

const SMCP_I18N_DIR = __DIR__ . '/../languages/';

/** Функції перекладу WordPress: ім'я => [позиція msgid, позиція plural|null, позиція context|null, позиція домену] */
function smcp_i18n_functions() {
    return [
        '__'          => [0, null, null, 1],
        '_e'          => [0, null, null, 1],
        'esc_html__'  => [0, null, null, 1],
        'esc_html_e'  => [0, null, null, 1],
        'esc_attr__'  => [0, null, null, 1],
        'esc_attr_e'  => [0, null, null, 1],
        '_x'          => [0, null, 1, 2],
        '_ex'         => [0, null, 1, 2],
        'esc_html_x'  => [0, null, 1, 2],
        'esc_attr_x'  => [0, null, 1, 2],
        '_n'          => [0, 1, null, 3],
        '_nx'         => [0, 1, 3, 4],
    ];
}

/**
 * Виклики функцій перекладу у файлі: [['line', 'fn', 'args' => [рядок|null для нелітерала …]]]. Аргументи — лише
 * рядкові літерали (інше — null), вкладені дужки пропускаються.
 */
function smcp_i18n_calls($file) {
    $tokens = token_get_all((string) file_get_contents($file));
    $fns    = smcp_i18n_functions();
    $calls  = [];
    $n      = count($tokens);
    for ($i = 0; $i < $n; $i++) {
        $t = $tokens[$i];
        if (!is_array($t) || $t[0] !== T_STRING || !isset($fns[$t[1]])) continue;
        // не метод і не оголошення функції
        $prev = $i - 1;
        while ($prev >= 0 && is_array($tokens[$prev]) && $tokens[$prev][0] === T_WHITESPACE) $prev--;
        if ($prev >= 0 && is_array($tokens[$prev]) && in_array($tokens[$prev][0], [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) continue;
        $j = $i + 1;
        while ($j < $n && is_array($tokens[$j]) && $tokens[$j][0] === T_WHITESPACE) $j++;
        if ($j >= $n || $tokens[$j] !== '(') continue;
        $args = [];
        $cur  = null;
        $only = true; // аргумент — лише один рядковий літерал
        $depth = 0;
        for ($k = $j + 1; $k < $n; $k++) {
            $tk = $tokens[$k];
            if ($tk === '(' || $tk === '[') { $depth++; $only = false; continue; }
            if ($tk === ')' || $tk === ']') {
                if ($depth === 0) { $args[] = $only ? $cur : null; break; }
                $depth--; continue;
            }
            if ($tk === ',' && $depth === 0) { $args[] = $only ? $cur : null; $cur = null; $only = true; continue; }
            if (is_array($tk) && in_array($tk[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
            if ($depth === 0 && is_array($tk) && $tk[0] === T_CONSTANT_ENCAPSED_STRING && $cur === null) {
                $raw = $tk[1];
                $cur = $raw[0] === "'"
                    ? str_replace(["\\'", '\\\\'], ["'", '\\'], substr($raw, 1, -1))
                    : stripcslashes(substr($raw, 1, -1));
                continue;
            }
            $only = false;
        }
        $calls[] = ['line' => $t[2], 'fn' => $t[1], 'args' => $args];
    }
    return $calls;
}

/** Файли плагіна з кодом, який потрапляє в реліз */
function smcp_i18n_files() {
    $root  = dirname(__DIR__);
    $files = [$root . '/simple-mcp.php', $root . '/uninstall.php'];
    foreach (glob($root . '/includes/*.php') ?: [] as $f) $files[] = $f;
    foreach (glob($root . '/includes/tools/*.php') ?: [] as $f) $files[] = $f;
    return $files;
}

/** Розбір .po/.pot: ["ctx\x04msgid" => ['plural' => …|null, 'str' => [0 => …, …]]] і заголовок */
function smcp_i18n_po($file) {
    $entries = [];
    $header  = '';
    $cur = [];
    $key = null;
    $flush = function () use (&$cur, &$entries, &$header) {
        if (!isset($cur['msgid'])) { $cur = []; return; }
        if ($cur['msgid'] === '') {
            $header = $cur['msgstr'][0] ?? '';
        } else {
            $k = (isset($cur['msgctxt']) ? $cur['msgctxt'] . "\x04" : '') . $cur['msgid'];
            $entries[$k] = ['plural' => $cur['msgid_plural'] ?? null, 'str' => $cur['msgstr'] ?? []];
        }
        $cur = [];
    };
    foreach (preg_split('/\r\n|\n|\r/', (string) file_get_contents($file)) as $line) { // не \R: без /u він ріже UTF-8 на байті 0x85
        if ($line === '' ) { $flush(); $key = null; continue; }
        if ($line[0] === '#') continue;
        if (preg_match('/^(msgctxt|msgid_plural|msgid|msgstr)(?:\[(\d+)\])? "(.*)"$/', $line, $m)) {
            $key = [$m[1], $m[2] === '' ? null : (int) $m[2]];
            $val = stripcslashes($m[3]);
            if ($key[0] === 'msgstr') $cur['msgstr'][$key[1] ?? 0] = $val;
            else $cur[$key[0]] = $val;
        } elseif ($key && preg_match('/^"(.*)"$/', $line, $m)) {
            $val = stripcslashes($m[1]);
            if ($key[0] === 'msgstr') $cur['msgstr'][$key[1] ?? 0] .= $val;
            else $cur[$key[0]] .= $val;
        }
    }
    $flush();
    return [$entries, $header];
}

/** Розбір .mo (GNU gettext): ["ctx\x04msgid" => [переклади]] */
function smcp_i18n_mo($file) {
    $data = (string) file_get_contents($file);
    $magic = unpack('V', substr($data, 0, 4))[1];
    $f = $magic === 0x950412de ? 'V' : 'N';
    [$count, $orig, $trans] = array_values(unpack("{$f}3", substr($data, 8, 12)));
    $out = [];
    for ($i = 0; $i < $count; $i++) {
        [$ol, $oo] = array_values(unpack("{$f}2", substr($data, $orig + $i * 8, 8)));
        [$tl, $to] = array_values(unpack("{$f}2", substr($data, $trans + $i * 8, 8)));
        $o = substr($data, $oo, $ol);
        if ($o === '') continue; // заголовок
        $out[explode("\0", $o)[0]] = explode("\0", substr($data, $to, $tl));
    }
    return $out;
}

/** Плейсхолдери sprintf у рядку, як множина: %s, %d, %1$s … (%% не рахується) */
function smcp_i18n_placeholders($s) {
    preg_match_all('/%(?:\d+\$)?[sd]/', str_replace('%%', '', $s), $m);
    $p = $m[0];
    sort($p);
    return array_values(array_unique($p));
}

smcp_test('i18n: every translation call names the simple-mcp domain and takes literal strings', function () {
    $bad = [];
    $fns = smcp_i18n_functions();
    foreach (smcp_i18n_files() as $file) {
        foreach (smcp_i18n_calls($file) as $c) {
            [$pid, $ppl, $pctx, $pdom] = $fns[$c['fn']];
            $where = basename($file) . ':' . $c['line'] . ' ' . $c['fn'] . '()';
            if (($c['args'][$pdom] ?? null) !== 'simple-mcp') $bad[] = $where . ' — domain is not \'simple-mcp\'';
            elseif (!is_string($c['args'][$pid] ?? null) || ($ppl !== null && !is_string($c['args'][$ppl] ?? null)) || ($pctx !== null && !is_string($c['args'][$pctx] ?? null))) {
                $bad[] = $where . ' — not a literal string, so it cannot be extracted';
            }
        }
    }
    smcp_assert_same([], $bad);
});

smcp_test('i18n: the source strings are English and every one has a Ukrainian translation with the same placeholders', function () {
    [$po, $header] = smcp_i18n_po(SMCP_I18N_DIR . 'simple-mcp-uk.po');
    smcp_assert_true(strpos($header, 'Language: uk') !== false, 'the .po is Ukrainian');
    smcp_assert_true(strpos($header, 'nplurals=3;') !== false, 'with the three Ukrainian plural forms');
    $fns     = smcp_i18n_functions();
    $missing = [];
    $count   = 0;
    foreach (smcp_i18n_files() as $file) {
        foreach (smcp_i18n_calls($file) as $c) {
            [$pid, $ppl, $pctx] = $fns[$c['fn']];
            $id = $c['args'][$pid] ?? null;
            if (!is_string($id)) continue; // попередній тест
            $count++;
            $where = basename($file) . ':' . $c['line'];
            if (preg_match('/[А-Яа-яЄєІіЇїҐґ]/u', $id)) $missing[] = "$where — the source string is not English: $id";
            $key = ($pctx !== null ? $c['args'][$pctx] . "\x04" : '') . $id;
            $e = $po[$key] ?? null;
            if (!$e) { $missing[] = "$where — no translation: $id"; continue; }
            $forms = $ppl !== null ? [0, 1, 2] : [0];
            foreach ($forms as $k) {
                $str = $e['str'][$k] ?? '';
                if ($str === '') { $missing[] = "$where — empty translation [$k]: $id"; continue; }
                $src = $ppl !== null && $k > 0 ? $c['args'][$ppl] : $id;
                if (smcp_i18n_placeholders($str) !== smcp_i18n_placeholders($src)) $missing[] = "$where — placeholders differ in [$k]: $id";
            }
        }
    }
    smcp_assert_true($count > 200, "the interface strings are all found ($count)");
    smcp_assert_same([], $missing);
});

smcp_test('i18n: the compiled .mo carries exactly the .po, and the .pot lists exactly the strings of the code', function () {
    [$po] = smcp_i18n_po(SMCP_I18N_DIR . 'simple-mcp-uk.po');
    $mo = smcp_i18n_mo(SMCP_I18N_DIR . 'simple-mcp-uk.mo');
    $want = [];
    foreach ($po as $k => $e) $want[$k] = array_values($e['str']);
    ksort($want);
    ksort($mo);
    smcp_assert_same(array_keys($want), array_keys($mo), 'the same strings (rebuild with wp i18n make-mo)');
    smcp_assert_true($want == $mo, 'and the same translations');

    [$pot] = smcp_i18n_po(SMCP_I18N_DIR . 'simple-mcp.pot');
    smcp_assert_same(array_keys($pot), array_keys($po), 'the .po has every string of the .pot, in its order (wp i18n update-po)');
    $code = [];
    $fns  = smcp_i18n_functions();
    foreach (smcp_i18n_files() as $file) {
        foreach (smcp_i18n_calls($file) as $c) {
            [$pid, , $pctx] = $fns[$c['fn']];
            if (is_string($c['args'][$pid] ?? null)) $code[($pctx !== null ? $c['args'][$pctx] . "\x04" : '') . $c['args'][$pid]] = true;
        }
    }
    $stale = array_diff(array_keys($pot), array_keys($code), ['Simple MCP', 'Vitalii Kaplia', 'https://kaplia.pro/',
        'A private MCP server for WordPress: its own endpoint outside the REST API, personal keys that mirror WordPress roles and capabilities, WP-CLI for administrators (with a deny-list) and safe typed tools for content, Gutenberg blocks, ACF, media and multilingual sites.']);
    smcp_assert_same([], array_values($stale), 'no string in the .pot that the code no longer has (wp i18n make-pot)');
    smcp_assert_same([], array_values(array_diff(array_keys($code), array_keys($pot))), 'no string in the code that the .pot lacks (wp i18n make-pot)');
});

smcp_test('i18n: the plugin header declares the text domain and the languages folder', function () {
    $head = (string) file_get_contents(dirname(__DIR__) . '/simple-mcp.php', false, null, 0, 2000);
    smcp_assert_true(strpos($head, ' * Text Domain: simple-mcp') !== false);
    smcp_assert_true(strpos($head, ' * Domain Path: /languages') !== false);
    smcp_assert_true((bool) preg_match('/^ \* Description: [ -~]+$/m', $head), 'the description is English (translated through the .po)');
});
