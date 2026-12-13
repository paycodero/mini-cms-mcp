// Consimțământul pentru măsurare (GA4). Până când vizitatorul apasă „Accept", de la Google nu se încarcă nimic:
// nici scriptul, nici cookie-urile. Alegerea stă în browser (localStorage), nu într-un cookie, și se schimbă din
// „Setări cookie", în subsol. Identificatorul GA4 vine din atributul data-ga4, pus de șablon (nu din conținut).
//
// Registrul de acord (0.30.0): fiecare alegere se trimite și serverului (POST /acord), cu un cod generat aici și
// păstrat lângă alegere, ca site-ul să poată dovedi acordul și momentul lui (Legea 506/2004, art. 4 alin. (5^6)).
// Un „da" salvat de o versiune mai veche, fără cod, nu are dovadă pe server: bannerul se arată din nou și GA4
// nu pornește până la o alegere nouă.
(function () {
  var CHEIE = 'minicms-consimtamant-ga4';
  var CHEIE_COD = 'minicms-consimtamant-ga4-cod';
  var eticheta = document.currentScript;
  var id = eticheta ? eticheta.getAttribute('data-ga4') : '';
  var banner = document.getElementById('consimtamant');
  if (!id || !banner) return;

  function citeste(k) { try { return localStorage.getItem(k); } catch (e) { return null; } }
  function scrie(k, v) { try { localStorage.setItem(k, v); } catch (e) {} }

  function codNou() {
    var b = new Uint8Array(16), s = '';
    (window.crypto || window.msCrypto).getRandomValues(b);
    for (var i = 0; i < b.length; i++) s += (b[i] < 16 ? '0' : '') + b[i].toString(16);
    return s;
  }
  function codulAlegerii() {
    var c = citeste(CHEIE_COD);
    if (!c || !/^[a-f0-9]{32}$/.test(c)) { c = codNou(); scrie(CHEIE_COD, c); }
    return c;
  }
  function arataCodul() {
    var c = citeste(CHEIE_COD), p = banner.querySelector('.consimtamant-cod');
    if (!p || !c) return;
    p.querySelector('code').textContent = c;
    p.hidden = false;
  }

  // Trimiterea nu oprește nimic: dacă nu ajunge (fără rețea), alegerea rămâne în browser ca până acum.
  function trimite(alegere) {
    var corp = JSON.stringify({ id: codulAlegerii(), alegere: alegere, versiune: banner.getAttribute('data-versiune') || '',
      pagina: location.pathname });
    try {
      if (navigator.sendBeacon && navigator.sendBeacon('/acord', new Blob([corp], { type: 'application/json' }))) return;
    } catch (e) {}
    try { fetch('/acord', { method: 'POST', body: corp, headers: { 'Content-Type': 'application/json' }, keepalive: true, credentials: 'same-origin' }); } catch (e) {}
  }

  // Consent Mode v2 (data-mod="da"): eticheta se încarcă de la început, cu stocarea refuzată. Fără cookie-uri și fără identificator,
  // Google primește doar semnale anonime de vizită; la „Accept" trece pe acordat și măsurarea devine completă. Reclamele rămân
  // mereu refuzate: site-ul nu face reclame.
  var mod = eticheta && eticheta.getAttribute('data-mod') === 'da';

  var pornit = false;
  function porneste(acordat) {
    if (pornit) return;
    pornit = true;
    window.dataLayer = window.dataLayer || [];
    window.gtag = function () { window.dataLayer.push(arguments); };
    if (mod) {
      window.gtag('consent', 'default', {
        analytics_storage: acordat ? 'granted' : 'denied',
        ad_storage: 'denied', ad_user_data: 'denied', ad_personalization: 'denied'
      });
    }
    window.gtag('js', new Date());
    window.gtag('config', id);
    var s = document.createElement('script');
    s.async = true;
    s.src = 'https://www.googletagmanager.com/gtag/js?id=' + encodeURIComponent(id);
    document.head.appendChild(s);
  }
  function actualizeaza(acordat) {
    if (pornit && window.gtag) window.gtag('consent', 'update', { analytics_storage: acordat ? 'granted' : 'denied' });
  }

  // La refuz, cookie-urile puse de GA4 la un acord anterior (_ga, _ga_<id>) se șterg. GA4 le pune pe domeniul cel mai
  // larg pe care îl poate folosi (pe cms.paycode.ro, pe .paycode.ro), deci se încearcă fiecare domeniu părinte al gazdei.
  function stergeCookieGa() {
    var parti = location.hostname.split('.'), domenii = [''];
    for (var i = 0; i < parti.length - 1; i++) {
      var d = parti.slice(i).join('.');
      domenii.push(';domain=' + d, ';domain=.' + d);
    }
    document.cookie.split(';').forEach(function (c) {
      var nume = c.split('=')[0].trim();
      if (!/^_ga/.test(nume)) return;
      domenii.forEach(function (d) {
        document.cookie = nume + '=;expires=Thu, 01 Jan 1970 00:00:00 GMT;path=/' + d;
      });
    });
  }

  // Butonul „Retrage acordul" din subsol: se vede doar după un „Accept" și retrage acordul dintr-un singur clic,
  // la fel de simplu cum a fost dat (Legea 506/2004, art. 4 alin. (5^5)). „Setări cookie" rămâne pentru a revedea alegerea.
  var retrage = document.querySelectorAll('[data-consimtamant-retrage]');
  function arataRetragerea(da) { retrage.forEach(function (b) { b.hidden = !da; }); }
  retrage.forEach(function (b) { b.addEventListener('click', function () { alege('nu'); }); });

  banner.addEventListener('click', function (ev) {
    var b = ev.target.closest('[data-consimtamant]');
    if (!b) return;
    alege(b.getAttribute('data-consimtamant') === 'da' ? 'da' : 'nu');
  });

  function alege(alegere) {
    scrie(CHEIE, alegere);
    trimite(alegere);
    banner.hidden = true;
    arataRetragerea(alegere === 'da');
    if (alegere === 'da') { window['ga-disable-' + id] = false; if (pornit) actualizeaza(true); else porneste(true); return; }
    // Eticheta deja încărcată poate rescrie _ga_<id> până la reîncărcare: o oprim întâi (opțiunea Google „ga-disable-<id>"),
    // apoi ștergem cookie-urile; la pagina următoare se șterg din nou, dacă au apucat să reapară.
    window['ga-disable-' + id] = true;
    stergeCookieGa();
    if (mod) { actualizeaza(false); return; }   // cu Consent Mode, refuzul se comunică etichetei; nu e nevoie de reîncărcare
    if (pornit) location.reload();   // scriptul Google deja încărcat nu se poate descărca altfel
  }

  document.querySelectorAll('[data-consimtamant-deschide]').forEach(function (b) {
    b.addEventListener('click', function () { arataCodul(); banner.hidden = false; });
  });

  var ales = citeste(CHEIE);
  var areCod = /^[a-f0-9]{32}$/.test(citeste(CHEIE_COD) || '');
  if (ales === 'da' && areCod) { porneste(true); arataRetragerea(true); }
  else {
    if (ales === 'nu') stergeCookieGa();   // după refuz nu rămâne niciun cookie Google, nici dintr-un acord vechi
    if (mod) porneste(false);   // înainte de acord și după refuz: eticheta rulează, dar fără stocare
    if (ales !== 'nu') banner.hidden = false;   // nicio alegere, sau un „da" vechi fără dovadă pe server
  }
})();
