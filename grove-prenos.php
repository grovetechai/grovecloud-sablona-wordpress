<?php
/**
 * Přenos stávajícího WordPressu do Cloudu a změna adresy webu.
 *
 * Starý web dostane malý plugin (grove-prenos-zdroj.php), který vydá kód. Tady se
 * kód vloží a tenhle web si soubory a databázi stáhne sám po malých dávkách, takže
 * přenos přežije zavřené okno, výpadek i nové nasazení.
 *
 * Databáze se plní do tabulek gpn_* vedle těch běžících a prohodí se najednou až
 * nakonec. Původní zůstanou 14 dní jako gpz_*, takže jde vrátit. Když se web po
 * prohození nerozběhne, vypnou se pluginy, které za to můžou, a jinak se vrátí sám.
 *
 * Do vypnutí zkušebního provozu běží starý web dál, proto kopie neposílá e-maily
 * z naplánovaných úloh a neúčtuje předplatná: jinak by zákazník dostal vše dvakrát.
 */
if (!defined('ABSPATH')) {
    exit;
}

/** Jak dlouho se dá vrátit stav před přenosem. */
const GROVE_PRENOS_DNI = 14;

function grove_prenos_t($cs, $en) {
    return preg_match('/^(cs|sk)/', (string) get_locale()) ? $cs : $en;
}

// ── Nahrazení adres ──────────────────────────────────────────────────────

/** Nahradí v textu i v serializovaných datech PHP. Objekty se nikdy nevytvářejí, jen se čte zápis. */
final class Grove_Nahrada {
    private $vzory = array();
    private $cesty = array();
    private $jehly = array();
    private $s;
    private $i;

    /**
     * @param array $adresy stará adresa => nová adresa (delší cesty první)
     * @param array $cesty stará složka na disku => nová
     */
    public function __construct(array $adresy, array $cesty = array()) {
        uksort($adresy, function ($a, $b) {
            return strlen($b) - strlen($a);
        });
        foreach ($adresy as $stara => $nova) {
            $p = parse_url($stara);
            $n = parse_url($nova);
            if (empty($p['host']) || empty($n['host'])) {
                continue;
            }
            $host = preg_replace('/^www\./i', '', $p['host']) . (isset($p['port']) ? ':' . $p['port'] : '');
            $casti = array_values(array_filter(explode('/', isset($p['path']) ? $p['path'] : ''), 'strlen'));
            $cesta = '';
            foreach ($casti as $c) {
                $cesta .= '\\\\*/' . preg_quote($c, '~');
            }
            $cil = $n['host'] . (isset($n['port']) ? ':' . $n['port'] : '');
            $ncesta = isset($n['path']) ? rtrim($n['path'], '/') : '';
            $schema = (isset($n['scheme']) ? $n['scheme'] : 'https') . ':';
            // //web.cz, https://web.cz i \/\/web.cz v JSONu. Ne web.czx ani web.cz.jinam.
            $this->vzory[] = array('~(https?:)?((\\\\*)/\\\\*/)(?:www\.)?' . preg_quote($host, '~') . $cesta . '(?![\w-]|\.\w|:\d)~i', function ($m) use ($cil, $ncesta, $schema) {
                return ($m[1] !== '' ? $schema : '') . $m[2] . $cil . str_replace('/', $m[3] . '/', $ncesta);
            });
            $this->vzory[] = array('~(https?)%3A%2F%2F(?:www\.)?' . preg_quote(rawurlencode($host), '~') . preg_quote(rawurlencode($casti ? '/' . implode('/', $casti) : ''), '~') . '(?![\w-]|\.\w|%3A\d)~i', function () use ($cil, $ncesta, $schema) {
                return rawurlencode($schema . '//' . $cil . $ncesta);
            });
            $this->jehly[] = $host;
            $this->jehly[] = rawurlencode($host);
        }
        foreach ($cesty as $stara => $nova) {
            $stara = rtrim($stara, '/');
            // Krátká cesta (/www) by se trefila do obyčejného textu.
            if (strlen($stara) < 8 || substr_count($stara, '/') < 2 || $stara === rtrim($nova, '/')) {
                continue;
            }
            foreach (array($stara => rtrim($nova, '/'), str_replace('/', '\/', $stara) => str_replace('/', '\/', rtrim($nova, '/'))) as $a => $b) {
                $this->cesty['~' . preg_quote($a, '~') . '(?![\w-])~'] = $b;
                $this->jehly[] = $a;
            }
        }
        $this->jehly = array_unique($this->jehly);
    }

    public function jehly() {
        return $this->jehly;
    }

    private function tykaSe($s) {
        foreach ($this->jehly as $j) {
            if (stripos($s, $j) !== false) {
                return true;
            }
        }
        return false;
    }

    public function text($s) {
        if (!is_string($s) || $s === '' || !$this->tykaSe($s)) {
            return $s;
        }
        if (preg_match('/^(?:[aOCs]:\d+:|E:\d+:)/', $s)) {
            $puvodni = array($this->s, $this->i);
            $this->s = $s;
            $this->i = 0;
            $r = $this->hodnota(0);
            $cele = $r !== null && $this->i === strlen($s);
            list($this->s, $this->i) = $puvodni;
            if ($cele) {
                return $r;
            }
        }
        foreach ($this->vzory as $v) {
            $r = preg_replace_callback($v[0], $v[1], $s);
            $s = is_string($r) ? $r : $s;
        }
        foreach ($this->cesty as $vzor => $b) {
            $r = preg_replace_callback($vzor, function () use ($b) {
                return $b;
            }, $s);
            $s = is_string($r) ? $r : $s;
        }
        return $s;
    }

    private function sedi($vzor) {
        if (!preg_match($vzor . 'A', $this->s, $m, 0, $this->i)) {
            return null;
        }
        $this->i += strlen($m[0]);
        return $m;
    }

    /** Obsah v uvozovkách dané délky, za ním $konec. */
    private function retezec($delka, $konec) {
        $x = substr($this->s, $this->i, $delka);
        if (strlen($x) !== $delka || substr($this->s, $this->i + $delka, strlen($konec)) !== $konec) {
            return null;
        }
        $this->i += $delka + strlen($konec);
        return $x;
    }

    private function hodnota($hloubka) {
        if ($hloubka > 200) {
            return null;
        }
        if ($m = $this->sedi('/(?:N|b:[01]|i:[+-]?\d+|d:[^;{}"]{1,40}|[rR]:\d+);/')) {
            return $m[0];
        }
        if ($m = $this->sedi('/s:(\d+):"/')) {
            $x = $this->retezec((int) $m[1], '";');
            if ($x === null) {
                return null;
            }
            $x = $this->text($x);
            return 's:' . strlen($x) . ':"' . $x . '";';
        }
        if ($m = $this->sedi('/E:(\d+):"/')) {
            $x = $this->retezec((int) $m[1], '";');
            return $x === null ? null : $m[0] . $x . '";';
        }
        if ($m = $this->sedi('/C:\d+:"[^"]*":(\d+):\{/')) {
            // Vlastní zápis třídy neznáme, necháme beze změny.
            $x = $this->retezec((int) $m[1], '}');
            return $x === null ? null : $m[0] . $x . '}';
        }
        if ($m = $this->sedi('/(?:a|O:\d+:"[^"]*"):(\d+):\{/')) {
            $out = array($m[0]);
            for ($k = 2 * (int) $m[1]; $k > 0; $k--) {
                $x = $this->hodnota($hloubka + 1);
                if ($x === null) {
                    return null;
                }
                $out[] = $x;
            }
            if (!$this->sedi('/\}/')) {
                return null;
            }
            return implode('', $out) . '}';
        }
        return null;
    }
}

// ── Stav ─────────────────────────────────────────────────────────────────

/** Vlastní tabulky bez předpony webu: prohození databáze je nesmí odnést. */
function grove_prenos_sql($sql) {
    global $wpdb;
    $r = mysqli_query($wpdb->dbh, $sql);
    if ($r === false) {
        throw new Exception('Databáze: ' . mysqli_error($wpdb->dbh));
    }
    return $r;
}

