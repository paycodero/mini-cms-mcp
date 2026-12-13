<?php
// Paginile și articolele: câte un fișier JSON în date/pagini/ și date/articole/.
// Orice scriere salvează întâi versiunea existentă în date/versiuni/; „ștergerea" mută fișierul acolo.
// Nicio funcție de aici nu scrie altceva decât .json în dosarele de date — niciodată cod.
declare(strict_types=1);

if (!defined('MINICMS')) { http_response_code(403); exit; }

const TIPURI = ['pagina' => 'pagini', 'articol' => 'articole'];
const STARI = ['ciorna', 'publicat'];
const SLUGURI_REZERVATE = ['articole', 'eticheta', 'media', 'assets', 'app', 'sabloane', 'date', 'mcp', 'jurnal',
    'index', 'sitemap', 'feed', 'robots', 'llms', 'admin', 'wp-admin', 'wp-login', 'favicon', 'cauta', 'api', 'previzualizare', 'fisiere'];
const LIMITA_HTML = 1000000;   // octeți de HTML pe element

function tip_valid($tip): bool
{
    return is_string($tip) && isset(TIPURI[$tip]);
}

function slug_valid($slug): bool
{
    return is_string($slug) && strlen($slug) <= 80 && preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) === 1;
}

function verifica_tip_slug($tip, $slug): void
{
    if (!tip_valid($tip)) throw new EroareCms('tip necunoscut: folosește "pagina" sau "articol"');
    if (!slug_valid($slug)) {
        throw new EroareCms('slug invalid: doar litere mici fără diacritice, cifre și cratime (ex. "despre-noi"), cel mult 80 de caractere');
    }
}

function fisier_element(string $tip, string $slug): string
{
    return dir_date(TIPURI[$tip]) . '/' . $slug . '.json';
}

function citeste_element(string $tip, string $slug): ?array
{
    if (!tip_valid($tip) || !slug_valid($slug)) return null;
    return json_citeste(fisier_element($tip, $slug));
}

// Pe site se vede ce e publicat și are data publicării trecută; un articol programat e publicat, dar încă ascuns.
function e_vizibil(array $e): bool
{
    if (($e['stare'] ?? '') !== 'publicat') return false;
    $la = (string) ($e['publicat_la'] ?? '');
    return $la === '' || (int) strtotime($la) <= time();
}

// $stare: 'toate', 'ciorna', 'publicat' (inclusiv programate) sau 'vizibil' (ce apare acum pe site).
function listeaza_elemente(string $tip, string $stare = 'toate'): array
{
    $rez = [];
    foreach (glob(dir_date(TIPURI[$tip]) . '/*.json') ?: [] as $f) {
        $e = json_citeste($f);
        if (!$e || ($stare === 'vizibil' ? !e_vizibil($e) : ($stare !== 'toate' && ($e['stare'] ?? '') !== $stare))) continue;
        $rez[] = $e;
    }
    usort($rez, function ($a, $b) use ($tip) {
        if ($tip === 'articol') {
            return strcmp((string) ($b['publicat_la'] ?? $b['creat'] ?? ''), (string) ($a['publicat_la'] ?? $a['creat'] ?? ''));
        }
        $ma = $a['meniu'] ?? 999;
        $mb = $b['meniu'] ?? 999;
        return $ma === $mb ? strcmp((string) $a['titlu'], (string) $b['titlu']) : $ma <=> $mb;
    });
    return $rez;
}

// Elementele unei limbi. Pe un site monolingv, limba_element întoarce mereu limba implicită, deci lista e neschimbată.
function listeaza_limba(string $tip, string $stare, ?string $lang = null): array
{
    $lang = $lang ?? limba_curenta();
    return array_values(array_filter(listeaza_elemente($tip, $stare), fn($e) => limba_element($e) === $lang));
}

// Grupul de traducere al unei pagini de start: al ei, sau „acasa" implicit. Home-ul fiecărei limbi împarte acest grup.
function grup_acasa(): string
{
    static $g = null;
    if ($g === null) {
        $h = citeste_element('pagina', 'acasa');
        $g = (string) (($h['grup'] ?? '') ?: 'acasa');
    }
    return $g;
}

// E acest element prima pagină a limbii lui? (slugul „acasa" al limbii implicite, sau o pagină din grupul home-ului.)
function e_home(array $e): bool
{
    if (($e['tip'] ?? '') !== 'pagina') return false;
    if (($e['slug'] ?? '') === 'acasa') return true;
    return e_multilingv() && (string) ($e['grup'] ?? '') !== '' && (string) ($e['grup'] ?? '') === grup_acasa();
}

// Prima pagină a unei limbi: „acasa" pentru limba implicită; pentru o limbă a doua, pagina ei din grupul home-ului.
function home_limba(string $lang): ?array
{
    if ($lang === limba_implicita()) {
        $h = citeste_element('pagina', 'acasa');
        return $h && e_vizibil($h) ? $h : null;
    }
    $grup = grup_acasa();
    foreach (listeaza_limba('pagina', 'vizibil', $lang) as $p) {
        if ((string) ($p['grup'] ?? '') === $grup) return $p;
    }
    return null;
}

// Traducerea unui element în altă limbă: elementul vizibil cu același grup, în limba cerută. Fără grup, fără pereche.
function pereche_element(array $e, string $lang): ?array
{
    if (limba_element($e) === $lang) return $e;
    $grup = (string) ($e['grup'] ?? '');
    // home-ul se împerechează după grupul lui, chiar dacă e „acasa" fără câmp grup
    if ($grup === '' && ($e['tip'] ?? '') === 'pagina' && ($e['slug'] ?? '') === 'acasa') return home_limba($lang);
    if ($grup === '') return null;
    foreach (['pagina', 'articol'] as $tip) {
        foreach (listeaza_limba($tip, 'vizibil', $lang) as $x) {
            if ((string) ($x['grup'] ?? '') === $grup) return $x;
        }
    }
    return null;
}

// Prefixul de adresă al unei limbi: „/en" pentru o limbă a doua, „" pentru limba implicită (care stă la /).
function prefix_limba(?string $lang = null): string
{
    $lang = $lang ?? limba_curenta();
    return $lang !== limba_implicita() ? '/' . $lang : '';
}

function url_element(array $e): string
{
    // Limba a doua primește prefix de adresă (/en/...); limba implicită stă la rădăcină, ca înainte.
    $lang = limba_element($e);
    $prefix = ($lang !== limba_implicita()) ? '/' . $lang : '';
    if (e_home($e)) return $prefix === '' ? '/' : $prefix;
    return $prefix . '/' . $e['slug'];
}

function rezumat_element(array $e): array
{
    $r = ['tip' => $e['tip'], 'slug' => $e['slug'], 'titlu' => $e['titlu'] ?? '', 'stare' => $e['stare'] ?? '',
          'url' => url_absolut(url_element($e)), 'actualizat' => $e['actualizat'] ?? null, 'publicat_la' => $e['publicat_la'] ?? null];
    if ($e['tip'] === 'articol') $r['etichete'] = $e['etichete'] ?? [];
    if ($e['tip'] === 'articol' && !empty($e['eveniment'])) $r['eveniment'] = $e['eveniment']['inceput'];
    if ($e['tip'] === 'pagina') $r +=['meniu' => $e['meniu'] ?? null, 'parinte' => $e['parinte'] ?? null];
    if (($e['stare'] ?? '') === 'publicat' && !e_vizibil($e)) $r['programat_pentru'] = $e['publicat_la'];
    if (isset($e['modificat_de'])) $r['modificat_de'] = $e['modificat_de'];
    return $r;
}

