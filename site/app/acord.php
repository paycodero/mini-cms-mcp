<?php
// Registrul de acord: dovada că un vizitator a acceptat (sau a refuzat) măsurarea și momentul în care a făcut-o.
// Legea nr. 219/2026 a adăugat art. 4 alin. (5^6) în Legea nr. 506/2004: cine pune cookie-uri pe baza acordului
// „trebuie să poată face dovada acordului și a momentului exprimării acestuia". Alegerea ținută doar în browser
// (localStorage) nu dovedește nimic site-ului, deci fiecare apăsare pe „Accept" sau „Refuz" se scrie și aici.
//
// Ce se păstrează, pe un rând: data și ora (cu fusul orar), codul alegerii (32 de caractere hexazecimale, generat
// în browser și păstrat acolo lângă alegere), alegerea („da"/„nu"), versiunea textului din banner (amprenta lui, iar
// textul întreg o singură dată, în versiuni.json), limba, pagina și felul măsurării. Fără IP, fără user-agent, fără nume:
// codul leagă rândul de un browser doar dacă vizitatorul îl arată (îl vede în banner, la „Setări cookie").
// Un fișier pe lună, date/acord/AAAA-LL.jsonl; lunile mai vechi decât păstrarea se șterg singure.
declare(strict_types=1);

if (!defined('MINICMS')) { http_response_code(403); exit; }

const ACORD_MAX_OCTETI_LUNA = 5 * 1024 * 1024;   // ~25.000 de rânduri; peste atât, luna nu mai crește (un val de cereri false nu umple discul)
const ACORD_MAX_CORP = 2048;
const ACORD_PASTRARE_LUNI = 25;                  // cookie-urile GA4 trăiesc 2 ani, plus o lună

// Textul bannerului, așa cum îl scrie baza.php. Aceeași funcție dă și amprenta versiunii, deci ce primește
// serverul se poate verifica: o versiune pe care site-ul n-a arătat-o niciodată e refuzată.
function acord_text_banner(bool $mod): string
{
    return $mod
        ? ui('Folosim Google Analytics ca să aflăm câte vizite are site-ul. Dacă refuzi, nu punem cookie-uri, dar Google primește tot un semnal anonim de vizită.')
        : ui('Folosim Google Analytics ca să aflăm câte vizite are site-ul. Pornește doar dacă accepți.');
}

function acord_versiune(string $text): string
{
    return substr(hash('sha256', $text), 0, 12);
}

// Măsurarea cu banner e pornită: GA4 are identificator și nu e pus pe „fără acord".
function acord_activ(): bool
{
    return (string) config('site.ga4') !== '' && (string) config('site.ga4_fara_acord') !== 'da';
}

function acord_mod(): bool
{
    return (string) config('site.ga4_mod_acord') === 'da';
}

// Versiunile valide acum: pentru fiecare limbă a site-ului, textul bannerului în modul curent.
function acord_versiuni_curente(): array
{
    $initial = limba_curenta();
    $v = [];
    foreach (limbi() as $l) {
        limba_curenta($l);
        $t = acord_text_banner(acord_mod());
        $v[acord_versiune($t)] = ['text' => $t, 'limba' => $l];
    }
    limba_curenta($initial);
    return $v;
}

function acord_raspunde(int $cod, string $mesaj = ''): void
{
    http_response_code($cod);
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    antete_securitate();
    if ($mesaj !== '') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_text(['eroare' => $mesaj]);
    }
}

// Cererea vine doar de pe site: Origin (sau, lipsind, Referer) trebuie să aibă aceeași gazdă.
function acord_de_pe_site(): bool
{
    $sursa = (string) ($_SERVER['HTTP_ORIGIN'] ?? '') ?: (string) ($_SERVER['HTTP_REFERER'] ?? '');
    $gazda = strtolower((string) parse_url($sursa, PHP_URL_HOST));
    $a_mea = strtolower((string) parse_url(url_site(), PHP_URL_HOST));
    return $gazda !== '' && $gazda === $a_mea;
}

// POST /acord, trimis de consimtamant.js la fiecare alegere. Răspunde 204 fără corp; nu întoarce nimic despre alții.
function acord_inregistreaza(): void
{
    if (!acord_activ()) { acord_raspunde(404); return; }
    if (!acord_de_pe_site()) { acord_raspunde(403, 'Cererea nu vine de pe site.'); return; }
    $brut = (string) file_get_contents('php://input', false, null, 0, ACORD_MAX_CORP + 1);
    if (strlen($brut) > ACORD_MAX_CORP) { acord_raspunde(413, 'Cerere prea mare.'); return; }
    $d = json_decode($brut, true);
    if (!is_array($d)) { acord_raspunde(400, 'Corpul trebuie să fie JSON.'); return; }

    $id = is_string($d['id'] ?? null) ? $d['id'] : '';
    $alegere = is_string($d['alegere'] ?? null) ? $d['alegere'] : '';
    $versiune = is_string($d['versiune'] ?? null) ? $d['versiune'] : '';
    $pagina = is_string($d['pagina'] ?? null) ? $d['pagina'] : '/';
    $versiuni = acord_versiuni_curente();
    if (!preg_match('/^[a-f0-9]{32}$/', $id)) { acord_raspunde(400, 'Cod de alegere invalid.'); return; }
    if ($alegere !== 'da' && $alegere !== 'nu') { acord_raspunde(400, 'Alegerea e „da" sau „nu".'); return; }
    if (!isset($versiuni[$versiune])) { acord_raspunde(400, 'Versiunea textului din banner nu e a acestui site.'); return; }
    if ($pagina === '' || $pagina[0] !== '/' || preg_match('/[\x00-\x1f\x7f]/', $pagina)) $pagina = '/';

    $rand = [
        'cand' => date('c'),
        'id' => $id,
        'alegere' => $alegere,
        'versiune' => $versiune,
        'limba' => $versiuni[$versiune]['limba'],
        'pagina' => mb_substr($pagina, 0, 200),
        'masurare' => acord_mod() ? 'consent-mode' : 'clasic',
    ];
    if (!acord_scrie($rand, $versiuni[$versiune]['text'])) { acord_raspunde(503); return; }
    acord_raspunde(204);
}

