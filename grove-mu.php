<?php
/**
 * Plugin Name: Grove Cloud
 * Description: Bezpečnostní výchozí nastavení Grove Cloudu — automatické aktualizace pluginů a šablon, vypnuté XML-RPC, skrytá verze WordPressu, žádný výčet uživatelů pro nepřihlášené, omezený počet pokusů o přihlášení, automatická aktualizace databáze po nové verzi jádra.
 * Author: Grove Tech
 */
if (!defined('ABSPATH')) {
    exit;
}

// Bezpečnostní opravy pluginů a šablon hned, ne až si někdo vzpomene.
add_filter('auto_update_plugin', '__return_true');
add_filter('auto_update_theme', '__return_true');
add_filter('auto_update_translation', '__return_true');
// Jádro mění jen nová image. Konstanta z entrypointu v pravidelné úloze (docker exec) není.
add_filter('auto_update_core', '__return_false');

// XML-RPC: brute-force hesel a pingback DDoS. Grove Cloud ho blokuje i v Caddy.
add_filter('xmlrpc_enabled', '__return_false');
// Předchozí filtr vypíná jen metody s přihlášením; pingback by dál odpovídal.
add_filter('xmlrpc_methods', '__return_empty_array');
add_filter('wp_headers', function ($h) {
    unset($h['X-Pingback']);
    return $h;
});

// Verze WordPressu nepatří do HTML (usnadňuje hledání známých děr).
remove_action('wp_head', 'wp_generator');
add_filter('the_generator', '__return_empty_string');

// Verze jádra ani v adresách stylů a skriptů (?ver=7.1.3) — sken ji jinak
// najde i bez meta generatoru. Verze pluginů a šablon necháváme (cache).
$grove_bez_verze = function ($src) {
    $v = preg_quote((string) get_bloginfo('version'), '/');
    if (is_string($src) && $v !== '' && preg_match('/[?&]ver=' . $v . '(&|$)/', $src)) {
        return remove_query_arg('ver', $src);
    }
    return $src;
};
add_filter('style_loader_src', $grove_bez_verze, 9999);
add_filter('script_loader_src', $grove_bez_verze, 9999);

// Zobrazované jméno = přihlašovací jméno → navenek ho neukazujeme (u
// příspěvku, v oEmbed, ve feedu). Útočník by měl polovinu přihlášení zadarmo.
// Správce si může jméno kdykoli změnit v profilu („Zobrazovat jméno jako").
$grove_jmeno = function ($jmeno, $user_id = null) {
    $u = $user_id ? get_userdata($user_id) : null;
    if (!$u) {
        global $authordata;
        $u = is_object($authordata) ? $authordata : null;
    }
    if ($u && is_string($jmeno) && $jmeno !== '' && strcasecmp($jmeno, $u->user_login) === 0) {
        return strpos((string) get_locale(), 'cs') === 0 || strpos((string) get_locale(), 'sk') === 0 ? 'Redakce' : 'Editorial team';
    }
    return $jmeno;
};
add_filter('the_author', function ($jmeno) use ($grove_jmeno) {
    return $grove_jmeno($jmeno);
});
add_filter('get_the_author_display_name', function ($jmeno, $user_id) use ($grove_jmeno) {
    return is_admin() ? $jmeno : $grove_jmeno($jmeno, $user_id);
}, 10, 2);
add_filter('oembed_response_data', function ($data, $post) use ($grove_jmeno) {
    if (isset($data['author_name']) && $post) {
        $data['author_name'] = $grove_jmeno($data['author_name'], (int) $post->post_author);
    }
    return $data;
}, 10, 2);

// Výčet uživatelských jmen pro nepřihlášené (?author=1, /wp-json/wp/v2/users).
// Priorita 1: jádro samo přesměrovává ?author=1 na /author/<jméno>/ (priorita 10).
add_action('template_redirect', function () {
    if (!is_user_logged_in() && isset($_GET['author'])) {
        wp_safe_redirect(home_url('/'), 301);
        exit;
    }
}, 1);
// Mapa webu autorů obsahuje adresy /author/<přihlašovací jméno>/.
add_filter('wp_sitemaps_add_provider', function ($provider, $nazev) {
    return $nazev === 'users' ? false : $provider;
}, 10, 2);
add_filter('rest_endpoints', function ($e) {
    if (!is_user_logged_in()) {
        unset($e['/wp/v2/users'], $e['/wp/v2/users/(?P<id>[\d]+)']);
    }
    return $e;
});

