<?php
/**
 * Plugin Name: Vibe Check přenos
 * Description: Přenese tento web do Vibe Check Cloudu. Nic na něm nemění, jen ho nechá přečíst tomu, kdo má kód. Po přenosu plugin smažte.
 * Version: 1.0.0
 * Requires PHP: 7.1
 * Author: Vibe Check
 *
 * Tenhle soubor běží na starém webu u cizího hostingu, proto jen čte a nemá závislosti.
 * Požadavek je podepsaný klíčem z kódu, odpověď jím zašifrovaná (AES-256-GCM), takže
 * hesla uživatelů neprojdou čitelně ani přes starý web bez https. Klíč platí 3 dny.
 */
if (!defined('ABSPATH')) {
    exit;
}

const GROVE_ZDROJ_BAJTU = 4194304;
const GROVE_ZDROJ_SEKUND = 8;

function grove_zdroj_t($cs, $en) {
    return preg_match('/^(cs|sk)/', (string) get_locale()) ? $cs : $en;
}

function grove_zdroj_klic() {
    $k = get_option('grove_zdroj_klic');
    return is_array($k) && isset($k['klic'], $k['do']) && $k['do'] > time() ? (string) $k['klic'] : '';
}

/** Co se nepřenáší: mezipaměti, zálohy, záznamy a soubory šité na starý hosting. */
function grove_zdroj_vynech($cesta) {
    return (bool) preg_match('~^(?:\.grove-zaloha|cache|upgrade|upgrade-temp-backup|wflogs|mu-plugins|et-cache|litespeed|ai1wm-backups|updraft|wpvividbackups|backups?|backup-[^/]+|backups-dup-(?:lite|pro)|(?:advanced-cache|object-cache|db|db-error|maintenance|php-error|fatal-error-handler|sunrise|blog-\w+)\.php|\.user\.ini|php\.ini|plugins/' . preg_quote(basename(__DIR__), '~') . ')(?:/|$)|(?:^|/)(?:error_log|debug\.log|\.git|\.svn|\.DS_Store)(?:/|$)|\.grove-cast$~i', $cesta);
}

/** Cesta uvnitř wp-content, nebo null. */
function grove_zdroj_cesta($cesta) {
    if (!is_string($cesta) || strpos($cesta, "\0") !== false || preg_match('~(?:^|[/\\\\])\.\.(?:[/\\\\]|$)~', $cesta) || $cesta !== '' && grove_zdroj_vynech($cesta)) {
        return null;
    }
    return rtrim(WP_CONTENT_DIR . '/' . $cesta, '/');
}

function grove_zdroj_info() {
    global $wpdb, $wp_version;
    $tabulky = array();
    $jine = 0;
    foreach ((array) $wpdb->get_results('SHOW TABLE STATUS', ARRAY_A) as $t) {
        if (empty($t['Engine'])) {
            continue; // pohled
        }
        if (strpos($t['Name'], $wpdb->prefix) !== 0) {
            $jine++;
            continue;
        }
        $tabulky[] = array('jmeno' => substr($t['Name'], strlen($wpdb->prefix)), 'radku' => (int) $t['Rows'], 'bajtu' => (int) $t['Data_length']);
    }
    $mu = array();
    foreach (is_dir(WPMU_PLUGIN_DIR) ? (array) scandir(WPMU_PLUGIN_DIR) : array() as $f) {
        if (substr($f, -4) === '.php' && $f !== 'index.php') {
            $mu[] = $f;
        }
    }
    // Co leží vedle WordPressu a zůstane na starém webu, ať o tom majitel ví.
    $koren = array_values(preg_grep('~^(?:\.|wp-|index\.php$|xmlrpc\.php$|(?:license|licence|readme|liesmich)[^/]*\.(?:txt|html)$|(?:cgi-bin|error_log|php\.ini)$)|^' . preg_quote(basename(WP_CONTENT_DIR), '~') . '$~i', (array) @scandir(ABSPATH), PREG_GREP_INVERT));
    $ht = (string) @file_get_contents(ABSPATH . '.htaccess');
    return array(
        'koren' => array_slice(array_filter($koren, function ($n) {
            return preg_match('//u', $n);
        }), 0, 30),
        'htaccess' => (bool) preg_match('/^\s*(?:Redirect|RewriteRule|Require|Deny|AuthType)/mi', (string) preg_replace('/# BEGIN WordPress.*?# END WordPress/s', '', $ht)),
        'verze' => 1, 'wp' => $wp_version, 'php' => PHP_VERSION, 'multisite' => is_multisite(), 'prefix' => $wpdb->prefix,
        'home' => (string) get_option('home'), 'siteurl' => (string) get_option('siteurl'), 'obsah_url' => content_url(),
        'abspath' => ABSPATH, 'obsah' => WP_CONTENT_DIR, 'nazev' => wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES),
        // Přesunutá složka s médii nebo pluginy by se bez upozornění nepřenesla.
        'mimo' => array_values(array_filter(array(wp_upload_dir(null, false)['basedir'], WP_PLUGIN_DIR), function ($d) {
            return strpos($d . '/', WP_CONTENT_DIR . '/') !== 0;
        })),
        'tabulky' => $tabulky, 'jine_tabulky' => $jine, 'mu' => $mu, 'plugin' => plugin_basename(__FILE__),
    );
}

