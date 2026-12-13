<?php
// mini-cms-mcp — nucleul, încărcat de fiecare punct de intrare (index.php, mcp.php, jurnal.php).
// Fără biblioteci externe, fără bază de date, fără fișiere de pe alte servere.
// Compatibil PHP 8.0 (versiunea de pe găzduirea paycode.ro) — fără enum, readonly, never, array_is_list.
declare(strict_types=1);

if (!defined('MINICMS')) { http_response_code(403); exit; }

const MINICMS_VERSIUNE = '0.31.3';

ini_set('display_errors', '0');   // un avertisment afișat ar strica JSON-ul MCP și ar scurge căi de pe server
// Versiunea PHP nu se anunță în antete (X-Powered-By): cine caută servere cu o versiune vulnerabilă n-o află de aici.
// expose_php nu se poate opri din cod, dar antetul se poate scoate înainte de trimitere (auditul paycode.ro, 13 dec 2026).
if (!headers_sent()) header_remove('X-Powered-By');
error_reporting(E_ALL);

class EroareCms extends RuntimeException {}   // eroare de validare, cu mesaj bun de arătat AI-ului

// --- configurarea ------------------------------------------------------------------------------

// Identitatea site-ului e conținut: AI-ul o schimbă cu seteaza_site, iar valorile stau în date/site.json.
// Ce scrie în config.php e doar punctul de plecare. Adresa (url) și cheile rămân numai în config.php.
const CAMPURI_IDENTITATE = ['nume', 'descriere', 'limba', 'limbi', 'traduceri', 'autor', 'culoare', 'logo', 'favicon', 'imagine_og', 'tema', 'legaturi', 'ga4',
    'subsol', 'realizare', 'realizare_url', 'nume_articole', 'arata_data', 'meniu_etichete', 'ga4_fara_acord', 'ga4_mod_acord', 'retea'];
const CAMPURI_LISTA = ['legaturi', 'limbi', 'traduceri'];   // câmpurile de identitate care se citesc ca array, nu ca text
// Câmpurile de identitate care pot avea o traducere per limbă (în site.traduceri[<limba>]).
const CAMPURI_TRADUSE = ['nume', 'descriere', 'subsol', 'nume_articole'];

function config(string $cale = '')
{
    static $c = null;
    if ($c === null) {
        $fisier = __DIR__ . '/config.php';
        if (!is_file($fisier)) oprire(503, 'Lipsește app/config.php (pornește de la app/config.exemplu.php).');
        $dat = require $fisier;
        if (!is_array($dat)) oprire(503, 'app/config.php trebuie să întoarcă un array.');
        $implicit = [
            'site' => ['nume' => '', 'descriere' => '', 'url' => '', 'limba' => 'ro', 'limbi' => [], 'traduceri' => [], 'autor' => '', 'culoare' => '#6d2be8',
                       'logo' => '', 'favicon' => '', 'imagine_og' => '', 'tema' => '', 'legaturi' => [], 'ga4' => '',
                       'subsol' => '', 'realizare' => '', 'realizare_url' => '', 'nume_articole' => '', 'arata_data' => '', 'meniu_etichete' => '', 'ga4_fara_acord' => '', 'ga4_mod_acord' => '', 'retea' => ''],
            'chei' => ['citire' => '', 'scriere' => '', 'cod' => ''],
            'depozit' => 'paycodero/mini-cms-mcp',   // de unde își ia site-ul versiunea nouă, când i-o ceri tu
            'depozit_ramura' => 'main',
            'depozit_zip' => '',      // adresa exactă a pachetului, dacă nu e GitHub
            'actualizare' => true,    // false = pagina /actualizare.php nu există deloc
            'date' => dirname(__DIR__) . '/date',
            'media' => dirname(__DIR__) . '/media',
            'fus_orar' => 'Europe/Bucharest',
            'cloudflare' => 'auto',   // IP-ul real din CF-Connecting-IP, doar când cererea vine din rețeaua Cloudflare
            'hsts' => 'auto',         // antetul HSTS pe orice răspuns servit prin https
            'csp_extra' => [],
            'verificari' => [],       // etichete meta de verificare, ex. ['google-site-verification' => '...', 'msvalidate.01' => '...']
            'vizite_ai' => 'auto',    // numără pe server citirile boților AI și vizitele venite din asistenți (fără IP); false îl oprește
            'verifica_boti_url' => '', // doar pentru teste: de unde își cere verifica_boti paginile (implicit: adresa site-ului)
            'indexnow' => 'auto',     // anunță Bing (IndexNow) când un articol apare, se schimbă sau iese de pe site; false îl oprește
            'oauth' => 'fereastra',   // 'fereastra' = înregistrarea și aprobarea merg doar în fereastra deschisă de om
                                      // (cu --oauth, cod de 6 cifre în terminal) · 'deschis' = ca în 0.5 · false = fără OAuth
            'oauth_gazde' => [],      // gazde https în plus la care OAuth poate trimite codul (implicit: claude.ai, claude.com, localhost)
            'articole_pe_pagina' => 12,
            'articole_acasa' => 6,    // câte articole arată prima pagină, la „Ultimele …”
            'imagini_url' => true,          // false = urca_imagine nu mai primește adrese (serverul nu descarcă nimic)
            'imagini_url_permise' => [],    // doar pentru teste: "gazdă:port" la care se acceptă http și adrese locale
            'pagina_imagini' => true,       // false = pagina /imagini.php (urcarea din browser, cu cheia) nu există
            'demo' => null,                 // ['resetare' => '03:00'] = site demo: conținutul revine zilnic la instantaneu (app/demo.php)
        ];
        foreach (['site', 'chei'] as $k) $dat[$k] = (array) ($dat[$k] ?? []) + $implicit[$k];
        $c = $dat + $implicit;
        $c['site']['url'] = rtrim((string) $c['site']['url'], '/');
        $identitate = json_citeste($c['date'] . '/site.json') ?? [];
        foreach (CAMPURI_IDENTITATE as $k) {
            $e_lista = in_array($k, CAMPURI_LISTA, true);
            if (isset($identitate[$k]) && ($e_lista ? is_array($identitate[$k]) : is_string($identitate[$k]))) $c['site'][$k] = $identitate[$k];
        }
        if ((string) $c['site']['nume'] === '') $c['site']['nume'] = (string) (parse_url($c['site']['url'], PHP_URL_HOST) ?: 'Site nou');
    }
    if ($cale === '') return $c;
    $v = $c;
    foreach (explode('.', $cale) as $p) {
        if (!is_array($v) || !array_key_exists($p, $v)) return null;
        $v = $v[$p];
    }
    return $v;
}

