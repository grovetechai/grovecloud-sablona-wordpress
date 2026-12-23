<?php
/**
 * Grove štít: zastaví útok na díru v pluginu dřív, než se plugin vůbec spustí.
 *
 * Běží před každým PHP souborem (auto_prepend_file přes grove-guard.php), tedy
 * i když útočník volá soubor pluginu přímo a WordPress obejde.
 *
 * Redaktoři smějí vkládat skripty i kód, proto se u nich nález jen odloží:
 * jakmile WordPress ověří přihlášení (grove-mu.php), rozhodne se podle účtu.
 * Cookie sama o sobě nic neodemyká, tu si útočník podvrhne.
 *
 * GROVECLOUD_DEFENDER_WAF: block (výchozí) | watch (jen zapíše) | off.
 */

function grove_stit_rezim() {
    $r = strtolower(trim((string) getenv('GROVECLOUD_DEFENDER_WAF')));
    if (in_array($r, array('off', '0', 'false', 'no'), true)) {
        return 'off';
    }
    return $r === 'watch' ? 'watch' : 'block';
}

/** preg_match, který při vyčerpání JIT zásobníku zkusí vzor ještě jednou bez něj. */
function grove_stit_sedi($vzor, $text, &$m = null) {
    $r = preg_match($vzor, $text, $m);
    if ($r === false && preg_last_error() === PREG_JIT_STACKLIMIT_ERROR) {
        ini_set('pcre.jit', '0');
        $r = preg_match($vzor, $text, $m);
        ini_set('pcre.jit', '1');
    }
    return $r === 1;
}

function grove_stit_url($s) {
    return preg_match('/%[0-9a-f]{2}/i', $s) ? rawurldecode(str_replace('+', ' ', $s)) : $s;
}

/** Stejný text ve všech podobách, ve kterých ho může plugin přečíst. */
function grove_stit_podoby($s) {
    $u1 = grove_stit_url($s);
    $u2 = grove_stit_url($u1);
    $out = array();
    foreach (array($s, $u1, $u2, html_entity_decode($u2, ENT_QUOTES | ENT_HTML5, 'UTF-8')) as $x) {
        $x = preg_replace(array('/[^\S\n]+/', '/ ?\n\s*/', '/([()])\1+/'), array(' ', "\n", '$1'), $x);
        $out[$x] = true;
        if (strpos($x, '/*') !== false) {
            // Obsah /*!50000 … */ databáze provede, není to poznámka.
            $x = preg_replace('~/\*M?!\d*([^*]{0,200})\*/~i', ' $1 ', $x);
            $out[preg_replace(array('~/\*[^*]{0,200}\*/~', '/ {2,}/'), ' ', $x)] = true;
        }
    }
    return array_map('strval', array_keys($out));
}

final class Grove_Stit {
    const MAX = 2048;
    private $p;
    private $znaku = 0;
    private $hodnot = 0;
    /** @var array|null kategorie, pravidlo, kde, výřez */
    public $nalez = null;

    public function __construct() {
        $this->p = require __DIR__ . '/grove-stit-pravidla.php';
    }

    private function nalez($kategorie, $pravidlo, $kde, $vyrez) {
        $this->nalez = array('kategorie' => $kategorie, 'pravidlo' => $pravidlo, 'kde' => $kde, 'vyrez' => substr(trim($vyrez), 0, 80));
        return true;
    }

    private function misto(array $klice) {
        $posledni = '';
        foreach ($klice as $k) {
            // Formulářové pluginy číslují pole, takže podle jména se zpráva od zákazníka nepozná.
            if (preg_match('/^(?:wpforms|form_fields|formdata|input_\d+|ff[-_].*|nf[-_]field.*|item_meta)$/i', $k)) {
                return 'text';
            }
            if (!preg_match('/^\d*$/', $k)) {
                $posledni = $k;
            }
        }
        $k = str_replace('-', '_', $posledni);
        if ($k === 'pwd' || preg_match($this->p['tajne'], $k)) {
            return 'tajne';
        }
        if (preg_match($this->p['text'], $k) || preg_match('/^(?:content|contents|body|html|data|value|values|messages|prompts?|code|source|snippet)$|(?:html|css|text|content)$/i', $k)) {
            return 'text';
        }
        return 'pole';
    }