function grove_zdroj_slozky($slozky) {
    $konec = microtime(true) + GROVE_ZDROJ_SEKUND;
    $out = array();
    foreach ((array) $slozky as $d) {
        if ($out && microtime(true) > $konec) {
            break;
        }
        $plna = grove_zdroj_cesta($d);
        $obsah = array('d' => array(), 'f' => array());
        $h = $plna !== null ? @opendir($plna) : false;
        while ($h && ($n = readdir($h)) !== false) {
            if ($n === '.' || $n === '..') {
                continue;
            }
            $c = $d === '' ? $n : $d . '/' . $n;
            // Jméno v cizím kódování by JSON zahodil; odkaz na složku může vést do kruhu nebo mimo web.
            if (grove_zdroj_vynech($c) || !preg_match('//u', $c) || is_link($plna . '/' . $n) && is_dir($plna . '/' . $n)) {
                continue;
            }
            if (is_dir($plna . '/' . $n)) {
                $obsah['d'][] = $c;
            } elseif (is_file($plna . '/' . $n)) {
                $obsah['f'][] = array($c, (int) @filesize($plna . '/' . $n), (int) @filemtime($plna . '/' . $n));
            }
        }
        if ($h) {
            closedir($h);
        }
        $out[$d === '' ? '.' : $d] = $obsah;
    }
    return $out;
}

/** Rámce: délka hlavičky (4 bajty), hlavička v JSON, obsah. */
function grove_zdroj_soubory($chci) {
    $konec = microtime(true) + GROVE_ZDROJ_SEKUND;
    $out = '';
    foreach ((array) $chci as $x) {
        $zbyva = GROVE_ZDROJ_BAJTU - strlen($out);
        if ($out !== '' && ($zbyva < 1 || microtime(true) > $konec)) {
            break;
        }
        $od = max(0, (int) $x[1]);
        $plna = grove_zdroj_cesta($x[0]);
        $h = $plna !== null && is_file($plna) ? @fopen($plna, 'rb') : false;
        $data = '';
        if ($h) {
            fseek($h, $od);
            $data = (string) stream_get_contents($h, $zbyva);
            fclose($h);
        }
        $hlava = (string) json_encode(array('p' => $x[0], 'od' => $od, 'n' => strlen($data), 'v' => $h ? (int) filesize($plna) : 0, 'm' => $h ? (int) filemtime($plna) : 0, 'ok' => (bool) $h));
        $out .= pack('N', strlen($hlava)) . $hlava . $data;
    }
    return $out;
}