// Limbile site-ului: prima e cea implicită (stă la /), celelalte primesc prefix de adresă (/en/...).
// O singură limbă (sau niciuna în „limbi") = site monolingv, exact ca înainte. „limba" rămâne codul implicit.
function limbi(): array
{
    $brut = (array) config('site.limbi');
    $l = [];
    foreach ($brut as $cod) {
        $cod = (string) $cod;
        if (preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $cod) && !in_array($cod, $l, true)) $l[] = $cod;
    }
    if (!$l) $l = [(string) config('site.limba')];
    return $l;
}

function limba_implicita(): string
{
    return limbi()[0];
}

// Limba cererii curente: pusă de rutare când adresa începe cu un prefix de limbă (/en/...). Implicit, limba de bază.
function limba_curenta(?string $set = null): string
{
    static $l = null;
    if ($set !== null) $l = $set;
    return $l ?? limba_implicita();
}

function e_multilingv(): bool
{
    return count(limbi()) > 1;
}

// Limba unui element: ce scrie în el, sau limba implicită dacă lipsește. Mereu una din limbile site-ului.
function limba_element(array $e): string
{
    $lang = (string) ($e['limba'] ?? '');
    return ($lang !== '' && in_array($lang, limbi(), true)) ? $lang : limba_implicita();
}

// Un câmp de identitate (nume, descriere, subsol, nume_articole) în limba cerută: traducerea din
// site.traduceri[<limba>], dacă există; altfel valoarea de bază (a limbii implicite). Un site monolingv nu are traduceri.
function text_site(string $camp, ?string $lang = null): string
{
    $baza = (string) config('site.' . $camp);
    $lang = $lang ?? limba_curenta();
    if ($lang === limba_implicita() || !in_array($camp, CAMPURI_TRADUSE, true)) return $baza;
    $val = ((array) config('site.traduceri'))[$lang][$camp] ?? '';
    return is_string($val) && $val !== '' ? $val : $baza;
}

function oprire(int $cod, string $mesaj): void
{
    if (!headers_sent()) {
        http_response_code($cod);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: no-store');
    }
    echo $mesaj, "\n";
    exit;
}

// --- fișiere -----------------------------------------------------------------------------------

// Paza dosarelor de date. E și semnătura după care recunoaștem un .htaccess care NU are ce căuta în rădăcina site-ului.
const HTACCESS_BLOCARE = "<IfModule mod_authz_core.c>\n  Require all denied\n</IfModule>\n"
    . "<IfModule !mod_authz_core.c>\n  Order allow,deny\n  Deny from all\n</IfModule>\n";