// Hádání hesla: nejvýš 10 pokusů o přihlášení z jedné adresy za 15 minut.
// Pokus se započítá PŘED ověřením hesla a jedním SQL příkazem, aby limit
// nešel obejít mnoha požadavky naráz. Úspěšné přihlášení počítadlo smaže.
// Limit je na adresu, ne na účet: cizí člověk tak nemůže zamknout správce.
$grove_klic_pokusu = function () {
    $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
    $bin = @inet_pton($ip);
    if ($bin === false) {
        return null;
    }
    if (strlen($bin) === 16) {
        $bin = substr($bin, 0, 8); // IPv6: jeden zákazník má celou síť /64
    }
    return 'grove_prihl_' . intdiv(time(), 900) . '_' . substr(hash('sha256', $bin), 0, 24);
};
$grove_moc_pokusu = false;
add_filter('authenticate', function ($user, $jmeno, $heslo) use ($grove_klic_pokusu, &$grove_moc_pokusu) {
    global $wpdb;
    if ((string) $jmeno === '' || (string) $heslo === '' || !($klic = $grove_klic_pokusu())) {
        return $user;
    }
    // Názvy _transient_*, aby staré řádky uklidil denní úklid WordPressu.
    $wpdb->query($wpdb->prepare(
        "INSERT INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, '1', 'off'), (%s, %s, 'off') ON DUPLICATE KEY UPDATE option_value = IF(option_name = %s, option_value + 1, option_value)",
        '_transient_' . $klic, '_transient_timeout_' . $klic, (string) (time() + 1800), '_transient_' . $klic
    ));
    $pokusu = (int) $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", '_transient_' . $klic));
    if ($pokusu > 10) {
        $grove_moc_pokusu = true;
        remove_filter('authenticate', 'wp_authenticate_username_password', 20);
        remove_filter('authenticate', 'wp_authenticate_email_password', 20);
    }
    return $user;
}, 1, 3);
$grove_cesky = function () {
    return strpos((string) get_locale(), 'cs') === 0 || strpos((string) get_locale(), 'sk') === 0;
};
add_filter('authenticate', function ($user) use (&$grove_moc_pokusu, $grove_cesky) {
    if ($grove_moc_pokusu) {
        status_header(429);
        return new WP_Error('grove_moc_pokusu', $grove_cesky()
            ? 'Příliš mnoho pokusů o přihlášení. Zkuste to znovu za 15 minut.'
            : 'Too many login attempts. Try again in 15 minutes.');
    }
    // Stejná hláška pro neexistující jméno i špatné heslo.
    if (is_wp_error($user) && array_intersect($user->get_error_codes(), array('invalid_username', 'invalid_email', 'incorrect_password'))) {
        return new WP_Error('incorrect_password', $grove_cesky()
            ? 'Přihlašovací jméno nebo heslo nesouhlasí.'
            : 'The username or password is incorrect.');
    }
    return $user;
}, PHP_INT_MAX);
add_action('wp_login', function () use ($grove_klic_pokusu) {
    global $wpdb;
    if ($klic = $grove_klic_pokusu()) {
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE option_name IN (%s, %s)", '_transient_' . $klic, '_transient_timeout_' . $klic));
    }
});

// Po aktualizaci jádra (nová image od Grove Cloudu) dokončí aktualizaci
// databáze sama — jinak by administrace čekala na kliknutí „Aktualizovat
// databázi" a do té doby by se do ní nikdo nedostal. Stejné jako `wp core update-db`.
add_action('init', function () {
    global $wp_db_version;
    if (wp_installing() || (int) get_option('db_version') >= (int) $wp_db_version) {
        return;
    }
    if (get_transient('grove_db_upgrade')) {
        return;
    }
    set_transient('grove_db_upgrade', 1, 300);
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    wp_upgrade();
    delete_transient('grove_db_upgrade');
}, 1);