    /** Útoky typické pro WordPress. Platí v každém poli, i v cookie. */
    private function wordpress($s, $kde, $jen_cookie) {
        foreach (array($s, rawurldecode($s)) as $x) {
            // Podvržený objekt pro unserialize(), i zabalený v base64.
            $b = preg_match('~^(?:Tz|Qz|YT)[A-Za-z0-9+/]{12,}={0,2}$~', $x) ? (string) base64_decode($x) : '';
            foreach (array($x, $b) as $y) {
                if ($y !== '' && preg_match('/(?:^|[;{}])[OC]:\+?\d{1,4}:"[\\\\\w]{1,200}":\d{1,6}:\{/', $y)) {
                    return $this->nalez('command_injection', 'wp_object_injection', $kde, '');
                }
            }
            if (preg_match('~^\s*(?:php|phar|expect|zip|glob|compress\.\w+)://~i', $x) || preg_match('~^\s*data:(?://)?text/(?:plain|x-php)[;,].*(?:<\?|PD9)~is', $x)) {
                return $this->nalez('path_traversal', 'wp_file_inclusion', $kde, $x);
            }
            if ($jen_cookie) {
                continue;
            }
            // Heslo databáze není v souboru, ale v proměnných běžícího procesu.
            if (preg_match('~^\s*(?:file:/*)?/proc/(?:self|thread-self|\d+)/~i', $x)) {
                return $this->nalez('path_traversal', 'wp_config_read', $kde, $x);
            }
            if (preg_match('~(?:\.\.[\\\\/]|^\s*(?:file:/*)?/|^\s*)(?:[\w.-]+[\\\\/])*wp-config\.php\s*(?:\x00.*)?$~i', $x)) {
                return $this->nalez('path_traversal', 'wp_config_read', $kde, $x);
            }
            if (preg_match('/\b(?:eval|assert)\s*\(\s*(?:@?\s*(?:base64_decode|gzinflate|gzuncompress|str_rot13)\s*\(|\$_(?:GET|POST|REQUEST|COOKIE|SERVER)\b)/i', $x)) {
                return $this->nalez('command_injection', 'wp_php_code', $kde, $x);
            }
        }
        return false;
    }

    private function hodnota($s, $kde, $misto, array $klice) {
        if ($this->nalez || ++$this->hodnot > 20000 || ($this->znaku += strlen($s)) > 1000000) {
            return true;
        }
        // Heslo se jen porovná s otiskem. Kdo má v hesle uvozovku a #, jinak by se nikdy nepřihlásil.
        if (count($klice) === 1 && in_array($klice[0], array('pwd', 'pass1', 'pass2', 'account_password', 'password_1', 'password_2', 'password_current'), true)
            && preg_match('~^/(?:wp-login|index)\.php$~', isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '')) {
            return false;
        }
        $t = trim($s);
        $cesta = implode('.', $klice);
        if (strcasecmp($t, 'administrator') === 0 && preg_match('/role|capabilit|option|meta/i', $cesta)
            || in_array($t, array('users_can_register', 'default_role'), true)) {
            return $this->nalez('command_injection', 'wp_privilege_escalation', $kde, $t);
        }
        if (strlen($s) < 3) {
            return false;
        }
        if ($this->wordpress($s, $kde, false)) {
            return true;
        }
        if ($misto === 'pole' && stripos($s, '<?php') !== false) {
            return $this->nalez('command_injection', 'wp_php_code', $kde, $s);
        }
        if (!preg_match($this->p['podezrele'], $s)) {
            return false;
        }
        // Celá data formuláře v jednom poli jako JSON (Ninja Forms, vlastní AJAX).
        if (($t[0] === '{' || $t[0] === '[') && is_array($json = json_decode($t, true, 64))) {
            return $this->projdi($json, $kde, $klice);
        }
        $casti = array($s);
        if (strlen($s) > 2 * self::MAX) {
            $casti = array(substr($s, 0, self::MAX) . "\n" . substr($s, -self::MAX));
            for ($od = self::MAX / 2; $od < strlen($s) - self::MAX; $od += 3 * self::MAX) {
                $casti[] = "\x02 " . substr($s, $od, 4 * self::MAX) . " \x02";
            }
        }
        foreach ($casti as $cast) {
            if ($this->jiste($cast, $kde, $misto)) {
                return true;
            }
        }
        return false;
    }

    private function jiste($s, $kde, $misto) {
        foreach (grove_stit_podoby($s) as $x) {
            // Slepé dotazování po písmenech (sqlmap): AND ASCII(SUBSTRING((SELECT user_pass FROM wp_users …
            if ($misto === 'pole' && grove_stit_sedi('/\bselect\b.{1,300}?\bfrom[\s`(]{1,10}(?:\w+`?\.`?)?\w{1,60}_(?:users|usermeta|options)\b/is', $x, $m)) {
                return $this->nalez('sql_injection', 'wp_sqli_tabulka', $kde, $m[0]);
            }
            foreach ($this->p['jiste'] as $pravidlo) {
                list($kategorie, $vzor, $v_textu) = $pravidlo;
                if ($misto === 'text' && $kategorie !== 'xss' || $misto === 'hlavicka' && $kategorie !== 'xss' && $kategorie !== 'sql_injection') {
                    continue;
                }
                if (grove_stit_sedi($misto === 'text' && $v_textu ? $v_textu : $vzor, $x, $m)) {
                    $jmena = array('sql_injection' => 'sqli_auto', 'xss' => 'xss_auto', 'command_injection' => 'cmdi_auto', 'path_traversal' => 'path_traversal_auto', 'ssrf' => 'ssrf_auto');
                    return $this->nalez($kategorie, $jmena[$kategorie], $kde, $misto === 'tajne' ? '' : $m[0]);
                }
            }
        }
        return false;
    }