// Orice dosar de date se creează cu .htaccess de blocare din prima clipă (lecția de la cinesunt.info:
// dosarele create fără el au stat citibile public).
function dir_protejat(string $dir): string
{
    if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
        throw new RuntimeException('nu pot crea dosarul de date ' . basename($dir));
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) @file_put_contents($ht, HTACCESS_BLOCARE);
    return $dir;
}

function dir_date(string $sub = ''): string
{
    $rad = dir_protejat((string) config('date'));
    return $sub === '' ? $rad : dir_protejat($rad . '/' . $sub);
}

// Scriere atomică: fișier temporar în același dosar, apoi rename. Dacă sistemul refuză rename peste un
// fișier existent (Windows), copiem și verificăm amprenta — lecția din deploy.php de la Gabriel.
function scrie_atomic(string $tinta, string $continut): bool
{
    $tmp = $tinta . '.tmp-' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $continut) === false) return false;
    $ok = @rename($tmp, $tinta)
        || (@copy($tmp, $tinta) && hash_file('sha256', $tinta) === hash('sha256', $continut));
    if (is_file($tmp)) @unlink($tmp);
    // Unele găzduiri țin codul PHP compilat în memorie și nu se uită după fișierul schimbat (cinesunt.info, 21 sept 2026):
    // fără asta, o actualizare scrisă pe disc continuă să ruleze codul vechi.
    if ($ok && substr($tinta, -4) === '.php' && function_exists('opcache_invalidate')) @opcache_invalidate($tinta, true);
    return $ok;
}

// Toate scrierile de conținut trec pe rând, printr-o singură blocare — un site mic nu are nevoie de mai mult.
function cu_blocare(callable $f)
{
    $fp = fopen(dir_date() . '/.blocare', 'c');
    if (!$fp) throw new RuntimeException('nu pot obține blocarea de scriere');
    flock($fp, LOCK_EX);
    try {
        return $f();
    } finally {
        flock($fp, LOCK_UN);
        fclose($fp);
    }
}

function json_citeste(string $f): ?array
{
    if (!is_file($f)) return null;
    $d = json_decode((string) file_get_contents($f), true);
    return is_array($d) ? $d : null;
}

function json_text($v, bool $frumos = false): string
{
    $f = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | ($frumos ? JSON_PRETTY_PRINT : 0);
    return (string) json_encode($v, $f);
}

// --- text --------------------------------------------------------------------------------------

function esc($s): string
{
    return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
}

// Text de o linie (titlu, descriere, etichetă): fără etichete HTML, fără caractere de control, tăiat la $max caractere.
function text_simplu($v, int $max): string
{
    $t = strip_tags((string) $v);
    $t = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $t);
    $t = trim((string) preg_replace('/\s+/u', ' ', $t));
    if (preg_match('/^.{0,' . min($max, 60000) . '}/us', $t, $m)) $t = $m[0];
    return trim($t);
}

function slug_din_text(string $t): string
{
    $t = strtr($t, ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
                    'Ă' => 'a', 'Â' => 'a', 'Î' => 'i', 'Ș' => 's', 'Ş' => 's', 'Ț' => 't', 'Ţ' => 't']);
    $t = strtolower($t);
    $t = (string) preg_replace('/[^a-z0-9]+/', '-', $t);
    return trim($t, '-');
}

// --- cererea HTTP ------------------------------------------------------------------------------

// Rețelele Cloudflare: CF-Connecting-IP e crezut DOAR dacă cererea vine chiar din Cloudflare.
const CLOUDFLARE = ['173.245.48.0/20', '103.21.244.0/22', '103.22.200.0/22', '103.31.4.0/22', '141.101.64.0/18',
    '108.162.192.0/18', '190.93.240.0/20', '188.114.96.0/20', '197.234.240.0/22', '198.41.128.0/17',
    '162.158.0.0/15', '104.16.0.0/13', '104.24.0.0/14', '172.64.0.0/13', '131.0.72.0/22',
    '2400:cb00::/32', '2606:4700::/32', '2803:f800::/32', '2405:b500::/32', '2405:8100::/32',
    '2a06:98c0::/29', '2c0f:f248::/32'];

function ip_in_retea(string $ip, string $cidr): bool
{
    [$retea, $bits] = explode('/', $cidr);
    $a = @inet_pton($ip);
    $b = @inet_pton($retea);
    if ($a === false || $b === false || strlen($a) !== strlen($b)) return false;
    $bits = (int) $bits;
    $octeti = intdiv($bits, 8);
    if (substr($a, 0, $octeti) !== substr($b, 0, $octeti)) return false;
    $rest = $bits % 8;
    if ($rest === 0) return true;
    $masca = chr((0xFF << (8 - $rest)) & 0xFF);
    return (($a[$octeti] & $masca) === ($b[$octeti] & $masca));
}