function grove_prenos_esc($s) {
    global $wpdb;
    return "'" . mysqli_real_escape_string($wpdb->dbh, (string) $s) . "'";
}

function grove_prenos_q($s) {
    return '`' . str_replace('`', '``', $s) . '`';
}

function grove_prenos_tabulky($vzor = null) {
    global $wpdb;
    $t = (array) $wpdb->get_col('SHOW TABLES');
    return $vzor === null ? $t : array_values(array_filter($t, function ($x) use ($vzor) {
        return strpos($x, $vzor) === 0;
    }));
}

function grove_prenos_stav() {
    global $wpdb;
    $stare = $wpdb->suppress_errors(true);
    $s = $wpdb->get_var('SELECT stav FROM grove_prenos WHERE id = 1');
    $wpdb->suppress_errors($stare);
    $s = json_decode((string) $s, true);
    return is_array($s) ? $s : null;
}

function grove_prenos_uloz(array $s) {
    grove_prenos_sql('REPLACE INTO grove_prenos (id, stav) VALUES (1, ' . grove_prenos_esc(json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE)) . ')');
}

// ── Spojení se starým webem ──────────────────────────────────────────────

function grove_prenos_kod($kod) {
    $kod = preg_replace('/\s+/', '', (string) $kod);
    $d = strpos($kod, 'grove1.') === 0 ? json_decode((string) base64_decode(strtr(substr($kod, 7), '-_', '+/')), true) : null;
    if (!is_array($d) || empty($d['u']) || !preg_match('~^https?://[^\s/]+~i', (string) $d['u']) || !preg_match('/^[0-9a-f]{64}$/', isset($d['k']) ? (string) $d['k'] : '')) {
        throw new Exception(grove_prenos_t('Kód není celý. Zkopírujte ho na starém webu znovu.', 'The code is incomplete. Copy it from the old site again.'));
    }
    return $d;
}

function grove_prenos_zdroj(array $zdroj, $co, array $data = array()) {
    $telo = (string) json_encode(array('co' => $co, 'nonce' => bin2hex(random_bytes(12))) + $data);
    $podpis = hash_hmac('sha256', $telo, $zdroj['k']);
    $r = wp_remote_post(add_query_arg('grove-prenos', time(), $zdroj['u']), array(
        'timeout' => 60, 'redirection' => 0, 'body' => $telo,
        // Staré weby mívají propadlý certifikát. Obsah je zašifrovaný a ověřený klíčem z kódu, na https nezávisí.
        'sslverify' => false,
        'headers' => array('Content-Type' => 'application/json', 'X-Grove-Podpis' => $podpis),
    ));
    if (is_wp_error($r)) {
        throw new Exception(grove_prenos_t('Starý web neodpovídá: ', 'The old site does not respond: ') . $r->get_error_message());
    }
    $stav = (int) wp_remote_retrieve_response_code($r);
    $t = (string) wp_remote_retrieve_body($r);
    $od = strpos(substr($t, 0, 4096), 'GROVE1'); // jiný plugin mohl před odpověď něco vypsat
    if ($od === false) {
        if ($stav === 403 || $stav === 401) {
            throw new Exception(grove_prenos_t('Starý web spojení odmítl. Kód možná vypršel, nebo ho blokuje bezpečnostní plugin či hosting.', 'The old site refused the connection. The code may have expired, or a security plugin or the hosting blocks it.'));
        }
        throw new Exception(sprintf(grove_prenos_t('Starý web odpověděl jinak, než má (HTTP %d). Je tam plugin pro přenos zapnutý?', 'The old site answered unexpectedly (HTTP %d). Is the transfer plugin active there?'), $stav));
    }
    $t = substr($t, $od + 6);
    $d = openssl_decrypt(substr($t, 28), 'aes-256-gcm', hash('sha256', 'data' . $zdroj['k'], true), OPENSSL_RAW_DATA, substr($t, 0, 12), substr($t, 12, 16), $podpis);
    if (!is_string($d) || $d === '') {
        throw new Exception(grove_prenos_t('Odpověď starého webu dorazila poškozená.', 'The answer from the old site arrived damaged.'));
    }
    $d = $d[0] === 'g' ? gzinflate(substr($d, 1)) : substr($d, 1);
    if (!is_string($d)) {
        throw new Exception(grove_prenos_t('Odpověď starého webu dorazila poškozená.', 'The answer from the old site arrived damaged.'));
    }
    if (strpos($d, 'CHYBA') === 0) {
        throw new Exception(grove_prenos_t('Starý web hlásí: ', 'The old site reports: ') . substr($d, 5, 300));
    }
    if ($co === 'soubory') {
        return $d;
    }
    $j = json_decode($d, true);
    if (!is_array($j)) {
        throw new Exception(grove_prenos_t('Odpověď starého webu nejde přečíst.', 'The answer from the old site cannot be read.'));
    }
    return $j;
}

// ── Kroky ────────────────────────────────────────────────────────────────