    /** Projde pole i JSON bez rekurze, ať hluboké zanoření nic neschová ani neshodí. */
    public function projdi($data, $kde, array $predci = array()) {
        $cekaji = array(array($data, $predci));
        while ($cekaji && !$this->nalez) {
            list($v, $klice) = array_pop($cekaji);
            if (is_array($v)) {
                foreach ($v as $k => $h) {
                    $k = (string) $k;
                    // Samotné `capabilities` posílá i Stripe, PayPal a připojení AI přes MCP, tam rozhodne až jméno práva.
                    if (preg_match('/^(?:\w+_capabilities|(?:\w+_)?user_level)$/i', $k)
                        || preg_match('/^(?:administrator|manage_options|(?:edit|create|promote|delete)_users|(?:install|activate|edit|update)_plugins|edit_files|unfiltered_(?:html|upload))$/', $k) && preg_grep('/role|capabilit/i', $klice)) {
                        return $this->nalez('command_injection', 'wp_privilege_escalation', $kde, $k);
                    }
                    if (strlen($k) > 2 && !preg_match('/^[\w.-]+$/', $k) && $this->hodnota($k, $kde . '.<klíč>', 'pole', array())) {
                        return true;
                    }
                    $dal = $klice;
                    $dal[] = $k;
                    $cekaji[] = array($h, array_slice($dal, -20));
                }
            } elseif (is_string($v)) {
                $jmeno = $klice ? '.' . substr(implode('.', $klice), 0, 60) : '';
                if ($this->hodnota($v, $kde . $jmeno, $this->misto($klice), $klice)) {
                    return true;
                }
            }
        }
        return $this->nalez !== null;
    }

    private function soubory(array $files) {
        foreach ($files as $f) {
            $jmena = isset($f['name']) ? (array) $f['name'] : array();
            array_walk_recursive($jmena, function ($n) use (&$zle) {
                if (preg_match('/\.(?:php\d?|phtml|phar|pht|phps|cgi|pl|py|sh|shtml|htaccess|user\.ini)(?:[.\s\x00:;%].*)?$/i', (string) $n)) {
                    $zle = (string) $n;
                }
            });
            if (isset($zle)) {
                return $this->nalez('command_injection', 'wp_upload_php', 'soubor', $zle);
            }
            $cesty = isset($f['tmp_name']) ? (array) $f['tmp_name'] : array();
            array_walk_recursive($cesty, function ($c) use (&$kod) {
                if (is_string($c) && $c !== '' && is_uploaded_file($c) && stripos((string) file_get_contents($c, false, null, 0, 2000000), '<?php') !== false) {
                    $kod = true;
                }
            });
            if (isset($kod)) {
                return $this->nalez('command_injection', 'wp_upload_php', 'soubor', 'PHP kód uvnitř souboru');
            }
        }
        return false;
    }