function acord_scrie(array $rand, string $text_versiune): bool
{
    try {
        $dir = dir_date('acord');
    } catch (Throwable $e) {
        return false;
    }
    $f = $dir . '/' . substr($rand['cand'], 0, 7) . '.jsonl';
    $fp = @fopen($f, 'a');
    if (!$fp) return false;
    flock($fp, LOCK_EX);
    clearstatcache(true, $f);
    $ok = true;
    if ((int) @filesize($f) < ACORD_MAX_OCTETI_LUNA) $ok = fwrite($fp, json_encode($rand, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n") !== false;
    fflush($fp);
    flock($fp, LOCK_UN);
    fclose($fp);
    acord_noteaza_versiunea($dir, $rand['versiune'], $text_versiune, $rand['cand']);
    acord_curata($dir);
    return $ok;
}

// Textul întreg al fiecărei versiuni, o singură dată, cu data primei folosiri: dovada arată și CE a văzut omul.
function acord_noteaza_versiunea(string $dir, string $versiune, string $text, string $cand): void
{
    $f = $dir . '/versiuni.json';
    $v = json_citeste($f) ?? [];
    if (isset($v[$versiune])) return;
    cu_blocare(function () use ($f, $versiune, $text, $cand) {
        $v = json_citeste($f) ?? [];
        if (!isset($v[$versiune])) {
            $v[$versiune] = ['text' => $text, 'prima_folosire' => $cand];
            scrie_atomic($f, json_text($v, true));
        }
    });
}

function acord_pastrare_luni(): int
{
    $c = config('acord_pastrare_luni');
    return is_int($c) && $c >= 1 ? $c : ACORD_PASTRARE_LUNI;
}

function acord_curata(string $dir): void
{
    $limita = date('Y-m', strtotime('first day of -' . acord_pastrare_luni() . ' months'));
    foreach (glob($dir . '/[0-9][0-9][0-9][0-9]-[0-9][0-9].jsonl') ?: [] as $f) {
        if (basename($f, '.jsonl') < $limita) @unlink($f);
    }
}

// Pentru om (prin AI): câte alegeri pe zi, pe „da" și „nu", ultimele rânduri, și toate rândurile unui cod anume.
function raport_acord(int $zile = 30, string $cod = '', int $ultimele = 20): array
{
    $zile = max(1, min(800, $zile));
    $ultimele = max(0, min(200, $ultimele));
    $cod = strtolower(trim($cod));
    $de_la = date('Y-m-d', strtotime('-' . ($zile - 1) . ' days'));
    $dir = config('date') . '/acord';
    $pe_zile = [];
    $total = ['da' => 0, 'nu' => 0];
    $ale_codului = [];
    $recente = [];
    foreach (glob($dir . '/[0-9][0-9][0-9][0-9]-[0-9][0-9].jsonl') ?: [] as $f) {
        foreach (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $linie) {
            $r = json_decode($linie, true);
            if (!is_array($r) || !isset($r['cand'], $r['alegere'], $r['id'])) continue;
            if ($cod !== '' && $r['id'] === $cod) $ale_codului[] = $r;
            $zi = substr((string) $r['cand'], 0, 10);
            if ($zi < $de_la) continue;
            $a = $r['alegere'] === 'da' ? 'da' : 'nu';
            $total[$a]++;
            $pe_zile[$zi][$a] = ($pe_zile[$zi][$a] ?? 0) + 1;
            $recente[] = $r;
        }
    }
    ksort($pe_zile);
    $recente = $ultimele > 0 ? array_slice(array_reverse($recente), 0, $ultimele) : [];
    $rez = [
        'perioada' => ['de_la' => $de_la, 'pana_la' => date('Y-m-d'), 'zile' => $zile],
        'pornit' => acord_activ(),
        'total' => $total,
        'pe_zile' => $pe_zile ?: new stdClass(),
        'ultimele' => $recente,
        'versiuni_text' => json_citeste($dir . '/versiuni.json') ?? new stdClass(),
        'pastrare_luni' => acord_pastrare_luni(),
        'ce_dovedeste' => 'Fiecare rând arată că, la data și ora scrise, browserul care ține codul respectiv a ales „da" sau „nu" '
            . 'la bannerul cu textul din versiuni_text. Codul îl vede vizitatorul în banner, la „Setări cookie"; fără el, un rând '
            . 'nu se poate lega de o persoană (nu se păstrează IP sau nume). Ultima alegere a unui cod e cea în vigoare.',
    ];
    if ($cod !== '') $rez['cod'] = ['cod' => $cod, 'randuri' => $ale_codului, 'alegerea_in_vigoare' => $ale_codului ? end($ale_codului)['alegere'] : null];
    return $rez;
}