function grove_zdroj_radky($jmeno, $od) {
    global $wpdb;
    $t = $wpdb->prefix . $jmeno;
    if (!is_string($jmeno) || !in_array($t, (array) $wpdb->get_col('SHOW TABLES'), true)) {
        throw new Exception('Neznámá tabulka.');
    }
    $q = '`' . str_replace('`', '``', $t) . '`';
    $klic = array();
    $sloupce = array();
    foreach ((array) $wpdb->get_results("SHOW COLUMNS FROM $q", ARRAY_A) as $s) {
        if (stripos((string) $s['Extra'], 'GENERATED') !== false && stripos((string) $s['Extra'], 'DEFAULT_GENERATED') === false) {
            continue; // dopočítaný sloupec si databáze vyplní sama
        }
        $sloupce[] = $s['Field'];
        if ($s['Key'] === 'PRI') {
            $klic[] = array($s['Field'], (bool) preg_match('/int/i', $s['Type']));
        }
    }
    $uvoz = function ($s) {
        return '`' . str_replace('`', '``', $s) . '`';
    };
    // Jeden číselný klíč: pokračuje se od posledního, i když mezitím řádky přibyly. Jinak pořadím.
    $podle = count($klic) === 1 && $klic[0][1] ? $klic[0][0] : null;
    $sql = 'SELECT ' . implode(',', array_map($uvoz, $sloupce)) . " FROM $q";
    if ($podle !== null) {
        $sql .= ($od === null ? '' : ' WHERE ' . $uvoz($podle) . ' > ' . (preg_match('/^-?\d+$/', (string) $od) ? $od : 0)) . ' ORDER BY ' . $uvoz($podle) . ' LIMIT 2000';
    } else {
        $sql .= ($klic ? ' ORDER BY ' . implode(',', array_map(function ($k) use ($uvoz) {
            return $uvoz($k[0]);
        }, $klic)) : '') . ' LIMIT ' . (int) $od . ', 2000';
    }
    // Bez načtení celého výsledku do paměti: jeden řádek může mít i megabajty.
    $r = mysqli_query($wpdb->dbh, $sql, MYSQLI_USE_RESULT);
    if (!$r) {
        throw new Exception('Databáze: ' . mysqli_error($wpdb->dbh));
    }
    $poradi = $podle !== null ? array_search($podle, $sloupce, true) : null;
    $radky = array();
    $velikost = 0;
    $konec = true;
    while ($x = mysqli_fetch_row($r)) {
        if ($radky && $velikost > GROVE_ZDROJ_BAJTU / 2) {
            $konec = false;
            break;
        }
        foreach ($x as $i => $v) {
            $velikost += strlen((string) $v) + 4;
            if ($v !== null && !preg_match('//u', $v)) {
                $x[$i] = array(base64_encode($v));
            }
        }
        $od = $poradi !== null ? $x[$poradi] : (int) $od + 1;
        $radky[] = $x;
    }
    mysqli_free_result($r);
    $out = array('sloupce' => $sloupce, 'radky' => $radky, 'od' => $od, 'konec' => $konec && count($radky) < 2000);
    $c = $wpdb->get_row("SHOW CREATE TABLE $q", ARRAY_N);
    $out['schema'] = (string) $c[1];
    return $out;
}

