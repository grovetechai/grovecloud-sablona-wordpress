<?php
/**
 * Grove štít pro PHP: zastaví útok na web dřív, než se aplikace vůbec spustí.
 *
 * Jeden zdroj pro tři místa: balíček pro libovolné PHP, plugin do WordPressu
 * a WordPress v Grove Cloudu. Tam soubor kopíruje scripts/gen-wp-stit.ts, takže
 * se upravuje jen v packages/defender-php/src. Vzory jsou z waf-auto.ts.
 *
 * Profil „wordpress": redaktoři smějí vkládat skripty i kód, proto se u nich
 * nález jen odloží, a jakmile WordPress ověří přihlášení, rozhodne se podle
 * účtu. Cookie sama o sobě nic neodemyká, tu si útočník podvrhne.
 *
 * Profil „obecny": aplikaci neznáme, blokuje se jen to, co v daném místě nemá
 * poctivý důvod být (stejně jako waf-auto.ts). Zbytek se jen zapíše.
 *
 * Chyba uvnitř štítu nesmí nikomu shodit web: požadavek jde dál.
 */

/** Takhle se verze hlásí do dashboardu. Předpona ji odliší od Node balíčku. */
const GROVE_STIT_VERZE = 'php-0.1.0';

/** Volby od toho, kdo štít zapíná: profil, rezim, slozka, klic, cesty. */
function grove_stit_volba($klic, $vychozi = null) {
    return isset($GLOBALS['grove_stit_volby'][$klic]) ? $GLOBALS['grove_stit_volby'][$klic] : $vychozi;
}