    public function pozadavek() {
        $cesta = (string) strtok(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', '?');
        if (preg_match($this->p['podezrele'], $cesta) || strpos($cesta, '%') !== false) {
            // V cestě jen skript a únik ze složky.
            if ($this->jiste($cesta, 'path', 'pole') && !in_array($this->nalez['kategorie'], array('xss', 'path_traversal'), true)) {
                $this->nalez = null;
            }
        }
        if ($this->nalez || $this->projdi($_GET, 'query') || $this->projdi($_POST, 'body') || $this->soubory($_FILES)) {
            return $this->nalez;
        }
        $typ = isset($_SERVER['CONTENT_TYPE']) ? strtolower((string) $_SERVER['CONTENT_TYPE']) : '';
        $metoda = isset($_SERVER['REQUEST_METHOD']) ? $_SERVER['REQUEST_METHOD'] : 'GET';
        if (!in_array($metoda, array('GET', 'HEAD'), true) && !$_POST && !$_FILES && strpos($typ, 'multipart/') !== 0) {
            $telo = (string) file_get_contents('php://input', false, null, 0, 2000000);
            if ($telo !== '') {
                $json = json_decode($telo, true);
                if (!is_array($json) && strpos($typ, 'form-urlencoded') !== false) {
                    parse_str($telo, $json); // PUT a DELETE do $_POST nepatří
                }
                if ($this->projdi(is_array($json) ? $json : array('body' => $telo), 'body')) {
                    return $this->nalez;
                }
            }
        }
        foreach ($_COOKIE as $k => $v) {
            $v = is_string($v) ? $v : (string) json_encode($v);
            if ($this->wordpress($v, 'cookie.' . substr((string) $k, 0, 40), true)) {
                return $this->nalez;
            }
        }
        foreach (array('HTTP_USER_AGENT', 'HTTP_REFERER', 'HTTP_X_FORWARDED_FOR', 'HTTP_CLIENT_IP', 'HTTP_X_REAL_IP') as $h) {
            if (!empty($_SERVER[$h]) && preg_match($this->p['podezrele'], $_SERVER[$h]) && $this->jiste(substr($_SERVER[$h], 0, 4096), $h, 'hlavicka')) {
                return $this->nalez;
            }
        }
        return null;
    }
}

function grove_stit_soubor() {
    return sys_get_temp_dir() . '/grove-stit.json';
}

/** Zapíše zásah. Odešle ho až mu-plugin z wp-cronu, ať útok nezdržuje web. */
function grove_stit_zapis(array $n, $zastaveno) {
    $f = @fopen(grove_stit_soubor(), 'c+');
    if (!$f) {
        return;
    }
    flock($f, LOCK_EX);
    $d = json_decode((string) stream_get_contents($f), true);
    $d = is_array($d) ? $d : array('stop' => 0, 'videno' => 0, 'udalosti' => array());
    $d[$zastaveno ? 'stop' : 'videno']++;
    if (count($d['udalosti']) < 100) {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '';
        $d['udalosti'][] = array(
            'layer' => 'web', 'category' => $n['kategorie'], 'severity' => $n['kategorie'] === 'xss' || $n['kategorie'] === 'path_traversal' ? 'high' : 'critical',
            'action' => $zastaveno ? 'block' : 'warn', 'rule' => $n['pravidlo'],
            'ip' => substr($ip, 0, 45), 'ipHash' => substr(hash('sha256', getenv('GROVECLOUD_APP_SLUG') . '|' . $ip), 0, 32),
            'pathOrModel' => mb_strcut((string) strtok((string) $_SERVER['REQUEST_URI'], '?'), 0, 200, 'UTF-8'),
            'excerpt' => mb_strcut($n['kde'] . ($n['vyrez'] !== '' ? ': ' . $n['vyrez'] : ''), 0, 200, 'UTF-8'),
            'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'),
        );
    }
    rewind($f);
    ftruncate($f, 0);
    fwrite($f, (string) json_encode($d, JSON_INVALID_UTF8_SUBSTITUTE));
    fclose($f);
}

function grove_stit_rozhodni(array $n) {
    $blokuj = grove_stit_rezim() === 'block';
    grove_stit_zapis($n, $blokuj);
    if (!$blokuj) {
        return;
    }
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    $cs = preg_match('/^\s*(?:cs|sk)/i', isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '');
    $nadpis = $cs ? 'Požadavek jsme zastavili' : 'Request blocked';
    $text = $cs ? 'Vypadal jako útok na tento web. Pokud jste jen vyplňovali formulář, zkuste text napsat bez kódu a zvláštních znaků.'
        : 'It looked like an attack on this website. If you were just filling in a form, try again without code or special characters.';
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . $nadpis . '</title><body style="font:16px/1.5 sans-serif;max-width:32rem;margin:15vh auto;padding:0 1rem"><h1 style="font-size:1.5rem">' . $nadpis . '</h1><p>' . $text . '</p>';
    exit;
}

(function () {
    if (PHP_SAPI === 'cli' || grove_stit_rezim() === 'off') {
        return;
    }
    $n = (new Grove_Stit())->pozadavek();
    if (!$n) {
        return;
    }
    // Přihlášení ověří WordPress. Soubor pluginu volaný přímo ho ověřit nemusí, tam se nečeká.
    $skript = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
    $z_ciziho_webu = isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] === 'cross-site';
    $prihlaseny = !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['PHP_AUTH_USER']) || isset($_GET['consumer_key'], $_GET['consumer_secret'])
        || preg_grep('/^wordpress_logged_in_/', array_map('strval', array_keys($_COOKIE)));
    if ($prihlaseny && !$z_ciziho_webu && strpos($skript, '/wp-content/') !== 0) {
        $GLOBALS['grove_stit_ceka'] = $n;
        return;
    }
    grove_stit_rozhodni($n);
})();