// --- versiuni ----------------------------------------------------------------------------------

function dir_versiuni(string $tip, string $slug): string
{
    return dir_date('versiuni/' . TIPURI[$tip] . '/' . $slug);
}

function versioneaza_element(string $tip, string $slug, string $sufix = ''): ?string
{
    $sursa = fisier_element($tip, $slug);
    if (!is_file($sursa)) return null;
    $dir = dir_versiuni($tip, $slug);
    $id = date('Ymd-His') . $sufix;
    for ($n = 2; is_file("$dir/$id.json"); $n++) $id = date('Ymd-His') . '-' . $n . $sufix;
    if (!copy($sursa, "$dir/$id.json")) throw new EroareCms('nu am putut salva versiunea anterioară — scrierea a fost oprită');
    return $id;
}

// Cine a adus elementul în starea asta (admin sau numele editorului). Trece în versiune odată cu elementul,
// deci listeaza_versiuni arată pentru fiecare versiune cine a scris-o. Scrierile din unelte locale nu au identitate.
function marcheaza_autor(array &$e): void
{
    $cine = (string) (identitate_curenta()['cine'] ?? '');
    if ($cine !== '') $e['modificat_de'] = $cine;
}

function listeaza_versiuni(string $tip, string $slug): array
{
    verifica_tip_slug($tip, $slug);
    $rez = [];
    foreach (glob(dir_versiuni($tip, $slug) . '/*.json') ?: [] as $f) {
        $id = basename($f, '.json');
        $e = json_citeste($f) ?? [];
        $rez[] = ['versiune' => $id, 'salvata_la' => date('c', (int) filemtime($f)), 'titlu' => $e['titlu'] ?? '',
                  'stare' => $e['stare'] ?? '', 'stearsa' => substr($id, -6) === '-sters', 'octeti' => filesize($f)]
                + (isset($e['modificat_de']) ? ['modificat_de' => $e['modificat_de']] : []);
    }
    usort($rez, fn($a, $b) => strcmp($b['versiune'], $a['versiune']));
    return $rez;
}

// --- scriere -----------------------------------------------------------------------------------

function etichete_valide($v): array
{
    if (!is_array($v)) throw new EroareCms('"etichete" trebuie să fie o listă de texte');
    $rez = [];
    foreach ($v as $t) {
        $t = text_simplu($t, 40);
        if ($t !== '' && slug_din_text($t) !== '' && !in_array($t, $rez, true)) $rez[] = $t;
    }
    return array_slice($rez, 0, 10);
}

function imagine_valida($v): string
{
    $v = trim((string) $v);
    if ($v === '') return '';
    if (preg_match('#^/media/([a-z0-9-]+\.(jpg|png|gif|webp))$#', $v, $m)) {
        if (!is_file(dir_media() . '/' . $m[1])) throw new EroareCms("imaginea $v nu există — urc-o întâi cu urca_imagine");
        return $v;
    }
    // Doar imagini de pe acest site: o copertă de pe alt domeniu ar trimite adresa IP a fiecărui vizitator acolo.
    throw new EroareCms('"imagine" e o adresă /media/... întoarsă de urca_imagine (imaginile de pe alte domenii nu se acceptă)');
}

// Un articol poate anunța un eveniment (concert, curs, lansare). Datele stau în câmpuri, nu în HTML: filtrul scoate orice
// <script>, deci datele structurate Event le compune site-ul. Cardul arată ziua evenimentului, iar prima pagină pune
// întâi evenimentele care urmează. null sau {} scoate evenimentul.
const EVENIMENT_TIPURI = ['Event', 'MusicEvent', 'TheaterEvent', 'DanceEvent', 'Festival', 'ExhibitionEvent', 'ScreeningEvent',
    'LiteraryEvent', 'EducationEvent', 'BusinessEvent', 'SocialEvent', 'ChildrensEvent', 'SportsEvent', 'FoodEvent', 'ComedyEvent'];
const EVENIMENT_STARI = ['programat' => 'EventScheduled', 'amanat' => 'EventPostponed', 'reprogramat' => 'EventRescheduled',
    'anulat' => 'EventCancelled'];

function eveniment_valid($v): ?array
{
    if ($v === null || $v === [] || $v === '') return null;
    if (!is_array($v)) throw new EroareCms('"eveniment" e un obiect: {"inceput": "2026-10-27 19:00", "loc": "…", …}; null = fără eveniment');
    $moment = function (string $camp) use ($v): ?string {
        $t = trim((string) ($v[$camp] ?? ''));
        if ($t === '') return null;
        $ts = strtotime($t);
        if ($ts === false || $ts < 0) throw new EroareCms("\"eveniment.$camp\" nu e o dată validă — ex. \"2026-10-27 19:00\" (ora României)");
        return date('c', $ts);
    };
    $inceput = $moment('inceput');
    if ($inceput === null) throw new EroareCms('"eveniment.inceput" e obligatoriu: ziua și ora, ex. "2026-10-27 19:00" (ora României)');
    $sfarsit = $moment('sfarsit');
    if ($sfarsit !== null && strtotime($sfarsit) < strtotime($inceput)) throw new EroareCms('"eveniment.sfarsit" e înainte de început');
    $tip = (string) ($v['tip'] ?? 'Event');
    if (!in_array($tip, EVENIMENT_TIPURI, true)) throw new EroareCms('"eveniment.tip" e unul dintre: ' . implode(', ', EVENIMENT_TIPURI));
    $stare = (string) ($v['stare'] ?? 'programat');
    if (!isset(EVENIMENT_STARI[$stare])) throw new EroareCms('"eveniment.stare" e unul dintre: ' . implode(', ', array_keys(EVENIMENT_STARI)));
    $loc = text_simplu($v['loc'] ?? '', 120);
    if ($loc === '') throw new EroareCms('"eveniment.loc" e obligatoriu: numele locului (ex. "Ateneul Român")');
    $tara = strtoupper(trim((string) ($v['tara'] ?? 'RO')));
    if (preg_match('/^[A-Z]{2}$/', $tara) !== 1) throw new EroareCms('"eveniment.tara" e codul de două litere al țării, ex. "RO"');
    $bilete = trim((string) ($v['bilete'] ?? ''));
    if ($bilete !== '' && (preg_match('#^https://[^\s/]+\.[^\s]+$#', $bilete) !== 1 || strlen($bilete) > 500)) {
        throw new EroareCms('"eveniment.bilete" e adresa https a paginii de bilete');
    }
    if (!is_array($v['artisti'] ?? [])) throw new EroareCms('"eveniment.artisti" e o listă: [{"nume": "…", "grup": true}]');
    $artisti = [];
    foreach (array_slice($v['artisti'] ?? [], 0, 20) as $a) {
        $nume = text_simplu(is_array($a) ? ($a['nume'] ?? '') : $a, 120);
        if ($nume !== '') $artisti[] = ['nume' => $nume, 'grup' => is_array($a) && !empty($a['grup'])];
    }
    return array_filter(['tip' => $tip, 'inceput' => $inceput, 'sfarsit' => $sfarsit, 'stare' => $stare, 'loc' => $loc,
        'adresa' => text_simplu($v['adresa'] ?? '', 200), 'oras' => text_simplu($v['oras'] ?? '', 80), 'tara' => $tara,
        'artisti' => $artisti, 'organizator' => text_simplu($v['organizator'] ?? '', 120), 'bilete' => $bilete],
        fn($x) => $x !== null && $x !== '' && $x !== []);
}