add_action('plugins_loaded', function () {
    if (!isset($_GET['grove-prenos']) || !isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
        return;
    }
    $klic = grove_zdroj_klic();
    $telo = (string) file_get_contents('php://input');
    $podpis = isset($_SERVER['HTTP_X_GROVE_PODPIS']) ? (string) $_SERVER['HTTP_X_GROVE_PODPIS'] : '';
    if ($klic === '' || !hash_equals(hash_hmac('sha256', $telo, $klic), $podpis)) {
        status_header(403);
        exit;
    }
    @ini_set('display_errors', '0');
    @set_time_limit(120);
    $p = json_decode($telo, true);
    try {
        switch (isset($p['co']) ? $p['co'] : '') {
            case 'info': $d = json_encode(grove_zdroj_info()); break;
            case 'slozky': $d = json_encode((object) grove_zdroj_slozky($p['slozky'])); break;
            case 'soubory': $d = grove_zdroj_soubory($p['soubory']); break;
            case 'radky': $d = json_encode(grove_zdroj_radky($p['tabulka'], isset($p['od']) ? $p['od'] : null)); break;
            default: throw new Exception('Neznámý požadavek.');
        }
        if (!is_string($d)) {
            throw new Exception('Data nejdou zapsat: ' . json_last_error_msg());
        }
    } catch (Throwable $e) {
        $d = 'CHYBA' . $e->getMessage();
    }
    $gz = function_exists('gzdeflate') ? gzdeflate($d, 3) : false;
    $d = $gz !== false ? 'g' . $gz : 'r' . $d;
    $iv = random_bytes(12);
    // Otisk požadavku v AAD: odpověď na jiný požadavek nejde podstrčit.
    $sifra = openssl_encrypt($d, 'aes-256-gcm', hash('sha256', 'data' . $klic, true), OPENSSL_RAW_DATA, $iv, $znacka, $podpis);
    while (ob_get_level()) {
        ob_end_clean();
    }
    status_header(200);
    nocache_headers();
    header('Content-Type: application/octet-stream');
    echo 'GROVE1' . $iv . $znacka . $sifra;
    exit;
}, -1000);

add_action('admin_menu', function () {
    $nazev = grove_zdroj_t('Přenos do Vibe Check Cloudu', 'Move to Vibe Check Cloud');
    add_management_page($nazev, $nazev, 'manage_options', 'grove-zdroj', function () use ($nazev) {
        echo '<div class="wrap"><h1>' . esc_html($nazev) . '</h1>';
        if (is_multisite() || !function_exists('openssl_encrypt') || !in_array('aes-256-gcm', openssl_get_cipher_methods(), true)) {
            echo '<p>' . esc_html(is_multisite() ? grove_zdroj_t('Síť více webů (multisite) přenést zatím neumíme.', 'WordPress multisite cannot be moved yet.') : grove_zdroj_t('Na tomto hostingu chybí rozšíření OpenSSL, bez něj web bezpečně nepřeneseme.', 'This hosting lacks the OpenSSL extension, which a safe move needs.')) . '</p></div>';
            return;
        }
        if (isset($_POST['grove_akce']) && check_admin_referer('grove_zdroj')) {
            if ($_POST['grove_akce'] === 'zrusit') {
                delete_option('grove_zdroj_klic');
            } else {
                update_option('grove_zdroj_klic', array('klic' => bin2hex(random_bytes(32)), 'do' => time() + 3 * DAY_IN_SECONDS), false);
            }
        }
        $klic = grove_zdroj_klic();
        echo '<form method="post">';
        wp_nonce_field('grove_zdroj');
        if ($klic === '') {
            echo '<p>' . esc_html(grove_zdroj_t('Vytvořte kód a vložte ho do nového webu. Na tomto webu se nic nezmění.', 'Create a code and paste it into the new site. Nothing changes on this site.')) . '</p><button class="button button-primary" name="grove_akce" value="vytvorit">' . esc_html(grove_zdroj_t('Vytvořit kód', 'Create code')) . '</button>';
        } else {
            $kod = 'grove1.' . rtrim(strtr(base64_encode((string) json_encode(array('u' => home_url('/'), 'k' => $klic))), '+/', '-_'), '=');
            echo '<p>' . esc_html(grove_zdroj_t('Zkopírujte kód a vložte ho v novém webu do Nástroje → Přenést web. Platí 3 dny. Kdo ho má, přečte celý tento web, proto ho nikomu neposílejte.', 'Copy the code and paste it in the new site under Tools → Move a site. It is valid for 3 days. Whoever has it can read this whole site, so do not share it.')) . '</p><textarea readonly rows="4" class="large-text code" onclick="this.select()">' . esc_textarea($kod) . '</textarea><p><button class="button" name="grove_akce" value="zrusit">' . esc_html(grove_zdroj_t('Zrušit kód', 'Revoke code')) . '</button></p>';
        }
        echo '</form></div>';
    });
});

register_deactivation_hook(__FILE__, function () {
    delete_option('grove_zdroj_klic');
});