// wp-cli a `php -r` spouštějí WordPress bez auto_prepend_file (štít v příkazové řádce nic nekontroluje).
if (!function_exists('grove_stit_soubor') && is_file('/usr/local/lib/grove/grove-stit.php')) {
    require_once '/usr/local/lib/grove/grove-stit.php';
}

// Štít (grove-stit.php) našel něco podezřelého od někoho, kdo se tváří jako
// přihlášený. Teď už jde přihlášení ověřit: kdo smí psát příspěvky, smí vkládat
// i kód. Všichni ostatní skončí stejně jako nepřihlášení.
add_action('plugins_loaded', function () {
    if (empty($GLOBALS['grove_stit_ceka'])) {
        return;
    }
    $id = (int) wp_validate_auth_cookie('', 'logged_in');
    if (!$id && !empty($_SERVER['PHP_AUTH_USER']) && isset($_SERVER['PHP_AUTH_PW'])) {
        add_filter('application_password_is_api_request', '__return_true');
        $u = wp_authenticate_application_password(null, (string) $_SERVER['PHP_AUTH_USER'], (string) $_SERVER['PHP_AUTH_PW']);
        remove_filter('application_password_is_api_request', '__return_true');
        $id = $u instanceof WP_User ? $u->ID : 0;
    }
    // Sklad nebo účetnictví nahrává produkty s HTML klíčem WooCommerce, ne heslem aplikace.
    if (!$id && function_exists('wc_api_hash')) {
        global $wpdb;
        $ck = isset($_SERVER['PHP_AUTH_USER']) ? $_SERVER['PHP_AUTH_USER'] : (isset($_GET['consumer_key']) ? $_GET['consumer_key'] : '');
        $cs = isset($_SERVER['PHP_AUTH_PW']) ? $_SERVER['PHP_AUTH_PW'] : (isset($_GET['consumer_secret']) ? $_GET['consumer_secret'] : '');
        if (is_string($ck) && is_string($cs) && $ck !== '' && $cs !== '') {
            $k = $wpdb->get_row($wpdb->prepare("SELECT user_id, consumer_secret FROM {$wpdb->prefix}woocommerce_api_keys WHERE consumer_key = %s AND permissions IN ('write', 'read_write')", wc_api_hash(sanitize_text_field($ck))));
            $id = $k && hash_equals((string) $k->consumer_secret, sanitize_text_field($cs)) ? (int) $k->user_id : 0;
        }
    }
    if (!$id || !user_can($id, 'edit_posts')) {
        grove_stit_rozhodni($GLOBALS['grove_stit_ceka']);
    }
}, PHP_INT_MIN);

// ── Spojení s Grove Cloudem (e-maily, hlášení stavu) ─────────────────────
$grove_api = function ($cesta, array $data, $timeout) {
    $p = explode('|', (string) getenv('GROVE_WP_PRIPOJENI'));
    if (count($p) !== 3) {
        return null;
    }
    $r = wp_remote_post($p[0] . '/api/grovecloud/wp/' . $cesta, array(
        'timeout' => $timeout,
        'headers' => array('Content-Type' => 'application/json', 'Authorization' => 'Bearer gcwp_' . $p[1] . '.' . $p[2]),
        'body' => (string) json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE),
    ));
    if (is_wp_error($r)) {
        return array('ok' => false, 'chyba' => $r->get_error_message());
    }
    $d = json_decode(wp_remote_retrieve_body($r), true);
    return is_array($d) ? $d : array('ok' => false, 'chyba' => 'HTTP ' . wp_remote_retrieve_response_code($r));
};

// Kdo posílá e-maily: vlastní SMTP z proměnných, SMTP plugin, jinak Grove Cloud.
$grove_posta = function () {
    if ((string) getenv('SMTP_HOST') !== '') {
        return 'vlastni';
    }
    foreach ((array) get_option('active_plugins', array()) as $p) {
        if (preg_match('/smtp|sendgrid|mailgun|mailin|postmark|sparkpost|mailjet|(?:^|-)ses(?:-|\/)/i', (string) $p)) {
            return 'plugin';
        }
    }
    return getenv('GROVE_WP_PRIPOJENI') ? 'grove' : null;
};