// Meniul are două niveluri: o pagină cu „parinte" stă în submeniul acelei pagini. Un singur nivel de subpagini:
// părintele nu are el însuși părinte, iar o pagină care are subpagini nu poate deveni subpagină.
function parinte_valid(string $slug, $v): ?string
{
    if ($v === null || $v === '') return null;
    if (!is_string($v) || !slug_valid($v)) throw new EroareCms('"parinte" e slugul unei pagini (ex. "servicii") sau "" pentru nicio secțiune');
    if ($v === $slug) throw new EroareCms('o pagină nu poate fi propriul părinte');
    if ($v === 'acasa' || $slug === 'acasa') throw new EroareCms('prima pagină nu intră în submeniuri');
    $p = citeste_element('pagina', $v);
    if ($p === null) throw new EroareCms("nu există pagina \"$v\" — creeaz-o întâi, apoi pune subpaginile sub ea");
    if (($p['parinte'] ?? null) !== null) {
        throw new EroareCms("\"$v\" e deja subpagină (sub \"{$p['parinte']}\"): meniul are un singur nivel de subpagini");
    }
    if ($copii = subpagini_pentru($slug, 'toate')) {
        throw new EroareCms("\"$slug\" are subpagini (" . implode(', ', array_column($copii, 'slug')) . '), deci nu poate fi subpagină');
    }
    return $v;
}

// Paginile care au $slug ca părinte, în ordinea din meniu (cele fără poziție la final, după titlu).
function subpagini_pentru(string $slug, string $stare = 'vizibil'): array
{
    return array_values(array_filter(listeaza_elemente('pagina', $stare), fn($p) => ($p['parinte'] ?? null) === $slug));
}

function salveaza_element(string $tip, string $slug, array $campuri): array
{
    // Un client MCP cu schema veche în cache poate trimite un câmp array/obiect ca text JSON: îl acceptăm decodat.
    foreach (['etichete', 'eveniment'] as $k) {
        if (isset($campuri[$k]) && is_string($campuri[$k])) {
            $d = json_decode($campuri[$k], true);
            if (is_array($d) || $d === null) $campuri[$k] = $d;
        }
    }
    verifica_tip_slug($tip, $slug);
    if (in_array($slug, SLUGURI_REZERVATE, true)) throw new EroareCms("slugul \"$slug\" e rezervat de site");
    if ($tip === 'articol' && $slug === 'acasa') throw new EroareCms('"acasa" e rezervat pentru prima pagină');
    $celalalt = $tip === 'pagina' ? 'articol' : 'pagina';

    return cu_blocare(function () use ($tip, $slug, $campuri, $celalalt) {
        if (is_file(fisier_element($celalalt, $slug))) {
            throw new EroareCms("există deja un $celalalt cu slugul \"$slug\" — paginile și articolele au adrese comune");
        }
        $vechi = citeste_element($tip, $slug);
        if ($vechi === null) {
            foreach (['titlu', 'continut_html'] as $obligatoriu) {
                if (!isset($campuri[$obligatoriu])) throw new EroareCms("la creare, \"$obligatoriu\" e obligatoriu");
            }
        }
        $nou = $vechi ?? ['tip' => $tip, 'slug' => $slug, 'stare' => 'ciorna', 'creat' => date('c'), 'publicat_la' => null];
        $raport = [];
        if (isset($campuri['titlu'])) {
            $nou['titlu'] = text_simplu($campuri['titlu'], 200);
            if ($nou['titlu'] === '') throw new EroareCms('titlul nu poate fi gol');
        }
        if (array_key_exists('descriere', $campuri)) $nou['descriere'] = text_simplu($campuri['descriere'] ?? '', 320);
        if (isset($campuri['continut_html'])) {
            if (!is_string($campuri['continut_html'])) throw new EroareCms('"continut_html" trebuie să fie text');
            if (strlen($campuri['continut_html']) > LIMITA_HTML) throw new EroareCms('conținutul depășește 1 MB');
            $nou['continut_html'] = curata_html($campuri['continut_html'], $raport);
        }
        if ($tip === 'articol') {
            if (array_key_exists('etichete', $campuri)) $nou['etichete'] = etichete_valide($campuri['etichete'] ?? []);
            if (array_key_exists('imagine', $campuri)) $nou['imagine'] = imagine_valida($campuri['imagine'] ?? '');
            if (array_key_exists('imagine_alt', $campuri)) $nou['imagine_alt'] = text_simplu($campuri['imagine_alt'] ?? '', 200);
            if (array_key_exists('autor', $campuri)) $nou['autor'] = text_simplu($campuri['autor'] ?? '', 80);
            if (array_key_exists('eveniment', $campuri)) {
                $ev = eveniment_valid($campuri['eveniment']);
                if ($ev !== null) $nou['eveniment'] = $ev;
                else unset($nou['eveniment']);   // articolele fără eveniment nu primesc câmpul degeaba
            }
            $nou += ['etichete' => [], 'imagine' => '', 'imagine_alt' => '', 'autor' => (string) config('site.autor')];
        } else {
            if (array_key_exists('meniu', $campuri)) {
                $nou['meniu'] = $campuri['meniu'] === null ? null : max(0, min(99, (int) $campuri['meniu']));
            }
            if (array_key_exists('parinte', $campuri)) {
                $p = parinte_valid($slug, $campuri['parinte']);
                if ($p !== null || array_key_exists('parinte', $nou)) $nou['parinte'] = $p;   // paginile vechi nu primesc câmpul degeaba
            }
            $nou += ['meniu' => null];
        }
        if ($tip === 'articol' && ($campuri['parinte'] ?? null) !== null && $campuri['parinte'] !== '') {
            throw new EroareCms('"parinte" e doar pentru pagini: articolele stau în /articole');
        }
        if ($tip === 'pagina' && !in_array($campuri['eveniment'] ?? null, [null, [], ''], true)) {
            throw new EroareCms('"eveniment" e doar pentru articole: un eveniment se anunță într-un articol');
        }
        // Limba elementului (site multilingv): limba implicită nu primește câmp, ca elementele vechi să rămână neatinse.
        if (array_key_exists('limba', $campuri)) {
            $lang = (string) ($campuri['limba'] ?? '');
            if ($lang !== '' && !preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $lang)) throw new EroareCms('"limba" e un cod ca "ro" sau "en"');
            if ($lang === '' || $lang === limba_implicita()) unset($nou['limba']);
            else $nou['limba'] = $lang;
        }
        // Grupul: leagă un element de traducerile lui în alte limbi (ex. despre_noi ro ↔ about_us en au același grup).
        if (array_key_exists('grup', $campuri)) {
            $g = slug_din_text((string) ($campuri['grup'] ?? ''));
            if ($g === '') unset($nou['grup']);
            else $nou['grup'] = $g;
        }
        $nou += ['descriere' => ''];

        if ($vechi !== null) {   // nimic schimbat = nicio scriere, nicio versiune nouă
            $a = $vechi; $b = $nou;
            unset($a['actualizat'], $b['actualizat']);
            if (json_text($a) === json_text($b)) {
                return ['operatie' => 'neschimbat', 'element' => rezumat_element($vechi), 'curatari' => $raport];
            }
        }
        $locuri = locuri_de_completat($nou);
        if ($locuri && $nou['stare'] === 'publicat') {   // pe o pagină publicată, un loc de completat ar apărea imediat pe site
            throw new EroareCms('elementul e publicat, iar conținutul nou mai are ' . count($locuri) . ' locuri de completat, de ex. ' . $locuri[0]);
        }
        $nou['actualizat'] = date('c');
        marcheaza_autor($nou);
        $json = json_text($nou, true);
        $versiune = $vechi !== null ? versioneaza_element($tip, $slug) : null;
        if (!scrie_atomic(fisier_element($tip, $slug), $json)) throw new EroareCms('scrierea pe disc a eșuat');
        $rez = ['operatie' => $vechi === null ? 'creat' : 'actualizat', 'element' => rezumat_element($nou),
                'versiune_anterioara' => $versiune, 'curatari' => $raport, 'amprenta' => hash('sha256', $json)];
        if ($nou['stare'] === 'publicat') {
            $rez['atentie'] = 'elementul e publicat: modificarea e deja vizibilă pe site';
            if (e_vizibil($nou)) indexnow_pentru($nou);   // Bing află de schimbare fără să aștepte următorul crawl
        }
        if ($vechi === null) $rez['atentie'] = 'creat ca ciornă — nu apare pe site până nu îl publici cu "publica"';
        if ($locuri) $rez['locuri_de_completat'] = $locuri;
        return $rez;
    });
}