/** Hodnota GROVECLOUD_DEFENDER_WAF. Prázdná nebo neznámá = výchozí režim místa, kde štít běží. */
function grove_stit_rezim($hodnota = null, $vychozi = null) {
    $r = strtolower(trim((string) ($hodnota === null ? grove_stit_volba('rezim', getenv('GROVECLOUD_DEFENDER_WAF')) : $hodnota)));
    if (in_array($r, array('off', '0', 'false', 'no'), true)) {
        return 'off';
    }
    if (in_array($r, array('block', 'blok', '1', 'true', 'on', 'yes'), true)) {
        return 'block';
    }
    return $r === 'watch' ? 'watch' : ($vychozi === null ? grove_stit_volba('vychozi', 'watch') : $vychozi);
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

/** Oříznutí na bajty bez rozseknutého znaku. mbstring v cizím PHP být nemusí. */
function grove_stit_orez($s, $max) {
    if (strlen($s) <= $max) {
        return $s;
    }
    return function_exists('mb_strcut') ? mb_strcut($s, 0, $max, 'UTF-8') : (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/', '', substr($s, 0, $max));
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
            $x = preg_replace('~/\*M?!\d*(.{0,200}?)\*/~is', ' $1 ', $x);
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
    /** @var array|null kategorie, pravidlo, kde, výřez. Jistý nález: smí se zastavit. */
    public $nalez = null;
    /** @var array|null totéž, ale jen k zapsání (profil „obecny") */
    public $nejisty = null;
    private $obecny;
    private $volna = false;

    public function __construct() {
        $this->p = require __DIR__ . '/grove-stit-pravidla.php';
        $this->obecny = grove_stit_volba('profil') === 'obecny';
    }

    private function zapisNejisty($kategorie, $pravidlo, $kde) {
        // Bez výřezu: nejistý nález může být obyčejná zpráva člověka.
        if (!$this->nejisty) {
            $this->nejisty = array('kategorie' => $kategorie, 'pravidlo' => $pravidlo, 'kde' => $kde, 'vyrez' => '');
        }
        return false;
    }

    private function nalez($kategorie, $pravidlo, $kde, $vyrez) {
        if ($this->obecny && strpos($pravidlo, 'wp_') === 0) {
            // Zvyky WordPressu v cizí aplikaci neplatí, proto se jen zapíšou.
            return $this->zapisNejisty($kategorie, 'php_' . substr($pravidlo, 3), $kde);
        }
        $this->nalez = array('kategorie' => $kategorie, 'pravidlo' => $pravidlo, 'kde' => $kde, 'vyrez' => substr(trim($vyrez), 0, 80));
        return true;
    }

    /**
     * Adresa, na které je kód běžný obsah (chat, administrace, webhook). Útočník si ji
     * nesmí vymyslet: PHP pustí i `/produkt.php/chat` a `/chat/../produkt.php`.
     */
    private function volnaCesta($cesta) {
        $skript = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
        $cesta = grove_stit_cesta($cesta);
        if ($skript !== '' && strpos($cesta, $skript . '/') === 0) {
            $cesta = $skript;
        }
        return preg_match($this->p['cesta_volna'], $cesta) === 1;
    }

    private function mistoObecne(array $klice, $kde) {
        if ($this->volna) {
            return 'kod';
        }
        $v_adrese = $kde === 'query';
        $misto = 'pole';
        foreach ($klice as $k) {
            if (preg_match($this->p[$v_adrese ? 'kod_adresa' : 'kod'], $k) || !$v_adrese && preg_match($this->p['kod_slozene'], $k)) {
                return 'kod';
            }
            if (preg_match($this->p['tajne'], $k)) {
                $misto = 'tajne';
            } elseif ($misto === 'pole' && preg_match($this->p['text'], $k)) {
                $misto = 'text';
            }
        }
        return $misto;
    }

    private function misto(array $klice, $kde = 'body') {
        if ($this->obecny) {
            return $this->mistoObecne($klice, $kde);
        }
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
        if (!$this->obecny && count($klice) === 1 && in_array($klice[0], array('pwd', 'pass1', 'pass2', 'account_password', 'password_1', 'password_2', 'password_current'), true)
            && preg_match('~^/(?:wp-login|index)\.php$~', isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '')) {
            return false;
        }
        $t = trim($s);
        $cesta = implode('.', $klice);
        if (!$this->obecny && strcasecmp($t, 'administrator') === 0 && preg_match('/role|capabilit|option|meta/i', $cesta)
            || !$this->obecny && in_array($t, array('users_can_register', 'default_role'), true)) {
            return $this->nalez('command_injection', 'wp_privilege_escalation', $kde, $t);
        }
        if (strlen($s) < 3) {
            return false;
        }
        if ($this->wordpress($s, $kde, false)) {
            return true;
        }
        if ($misto === 'pole' && stripos($s, '<?php') !== false && !$this->obecny) {
            return $this->nalez('command_injection', 'wp_php_code', $kde, $s);
        }
        if (!preg_match($this->p['podezrele'], $s)) {
            return false;
        }
        // Celá data formuláře v jednom poli jako JSON (Ninja Forms, vlastní AJAX).
        if (!$this->obecny && $t !== '' && ($t[0] === '{' || $t[0] === '[') && is_array($json = json_decode($t, true, 64))) {
            return $this->projdi($json, $kde, $klice);
        }
        if ($misto === 'kod') {
            return $this->nejiste($s, $kde);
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
        return $this->obecny && $misto !== 'tajne' && $misto !== 'hlavicka' ? $this->nejiste($s, $kde) : false;
    }

    /** Podezřelé, ale poctivý důvod to mít může: jen zapsat. */
    private function nejiste($s, $kde) {
        if ($this->nejisty) {
            return false;
        }
        $v = strlen($s) > 2 * self::MAX ? substr($s, 0, self::MAX) . "\n" . substr($s, -self::MAX) : $s;
        $u1 = grove_stit_url($v);
        $u2 = grove_stit_url($u1);
        foreach (array_unique(array($v, $u1, $u2, html_entity_decode($u1, ENT_QUOTES | ENT_HTML5, 'UTF-8'))) as $x) {
            foreach ($this->p['nejiste'] as $pravidlo) {
                if (grove_stit_sedi($pravidlo[2], $x)) {
                    return $this->zapisNejisty($pravidlo[0], $pravidlo[1], $kde);
                }
            }
        }
        return false;
    }

    private function jiste($s, $kde, $misto) {
        foreach (grove_stit_podoby($s) as $x) {
            // Slepé dotazování po písmenech (sqlmap): AND ASCII(SUBSTRING((SELECT user_pass FROM wp_users …
            if (!$this->obecny && $misto === 'pole' && grove_stit_sedi('/\bselect\b.{1,300}?\bfrom[\s`(]{1,10}(?:\w+`?\.`?)?\w{1,60}_(?:users|usermeta|options)\b/is', $x, $m)) {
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
                    if (!$this->obecny && (preg_match('/^(?:\w+_capabilities|(?:\w+_)?user_level)$/i', $k)
                        || preg_match('/^(?:administrator|manage_options|(?:edit|create|promote|delete)_users|(?:install|activate|edit|update)_plugins|edit_files|unfiltered_(?:html|upload))$/', $k) && preg_grep('/role|capabilit/i', $klice))) {
                        return $this->nalez('command_injection', 'wp_privilege_escalation', $kde, $k);
                    }
                    if (strlen($k) > 2 && !preg_match('/^[\w.-]+$/', $k) && $this->hodnota($k, $kde . '.<klíč>', $this->volna ? 'kod' : 'pole', array())) {
                        return true;
                    }
                    $dal = $klice;
                    $dal[] = $k;
                    $cekaji[] = array($h, array_slice($dal, -20));
                }
            } elseif (is_string($v)) {
                $jmeno = $klice ? '.' . substr(implode('.', $klice), 0, 60) : '';
                if ($this->hodnota($v, $kde . $jmeno, $this->misto($klice, $kde), $klice)) {
                    return true;
                }
            }
        }
        return $this->nalez !== null;
    }

    private function soubory(array $files) {
        foreach ($files as $f) {
            $jmena = isset($f['name']) ? (array) $f['name'] : array();
            if ($this->obecny) {
                // Obsah souboru se nečte, jen jeho jméno. PHP z něj cestu usekne, celou ji nese full_path (8.1+).
                $cele = array($jmena, isset($f['full_path']) ? (array) $f['full_path'] : array());
                array_walk_recursive($cele, function ($n) {
                    $n = (string) $n;
                    if (!$this->nalez && !$this->hodnota($n, 'body.<soubor>', 'pole', array()) && preg_match('/\.(?:php\d?|phtml|phar|pht|htaccess|user\.ini)$/i', $n)) {
                        $this->nalez('command_injection', 'wp_upload_php', 'soubor', '');
                    }
                });
                if ($this->nalez) {
                    return true;
                }
                continue;
            }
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

    /** /.env, /.git a spol. Skript, který aplikace opravdu má (třeba info.php), se jen zapíše. */
    private function citlivaCesta($cesta) {
        $kanon = grove_stit_cesta($cesta);
        if (!preg_match($this->p['citlive'], $cesta) && !preg_match($this->p['citlive'], $kanon) && !preg_match($this->p['citlive'], $kanon . '/')) {
            return false;
        }
        if (isset($_SERVER['SCRIPT_NAME']) && $_SERVER['SCRIPT_NAME'] === $kanon) {
            return $this->zapisNejisty('sensitive_path', 'sensitive_path', 'path');
        }
        return $this->nalez('sensitive_path', 'sensitive_path', 'path', $cesta);
    }

    public function pozadavek() {
        $cesta = (string) strtok(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', '?');
        if (grove_stit_volba('cesty') && $this->citlivaCesta($cesta)) {
            return $this->nalez;
        }
        $this->volna = $this->obecny && $this->volnaCesta($cesta);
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
                if (!$this->obecny) {
                    return $this->nalez;
                }
                // Hlavičky Node vrstva neposuzuje, tady se aspoň zapíšou.
                $this->zapisNejisty($this->nalez['kategorie'], $this->nalez['pravidlo'], $h);
                $this->nalez = null;
            }
        }
        return null;
    }
}

/** Podoba cesty, ve které ji uvidí server souborů (stejně jako cesta.ts). */
function grove_stit_cesta($cesta) {
    for ($i = 0; $i < 2 && preg_match('/%[0-9a-f]{2}/i', $cesta); $i++) {
        $cesta = rawurldecode($cesta);
    }
    $casti = array();
    foreach (explode('/', str_replace(array('\\', "\0"), array('/', ''), $cesta)) as $c) {
        $c = (string) strstr($c . ';', ';', true);
        if ($c === '..') {
            array_pop($casti);
        } elseif ($c !== '' && $c !== '.') {
            $casti[] = $c;
        }
    }
    return '/' . implode('/', $casti);
}

function grove_stit_v_siti($ip, array $site) {
    $b = @inet_pton($ip);
    foreach ($site as $s) {
        list($adresa, $bitu) = explode('/', $s);
        $a = inet_pton($adresa);
        if ($b === false || strlen($a) !== strlen($b)) {
            continue;
        }
        $bajtu = intdiv((int) $bitu, 8);
        $zbytek = (int) $bitu % 8;
        if (strncmp($a, $b, $bajtu) === 0 && ($zbytek === 0 || (ord($a[$bajtu]) ^ ord($b[$bajtu])) >> (8 - $zbytek) === 0)) {
            return true;
        }
    }
    return false;
}

/**
 * Skutečná adresa návštěvníka (stejná pravidla jako client-ip.ts): hlavičkám věříme jen od
 * proxy v soukromé síti nebo od Cloudflare a čteme je zprava, vlevo si útočník napíše co chce.
 * Vrací null, když proxy klienta neprozradí.
 */
function grove_stit_ip() {
    static $cf = null;
    if ($cf === null) {
        $p = require __DIR__ . '/grove-stit-pravidla.php';
        $cf = $p['cloudflare'];
    }
    $soukroma = array('10.0.0.0/8', '127.0.0.0/8', '192.168.0.0/16', '172.16.0.0/12', '169.254.0.0/16', '100.64.0.0/10', '0.0.0.0/8', '::1/128', '::/128', 'fe80::/10', 'fc00::/7');
    $cista = function ($x) {
        $x = preg_replace('/^::ffff:(?=\d+\.)/i', '', trim((string) $x));
        if (preg_match('/^(\d+\.\d+\.\d+\.\d+):\d+$/', $x, $m) || preg_match('/^\[([0-9a-f:]+)\](?::\d+)?$/i', $x, $m)) {
            $x = $m[1];
        }
        return filter_var($x, FILTER_VALIDATE_IP) ? strtolower($x) : null;
    };
    $primo = $cista(isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : '');
    $pres_cf = $primo && grove_stit_v_siti($primo, $cf);
    if ($primo && !$pres_cf && !grove_stit_v_siti($primo, $soukroma)) {
        return $primo;
    }
    foreach (array_reverse(array_slice(explode(',', isset($_SERVER['HTTP_X_FORWARDED_FOR']) ? (string) $_SERVER['HTTP_X_FORWARDED_FOR'] : ''), -20)) as $x) {
        $ip = $cista($x);
        if ($ip && grove_stit_v_siti($ip, $cf)) {
            $pres_cf = true;
        } elseif ($ip && !grove_stit_v_siti($ip, $soukroma)) {
            return $ip;
        }
    }
    $ip = $pres_cf && isset($_SERVER['HTTP_CF_CONNECTING_IP']) ? $cista($_SERVER['HTTP_CF_CONNECTING_IP']) : null;
    return $ip && !grove_stit_v_siti($ip, $soukroma) && !grove_stit_v_siti($ip, $cf) ? $ip : null;
}

// ── Zápis zásahů ─────────────────────────────────────────────────────────
// PHP nemá proces na pozadí: zásah se zapíše do souboru a odešle se později
// (grove-telemetrie.php, v Cloudu mu-plugin z wp-cronu), ať útok nezdržuje web.

function grove_stit_soubor() {
    return grove_stit_volba('slozka', sys_get_temp_dir()) . '/grove-stit.json';
}

/** Otevře soubor, pod zámkem ho předá $zmen a uloží, co vrátí (null = nechat být). */
function grove_stit_uprav($soubor, $zmen) {
    if (grove_stit_volba('slozka') === '') {
        return null; // není kam psát
    }
    // Odkaz na cizí soubor by ve sdíleném /tmp mohl nastražit soused.
    $f = is_link($soubor) ? false : @fopen($soubor, 'c+');
    if (!$f) {
        return null;
    }
    flock($f, LOCK_EX);
    $d = json_decode((string) stream_get_contents($f), true);
    $d = is_array($d) ? $d : array();
    $nove = $zmen($d);
    if ($nove !== null) {
        rewind($f);
        ftruncate($f, 0);
        fwrite($f, $nove ? (string) json_encode($nove, JSON_INVALID_UTF8_SUBSTITUTE) : '');
    }
    fclose($f);
    return $d;
}

/** Přidá zásahy k tomu, co čeká na odeslání. Strop drží soubor malý i při náporu. */
function grove_stit_pridej(array $udalosti, $stop, $videno) {
    grove_stit_uprav(grove_stit_soubor(), function ($d) use ($udalosti, $stop, $videno) {
        $d += array('stop' => 0, 'videno' => 0, 'udalosti' => array());
        $d['stop'] += $stop;
        $d['videno'] += $videno;
        $d['udalosti'] = array_slice(array_merge($d['udalosti'], $udalosti), 0, 100);
        return $d;
    });
}

/** Vezme všechno, co čeká, a soubor vyprázdní. */
function grove_stit_vyber() {
    $d = is_file(grove_stit_soubor()) && filesize(grove_stit_soubor()) ? grove_stit_uprav(grove_stit_soubor(), function () { return array(); }) : null;
    return $d ? $d + array('stop' => 0, 'videno' => 0, 'udalosti' => array()) : null;
}

function grove_stit_udalost($kategorie, $pravidlo, $zavaznost, $zastaveno, $vyrez, array $metadata) {
    $ip = grove_stit_ip();
    $adresa = $ip !== null ? $ip : (isset($_SERVER['REMOTE_ADDR']) ? (string) $_SERVER['REMOTE_ADDR'] : '');
    return array(
        'layer' => 'web', 'category' => $kategorie, 'severity' => $zavaznost,
        'action' => $zastaveno ? 'block' : 'warn', 'rule' => $pravidlo,
        'ip' => substr($adresa, 0, 45), 'ipHash' => substr(hash('sha256', grove_stit_volba('klic', (string) getenv('GROVETECH_DEFENDER_KEY')) . '|' . $adresa), 0, 32),
        'pathOrModel' => grove_stit_orez((string) strtok(isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '/', '?'), 200),
        'excerpt' => grove_stit_orez($vyrez, 200), 'metadata' => $metadata,
        'occurredAt' => gmdate('Y-m-d\TH:i:s\Z'),
    );
}

/** Zapíše nález štítu. Názvy pravidel jako u Node (`waf_…`), ať je dashboard a upozornění poznají. */
function grove_stit_zapis(array $n, $zastaveno, $jiste = true) {
    // Jen sledované je nejvýš střední: o každém robotovi nesmí chodit e-mail o vážném útoku.
    $zavaznost = !$zastaveno ? 'medium' : (in_array($n['kategorie'], array('xss', 'path_traversal', 'sensitive_path'), true) ? 'high' : 'critical');
    $pravidlo = $n['kategorie'] === 'sensitive_path' ? 'sensitive_path' : 'waf_' . $n['pravidlo'];
    grove_stit_pridej(array(grove_stit_udalost($n['kategorie'], $pravidlo, $zavaznost, $zastaveno, $n['kde'] . ($n['vyrez'] !== '' ? ': ' . $n['vyrez'] : ''),
        array('stit' => 'php', 'jiste' => $jiste, 'rezim' => $zastaveno ? 'blok' : 'sledovani'))), $zastaveno ? 1 : 0, $zastaveno ? 0 : 1);
}

function grove_stit_rozhodni(array $n) {
    $blokuj = grove_stit_rezim() === 'block';
    grove_stit_zapis($n, $blokuj);
    if (!$blokuj) {
        return;
    }
    http_response_code($n['kategorie'] === 'sensitive_path' ? 404 : 403);
    header('Cache-Control: no-store');
    if ($n['kategorie'] === 'sensitive_path') {
        header('Content-Type: text/plain; charset=utf-8');
        echo 'Not Found';
        exit;
    }
    foreach (array('HTTP_ACCEPT', 'CONTENT_TYPE') as $h) {
        if (isset($_SERVER[$h]) && preg_match('~^\s*application/(?:[\w.+-]*\+)?json~i', (string) $_SERVER[$h])) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(array('error' => 'blocked_by_defender', 'rule' => 'waf_' . $n['pravidlo']));
            exit;
        }
    }
    header('Content-Type: text/html; charset=utf-8');
    $cs = preg_match('/^\s*(?:cs|sk)/i', isset($_SERVER['HTTP_ACCEPT_LANGUAGE']) ? (string) $_SERVER['HTTP_ACCEPT_LANGUAGE'] : '');
    $nadpis = $cs ? 'Požadavek jsme zastavili' : 'Request blocked';
    $text = $cs ? 'Vypadal jako útok na tento web. Pokud jste jen vyplňovali formulář, zkuste text napsat bez kódu a zvláštních znaků.'
        : 'It looked like an attack on this website. If you were just filling in a form, try again without code or special characters.';
    echo '<!doctype html><meta charset="utf-8"><meta name="viewport" content="width=device-width"><title>' . $nadpis . '</title><body style="font:16px/1.5 sans-serif;max-width:32rem;margin:15vh auto;padding:0 1rem"><h1 style="font-size:1.5rem">' . $nadpis . '</h1><p>' . $text . '</p>';
    exit;
}

/**
 * WordPress už umí ověřit přihlášení: kdo smí psát příspěvky, smí vkládat i kód.
 * Všichni ostatní skončí stejně jako nepřihlášení. Volá se z háčku plugins_loaded.
 */
function grove_stit_over() {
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
}

/** Zapne štít pro tenhle požadavek. */
function grove_stit_spust(array $volby) {
    $GLOBALS['grove_stit_volby'] = $volby;
    if (PHP_SAPI === 'cli' || grove_stit_rezim() === 'off') {
        return;
    }
    try {
        $stit = new Grove_Stit();
        $n = $stit->pozadavek();
        if (!$n) {
            if ($stit->nejisty) {
                grove_stit_zapis($stit->nejisty, false, false);
            }
            return;
        }
        // Přihlášení ověří WordPress. Soubor pluginu volaný přímo ho ověřit nemusí, tam se nečeká.
        $skript = isset($_SERVER['SCRIPT_NAME']) ? (string) $_SERVER['SCRIPT_NAME'] : '';
        $z_ciziho_webu = isset($_SERVER['HTTP_SEC_FETCH_SITE']) && $_SERVER['HTTP_SEC_FETCH_SITE'] === 'cross-site';
        $prihlaseny = !empty($_SERVER['HTTP_AUTHORIZATION']) || !empty($_SERVER['PHP_AUTH_USER']) || isset($_GET['consumer_key'], $_GET['consumer_secret'])
            || preg_grep('/^wordpress_logged_in_/', array_map('strval', array_keys($_COOKIE)));
        if (grove_stit_volba('profil') !== 'obecny' && $prihlaseny && !$z_ciziho_webu && strpos($skript, '/wp-content/') !== 0) {
            $GLOBALS['grove_stit_ceka'] = $n;
            return;
        }
        grove_stit_rozhodni($n);
    } catch (Throwable $e) {
        error_log('[defender] štít přeskočen: ' . $e->getMessage());
    }
}