function grove_prenos_zacni($kod) {
    global $wpdb;
    $zdroj = grove_prenos_kod($kod);
    $i = grove_prenos_zdroj($zdroj, 'info');
    if (!empty($i['multisite'])) {
        throw new Exception(grove_prenos_t('Síť více webů (multisite) přenést zatím neumíme.', 'WordPress multisite cannot be moved yet.'));
    }
    if (!empty($i['mimo'])) {
        throw new Exception(grove_prenos_t('Starý web má média nebo pluginy mimo složku wp-content: ', 'The old site keeps media or plugins outside wp-content: ') . implode(', ', $i['mimo']) . '. ' . grove_prenos_t('Napište nám, přeneseme ho ručně.', 'Write to us, we will move it by hand.'));
    }
    if (untrailingslashit($i['home']) === untrailingslashit(home_url())) {
        throw new Exception(grove_prenos_t('Kód je z tohoto webu. Vytvořte ho na starém webu.', 'This code comes from this very site. Create it on the old one.'));
    }
    grove_prenos_sql('CREATE TABLE IF NOT EXISTS grove_prenos (id INT PRIMARY KEY, stav LONGTEXT NOT NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    grove_prenos_sql('DROP TABLE IF EXISTS grove_prenos_soubory');
    grove_prenos_sql('CREATE TABLE grove_prenos_soubory (id INT AUTO_INCREMENT PRIMARY KEY, typ CHAR(1) NOT NULL, cesta TEXT NOT NULL, velikost BIGINT NOT NULL DEFAULT 0, cas BIGINT NOT NULL DEFAULT 0, od BIGINT NOT NULL DEFAULT 0, stav TINYINT NOT NULL DEFAULT 0, KEY stav (stav, typ, id)) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    foreach (grove_prenos_tabulky('gpn_') as $t) {
        grove_prenos_sql('DROP TABLE ' . grove_prenos_q($t));
    }
    grove_prenos_odlozene(false);
    grove_prenos_sql("INSERT INTO grove_prenos_soubory (typ, cesta) VALUES ('d', '')");
    $s = array(
        'faze' => 'seznam', 'zdroj' => $zdroj, 'info' => $i, 'token' => bin2hex(random_bytes(24)), 'nova' => untrailingslashit(home_url()),
        'prefix' => $wpdb->prefix, 'tab' => 0, 'od' => null, 'radku' => 0, 'bajtu' => 0, 'celkem' => 0, 'zprava' => array('chybi' => 0, 'php' => 0, 'pluginy' => array(), 'radky' => 0),
        'chyba' => null, 'zacatek' => time(),
    );
    grove_prenos_uloz($s);
    wp_clear_scheduled_hook('grove_prenos_krok');
    wp_schedule_single_event(time() + 120, 'grove_prenos_krok');
    return $s;
}

/** Cesta ze starého webu smí jen dovnitř wp-content a ne do souborů Cloudu. */
function grove_prenos_cil($cesta) {
    if (!is_string($cesta) || $cesta === '' || $cesta[0] === '/' || strlen($cesta) > 1000 || preg_match('~\x00|\\\\|(?:^|/)\.\.?(?:/|$)|^mu-plugins(?:/|$)|^[^/]+\.php$~i', $cesta) && $cesta !== 'index.php') {
        return null;
    }
    // PHP v nahraných souborech Cloud stejně nespustí a bývá to zadní vrátko. index.php je jen prázdná zarážka.
    if (preg_match('~^uploads/.*\.(?:php\d?|phtml|phar)$~i', $cesta)) {
        return null;
    }
    // Odkaz v cestě by zápis vyvedl ven.
    for ($d = dirname($cesta); $d !== '.' && $d !== ''; $d = dirname($d)) {
        if (is_link(WP_CONTENT_DIR . '/' . $d)) {
            return null;
        }
    }
    return WP_CONTENT_DIR . '/' . $cesta;
}

// ── Přepsané soubory ─────────────────────────────────────────────────────

/** Apache drží přeložené PHP až minutu, web by zatím běžel na starém souboru. */
function grove_prenos_opcache($soubor) {
    if (substr($soubor, -4) === '.php' && function_exists('opcache_invalidate')) {
        @opcache_invalidate($soubor, true);
    }
}

function grove_prenos_zaloha() {
    return WP_CONTENT_DIR . '/.grove-zaloha';
}

/** Soubor, který přenos přepíše, se odloží, aby šel vrátit spolu s databází. */
function grove_prenos_odloz($cesta) {
    $z = grove_prenos_zaloha();
    if (!is_file(WP_CONTENT_DIR . '/' . $cesta) || is_file("$z/s/$cesta")) {
        return;
    }
    if (!is_file("$z/.htaccess") && (!wp_mkdir_p($z) || !file_put_contents("$z/.htaccess", "Require all denied\n"))
        || !wp_mkdir_p(dirname("$z/s/$cesta")) || !@rename(WP_CONTENT_DIR . '/' . $cesta, "$z/s/$cesta")) {
        throw new Exception(grove_prenos_t('Původní soubor nejde odložit: ', 'The original file cannot be set aside: ') . $cesta);
    }
}

/** Vrátí soubory do stavu před přenosem ($vratit), nebo odložené jen smaže. */
function grove_prenos_odlozene($vratit) {
    $z = grove_prenos_zaloha();
    if ($vratit && grove_prenos_tabulky('grove_prenos_soubory')) {
        $r = mysqli_query($GLOBALS['wpdb']->dbh, "SELECT cesta FROM grove_prenos_soubory WHERE typ = 'f' AND stav = 1");
        while ($r && $x = mysqli_fetch_row($r)) {
            $cil = grove_prenos_cil($x[0]);
            if ($cil !== null && is_file($cil)) {
                @unlink($cil);
                grove_prenos_opcache($cil);
            }
        }
    }
    if (!is_dir($z)) {
        return;
    }
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($z, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $c = $f->getPathname();
        if ($f->isDir() && !$f->isLink()) {
            @rmdir($c);
        } elseif ($vratit && strpos($c, "$z/s/") === 0 && @rename($c, $cil = WP_CONTENT_DIR . substr($c, strlen("$z/s")))) {
            grove_prenos_opcache($cil);
        } else {
            @unlink($c);
        }
    }
    @rmdir($z);
}

function grove_prenos_seznam(array &$s) {
    global $wpdb;
    $d = $wpdb->get_results("SELECT id, cesta FROM grove_prenos_soubory WHERE stav = 0 AND typ = 'd' ORDER BY id LIMIT 200", ARRAY_A);
    if (!$d) {
        $x = $wpdb->get_row("SELECT COALESCE(SUM(velikost), 0) v FROM grove_prenos_soubory WHERE typ = 'f' AND stav = 0", ARRAY_A);
        $s['celkem'] = (int) $x['v'];
        $db = array_sum(array_column($s['info']['tabulky'], 'bajtu'));
        $volno = @disk_free_space(WP_CONTENT_DIR);
        if ($volno !== false && $volno < $s['celkem'] * 1.1 + 2 * $db + 200 * MB_IN_BYTES) {
            throw new Exception(sprintf(grove_prenos_t('Web se sem nevejde: má %1$s, volných je %2$s. Napište nám, místo přidáme.', 'The site does not fit: it has %1$s and %2$s are free. Write to us and we will add space.'), size_format($s['celkem'] + $db), size_format((float) $volno)));
        }
        $s['faze'] = 'soubory';
        return;
    }
    $r = grove_prenos_zdroj($s['zdroj'], 'slozky', array('slozky' => array_column($d, 'cesta')));
    grove_prenos_sql('START TRANSACTION');
    foreach ($d as $x) {
        $k = $x['cesta'] === '' ? '.' : $x['cesta'];
        if (!isset($r[$k])) {
            continue; // starý web nestihl, příště
        }
        $radky = array();
        foreach ($r[$k]['d'] as $c) {
            if (grove_prenos_cil($c) !== null) {
                $radky[] = "('d'," . grove_prenos_esc($c) . ',0,0)';
            }
        }
        foreach ($r[$k]['f'] as $f) {
            $cil = grove_prenos_cil($f[0]);
            if ($cil === null) {
                if (basename($f[0]) !== 'index.php') {
                    $s['zprava']['php']++;
                }
                continue;
            }
            // Druhý přenos stahuje jen to, co se změnilo.
            if (!is_file($cil) || filesize($cil) !== (int) $f[1] || filemtime($cil) !== (int) $f[2]) {
                $radky[] = "('f'," . grove_prenos_esc($f[0]) . ',' . (int) $f[1] . ',' . (int) $f[2] . ')';
            }
        }
        foreach (array_chunk($radky, 500) as $c) {
            grove_prenos_sql('INSERT INTO grove_prenos_soubory (typ, cesta, velikost, cas) VALUES ' . implode(',', $c));
        }
        grove_prenos_sql('UPDATE grove_prenos_soubory SET stav = 1 WHERE id = ' . (int) $x['id']);
    }
    grove_prenos_uloz($s);
    grove_prenos_sql('COMMIT');
}

function grove_prenos_soubory(array &$s) {
    global $wpdb;
    $fronta = $wpdb->get_results("SELECT id, cesta, velikost, od FROM grove_prenos_soubory WHERE stav = 0 AND typ = 'f' ORDER BY id LIMIT 400", ARRAY_A);
    if (!$fronta) {
        $s['faze'] = 'databaze';
        return;
    }
    $chci = array();
    $podle = array();
    $bajtu = 0;
    foreach ($fronta as $f) {
        if ($chci && $bajtu + $f['velikost'] - $f['od'] > 4 * MB_IN_BYTES) {
            break;
        }
        $bajtu += $f['velikost'] - $f['od'];
        $chci[] = array($f['cesta'], (int) $f['od']);
        $podle[$f['cesta']] = $f;
    }
    $d = grove_prenos_zdroj($s['zdroj'], 'soubory', array('soubory' => $chci));
    $hotove = array();
    for ($i = 0; $i + 4 <= strlen($d);) {
        $n = unpack('N', substr($d, $i, 4))[1];
        $h = json_decode(substr($d, $i + 4, $n), true);
        $i += 4 + $n;
        if (!is_array($h) || !isset($podle[$h['p']])) {
            throw new Exception(grove_prenos_t('Odpověď starého webu nejde přečíst.', 'The answer from the old site cannot be read.'));
        }
        $f = $podle[$h['p']];
        $data = substr($d, $i, $h['n']);
        $i += $h['n'];
        if (empty($h['ok'])) {
            $s['zprava']['chybi']++; // mezitím smazaný nebo nečitelný
            grove_prenos_sql('UPDATE grove_prenos_soubory SET stav = 2 WHERE id = ' . (int) $f['id']);
            continue;
        }
        $cil = grove_prenos_cil($f['cesta']);
        $cast = $cil . '.grove-cast';
        if (!wp_mkdir_p(dirname($cil))) {
            throw new Exception(grove_prenos_t('Nejde založit složku ', 'Cannot create the folder ') . dirname($f['cesta']));
        }
        $od = (int) $h['od'];
        if ($od > 0 && (int) @filesize($cast) !== $od || $h['n'] === 0 && $h['v'] > $od) {
            grove_prenos_sql('UPDATE grove_prenos_soubory SET od = 0 WHERE id = ' . (int) $f['id']);
            clearstatcache();
            continue;
        }
        $o = @fopen($cast, $od > 0 ? 'ab' : 'wb');
        if (!$o || fwrite($o, $data) !== strlen($data) || !fclose($o)) {
            throw new Exception(grove_prenos_t('Soubor nejde zapsat, možná došlo místo: ', 'The file cannot be written, the disk may be full: ') . $f['cesta']);
        }
        $s['bajtu'] += $h['n'];
        if ($od + $h['n'] >= $h['v']) {
            @touch($cast, (int) $h['m']);
            grove_prenos_odloz($f['cesta']);
            if (!@rename($cast, $cil)) {
                throw new Exception(grove_prenos_t('Soubor nejde zapsat: ', 'The file cannot be written: ') . $f['cesta']);
            }
            grove_prenos_opcache($cil);
            $hotove[] = (int) $f['id'];
        } else {
            clearstatcache();
            grove_prenos_sql('UPDATE grove_prenos_soubory SET od = ' . ($od + $h['n']) . ', velikost = ' . (int) $h['v'] . ' WHERE id = ' . (int) $f['id']);
        }
    }
    if ($hotove) {
        grove_prenos_sql('UPDATE grove_prenos_soubory SET stav = 1 WHERE id IN (' . implode(',', $hotove) . ')');
    }
}

/** CREATE TABLE ze starého webu (MySQL i MariaDB, libovolná verze) pro naši MariaDB. */
function grove_prenos_schema($schema, $nova) {
    if (!preg_match('/^CREATE TABLE `(?:[^`]|``)+` \(/', $schema)) {
        throw new Exception('Neznámý zápis tabulky.');
    }
    $schema = preg_replace('/^CREATE TABLE `(?:[^`]|``)+` \(/', 'CREATE TABLE ' . grove_prenos_q($nova) . ' (', $schema);
    $radky = explode("\n", $schema);
    $konec = '';
    while ($radky && strpos($konec, ')') !== 0) {
        $konec = array_pop($radky) . ($konec === '' ? '' : "\n" . $konec);
    }
    $telo = array();
    foreach (array_slice($radky, 1) as $r) {
        // Cizí klíče míří na tabulky pod starým jménem, WordPress se na ně nespoléhá.
        if (preg_match('/^\s*CONSTRAINT .* FOREIGN KEY /', $r)) {
            continue;
        }
        // Části v uvozovkách (výchozí hodnoty, popisy) se nemění.
        $r = preg_replace_callback("/'(?:[^'\\\\]|''|\\\\.)*'|[^']+/", function ($m) {
            if ($m[0][0] === "'") {
                return $m[0];
            }
            return preg_replace(array('/\s*\/\*!.*?\*\//', '/ CHARACTER SET \w+/i', '/ COLLATE \w+_bin\b/i', '/ COLLATE (?!utf8mb4_bin)\w+/i'), array('', ' CHARACTER SET utf8mb4', ' COLLATE utf8mb4_bin', ' COLLATE utf8mb4_unicode_520_ci'), $m[0]);
        }, $r);
        $telo[] = rtrim(rtrim($r), ',');
    }
    $auto = preg_match('/\bAUTO_INCREMENT=(\d+)/', $konec, $m) ? ' AUTO_INCREMENT=' . $m[1] : '';
    return $radky[0] . "\n" . implode(",\n", $telo) . "\n) ENGINE=InnoDB" . $auto . ' DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci ROW_FORMAT=DYNAMIC';
}

function grove_prenos_nahrada(array $i, $nova) {
    return new Grove_Nahrada(
        array($i['home'] => $nova, $i['siteurl'] => $nova, $i['obsah_url'] => $nova . '/wp-content'),
        array($i['obsah'] => WP_CONTENT_DIR, $i['abspath'] => ABSPATH)
    );
}

function grove_prenos_databaze(array &$s) {
    $t = isset($s['info']['tabulky'][$s['tab']]) ? $s['info']['tabulky'][$s['tab']] : null;
    if (!$t) {
        $s['faze'] = 'prepnuti';
        return;
    }
    $stary = $s['info']['prefix'];
    $nova = 'gpn_' . $t['jmeno'];
    $d = grove_prenos_zdroj($s['zdroj'], 'radky', array('tabulka' => $t['jmeno'], 'od' => $s['od']));
    if (empty($s['zalozena'])) {
        grove_prenos_sql('DROP TABLE IF EXISTS ' . grove_prenos_q($nova));
        grove_prenos_sql(grove_prenos_schema($d['schema'], $nova));
        $s['zalozena'] = true;
        grove_prenos_uloz($s);
    }
    $nahrada = grove_prenos_nahrada($s['info'], $s['nova']);
    $sl = array_flip($d['sloupce']);
    $hodnoty = array();
    foreach ($d['radky'] as $r) {
        if ($t['jmeno'] === 'options') {
            $jm = $r[$sl['option_name']];
            if (is_string($jm) && preg_match('/^_(?:site_)?transient_/', $jm) || in_array($jm, array('grove_zdroj_klic', 'rewrite_rules'), true)) {
                continue;
            }
            if ($jm === $stary . 'user_roles') {
                $r[$sl['option_name']] = $s['prefix'] . 'user_roles';
            }
        } elseif ($t['jmeno'] === 'usermeta' && is_string($r[$sl['meta_key']]) && strpos($r[$sl['meta_key']], $stary) === 0) {
            $r[$sl['meta_key']] = $s['prefix'] . substr($r[$sl['meta_key']], strlen($stary));
        }
        $x = array();
        foreach ($r as $k => $v) {
            if ($v === null) {
                $x[] = 'NULL';
            } elseif (is_array($v)) {
                $b = (string) base64_decode($v[0]);
                $x[] = $b === '' ? "''" : '0x' . bin2hex($b);
            } else {
                // guid je trvalé označení článku pro čtečky, ne odkaz.
                $x[] = grove_prenos_esc($d['sloupce'][$k] === 'guid' ? $v : $nahrada->text((string) $v));
            }
        }
        $hodnoty[] = '(' . implode(',', $x) . ')';
    }
    $hlava = 'INSERT IGNORE INTO ' . grove_prenos_q($nova) . ' (' . implode(',', array_map('grove_prenos_q', $d['sloupce'])) . ') VALUES ';
    grove_prenos_sql('START TRANSACTION');
    $davka = array();
    $delka = 0;
    $zapis = function () use (&$davka, &$delka, $hlava, &$s) {
        global $wpdb;
        if ($davka) {
            grove_prenos_sql($hlava . implode(',', $davka));
            $s['zprava']['radky'] += count($davka) - max(0, (int) mysqli_affected_rows($wpdb->dbh));
        }
        $davka = array();
        $delka = 0;
    };
    foreach ($hodnoty as $h) {
        if ($delka + strlen($h) > 4 * MB_IN_BYTES) {
            $zapis();
        }
        $davka[] = $h;
        $delka += strlen($h);
    }
    $zapis();
    $s['radku'] += count($d['radky']);
    $s['od'] = $d['od'];
    if ($d['konec']) {
        $s['tab']++;
        $s['od'] = null;
        $s['zalozena'] = false;
    }
    grove_prenos_uloz($s);
    grove_prenos_sql('COMMIT');
}

function grove_prenos_volba($jmeno, $hodnota, $tabulka) {
    $h = grove_prenos_esc(is_array($hodnota) ? serialize($hodnota) : $hodnota);
    grove_prenos_sql('INSERT INTO ' . grove_prenos_q($tabulka) . ' (option_name, option_value, autoload) VALUES (' . grove_prenos_esc($jmeno) . ", $h, 'yes') ON DUPLICATE KEY UPDATE option_value = $h");
}

function grove_prenos_prepni(array &$s) {
    $nove = grove_prenos_tabulky('gpn_');
    foreach (array('options', 'users', 'usermeta', 'posts', 'postmeta') as $t) {
        if (!in_array('gpn_' . $t, $nove, true)) {
            throw new Exception(grove_prenos_t('Ze starého webu nedorazila tabulka ', 'The old site did not send the table ') . $t . '.');
        }
    }
    $r = mysqli_fetch_row(grove_prenos_sql("SELECT option_value FROM gpn_options WHERE option_name = 'active_plugins'"));
    $aktivni = $r ? @unserialize($r[0], array('allowed_classes' => false)) : array();
    $aktivni = array_values(array_diff(is_array($aktivni) ? $aktivni : array(), array($s['info']['plugin'])));
    grove_prenos_volba('active_plugins', $aktivni, 'gpn_options');
    grove_prenos_volba('siteurl', $s['nova'], 'gpn_options');
    grove_prenos_volba('home', $s['nova'], 'gpn_options');
    grove_prenos_volba('upload_path', '', 'gpn_options');
    grove_prenos_volba('upload_url_path', '', 'gpn_options');
    grove_prenos_volba('grove_zkouska', '1', 'gpn_options');
    foreach (grove_prenos_tabulky('gpz_') as $t) {
        grove_prenos_sql('DROP TABLE ' . grove_prenos_q($t));
    }
    $jsou = grove_prenos_tabulky();
    $prejmenuj = array();
    $s['prohozeno'] = array();
    foreach ($nove as $t) {
        $jmeno = substr($t, 4);
        $ma = in_array($s['prefix'] . $jmeno, $jsou, true);
        if ($ma) {
            $prejmenuj[] = grove_prenos_q($s['prefix'] . $jmeno) . ' TO ' . grove_prenos_q('gpz_' . $jmeno);
        }
        $prejmenuj[] = grove_prenos_q($t) . ' TO ' . grove_prenos_q($s['prefix'] . $jmeno);
        $s['prohozeno'][$jmeno] = $ma;
    }
    // Fáze se uloží předem: kdyby proces spadl hned po prohození, kontrola to pozná podle tabulek gpn_*.
    $s['faze'] = 'kontrola';
    $s['aktivni'] = $aktivni;
    $s['prepnuto'] = time();
    grove_prenos_uloz($s);
    grove_prenos_sql('RENAME TABLE ' . implode(', ', $prejmenuj)); // všechny najednou, nebo žádná
    wp_cache_flush();
    // Čerstvá instalace bez hezkých adres mívá pravidla pro Apache prázdná.
    @copy('/usr/src/wordpress/.htaccess', ABSPATH . '.htaccess');
    wp_schedule_single_event(time() + 120, 'grove_prenos_krok'); // plán úloh je teď ze starého webu
}

function grove_prenos_vrat(array &$s) {
    $prejmenuj = array();
    foreach (isset($s['prohozeno']) ? $s['prohozeno'] : array() as $jmeno => $ma) {
        $prejmenuj[] = grove_prenos_q($s['prefix'] . $jmeno) . ' TO ' . grove_prenos_q('gpn_' . $jmeno);
        if ($ma) {
            $prejmenuj[] = grove_prenos_q('gpz_' . $jmeno) . ' TO ' . grove_prenos_q($s['prefix'] . $jmeno);
        }
    }
    if (!$prejmenuj || !in_array('gpz_options', grove_prenos_tabulky('gpz_'), true)) {
        throw new Exception(grove_prenos_t('Stav před přenosem už nemáme.', 'The state before the move is no longer kept.'));
    }
    grove_prenos_sql('RENAME TABLE ' . implode(', ', $prejmenuj));
    grove_prenos_odlozene(true);
    $s['prohozeno'] = array();
    wp_cache_flush();
}

/** Odpovídá web bez chyby? Ptá se sám sebe uvnitř kontejneru, doména nemusí být nasměrovaná. */
function grove_prenos_zije($nova) {
    foreach (array('/', '/wp-login.php', '/wp-admin/admin-ajax.php?action=heartbeat') as $c) {
        $r = wp_remote_get('http://127.0.0.1:' . (getenv('PORT') ?: '8080') . $c, array(
            'timeout' => 30, 'redirection' => 0,
            'headers' => array('Host' => preg_replace('~^https?://~', '', $nova), 'X-Forwarded-Proto' => 'https', 'X-Real-IP' => '127.0.0.1'),
        ));
        if (is_wp_error($r) || (int) wp_remote_retrieve_response_code($r) >= 500) {
            return false;
        }
    }
    return true;
}

function grove_prenos_kontrola(array &$s) {
    if (grove_prenos_tabulky('gpn_')) {
        $s['faze'] = 'prepnuti'; // prohození se nestihlo
        return;
    }
    $volby = $s['prefix'] . 'options';
    if (!isset($s['zkousim'])) {
        if (PHP_SAPI === 'cli') {
            sleep(61); // z příkazové řádky na opcache Apache nedosáhneme
        }
        if (grove_prenos_zije($s['nova'])) {
            grove_prenos_hotovo($s);
            return;
        }
        grove_prenos_volba('active_plugins', array(), $volby);
        if (!grove_prenos_zije($s['nova'])) {
            grove_prenos_vrat($s);
            foreach (grove_prenos_tabulky('gpn_') as $t) {
                grove_prenos_sql('DROP TABLE ' . grove_prenos_q($t));
            }
            $s['faze'] = 'vraceno';
            return;
        }
        $s['zkousim'] = $s['aktivni'];
        $s['jede'] = array();
        return;
    }
    if (!$s['zkousim']) {
        grove_prenos_hotovo($s);
        return;
    }
    // Web bez pluginů jede: přidávají se po jednom a kdo ho shodí, zůstane vypnutý.
    $p = $s['zkousim'][0];
    $zkus = array_merge($s['jede'], array($p));
    grove_prenos_volba('active_plugins', $zkus, $volby);
    if (grove_prenos_zije($s['nova'])) {
        $s['jede'] = $zkus;
    } else {
        grove_prenos_volba('active_plugins', $s['jede'], $volby);
        $s['zprava']['pluginy'][] = $p;
    }
    array_shift($s['zkousim']);
}

function grove_prenos_hotovo(array &$s) {
    $s['faze'] = 'hotovo';
    // Pravidla adres mohla vzniknout při zkoušce s vypnutými pluginy.
    grove_prenos_volba('rewrite_rules', '', $s['prefix'] . 'options');
    $s['konec'] = time();
    wp_cache_flush();
    wp_clear_scheduled_hook('grove_prenos_uklid');
    wp_schedule_single_event(time() + GROVE_PRENOS_DNI * DAY_IN_SECONDS, 'grove_prenos_uklid');
}

/** Udělá, co se stihne za $sekund. Souběžné volání (okno a úloha na pozadí) se vystřídá zámkem. */
function grove_prenos_krok($sekund) {
    global $wpdb;
    $zamek = grove_prenos_esc('grove_prenos_' . DB_NAME);
    if ((int) $wpdb->get_var("SELECT GET_LOCK($zamek, 0)") !== 1) {
        return grove_prenos_stav();
    }
    @set_time_limit($sekund + 240);
    ignore_user_abort(true);
    $s = grove_prenos_stav();
    grove_prenos_sql("SET SESSION sql_mode = '', foreign_key_checks = 0");
    $konec = microtime(true) + $sekund;
    $kroky = array('seznam' => 'grove_prenos_seznam', 'soubory' => 'grove_prenos_soubory', 'databaze' => 'grove_prenos_databaze', 'prepnuti' => 'grove_prenos_prepni', 'kontrola' => 'grove_prenos_kontrola');
    try {
        while ($s && isset($kroky[$s['faze']]) && microtime(true) < $konec) {
            $kroky[$s['faze']]($s);
            $s['chyba'] = null;
            grove_prenos_uloz($s);
        }
    } catch (Throwable $e) {
        mysqli_query($wpdb->dbh, 'ROLLBACK');
        // Rozdělaná dávka se zahodila, platí naposledy uložený stav.
        $s = grove_prenos_stav();
        $s['chyba'] = $e->getMessage();
        grove_prenos_uloz($s);
        error_log('[grove] přenos webu: ' . $e->getMessage());
    }
    $wpdb->get_var("SELECT RELEASE_LOCK($zamek)");
    return $s;
}

function grove_prenos_verejne($s) {
    if (!$s) {
        return array('faze' => null);
    }
    $radku = max(1, array_sum(array_column($s['info']['tabulky'], 'radku')));
    $podil = array('seznam' => 2, 'soubory' => 5 + 60 * min(1, $s['bajtu'] / max(1, $s['celkem'])), 'databaze' => 65 + 30 * min(1, $s['radku'] / $radku), 'prepnuti' => 95, 'kontrola' => 97, 'hotovo' => 100, 'vraceno' => 100);
    $texty = array(
        'seznam' => grove_prenos_t('Procházím soubory starého webu', 'Listing the files of the old site'),
        'soubory' => grove_prenos_t('Stahuji soubory', 'Downloading files') . ': ' . size_format($s['bajtu'], 1) . ' / ' . size_format($s['celkem'], 1),
        'databaze' => grove_prenos_t('Stahuji databázi', 'Downloading the database') . ': ' . min($s['tab'] + 1, count($s['info']['tabulky'])) . ' / ' . count($s['info']['tabulky']),
        'prepnuti' => grove_prenos_t('Přepínám na přenesený web', 'Switching to the moved site'),
        'kontrola' => grove_prenos_t('Kontroluji, že web běží', 'Checking that the site runs'),
        'hotovo' => grove_prenos_t('Hotovo', 'Done'),
        'vraceno' => grove_prenos_t('Přenesený web se nerozběhl ani s vypnutými pluginy, proto jsme vrátili původní stav. Napište nám.', 'The moved site did not start even with its plugins off, so we restored the previous state. Write to us.'),
    );
    return array('faze' => $s['faze'], 'procent' => (int) $podil[$s['faze']], 'text' => $texty[$s['faze']], 'chyba' => $s['chyba']);
}

// Token místo přihlášení: po prohození databáze platí účty starého webu a původní přihlášení skončí.
$grove_prenos_ajax = function () {
    $s = grove_prenos_stav();
    $t = isset($_POST['token']) && is_string($_POST['token']) ? $_POST['token'] : '';
    if (!$s || !hash_equals((string) $s['token'], $t)) {
        wp_send_json(array('faze' => null), 403);
    }
    wp_send_json(grove_prenos_verejne(grove_prenos_krok(12)));
};
add_action('wp_ajax_grove_prenos_krok', $grove_prenos_ajax);
add_action('wp_ajax_nopriv_grove_prenos_krok', $grove_prenos_ajax);

// Zavřené okno: dokončí to úloha na pozadí.
add_action('grove_prenos_krok', function () {
    $s = grove_prenos_stav();
    if (!$s || in_array($s['faze'], array('hotovo', 'vraceno'), true) || time() - $s['zacatek'] > 3 * DAY_IN_SECONDS) {
        return;
    }
    // Naplánuje se předem, aby přenos přežil i pád tohohle procesu.
    wp_schedule_single_event(time() + 120, 'grove_prenos_krok', array(time()));
    grove_prenos_krok(100);
}, 10, 0);

add_action('grove_prenos_uklid', function () {
    foreach (grove_prenos_tabulky('gpz_') as $t) {
        grove_prenos_sql('DROP TABLE ' . grove_prenos_q($t));
    }
    grove_prenos_odlozene(false);
    grove_prenos_sql('DROP TABLE IF EXISTS grove_prenos_soubory');
});

// ── Zkušební provoz ──────────────────────────────────────────────────────

if (get_option('grove_zkouska')) {
    add_filter('pre_wp_mail', function ($hotovo) {
        return wp_doing_cron() ? true : $hotovo;
    }, 1);
    // Obnovy předplatných, newslettery a další úlohy WooCommerce (Action Scheduler).
    add_filter('action_scheduler_queue_runner_concurrent_batches', '__return_zero', PHP_INT_MAX);
    add_filter('action_scheduler_allow_async_request_runner', '__return_false', PHP_INT_MAX);
    add_filter('wp_robots', 'wp_robots_no_robots', PHP_INT_MAX);
    add_action('admin_notices', function () {
        if (current_user_can('manage_options')) {
            echo '<div class="notice notice-warning"><p>' . esc_html(grove_prenos_t('Zkušební provoz: web je skrytý před vyhledávači a naplánované úlohy neposílají e-maily ani neúčtují předplatná.', 'Trial mode: the site is hidden from search engines and scheduled tasks send no e-mails and charge no subscriptions.')) . ' <a href="' . esc_url(admin_url('tools.php?page=grove-prenos')) . '">' . esc_html(grove_prenos_t('Spustit naostro', 'Go live')) . '</a></p></div>';
        }
    });
}

// ── Změna adresy ─────────────────────────────────────────────────────────

add_action('init', function () {
    if (isset($_GET['grove-overeni']) && is_string($_GET['grove-overeni']) && preg_match('/^[0-9a-f]{32}$/', $_GET['grove-overeni'])) {
        $o = get_transient('grove_overeni');
        nocache_headers();
        header('Content-Type: text/plain');
        echo is_string($o) ? hash_hmac('sha256', $_GET['grove-overeni'], $o) : '';
        exit;
    }
}, -1000);

/** Vede doména opravdu sem? Jinak by se po změně adresy nikdo nepřihlásil. */
function grove_adresa_over($domena) {
    $domena = strtolower(trim(preg_replace('~^https?://|/.*$~i', '', trim((string) $domena))));
    if (!preg_match('/^(?=.{4,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z][a-z0-9-]{0,61}[a-z0-9]$/', $domena)) {
        throw new Exception(grove_prenos_t('Napište doménu, třeba www.mojefirma.cz.', 'Enter a domain such as www.mycompany.com.'));
    }
    $klic = bin2hex(random_bytes(16));
    $n = bin2hex(random_bytes(16));
    set_transient('grove_overeni', $klic, 300);
    $r = wp_remote_get('https://' . $domena . '/?grove-overeni=' . $n, array('timeout' => 20, 'redirection' => 0));
    delete_transient('grove_overeni');
    if (is_wp_error($r) || !hash_equals(hash_hmac('sha256', $n, $klic), trim((string) wp_remote_retrieve_body($r)))) {
        throw new Exception(sprintf(grove_prenos_t('Doména %s zatím nevede na tento web. Přidejte ji v Cloudu u aplikace (Domény), nastavte DNS a zkuste to znovu.', 'The domain %s does not lead to this site yet. Add it to the app in Cloud (Domains), set the DNS and try again.'), $domena));
    }
    return 'https://' . $domena;
}

/** Přepíše starou adresu na novou ve všech tabulkách webu. */
function grove_adresa_zmen($stara, $nova) {
    global $wpdb;
    @set_time_limit(600);
    $nahrada = new Grove_Nahrada(array($stara => $nova));
    $zmen = 0;
    foreach (grove_prenos_tabulky($wpdb->prefix) as $t) {
        $klic = array();
        $text = array();
        foreach ((array) $wpdb->get_results('SHOW COLUMNS FROM ' . grove_prenos_q($t), ARRAY_A) as $c) {
            if ($c['Key'] === 'PRI') {
                $klic[] = $c['Field'];
            } elseif (preg_match('/char|text|json/i', $c['Type']) && $c['Field'] !== 'guid') {
                $text[] = $c['Field'];
            }
        }
        if (!$klic || !$text) {
            continue;
        }
        $kde = array();
        foreach ($text as $c) {
            foreach ($nahrada->jehly() as $j) {
                $kde[] = grove_prenos_q($c) . ' LIKE ' . grove_prenos_esc('%' . $wpdb->esc_like($j) . '%');
            }
        }
        // Nejdřív jen klíče: řádky se pak čtou po jednom a nenaplní paměť.
        $klice = mysqli_fetch_all(grove_prenos_sql('SELECT ' . implode(',', array_map('grove_prenos_q', $klic)) . ' FROM ' . grove_prenos_q($t) . ' WHERE ' . implode(' OR ', $kde)), MYSQLI_ASSOC);
        foreach ($klice as $k) {
            $w = array();
            foreach ($k as $sl => $v) {
                $w[] = grove_prenos_q($sl) . ' = ' . grove_prenos_esc($v);
            }
            $w = ' WHERE ' . implode(' AND ', $w);
            $r = mysqli_fetch_assoc(grove_prenos_sql('SELECT ' . implode(',', array_map('grove_prenos_q', $text)) . ' FROM ' . grove_prenos_q($t) . $w));
            $set = array();
            foreach ((array) $r as $sl => $v) {
                $n = $v === null ? null : $nahrada->text($v);
                if ($n !== $v) {
                    $set[] = grove_prenos_q($sl) . ' = ' . grove_prenos_esc($n);
                }
            }
            if ($set) {
                grove_prenos_sql('UPDATE ' . grove_prenos_q($t) . ' SET ' . implode(', ', $set) . $w);
                $zmen++;
            }
        }
    }
    wp_cache_flush();
    update_option('home', $nova);
    update_option('siteurl', $nova);
    delete_option('rewrite_rules');
    return $zmen;
}

// ── Stránka v administraci ───────────────────────────────────────────────

add_action('admin_post_grove_prenos_plugin', function () {
    if (!current_user_can('manage_options') || !check_admin_referer('grove_prenos_plugin')) {
        wp_die('', '', array('response' => 403));
    }
    $f = wp_tempnam('grove');
    $z = new ZipArchive();
    $z->open($f, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFile(__DIR__ . '/grove-prenos-zdroj.php', 'vibecheck-prenos/vibecheck-prenos.php');
    $z->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="vibecheck-prenos.zip"');
    readfile($f);
    unlink($f);
    exit;
});

function grove_prenos_akce($akce) {
    global $wpdb;
    // Rozběhnutý krok nejdřív doběhne, jinak by zrušený přenos zapisoval dál.
    if (in_array($akce, array('zacit', 'zrusit', 'vratit'), true) && (int) $wpdb->get_var('SELECT GET_LOCK(' . grove_prenos_esc('grove_prenos_' . DB_NAME) . ', 45)') !== 1) {
        throw new Exception(grove_prenos_t('Přenos právě pracuje, zkuste to za chvíli.', 'The move is busy, try again in a moment.'));
    }
    if ($akce === 'zacit') {
        if (empty($_POST['souhlas'])) {
            throw new Exception(grove_prenos_t('Potvrďte, že se obsah tohoto webu nahradí.', 'Confirm that the content of this site will be replaced.'));
        }
        grove_prenos_zacni(isset($_POST['kod']) ? wp_unslash($_POST['kod']) : '');
        return '';
    }
    if ($akce === 'zrusit') {
        $s = grove_prenos_stav();
        if ($s && !in_array($s['faze'], array('kontrola', 'hotovo'), true)) {
            foreach (grove_prenos_tabulky('gpn_') as $t) {
                grove_prenos_sql('DROP TABLE ' . grove_prenos_q($t));
            }
            grove_prenos_odlozene(true);
            grove_prenos_sql('DROP TABLE IF EXISTS grove_prenos_soubory');
            grove_prenos_sql('DELETE FROM grove_prenos');
        }
        return '';
    }
    if ($akce === 'vratit') {
        $s = grove_prenos_stav();
        if (!$s || $s['faze'] !== 'hotovo') {
            throw new Exception(grove_prenos_t('Není co vrátit.', 'There is nothing to restore.'));
        }
        grove_prenos_vrat($s);
        foreach (grove_prenos_tabulky('gpn_') as $t) {
            grove_prenos_sql('DROP TABLE ' . grove_prenos_q($t));
        }
        grove_prenos_sql('DROP TABLE IF EXISTS grove_prenos_soubory');
        grove_prenos_sql('DELETE FROM grove_prenos');
        return grove_prenos_t('Vrátili jsme stav před přenosem. Přihlaste se původním účtem.', 'The state before the move is back. Sign in with the original account.');
    }
    if ($akce === 'naostro') {
        delete_option('grove_zkouska');
        return grove_prenos_t('Web běží naostro.', 'The site is live.');
    }
    if ($akce === 'adresa') {
        $nova = grove_adresa_over(isset($_POST['domena']) ? wp_unslash($_POST['domena']) : '');
        grove_adresa_zmen(untrailingslashit(get_option('home')), $nova);
        delete_option('grove_zkouska');
        return array('presmeruj' => $nova . '/wp-login.php');
    }
    return '';
}

add_action('admin_menu', function () {
    $nazev = grove_prenos_t('Přenést web', 'Move a site');
    $hook = add_management_page($nazev, $nazev, 'manage_options', 'grove-prenos', 'grove_prenos_stranka');
    add_action('load-' . $hook, function () {
        if (!isset($_POST['grove_akce']) || !check_admin_referer('grove_prenos')) {
            return;
        }
        try {
            $r = grove_prenos_akce((string) $_POST['grove_akce']);
            if (is_array($r)) {
                wp_redirect($r['presmeruj']);
                exit;
            }
            $GLOBALS['grove_prenos_hlaska'] = $r === '' ? null : array('success', $r);
        } catch (Throwable $e) {
            $GLOBALS['grove_prenos_hlaska'] = array('error', $e->getMessage());
        }
    });
});

function grove_prenos_tlacitko($akce, $text, $hlavni = false, $potvrd = '') {
    echo '<form method="post" style="display:inline-block;margin-right:8px"' . ($potvrd !== '' ? ' onsubmit="return confirm(' . esc_attr((string) json_encode($potvrd)) . ')"' : '') . '>';
    wp_nonce_field('grove_prenos');
    echo '<button class="button' . ($hlavni ? ' button-primary' : '') . '" name="grove_akce" value="' . esc_attr($akce) . '">' . esc_html($text) . '</button></form>';
}

function grove_prenos_stranka() {
    $s = grove_prenos_stav();
    $h = isset($GLOBALS['grove_prenos_hlaska']) ? $GLOBALS['grove_prenos_hlaska'] : null;
    echo '<div class="wrap" style="max-width:820px"><h1>' . esc_html(grove_prenos_t('Přenést web', 'Move a site')) . '</h1>';
    if ($h) {
        echo '<div class="notice notice-' . esc_attr($h[0]) . '"><p>' . esc_html($h[1]) . '</p></div>';
    }
    $bezi = $s && !in_array($s['faze'], array('hotovo', 'vraceno'), true);
    if ($bezi) {
        $v = grove_prenos_verejne($s);
        echo '<h2>' . esc_html($s['info']['home']) . '</h2><progress id="grove-p" max="100" value="' . (int) $v['procent'] . '" style="width:100%;height:18px"></progress><p id="grove-t" role="status">' . esc_html($v['text']) . '</p><p id="grove-e" role="alert" style="color:#b32d2e"></p>';
        echo '<p id="grove-k">' . esc_html(grove_prenos_t('Starý web běží beze změny dál. Okno můžete zavřít, přenos poběží na pozadí, jen pomaleji.', 'The old site keeps running unchanged. You can close this window, the move continues in the background, only slower.')) . '</p><div id="grove-z">';
        grove_prenos_tlacitko('zrusit', grove_prenos_t('Zrušit přenos', 'Cancel the move'));
        echo '</div>';
        $js = array(
            'url' => admin_url('admin-ajax.php'), 'token' => $s['token'], 'prihlaseni' => $s['nova'] . '/wp-login.php',
            'hotovo' => grove_prenos_t('Web je přenesený. Přihlaste se jménem a heslem ze starého webu.', 'The site has been moved. Sign in with the user name and password from the old site.'),
            'odkaz' => grove_prenos_t('Přihlásit se', 'Sign in'), 'znovu' => grove_prenos_t('Zkouším to znovu.', 'Trying again.'),
            'spojeni' => grove_prenos_t('Spojení vypadlo.', 'The connection dropped.'),
        );
        ?>
<script>
(function (c) {
  var el = function (i) { return document.getElementById('grove-' + i); }, chyb = 0;
  function dal(ms) { setTimeout(krok, ms); }
  function chyba(t) { chyb++; el('e').textContent = t + ' ' + c.znovu; dal(Math.min(60000, 3000 * chyb)); }
  function krok() {
    fetch(c.url, { method: 'POST', body: new URLSearchParams({ action: 'grove_prenos_krok', token: c.token }) })
      .then(function (r) { return r.json(); })
      .then(function (d) {
        if (!d.faze) { location.reload(); return; }
        el('p').value = d.procent; el('t').textContent = d.text;
        if (d.faze === 'hotovo' || d.faze === 'vraceno') {
          el('e').textContent = ''; el('k').textContent = ''; el('z').textContent = '';
          if (d.faze === 'hotovo') {
            var a = document.createElement('a');
            a.href = c.prihlaseni; a.className = 'button button-primary'; a.textContent = c.odkaz;
            el('t').textContent = c.hotovo; el('k').appendChild(a);
          }
          return;
        }
        if (d.chyba) { chyba(d.chyba); return; }
        chyb = 0; el('e').textContent = ''; dal(200);
      })
      .catch(function () { chyba(c.spojeni); });
  }
  krok();
})(<?php echo wp_json_encode($js, JSON_HEX_TAG | JSON_HEX_AMP); ?>);
</script>
        <?php
        echo '</div>';
        return;
    }
    if ($s && $s['faze'] === 'vraceno') {
        echo '<div class="notice notice-error"><p>' . esc_html(grove_prenos_verejne($s)['text']) . '</p></div>';
    }
    if ($s && $s['faze'] === 'hotovo') {
        $z = $s['zprava'];
        echo '<h2>' . esc_html(sprintf(grove_prenos_t('Přeneseno z %s', 'Moved from %s'), $s['info']['home'])) . '</h2><ul style="list-style:disc;padding-left:20px">';
        $body = array();
        if ($z['pluginy']) {
            $body[] = grove_prenos_t('Vypnuli jsme pluginy, se kterými web nenaběhl: ', 'We turned off plugins the site could not start with: ') . implode(', ', array_map('dirname', $z['pluginy']));
        }
        if ($s['info']['mu']) {
            $body[] = grove_prenos_t('Nepřenesli jsme pevné pluginy starého hostingu (mu-plugins): ', 'We left out fixed plugins of the old hosting (mu-plugins): ') . implode(', ', $s['info']['mu']);
        }
        if (!empty($s['info']['koren'])) {
            $body[] = grove_prenos_t('Mimo WordPress leží na starém webu ještě: ', 'The old site also has, outside WordPress: ') . implode(', ', $s['info']['koren']) . '. ' . grove_prenos_t('Nepřenesli jsme to.', 'We left it out.');
        }
        if (!empty($s['info']['htaccess'])) {
            $body[] = grove_prenos_t('Starý web má vlastní pravidla v souboru .htaccess, třeba přesměrování. Nepřenesli jsme je, nastavte je pluginem.', 'The old site has its own rules in .htaccess, such as redirects. We left them out, set them up with a plugin.');
        }
        if ($z['php']) {
            $body[] = sprintf(grove_prenos_t('PHP soubory mezi nahranými soubory, které sem nepatří: %d. Nepřenesli jsme je, mohly zůstat po napadení starého webu.', 'PHP files among uploads, where they do not belong: %d. We left them out, they may come from an attack on the old site.'), $z['php']);
        }
        if ($z['chybi']) {
            $body[] = sprintf(grove_prenos_t('Souborů, které starý web nevydal: %d.', 'Files the old site did not hand over: %d.'), $z['chybi']);
        }
        if ($z['radky']) {
            $body[] = sprintf(grove_prenos_t('Řádků databáze, které nešly uložit: %d.', 'Database rows that could not be saved: %d.'), $z['radky']);
        }
        if (!empty($s['info']['jine_tabulky'])) {
            $body[] = sprintf(grove_prenos_t('Tabulky v databázi, které k tomuto webu nepatří: %d. Nepřenesli jsme je.', 'Tables in the database that do not belong to this site: %d. We left them out.'), $s['info']['jine_tabulky']);
        }
        foreach ($body ?: array(grove_prenos_t('Přenesly se všechny soubory i databáze.', 'All files and the database were moved.')) as $b) {
            echo '<li>' . esc_html($b) . '</li>';
        }
        echo '</ul>';
        if (time() - $s['prepnuto'] < GROVE_PRENOS_DNI * DAY_IN_SECONDS) {
            grove_prenos_tlacitko('vratit', grove_prenos_t('Vrátit stav před přenosem', 'Restore the state before the move'), false, grove_prenos_t('Databáze se vrátí do stavu před přenosem. Změny od té doby zmizí.', 'The database returns to the state before the move. Later changes are lost.'));
        }
    }

    echo '<h2>' . esc_html(grove_prenos_t('Vlastní doména', 'Your own domain')) . '</h2><p>' . esc_html(sprintf(grove_prenos_t('Web má adresu %s. Až doménu v Cloudu přidáte a povede sem, přepněte web na ni. Odkazy a obrázky přepíšeme.', 'The site address is %s. Once you add your domain in Cloud and it leads here, switch the site to it. We rewrite the links and images.'), home_url())) . '</p><form method="post">';
    wp_nonce_field('grove_prenos');
    echo '<input type="text" name="domena" class="regular-text" aria-label="' . esc_attr(grove_prenos_t('Doména', 'Domain')) . '" placeholder="www.mojefirma.cz" required> <button class="button" name="grove_akce" value="adresa">' . esc_html(grove_prenos_t('Přepnout web na doménu', 'Switch the site to the domain')) . '</button></form>';
    if (get_option('grove_zkouska')) {
        echo '<p>' . esc_html(grove_prenos_t('Tím skončí i zkušební provoz. Chcete ho ukončit bez změny adresy?', 'This also ends the trial mode. Want to end it without changing the address?')) . '</p>';
        grove_prenos_tlacitko('naostro', grove_prenos_t('Spustit naostro', 'Go live'), false, grove_prenos_t('Běží-li ještě starý web, mohou zákazníci dostat e-maily a platby dvakrát. Pokračovat?', 'If the old site still runs, customers may get e-mails and charges twice. Continue?'));
    }

    $odkaz = wp_nonce_url(admin_url('admin-post.php?action=grove_prenos_plugin'), 'grove_prenos_plugin');
    echo '<h2>' . esc_html($s ? grove_prenos_t('Přenést znovu', 'Move again') : grove_prenos_t('Přenést stávající WordPress', 'Move an existing WordPress')) . '</h2>';
    if ($s && $s['faze'] === 'hotovo') {
        echo '<p>' . esc_html(grove_prenos_t('Soubory se stáhnou jen změněné, databáze se nahradí celá.', 'Only changed files are downloaded, the database is replaced as a whole.')) . '</p>';
    }
    echo '<ol><li><a href="' . esc_url($odkaz) . '">' . esc_html(grove_prenos_t('Stáhněte plugin', 'Download the plugin')) . '</a> ' . esc_html(grove_prenos_t('a na starém webu ho nahrajte v Pluginy → Přidat → Nahrát plugin.', 'and upload it on the old site under Plugins → Add → Upload Plugin.')) . '</li><li>' . esc_html(grove_prenos_t('Na starém webu otevřete Nástroje → Přenos do Vibe Check Cloudu a vytvořte kód.', 'On the old site open Tools → Move to Vibe Check Cloud and create a code.')) . '</li><li>' . esc_html(grove_prenos_t('Kód vložte sem.', 'Paste the code here.')) . '</li></ol><form method="post">';
    wp_nonce_field('grove_prenos');
    echo '<textarea name="kod" rows="4" class="large-text code" required aria-label="' . esc_attr(grove_prenos_t('Kód ze starého webu', 'Code from the old site')) . '"></textarea><p><label><input type="checkbox" name="souhlas" value="1" required> ' . esc_html(grove_prenos_t('Obsah, uživatelé a nastavení tohoto webu se nahradí starým webem.', 'The content, users and settings of this site will be replaced by the old site.')) . '</label></p><button class="button button-primary" name="grove_akce" value="zacit">' . esc_html(grove_prenos_t('Přenést web', 'Move the site')) . '</button></form></div>';
}