// La publicare, $la (opțional) e data publicării: în viitor = programat (apare singur la ora aceea, fără sarcini
// pe server), în trecut = se păstrează data (ex. la mutarea unui articol vechi). Fără $la: acum, sau data inițială
// dacă elementul a mai fost publicat.
function schimba_stare(string $tip, string $slug, string $stare, ?string $la = null, ?string $aprobare = null): array
{
    verifica_tip_slug($tip, $slug);
    $moment = null;
    if ($la !== null && trim($la) !== '') {
        if ($stare !== 'publicat') throw new EroareCms('"la" se folosește doar la publicare');
        $ts = strtotime(trim($la));
        if ($ts === false || $ts < 0) throw new EroareCms('"la" nu e o dată validă — ex. "2026-10-01 09:00" (ora României)');
        $moment = date('c', $ts);
    }
    return cu_blocare(function () use ($tip, $slug, $stare, $moment, $aprobare) {
        $e = citeste_element($tip, $slug);
        if ($e === null) throw new EroareCms("nu există $tip cu slugul \"$slug\"");
        if ($stare === 'publicat') verifica_aprobare($e, $aprobare);   // fără previzualizare pentru exact acest conținut, nu se publică
        if ($stare === 'publicat' && ($locuri = locuri_de_completat($e))) {   // un schelet de pornire necompletat nu ajunge pe site
            throw new EroareCms('elementul mai are ' . count($locuri) . ' locuri de completat, de ex. ' . $locuri[0]
                . ' — completează-le (sau scoate blocul) cu salveaza, apoi publică');
        }
        $data = $e['publicat_la'] ?? null;
        if ($stare === 'publicat') {
            $data = $moment ?? ((empty($data) || strtotime((string) $data) > time()) ? date('c') : $data);
        }
        if (($e['stare'] ?? '') === $stare && $data === ($e['publicat_la'] ?? null)) {
            return ['operatie' => 'neschimbat', 'element' => rezumat_element($e)];
        }
        $versiune = versioneaza_element($tip, $slug);
        $e['stare'] = $stare;
        $e['publicat_la'] = $data;
        $e['actualizat'] = date('c');
        marcheaza_autor($e);
        $json = json_text($e, true);
        if (!scrie_atomic(fisier_element($tip, $slug), $json)) throw new EroareCms('scrierea pe disc a eșuat');
        $rez = ['operatie' => $stare === 'publicat' ? 'publicat' : 'retras (ciornă)', 'element' => rezumat_element($e),
                'versiune_anterioara' => $versiune, 'amprenta' => hash('sha256', $json)];
        if ($stare !== 'publicat' || e_vizibil($e)) indexnow_pentru($e);   // și retragerea e o schimbare de anunțat
        if ($stare === 'publicat' && !e_vizibil($e)) {
            $rez['operatie'] = 'programat';
            $rez['atentie'] = 'apare pe site singur la ' . $data . '; până atunci se vede doar prin previzualizeaza';
        }
        return $rez;
    });
}

function sterge_element(string $tip, string $slug): array
{
    verifica_tip_slug($tip, $slug);
    return cu_blocare(function () use ($tip, $slug) {
        if (!is_file(fisier_element($tip, $slug))) throw new EroareCms("nu există $tip cu slugul \"$slug\"");
        if ($tip === 'pagina' && ($copii = subpagini_pentru($slug, 'toate'))) {
            throw new EroareCms("\"$slug\" are subpagini (" . implode(', ', array_column($copii, 'slug'))
                . ') — mută-le întâi (salveaza cu alt "parinte" sau cu "parinte": ""), apoi șterge pagina');
        }
        $versiune = versioneaza_element($tip, $slug, '-sters');
        if (!@unlink(fisier_element($tip, $slug))) throw new EroareCms('ștergerea a eșuat');
        return ['operatie' => 'șters (mutat între versiuni)', 'tip' => $tip, 'slug' => $slug, 'versiune' => $versiune,
                'refacere' => 'restaureaza cu versiunea ' . $versiune];
    });
}

function restaureaza_element(string $tip, string $slug, string $versiune): array
{
    verifica_tip_slug($tip, $slug);
    if (!preg_match('/^[0-9]{8}-[0-9]{6}(-[0-9]+)?(-sters)?$/', $versiune)) throw new EroareCms('identificator de versiune invalid');
    return cu_blocare(function () use ($tip, $slug, $versiune) {
        $e = json_citeste(dir_versiuni($tip, $slug) . "/$versiune.json");
        if ($e === null || ($e['tip'] ?? '') !== $tip || ($e['slug'] ?? '') !== $slug) throw new EroareCms('versiunea nu există');
        $curenta = versioneaza_element($tip, $slug);
        $e['continut_html'] = curata_html((string) ($e['continut_html'] ?? ''));
        $e['stare'] = 'ciorna';   // o versiune veche nu ajunge direct pe site: se verifică, apoi se publică
        $e['actualizat'] = date('c');
        marcheaza_autor($e);
        $json = json_text($e, true);
        if (!scrie_atomic(fisier_element($tip, $slug), $json)) throw new EroareCms('scrierea pe disc a eșuat');
        return ['operatie' => 'restaurat ca ciornă', 'element' => rezumat_element($e), 'din_versiunea' => $versiune,
                'versiune_anterioara' => $curenta, 'amprenta' => hash('sha256', $json)];
    });
}

// --- identitatea site-ului (date/site.json) -----------------------------------------------------

function identitate_site(): array
{
    $s = (array) config('site');
    $rez = [];
    foreach (CAMPURI_IDENTITATE as $k) {
        $rez[$k] = in_array($k, CAMPURI_LISTA, true) ? array_values((array) ($s[$k] ?? [])) : (string) ($s[$k] ?? '');
    }
    return $rez;
}

// Legăturile site-ului: celelalte site-uri și conturi ale aceluiași om sau firme. Apar în subsol, pe fiecare
// pagină, și în datele structurate ca "sameAs" — de acolo află Google și Bing că profilurile sunt ale aceleiași
// entități. Se acceptă fie {"titlu": "...", "url": "..."}, fie doar adresa (titlul iese din ea).
function legaturi_valide($v): array
{
    if (!is_array($v)) throw new EroareCms('"legaturi" e o listă: fie adrese, fie {"titlu": "…", "url": "https://…"}');
    $rez = [];
    foreach ($v as $l) {
        $url = trim((string) (is_array($l) ? ($l['url'] ?? '') : $l));
        if ($url === '') continue;
        if (!url_sigur($url, false, ['https', 'http']) || strlen($url) > 300) throw new EroareCms("\"$url\" nu e o adresă http(s) validă");
        $titlu = text_simplu(is_array($l) ? ($l['titlu'] ?? '') : '', 60);
        if ($titlu === '') {   // fără titlu: numele gazdei, fără www și fără terminație, plus contul dacă e unul
            $p = parse_url($url);
            $gazda = (string) preg_replace('/^www\./', '', strtolower((string) ($p['host'] ?? '')));
            $cont = preg_match('#/@?([A-Za-z0-9._-]{2,40})/?$#', (string) ($p['path'] ?? ''), $m) ? $m[1] : '';
            $titlu = $gazda . ($cont !== '' ? ' · ' . $cont : '');
        }
        if ($titlu === '') continue;
        foreach ($rez as $g) if ($g['url'] === $url) continue 2;   // aceeași adresă, o singură dată
        $rez[] = ['titlu' => $titlu, 'url' => $url];
    }
    return array_slice($rez, 0, 15);
}

