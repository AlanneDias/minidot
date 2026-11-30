/*!
 * Minidot · rastreamento leve de visitas e cliques de contato.
 * Uso (antes de </body>):
 *   <script defer src="https://minidot.me/assets/track.js" data-site="CHAVE_DO_SITE"></script>
 * Nao usa cookies, mas GUARDA UM IDENTIFICADOR ALEATORIO no localStorage do
 * navegador para contar visitantes unicos -- isso e armazenamento no dispositivo,
 * nao "ausencia de rastreamento". Avalie aviso/consentimento conforme a LGPD.
 * Respeita "Do Not Track" e Global Privacy Control.
 * Cliques manuais: window.minidot.track('whatsapp') ou atributo data-mdot="whatsapp".
 */
(function () {
  'use strict';
  // Endpoint proprio (MySQL). Antes era a RPC track_event do Supabase.
  // Absoluto para funcionar a partir do dominio de cada cliente.
  var ENDPOINT = 'https://minidot.me/api/track';

  var script = document.currentScript || document.querySelector('script[data-site]');
  var key = script && script.getAttribute('data-site');
  var noop = { track: function () {} };
  if (!key) { window.minidot = noop; return; }

  var host = location.hostname.toLowerCase();
  var isLocal = /^(localhost|127\.0\.0\.1|\[::1\])$/.test(host) || host.slice(-6) === '.local';
  if (isLocal && script.getAttribute('data-dev') === null) { window.minidot = noop; return; }
  if (navigator.globalPrivacyControl === true || navigator.doNotTrack === '1' || window.doNotTrack === '1') {
    window.minidot = noop; return;
  }

  function store(kind) { try { var s = window[kind]; s.setItem('_mdot', '1'); s.removeItem('_mdot'); return s; } catch (e) { return null; } }
  var ls = store('localStorage'), ss = store('sessionStorage');

  function randomId() {
    var a = new Uint8Array(12);
    (window.crypto || window.msCrypto).getRandomValues(a);
    return Array.prototype.map.call(a, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
  }
  var visitor = (ls && ls.getItem('mdot_v')) || (ss && ss.getItem('mdot_v'));
  if (!visitor) { visitor = randomId(); (ls || ss) && (ls || ss).setItem('mdot_v', visitor); }

  // Origem da visita, fixada por sessão (navegação interna mantém a origem inicial).
  var SOURCES = [
    [/(^|\.)instagram\.com$|^l\.instagram\.com$/, 'instagram'],
    [/(^|\.)facebook\.com$|^fb\.me$|(^|\.)fb\.com$/, 'facebook'],
    [/(^|\.)whatsapp\.(com|net)$|^wa\.me$/, 'whatsapp'],
    [/(^|\.)google\.[a-z.]+$/, 'google'],
    [/(^|\.)bing\.com$/, 'bing'],
    [/(^|\.)tiktok\.com$/, 'tiktok'],
    [/(^|\.)youtube\.com$|^youtu\.be$/, 'youtube'],
    [/(^|\.)linkedin\.com$|^lnkd\.in$/, 'linkedin'],
    [/(^|\.)(t\.co|twitter\.com|x\.com)$/, 'x'],
    [/(^|\.)linktr\.ee$/, 'linktree']
  ];
  function detectSource() {
    var p = new URLSearchParams(location.search);
    var utm = p.get('utm_source') || p.get('ref') && 'indicacao';
    if (utm) return String(utm).toLowerCase().slice(0, 40);
    var ref = '';
    try { ref = document.referrer ? new URL(document.referrer).hostname.toLowerCase() : ''; } catch (e) {}
    if (!ref || ref === host) return 'direto';
    for (var i = 0; i < SOURCES.length; i++) if (SOURCES[i][0].test(ref)) return SOURCES[i][1];
    return ref.replace(/^www\./, '').slice(0, 40);
  }
  var source = ss && ss.getItem('mdot_s');
  if (!source) { source = detectSource(); ss && ss.setItem('mdot_s', source); }

  function device() {
    var ua = navigator.userAgent || '';
    if (/iPad|Tablet|PlayBook|Silk/i.test(ua) || (/Android/i.test(ua) && !/Mobile/i.test(ua)) ||
        (navigator.maxTouchPoints > 1 && /Macintosh/.test(ua))) return 'tablet';
    if (/Mobi|iPhone|iPod|Android|IEMobile|Opera Mini/i.test(ua)) return 'mobile';
    return 'desktop';
  }
  var dev = device();

  function send(type, target) {
    var body = JSON.stringify({
      key: key, type: type, visitor: visitor,
      path: (location.pathname || '/').slice(0, 300),
      source: source, device: dev, target: target || null, host: host
    });
    try {
      fetch(ENDPOINT, {
        method: 'POST', keepalive: true, mode: 'cors', credentials: 'omit',
        headers: { 'Content-Type': 'application/json' },
        body: body
      }).catch(function () {});
    } catch (e) {}
  }

  function classify(el) {
    var manual = el.getAttribute('data-mdot');
    if (manual) return manual;
    var href = (el.getAttribute('href') || '').trim().toLowerCase();
    if (!href) return null;
    if (/^whatsapp:|\/\/(wa\.me|api\.whatsapp\.com|web\.whatsapp\.com|chat\.whatsapp\.com)/.test(href)) return 'whatsapp';
    if (/\/\/(www\.)?instagram\.com|^instagram:/.test(href)) return 'instagram';
    if (/^tel:/.test(href)) return 'telefone';
    if (/^mailto:/.test(href)) return 'email';
    if (/\/\/(maps\.app\.goo\.gl|goo\.gl\/maps|maps\.google\.|www\.google\.[a-z.]+\/maps|(www\.)?waze\.com|maps\.apple\.com)/.test(href) || /^geo:/.test(href)) return 'mapa';
    return null;
  }

  var lastClick = 0;
  document.addEventListener('click', function (e) {
    var el = e.target && e.target.closest ? e.target.closest('a[href],[data-mdot]') : null;
    if (!el) return;
    var target = classify(el);
    if (!target) return;
    var now = Date.now();
    if (now - lastClick < 800) return; // evita duplo clique contado duas vezes
    lastClick = now;
    send('click', target);
  }, true);

  window.minidot = { track: function (target) { send('click', target || 'outro'); } };

  if (document.visibilityState === 'prerender') {
    document.addEventListener('visibilitychange', function once() {
      if (document.visibilityState !== 'prerender') { document.removeEventListener('visibilitychange', once); send('pageview'); }
    });
  } else {
    send('pageview');
  }
})();