add_action('phpmailer_init', function ($m) use ($grove_posta) {
    if ($grove_posta() !== 'vlastni') {
        return;
    }
    $m->isSMTP();
    $m->Host = (string) getenv('SMTP_HOST');
    $m->Port = (int) getenv('SMTP_PORT') ?: 587;
    $m->SMTPSecure = $m->Port === 465 ? 'ssl' : 'tls';
    $m->Timeout = 15;
    if ((string) getenv('SMTP_USER') !== '') {
        $m->SMTPAuth = true;
        $m->Username = (string) getenv('SMTP_USER');
        $m->Password = (string) getenv('SMTP_PASS');
    }
    $od = (string) getenv('SMTP_FROM') ?: (string) getenv('SMTP_USER');
    if (is_email($od)) {
        $m->setFrom($od, $m->FromName === 'WordPress' ? wp_specialchars_decode(get_bloginfo('name'), ENT_QUOTES) : $m->FromName, false);
        $m->Sender = $od;
    }
});

// V kontejneru není sendmail: bez tohohle by nepřišla obnova hesla ani zprávy
// z formulářů. Zprávu odešle Grove Cloud ze své adresy, odpověď jde na web.
add_filter('pre_wp_mail', function ($hotovo, $a) use ($grove_api, $grove_posta) {
    if ($hotovo !== null || $grove_posta() !== 'grove') {
        return $hotovo;
    }
    $rozdel = function ($v) {
        $out = array();
        foreach (is_array($v) ? $v : explode(',', (string) $v) as $x) {
            $x = trim((string) $x);
            if (preg_match('/<([^<>]+)>\s*$/', $x, $m)) {
                $x = trim($m[1]);
            }
            if ($x !== '') {
                $out[] = $x;
            }
        }
        return $out;
    };
    $h = array('cc' => array(), 'bcc' => array(), 'reply-to' => array(), 'content-type' => '');
    foreach (is_array($a['headers']) ? $a['headers'] : explode("\n", str_replace("\r\n", "\n", (string) $a['headers'])) as $k => $r) {
        $r = is_string($k) ? $k . ': ' . $r : (string) $r;
        if (strpos($r, ':') === false) {
            continue;
        }
        list($jmeno, $hodnota) = explode(':', $r, 2);
        $jmeno = strtolower(trim($jmeno));
        if ($jmeno === 'content-type') {
            $h[$jmeno] = trim($hodnota);
        } elseif (isset($h[$jmeno])) {
            $h[$jmeno] = array_merge($h[$jmeno], $rozdel($hodnota));
        }
    }
    $typ = trim((string) strtok($h['content-type'], ';')) ?: 'text/plain';
    $typ = (string) apply_filters('wp_mail_content_type', $typ);
    $prilohy = array();
    $velikost = 0;
    $chyba = '';
    foreach (is_array($a['attachments']) ? $a['attachments'] : explode("\n", (string) $a['attachments']) as $nazev => $soubor) {
        if (!is_string($soubor) || trim($soubor) === '') {
            continue;
        }
        $soubor = trim($soubor);
        $velikost += is_file($soubor) ? (int) filesize($soubor) : 0;
        if (!is_file($soubor) || $velikost > 3500000) {
            $chyba = 'Příloha chybí nebo je moc velká (nejvýš 3,5 MB).';
            break;
        }
        $jmeno = is_string($nazev) && $nazev !== '' ? $nazev : wp_basename($soubor);
        $ft = wp_check_filetype($jmeno);
        $prilohy[] = array('nazev' => $jmeno, 'typ' => $ft['type'] ?: 'application/octet-stream', 'data' => base64_encode((string) file_get_contents($soubor)));
    }
    $r = $chyba !== '' ? array('ok' => false, 'chyba' => $chyba) : $grove_api('mail', array(
        'komu' => $rozdel($a['to']), 'kopie' => $h['cc'], 'skryte' => $h['bcc'],
        'odpovedet' => $h['reply-to'] ? $h['reply-to'][0] : (string) get_option('admin_email'),
        'predmet' => wp_specialchars_decode((string) $a['subject'], ENT_QUOTES), 'telo' => (string) $a['message'],
        'html' => stripos($typ, 'html') !== false, 'prilohy' => $prilohy,
    ), 20);
    if (!empty($r['ok'])) {
        do_action('wp_mail_succeeded', $a);
        return true;
    }
    $duvod = isset($r['chyba']) ? (string) $r['chyba'] : 'Grove Cloud neodpověděl.';
    error_log('[grove] e-mail se neposlal: ' . $duvod);
    do_action('wp_mail_failed', new WP_Error('wp_mail_failed', $duvod, $a));
    return false;
}, 100, 2);