// Temele: foi de stil puse de om în assets/teme/<nume>.css (cu fonturile lor în assets/teme/<nume>/).
// AI-ul doar alege una dintre ele; nu poate scrie CSS. Fără temă, site-ul are aspectul din assets/stil.css.
function teme_disponibile(): array
{
    $teme = [];
    foreach (glob(dirname(__DIR__) . '/assets/teme/*.css') ?: [] as $f) {
        $nume = basename($f, '.css');
        if (preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $nume)) $teme[] = $nume;
    }
    sort($teme);
    return $teme;
}

// Ce spune tema despre ea: primul comentariu din foaia de stil. Acolo își descrie autorul temei blocurile (clasele)
// pe care le știe, ca AI-ul să le poată folosi în conținut fără să ghicească.
function tema_despre(string $tema): string
{
    if (!in_array($tema, teme_disponibile(), true)) return '';
    $css = (string) @file_get_contents(dirname(__DIR__) . "/assets/teme/$tema.css", false, null, 0, 8000);
    if (!preg_match('#^\s*/\*(.*?)\*/#s', $css, $m)) return '';
    return trim((string) preg_replace('/[ \t]*\n[ \t]*/', "\n", $m[1]));
}

// Temele proprii: puse pe acest site de om, cu cheia de cod (unelte/tema.php), nu venite din depozitul public — lucrări
// pentru un client, care nu au ce căuta pe GitHub. Registrul lor stă în date/, pe care sincronizarea nu-l atinge; după el,
// sincronizarea le ocolește, ca o temă publică nouă cu același nume să nu scrie peste ele.
function teme_proprii(): array
{
    $r = json_citeste(config('date') . '/teme-proprii.json') ?? [];
    return array_filter($r, fn($info, $nume) => is_string($nume) && is_array($info) && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/', $nume),
        ARRAY_FILTER_USE_BOTH);
}

// Tema aleasă, doar dacă foaia ei e încă pe server (o copie pusă pe alt site poate cere o temă pe care el nu o are).
function tema_activa(): string
{
    $t = (string) config('site.tema');
    return $t !== '' && in_array($t, teme_disponibile(), true) ? $t : '';
}