// Antetele puse de Cloudflare (CF-Connecting-IP, X-Forwarded-Proto) se cred doar dacă cererea vine chiar din
// rețeaua Cloudflare: acolo Cloudflare le suprascrie, clientul nu le poate impune. Oricine altcineva le trimite,
// sunt ignorate. Așa setarea se potrivește singură, fără să știi dinainte dacă domeniul trece prin Cloudflare.
// Cu 'cloudflare' => false în config.php, antetele sunt ignorate mereu.
function din_cloudflare(): bool
{
    static $rez = null;
    if ($rez === null) {
        $rez = false;
        if (config('cloudflare') !== false) {
            $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
            foreach (CLOUDFLARE as $retea) {
                if (ip_in_retea($ip, $retea)) { $rez = true; break; }
            }
        }
    }
    return $rez;
}

function ip_client(): string
{
    $cf = (string) ($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if (din_cloudflare() && filter_var($cf, FILTER_VALIDATE_IP)) return $cf;
    return (string) ($_SERVER['REMOTE_ADDR'] ?? 'necunoscut');
}

function este_https(): bool
{
    if (!empty($_SERVER['HTTPS']) && strtolower((string) $_SERVER['HTTPS']) !== 'off') return true;
    if ((string) ($_SERVER['SERVER_PORT'] ?? '') === '443') return true;
    return din_cloudflare() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
}

function url_site(): string
{
    $u = (string) config('site.url');
    if ($u !== '') return $u;
    $gazda = (string) preg_replace('/[^A-Za-z0-9.:\-\[\]]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    return (este_https() ? 'https' : 'http') . '://' . $gazda;
}

function url_absolut(string $cale): string
{
    return url_site() . $cale;
}

// --- antete de securitate, puse din PHP: merg și unde .htaccess nu are mod_headers ------------

function antete_securitate(?string $csp = null): void
{
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('Permissions-Policy: camera=(), microphone=(), geolocation=()');
    header('Cross-Origin-Opener-Policy: same-origin');
    if (config('hsts') !== false && este_https()) header('Strict-Transport-Security: max-age=31536000');
    if ($csp !== null) header('Content-Security-Policy: ' . $csp);
}

function csp_pagina(string $nonce, array $extra = []): string
{
    $surse = [
        'default-src' => ["'self'"],
        'script-src' => ["'self'", "'nonce-$nonce'"],
        'style-src' => ["'self'", "'nonce-$nonce'"],
        'img-src' => ["'self'", 'https:', 'data:'],
        'font-src' => ["'self'"],
        'connect-src' => ["'self'"],
        'frame-src' => ['https://www.youtube-nocookie.com', 'https://www.youtube.com', 'https://player.vimeo.com'],
        'object-src' => ["'none'"],
        'base-uri' => ["'self'"],
        'form-action' => ["'self'"],
        'frame-ancestors' => ["'none'"],
    ];
    // Măsurarea (GA4) își aduce singură sursele de care are nevoie, și numai dacă e pornită. Fără ea, nimic în plus.
    if ((string) config('site.ga4') !== '') {
        $extra = array_merge_recursive($extra, [
            'script-src' => ['https://www.googletagmanager.com'],
            'img-src' => ['https://www.googletagmanager.com'],
            'connect-src' => ['https://*.google-analytics.com', 'https://*.analytics.google.com', 'https://www.googletagmanager.com'],
        ]);
    }
    foreach (array_merge_recursive((array) config('csp_extra'), $extra) as $directiva => $lista) {
        if (isset($surse[$directiva])) $surse[$directiva] = array_merge($surse[$directiva], (array) $lista);
    }
    $parti = [];
    foreach ($surse as $directiva => $lista) $parti[] = $directiva . ' ' . implode(' ', $lista);
    return implode('; ', $parti);
}

date_default_timezone_set((string) (config('fus_orar') ?: 'Europe/Bucharest'));

require __DIR__ . '/jurnalizare.php';
require __DIR__ . '/securitate.php';
require __DIR__ . '/curatare.php';
require __DIR__ . '/continut.php';
require __DIR__ . '/pornire.php';
require __DIR__ . '/imagini.php';
require __DIR__ . '/fisiere.php';
require __DIR__ . '/oauth.php';
require __DIR__ . '/seo.php';
require __DIR__ . '/vizite_ai.php';
require __DIR__ . '/acord.php';
require __DIR__ . '/verifica_boti.php';
require __DIR__ . '/retea.php';
require __DIR__ . '/citabilitate.php';
require __DIR__ . '/actualizare.php';
require __DIR__ . '/demo.php';

demo_reseteaza_daca_e_timpul();