// Zastavené útoky do přehledu Defenderu. Web to nezdržuje, běží z wp-cronu.
$grove_utoky = function () {
    if (!function_exists('grove_stit_soubor')) {
        return;
    }
    $kam = grove_stit_soubor();
    $mezi = $kam . '.' . getmypid();
    if (!@rename($kam, $mezi)) {
        return;
    }
    $d = json_decode((string) file_get_contents($mezi), true);
    @unlink($mezi);
    if (!is_array($d)) {
        return;
    }
    $p = (array) get_option('grove_stit_pocty', array());
    foreach (array('stop', 'videno') as $k) {
        $p[$k] = (isset($p[$k]) ? (int) $p[$k] : 0) + (int) $d[$k];
    }
    update_option('grove_stit_pocty', $p, false);
    $server = explode('|', (string) getenv('GROVE_WP_PRIPOJENI'));
    if ($d['udalosti'] && count($server) === 3 && getenv('GROVETECH_DEFENDER_KEY')) {
        wp_remote_post($server[0] . '/api/defender/ingest', array(
            'timeout' => 15,
            'headers' => array('Content-Type' => 'application/json', 'Authorization' => 'Bearer ' . getenv('GROVETECH_DEFENDER_KEY')),
            'body' => (string) json_encode(array('hostname' => (string) wp_parse_url(home_url(), PHP_URL_HOST), 'requests' => 0, 'events' => $d['udalosti'])),
        ));
    }
};
add_action('grove_utoky', $grove_utoky);

// Hodinové hlášení: jaké pluginy a šablony tu běží, ať je Grove Cloud porovná
// s databází známých děr. Najde-li díru, web si hned stáhne aktualizace.
add_action('grove_stav', function () use ($grove_api, $grove_posta, $grove_utoky) {
    $grove_utoky();
    require_once ABSPATH . 'wp-admin/includes/plugin.php';
    $aktivni = (array) get_option('active_plugins', array());
    $kusy = array();
    foreach (get_plugins() as $soubor => $p) {
        $kusy[] = array('typ' => 'plugin', 'slug' => strpos($soubor, '/') ? dirname($soubor) : basename($soubor, '.php'), 'nazev' => wp_strip_all_tags($p['Name']), 'verze' => $p['Version'], 'aktivni' => in_array($soubor, $aktivni, true));
    }
    foreach (wp_get_themes() as $slug => $t) {
        $kusy[] = array('typ' => 'sablona', 'slug' => (string) $slug, 'nazev' => wp_strip_all_tags((string) $t->get('Name')), 'verze' => (string) $t->get('Version'), 'aktivni' => $slug === get_stylesheet() || $slug === get_template());
    }
    $p = (array) get_option('grove_stit_pocty', array());
    $r = $grove_api('stav', array('wp' => get_bloginfo('version'), 'kusy' => $kusy, 'posta' => $grove_posta(),
        'stop' => isset($p['stop']) ? $p['stop'] : 0, 'videno' => isset($p['videno']) ? $p['videno'] : 0), 20);
    if (empty($r['ok'])) {
        return;
    }
    delete_option('grove_stit_pocty');
    if (empty($r['overeno'])) {
        wp_schedule_single_event(time() + 900, 'grove_stav', array('znovu'));
    }
    if (!empty($r['aktualizovat'])) {
        delete_site_transient('update_plugins');
        delete_site_transient('update_themes');
        wp_update_plugins();
        wp_update_themes();
        wp_maybe_auto_update();
    }
});
add_action('init', function () {
    if (wp_installing() || !getenv('GROVE_WP_PRIPOJENI')) {
        return;
    }
    if (!wp_next_scheduled('grove_stav')) {
        wp_schedule_event(time() + 60, 'hourly', 'grove_stav');
    }
    if (function_exists('grove_stit_soubor') && is_file(grove_stit_soubor()) && !wp_next_scheduled('grove_utoky')) {
        wp_schedule_single_event(time() + 30, 'grove_utoky');
    }
}, 20);