function seteaza_identitate(array $campuri): array
{
    // Unele clienți MCP cu schema veche în cache trimit un câmp array/obiect ca text JSON: îl acceptăm decodat.
    foreach (['limbi', 'traduceri', 'legaturi'] as $k) {
        if (isset($campuri[$k]) && is_string($campuri[$k])) {
            $d = json_decode($campuri[$k], true);
            if (is_array($d)) $campuri[$k] = $d;
        }
    }
    $nou = [];
    if (array_key_exists('nume', $campuri)) {
        $nou['nume'] = text_simplu($campuri['nume'] ?? '', 80);
        if ($nou['nume'] === '') throw new EroareCms('numele site-ului nu poate fi gol');
    }
    if (array_key_exists('descriere', $campuri)) $nou['descriere'] = text_simplu($campuri['descriere'] ?? '', 300);
    if (array_key_exists('autor', $campuri)) $nou['autor'] = text_simplu($campuri['autor'] ?? '', 80);
    if (array_key_exists('limba', $campuri)) {
        $nou['limba'] = (string) ($campuri['limba'] ?? '');
        if (!preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $nou['limba'])) throw new EroareCms('"limba" e un cod ca "ro" sau "en-GB"');
    }
    // Limbile site-ului: prima e cea implicită (stă la /), restul primesc prefix de adresă (/en/...).
    // Listă goală sau cu o singură limbă = site monolingv. Nu se cere ca „limba" să fie prima: se aliniază singură.
    if (array_key_exists('limbi', $campuri)) {
        $nou['limbi'] = [];
        foreach ((array) ($campuri['limbi'] ?? []) as $cod) {
            $cod = (string) $cod;
            if (!preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $cod)) throw new EroareCms('fiecare cod din "limbi" e ca "ro" sau "en-GB"');
            if (!in_array($cod, $nou['limbi'], true)) $nou['limbi'][] = $cod;
        }
    }
    // Identitatea tradusă: pentru fiecare limbă, variantele de nume/descriere/subsol/nume_articole. Ce lipsește cade pe limba de bază.
    if (array_key_exists('traduceri', $campuri)) {
        $nou['traduceri'] = [];
        foreach ((array) ($campuri['traduceri'] ?? []) as $cod => $campuri_lb) {
            $cod = (string) $cod;
            if (!preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/', $cod)) throw new EroareCms('cheile din "traduceri" sunt coduri de limbă, ex. "en"');
            if (!is_array($campuri_lb)) throw new EroareCms("\"traduceri.$cod\" e un obiect cu nume/descriere/subsol/nume_articole");
            $t = [];
            foreach (CAMPURI_TRADUSE as $k) {
                if (!array_key_exists($k, $campuri_lb)) continue;
                $lung = $k === 'descriere' ? 300 : ($k === 'subsol' ? 300 : 80);
                $v = text_simplu($campuri_lb[$k] ?? '', $lung);
                if ($v !== '') $t[$k] = $v;
            }
            if ($t) $nou['traduceri'][$cod] = $t;
        }
    }
    if (array_key_exists('culoare', $campuri)) {
        $nou['culoare'] = strtolower((string) ($campuri['culoare'] ?? ''));
        if (!preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/', $nou['culoare'])) throw new EroareCms('"culoare" e un cod hex, ex. "#6d2be8"');
    }
    foreach (['logo', 'favicon', 'imagine_og'] as $k) {
        if (!array_key_exists($k, $campuri)) continue;
        $nou[$k] = trim((string) ($campuri[$k] ?? ''));
        if ($nou[$k] !== '' && !preg_match('#^/media/[a-z0-9-]+\.(jpg|png|gif|webp)$#', $nou[$k])) {
            throw new EroareCms("\"$k\" e adresa unei imagini urcate, ex. \"/media/sigla-a1b2c3d4.png\" (gol = fără $k)");
        }
        if ($nou[$k] !== '' && !is_file(dir_media() . '/' . basename($nou[$k]))) throw new EroareCms("imaginea {$nou[$k]} nu există — urc-o întâi cu urca_imagine");
    }
    if (array_key_exists('legaturi', $campuri)) $nou['legaturi'] = legaturi_valide($campuri['legaturi'] ?? []);
    if (array_key_exists('ga4', $campuri)) {
        // Doar identificatorul, nu cod. Site-ul compune singur eticheta, cu nonce-ul paginii: așa se poate măsura
        // traficul fără ca AI-ul să poată pune vreodată JavaScript în pagină.
        $nou['ga4'] = strtoupper(trim((string) ($campuri['ga4'] ?? '')));
        if ($nou['ga4'] !== '' && !preg_match('/^G-[A-Z0-9]{6,14}$/', $nou['ga4'])) {
            throw new EroareCms('"ga4" e identificatorul de măsurare Google Analytics 4, ex. "G-798XLP278H" (gol = fără măsurare). '
                . 'Nu se trimite eticheta de script, doar identificatorul.');
        }
    }
    if (array_key_exists('retea', $campuri)) {
        // Adresa indexului comun al rețelei (JSON), citit pe server: doar https, fără parametri ascunși.
        $nou['retea'] = trim((string) ($campuri['retea'] ?? ''));
        if ($nou['retea'] !== '' && !filter_var($nou['retea'], FILTER_VALIDATE_URL) || ($nou['retea'] !== '' && !preg_match('#^https://#i', $nou['retea']))) {
            throw new EroareCms('"retea" e adresa https a indexului comun al rețelei, ex. "https://simpluspv.eu/retea.json" (gol = fără bloc)');
        }
    }
    if (array_key_exists('tema', $campuri)) {
        $nou['tema'] = trim((string) ($campuri['tema'] ?? ''));
        $teme = teme_disponibile();
        if ($nou['tema'] !== '' && !in_array($nou['tema'], $teme, true)) {
            throw new EroareCms('"tema" e una dintre temele de pe server: ' . ($teme ? '"' . implode('", "', $teme) . '"' : 'nu e niciuna') . ' ("" = aspectul implicit)');
        }
    }
    // Textul din subsol, pe fiecare pagină: o mențiune care trebuie să fie peste tot (ce nu e site-ul, firma și CUI-ul).
    if (array_key_exists('subsol', $campuri)) $nou['subsol'] = text_simplu($campuri['subsol'] ?? '', 300);
    // Cine a făcut site-ul („Website realizat cu …”), pe rândul cu ©, cu link dacă are adresă. Nu e o legătură a autorului:
    // nu intră în "sameAs", nu primește rel="me" și nu apare în llms.txt, ca motoarele să nu lege realizatorul de autor.
    if (array_key_exists('realizare', $campuri)) $nou['realizare'] = text_simplu($campuri['realizare'] ?? '', 80);
    if (array_key_exists('realizare_url', $campuri)) {
        $nou['realizare_url'] = trim((string) ($campuri['realizare_url'] ?? ''));
        if ($nou['realizare_url'] !== '' && (!url_sigur($nou['realizare_url'], false, ['https', 'http']) || strlen($nou['realizare_url']) > 300)) {
            throw new EroareCms('"realizare_url" e o adresă http(s) validă, ex. "https://exemplu.ro/" (gol = mențiunea fără link)');
        }
    }
    // Cum se numesc articolele pe site („ghiduri", „rețete"): în meniu, pe prima pagină, în liste. Adresa rămâne /articole.
    if (array_key_exists('nume_articole', $campuri)) {
        $nou['nume_articole'] = text_simplu($campuri['nume_articole'] ?? '', 30);
        if ($nou['nume_articole'] !== '' && !preg_match('/^[\p{Ll}]{3,30}$/u', $nou['nume_articole'])) {
            throw new EroareCms('"nume_articole" e un singur cuvânt la plural, cu litere mici, ex. "ghiduri" (gol = "articole")');
        }
    }
    if (array_key_exists('arata_data', $campuri)) {
        $nou['arata_data'] = (string) ($campuri['arata_data'] ?? '');
        if (!in_array($nou['arata_data'], ['', 'da'], true)) throw new EroareCms('"arata_data" e "da" (data publicării apare pe pagini) sau "" (nu apare)');
    }
    // Etichetele articolelor, ca submeniu sub linkul spre articole/nume_articole (ex. „Ghiduri" > decizii, timp, ...).
    if (array_key_exists('meniu_etichete', $campuri)) {
        $nou['meniu_etichete'] = (string) ($campuri['meniu_etichete'] ?? '');
        if (!in_array($nou['meniu_etichete'], ['', 'da'], true)) {
            throw new EroareCms('"meniu_etichete" e "da" (etichetele articolelor apar ca submeniu în antet) sau "" (nu apar, implicit)');
        }
    }
    // GA4 fără banner de consimțământ (cum era înainte de 0.23): doar la cererea proprietarului, care răspunde de acord.
    if (array_key_exists('ga4_fara_acord', $campuri)) {
        $nou['ga4_fara_acord'] = (string) ($campuri['ga4_fara_acord'] ?? '');
        if (!in_array($nou['ga4_fara_acord'], ['', 'da'], true)) {
            throw new EroareCms('"ga4_fara_acord" e "da" (GA4 se încarcă direct, fără banner) sau "" (bannerul de consimțământ, implicit)');
        }
    }
    // GA4 cu Consent Mode v2: eticheta se încarcă de la început, dar cu stocarea refuzată; fără cookie-uri până la „Accept".
    if (array_key_exists('ga4_mod_acord', $campuri)) {
        $nou['ga4_mod_acord'] = (string) ($campuri['ga4_mod_acord'] ?? '');
        if (!in_array($nou['ga4_mod_acord'], ['', 'da'], true)) {
            throw new EroareCms('"ga4_mod_acord" e "da" (Consent Mode v2: GA4 trimite semnale anonime fără cookie-uri înainte de acord) sau "" (nimic de la Google până la „Accept", implicit)');
        }
    }
    if (!$nou) throw new EroareCms('trimite cel puțin un câmp: nume, descriere, autor, limba, culoare, logo, favicon, tema, legaturi, ga4, '
        . 'subsol, realizare, realizare_url, nume_articole, arata_data, meniu_etichete, ga4_fara_acord sau ga4_mod_acord');

    return cu_blocare(function () use ($nou) {
        $fisier = dir_date() . '/site.json';
        $inainte = identitate_site();
        $salvat = json_citeste($fisier) ?? [];
        $dupa = [];
        foreach (CAMPURI_IDENTITATE as $k) $dupa[$k] = $nou[$k] ?? $inainte[$k];
        if ($dupa === $inainte) return ['operatie' => 'neschimbat', 'site' => $inainte];
        $versiune = null;
        if (is_file($fisier)) {
            $dir = dir_date('versiuni/site');
            $versiune = date('Ymd-His');
            for ($n = 2; is_file("$dir/$versiune.json"); $n++) $versiune = date('Ymd-His') . '-' . $n;
            if (!copy($fisier, "$dir/$versiune.json")) throw new EroareCms('nu am putut salva versiunea anterioară — scrierea a fost oprită');
        }
        $json = json_text(array_intersect_key($nou + $salvat, array_flip(CAMPURI_IDENTITATE)) + ['actualizat' => date('c')], true);
        if (!scrie_atomic($fisier, $json)) throw new EroareCms('scrierea pe disc a eșuat');
        return ['operatie' => 'actualizat', 'site' => $dupa, 'inainte' => $inainte, 'versiune_anterioara' => $versiune,
                'atentie' => 'schimbarea e deja vizibilă pe tot site-ul', 'amprenta' => hash('sha256', $json)];
    });
}

// --- redirecționări (date/redirectionari.json) ------------------------------------------------
// Pentru adrese schimbate și pentru site-uri vechi mutate aici: /vechi → /nou, 301. Doar spre adrese de pe acest site.
// Se aplică numai când la adresa veche nu mai e nimic (în locul paginii 404).

const PREFIXE_REZERVATE = ['/mcp', '/mcp.php', '/app', '/date', '/media', '/assets', '/sabloane', '/jurnal.php', '/index.php',
    '/sitemap.xml', '/feed.xml', '/robots.txt', '/llms.txt', '/cauta', '/previzualizare', '/articole', '/eticheta', '/.well-known', '/fisiere'];

function cale_redirectionare($v, string $camp): string
{
    $v = trim((string) $v);
    if (preg_match('#^https?://#i', $v)) {   // adresa întreagă de pe site-ul vechi: contează doar calea
        $p = parse_url($v);
        $v = ($p['path'] ?? '/') . (isset($p['query']) ? '?' . $p['query'] : '');
    }
    if ($v === '' || $v[0] !== '/' || strlen($v) > 300 || preg_match('#^//|[\x00-\x20\x7F\\\\]#', $v)) {
        throw new EroareCms("\"$camp\" e o cale de pe site, ex. \"/despre-noi.html\" (fără spații, cel mult 300 de caractere)");
    }
    [$cale, $query] = array_pad(explode('?', $v, 2), 2, '');
    $cale = rawurldecode($cale);
    if (preg_match('#[\x00-\x1F\x7F]|(^|/)\.\.?(/|$)#', $cale)) throw new EroareCms("\"$camp\" conține caractere sau segmente nepermise");
    $cale = rtrim($cale, '/') ?: '/';
    return $cale . ($query !== '' ? '?' . $query : '');
}

function citeste_redirectionari(): array
{
    return json_citeste(config('date') . '/redirectionari.json') ?? [];
}

// $la gol = scoate redirecționarea.
function seteaza_redirectionare($de, $la): array
{
    $de = cale_redirectionare($de, 'de');
    $cale_de = explode('?', $de, 2)[0];
    if ($cale_de === '/') throw new EroareCms('prima pagină nu se poate redirecționa');
    foreach (PREFIXE_REZERVATE as $p) {
        // sub /articole/ site-ul nu servește nimic: acolo stăteau articolele unui blog mutat (ex. un slug vechi prea lung)
        $sub = strpos($cale_de, $p . '/') === 0 && $p !== '/articole';
        if ($cale_de === $p || $sub) throw new EroareCms("adresa $de e folosită de site și nu se poate redirecționa");
    }
    $sterge = $la === null || trim((string) $la) === '';
    if (!$sterge) {
        $gazda = parse_url(trim((string) $la), PHP_URL_HOST);
        if ($gazda !== null && strtolower((string) $gazda) !== strtolower((string) parse_url(url_site(), PHP_URL_HOST))) {
            throw new EroareCms('"la" trebuie să fie o adresă de pe acest site (ex. "/despre"), nu de pe alt domeniu');
        }
        $la = cale_redirectionare($la, 'la');
        if ($la === $de) throw new EroareCms('adresa țintă e aceeași cu cea veche');
    }
    return cu_blocare(function () use ($de, $la, $sterge, $cale_de) {
        $fisier = dir_date() . '/redirectionari.json';
        $toate = citeste_redirectionari();
        if ($sterge) {
            if (!isset($toate[$de])) throw new EroareCms("nu există o redirecționare de la $de");
            unset($toate[$de]);
        } else {
            if (($toate[$de]['la'] ?? null) === $la) return ['operatie' => 'neschimbat', 'de' => $de, 'la' => $la];
            $toate[$de] = ['la' => $la, 'creat' => date('c')];
            for ($pas = $de, $vazute = []; isset($toate[$pas]); $pas = $toate[$pas]['la']) {   // lanțul nu are voie să se închidă
                if (isset($vazute[$pas])) throw new EroareCms("redirecționarea ar face o buclă: $de → … → $pas");
                $vazute[$pas] = true;
            }
        }
        $versiune = null;
        if (is_file($fisier)) {
            $dir = dir_date('versiuni/redirectionari');
            $versiune = date('Ymd-His');
            for ($n = 2; is_file("$dir/$versiune.json"); $n++) $versiune = date('Ymd-His') . '-' . $n;
            if (!copy($fisier, "$dir/$versiune.json")) throw new EroareCms('nu am putut salva versiunea anterioară — scrierea a fost oprită');
        }
        ksort($toate);
        $json = json_text($toate ?: new stdClass(), true);
        if (!scrie_atomic($fisier, $json)) throw new EroareCms('scrierea pe disc a eșuat');
        $rez = ['operatie' => $sterge ? 'scoasă' : 'adăugată', 'de' => $de, 'la' => $sterge ? null : $la,
                'versiune_anterioara' => $versiune, 'amprenta' => hash('sha256', $json)];
        $slug = ltrim($cale_de, '/');
        if (!$sterge && slug_valid($slug) && (citeste_element('pagina', $slug) || citeste_element('articol', $slug))) {
            $rez['atentie'] = "la $cale_de există o pagină sau un articol: redirecționarea se aplică doar dacă elementul dispare de pe site";
        }
        return $rez;
    });
}

function cauta_redirectionare(string $cale, string $query): ?string
{
    $toate = citeste_redirectionari();
    $cale = rtrim($cale, '/') ?: '/';
    if ($query !== '' && isset($toate["$cale?$query"]['la'])) return (string) $toate["$cale?$query"]['la'];
    return isset($toate[$cale]['la']) ? (string) $toate[$cale]['la'] : null;
}

// --- căutarea pentru vizitatori ----------------------------------------------------------------
// Doar ce se vede pe site. Fără diacritice în căutare: „sedinta" găsește și „ședința".

const DIACRITICE = ['ă' => 'a', 'â' => 'a', 'î' => 'i', 'ș' => 's', 'ş' => 's', 'ț' => 't', 'ţ' => 't',
                    'Ă' => 'a', 'Â' => 'a', 'Î' => 'i', 'Ș' => 's', 'Ş' => 's', 'Ț' => 't', 'Ţ' => 't'];

function model_fara_diacritice(string $cuvant): string
{
    $clase = ['a' => '[aăâ]', 'i' => '[iî]', 's' => '[sșş]', 't' => '[tțţ]'];
    $r = '';
    foreach (preg_split('//u', $cuvant, -1, PREG_SPLIT_NO_EMPTY) ?: [] as $c) $r .= $clase[$c] ?? preg_quote($c, '/');
    return $r;
}

// Căutarea vizitatorilor e singura pagină publică ce scanează tot conținutul, deci are un plafon:
// primii 200 KB dintr-un element. Altfel, câteva articole foarte lungi ar transforma /cauta în pârghie de CPU.
const CAUTARE_MAX_OCTETI = 200000;

function text_simplu_element(array $e): string
{
    $html = substr((string) ($e['continut_html'] ?? ''), 0, CAUTARE_MAX_OCTETI);
    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('<', ' <', $html)),
        ENT_QUOTES | ENT_HTML5, 'UTF-8')));
}

function cauta_public(string $q): array
{
    $q = strtolower(strtr(text_simplu($q, 100), DIACRITICE));
    $cuvinte = array_slice(array_values(array_unique(array_filter(preg_split('/\s+/u', $q) ?: [], fn($c) => strlen($c) >= 2))), 0, 8);
    if (!$cuvinte) return ['modele' => [], 'rezultate' => []];
    $modele = array_map('model_fara_diacritice', $cuvinte);
    $rez = [];
    foreach (array_keys(TIPURI) as $tip) {
        foreach (listeaza_elemente($tip, 'vizibil') as $e) {
            $text = text_simplu_element($e);
            $tot = ($e['titlu'] ?? '') . ' ' . ($e['descriere'] ?? '') . ' ' . $text;
            $scor = 0;
            foreach ($modele as $m) {
                if (!preg_match("/$m/iu", $tot)) continue 2;
                if (preg_match("/$m/iu", (string) ($e['titlu'] ?? ''))) $scor += 10;
                $scor += min(5, preg_match_all("/$m/iu", $text));
            }
            $fragment = '';
            foreach ($modele as $m) {
                if (preg_match('/\S.{0,90}' . $m . '.{0,140}/isu', ' ' . $text, $g)) { $fragment = trim($g[0]); break; }
            }
            $rez[] = ['e' => $e, 'scor' => $scor, 'fragment' => $fragment !== '' ? '…' . $fragment . '…' : (string) ($e['descriere'] ?? '')];
        }
    }
    usort($rez, fn($a, $b) => [$b['scor'], (string) ($b['e']['publicat_la'] ?? '')] <=> [$a['scor'], (string) ($a['e']['publicat_la'] ?? '')]);
    return ['modele' => $modele, 'rezultate' => array_slice($rez, 0, 50)];
}

// Textul, cu potrivirile marcate: fiecare bucată e escapată separat, deci nimic din text nu devine HTML.
function evidentiaza(string $text, array $modele): string
{
    if (!$modele) return esc($text);
    $parti = preg_split('/(' . implode('|', $modele) . ')/iu', $text, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$text];
    $html = '';
    foreach ($parti as $i => $p) $html .= $i % 2 ? '<mark>' . esc($p) . '</mark>' : esc($p);
    return $html;
}

// --- export: tot conținutul, pentru copia de siguranță (unelte/copie.php) -----------------------

function exporta_continut(): array
{
    $rez = ['format' => 'mini-cms-mcp/export', 'versiune' => MINICMS_VERSIUNE, 'exportat_la' => date('c'),
            'site' => ['url' => url_site()] + identitate_site()];
    foreach (TIPURI as $tip => $plural) $rez[$plural] = listeaza_elemente($tip);
    $rez['redirectionari'] = citeste_redirectionari() ?: new stdClass();
    $rez['imagini'] = [];
    foreach (listeaza_imagini() as $i) $rez['imagini'][] = $i + ['amprenta' => hash_file('sha256', dir_media() . '/' . $i['nume'])];
    $rez['fisiere'] = [];
    foreach (listeaza_fisiere() as $f) $rez['fisiere'][] = $f + ['amprenta' => hash_file('sha256', dir_fisiere() . '/' . $f['nume'])];
    return $rez;
}

// --- previzualizarea ciornelor ---------------------------------------------------------------
// Un link semnat, valabil un timp scurt: /previzualizare/<slug>?e=<expirare>&s=<semnătură>.
// Cheia de semnare stă în date/securitate/ și se creează la prima cerere de link.

function cheie_previzualizare(bool $creeaza): string
{
    $f = config('date') . '/securitate/previzualizare.cheie';
    $cheie = is_file($f) ? trim((string) file_get_contents($f)) : '';
    if ($cheie === '' && $creeaza) {
        $f = dir_date('securitate') . '/previzualizare.cheie';
        $cheie = bin2hex(random_bytes(32));
        if (!scrie_atomic($f, $cheie)) throw new EroareCms('nu am putut crea cheia de previzualizare');
    }
    return $cheie;
}

// Aprobarea la publicare: previzualizeaza întoarce un token semnat (HMAC) pe tip|slug|amprenta conținutului|expirare, iar publica
// îl cere. Dacă textul s-a schimbat după previzualizare, amprenta nu mai corespunde și tokenul nu mai merge: se previzualizează iar.
// Tokenul dovedește că previzualizarea a fost cerută pentru exact acest conținut, nu că omul a deschis linkul.
const APROBARE_SECUNDE = 86400;

function amprenta_continut(array $e): string
{
    $campuri = [];
    foreach (['tip', 'slug', 'titlu', 'descriere', 'continut_html', 'etichete', 'imagine', 'imagine_alt', 'limba', 'grup', 'meniu', 'parinte', 'autor', 'eveniment'] as $c) {
        $campuri[$c] = $e[$c] ?? null;
    }
    return hash('sha256', (string) json_encode($campuri, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
}

function token_aprobare(string $tip, string $slug, string $amprenta, int $expira, string $cheie): string
{
    return $expira . '.' . hash_hmac('sha256', "aprobare|$tip|$slug|$amprenta|$expira", $cheie);
}

function verifica_aprobare(array $e, ?string $token): void
{
    $tip = (string) ($e['tip'] ?? '');
    $slug = (string) ($e['slug'] ?? '');
    $indrumare = 'cheamă previzualizeaza pentru acest element, arată-i omului linkul, iar după acordul lui trimite "aprobare" (token_aprobare din răspuns) la publica';
    if ($token === null || trim($token) === '') throw new EroareCms("publicarea cere \"aprobare\": $indrumare");
    $cheie = cheie_previzualizare(false);
    if ($cheie === '' || !preg_match('/^([0-9]{9,11})\.([0-9a-f]{64})$/', trim($token), $m)) {
        throw new EroareCms("\"aprobare\" nu e un token valid: $indrumare");
    }
    $expira = (int) $m[1];
    if ($expira < time()) throw new EroareCms("tokenul de aprobare a expirat: $indrumare");
    if (!hash_equals(token_aprobare($tip, $slug, amprenta_continut($e), $expira, $cheie), $expira . '.' . $m[2])) {
        throw new EroareCms("tokenul de aprobare nu se potrivește cu conținutul de acum (s-a schimbat după previzualizare, sau e al altui element): $indrumare");
    }
}

function link_previzualizare(string $tip, string $slug, int $minute): array
{
    verifica_tip_slug($tip, $slug);
    $e = citeste_element($tip, $slug);
    if ($e === null) throw new EroareCms("nu există $tip cu slugul \"$slug\"");
    $minute = max(5, min(1440, $minute));
    $expira = time() + $minute * 60;
    $semn = hash_hmac('sha256', "$slug|$expira", cheie_previzualizare(true));
    $aprobare_expira = time() + APROBARE_SECUNDE;
    return ['url' => url_absolut("/previzualizare/$slug?e=$expira&s=$semn"), 'expira' => date('c', $expira),
            'stare' => $e['stare'] ?? '', 'pe_site' => e_vizibil($e),
            'token_aprobare' => token_aprobare($tip, $slug, amprenta_continut($e), $aprobare_expira, cheie_previzualizare(true)),
            'token_expira' => date('c', $aprobare_expira),
            'atentie' => 'linkul arată elementul exact ca pe site, cu oricine îl primește, până la expirare. '
                . 'token_aprobare se trimite la publica DOAR după ce omul a văzut previzualizarea și a aprobat; se leagă de conținutul de acum: '
                . 'dacă mai modifici elementul, ceri alt link'];
}

function previzualizare_valida(string $slug, int $expira, string $semn): bool
{
    $cheie = cheie_previzualizare(false);
    if ($cheie === '' || $expira < time() || $expira > time() + 86400 + 60) return false;
    return hash_equals(hash_hmac('sha256', "$slug|$expira", $cheie), $semn);
}

function cauta_elemente(string $text, ?string $tip): array
{
    $text = text_simplu($text, 100);
    if (strlen($text) < 2) throw new EroareCms('textul căutat trebuie să aibă cel puțin 2 caractere');
    $model = '/.{0,60}' . preg_quote($text, '/') . '.{0,100}/isu';   // potrivirea cu context, pe caractere, nu pe octeți
    $rez = [];
    foreach ($tip ? [$tip] : array_keys(TIPURI) as $t) {
        foreach (listeaza_elemente($t) as $e) {
            $simplu = (string) preg_replace('/\s+/u', ' ', ($e['titlu'] ?? '') . ' — ' . ($e['descriere'] ?? '') . ' — '
                . html_entity_decode(strip_tags((string) ($e['continut_html'] ?? '')), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if (!preg_match($model, $simplu, $m)) continue;
            $r = rezumat_element($e);
            $r['fragment'] = '…' . $m[0] . '…';
            $rez[] = $r;
        }
    }
    return $rez;
}
