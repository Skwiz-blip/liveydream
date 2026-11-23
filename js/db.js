/* Accès à la base : l'API PHP + MySQL de Live Y Dream (api/, chez Afrique.host) ou, avant la bascule, Supabase.
   Les deux répondent aux mêmes adresses (/rest/v1, /auth/v1, /storage/v1) : seul js/config.js change. */
(function () {
  var CONF = window.LYD_API || window.LYD_SUPABASE || {};
  var BASE = String(CONF.url || '').replace(/\/+$/, '');
  var PHP = !!window.LYD_API;
  var KEY = CONF.key || (PHP ? 'lyd' : '');
  var SESSION = 'lyd_sb_session';
  var refreshing = null;

  
  function readSession() {
    try {
      var raw = sessionStorage.getItem(SESSION) || localStorage.getItem(SESSION);
      return raw ? JSON.parse(raw) : null;
    } catch (e) { return null; }
  }
  function writeSession(s, remember) {
    if (remember === undefined) { var old = readSession(); remember = !!(old && old.remember); }
    var data = {
      access_token: s.access_token, refresh_token: s.refresh_token,
      expires_at: s.expires_at || Math.floor(Date.now() / 1000) + (s.expires_in || 3600),
      user: s.user || null, remember: !!remember
    };
    try {
      sessionStorage.removeItem(SESSION); localStorage.removeItem(SESSION);
      (remember ? localStorage : sessionStorage).setItem(SESSION, JSON.stringify(data));
    } catch (e) {}
    return data;
  }
  function clearSession() {
    try { sessionStorage.removeItem(SESSION); localStorage.removeItem(SESSION); } catch (e) {}
  }
 
  var MESSAGES = {
    invalid_credentials: 'Email ou mot de passe incorrect.',
    email_not_confirmed: "Adresse email pas encore confirmée : ouvrez le lien reçu par email, puis reconnectez-vous.",
    user_already_exists: 'Un compte existe déjà avec cette adresse email.',
    email_exists: 'Un compte existe déjà avec cette adresse email.',
    weak_password: 'Mot de passe trop faible : choisissez-en un plus long.',
    same_password: "Le nouveau mot de passe doit être différent de l'ancien.",
    over_email_send_rate_limit: "Trop d'emails envoyés : réessayez dans une heure.",
    over_request_rate_limit: 'Trop de tentatives : réessayez dans quelques minutes.',
    signup_disabled: 'La création de compte est fermée.',
    email_address_invalid: "Cette adresse email n'est pas acceptée.",
    session_not_found: 'Votre session a expiré : reconnectez-vous.',
    refresh_token_not_found: 'Votre session a expiré : reconnectez-vous.',
    otp_expired: 'Ce lien a expiré ou a déjà servi : demandez-en un nouveau.'
  };
  function failure(status, body) {
    var b = body || {}, code = b.error_code || b.code || b.error || '';
    var text = MESSAGES[code] || '';
    if (!text && /invalid login credentials/i.test(b.msg || b.error_description || '')) text = MESSAGES.invalid_credentials;
    if (!text && code === '42501') text = "Action refusée : votre compte n'a pas les droits nécessaires.";
    if (!text && code === '23505') text = 'Cet élément existe déjà.';
    if (!text && status === 429) text = MESSAGES.over_request_rate_limit;
    if (!text) text = b.message || b.msg || b.error_description || ('Erreur de la base (' + status + ').');
    var err = new Error(text);
    err.status = status;
    err.code = String(code);
    return err;
  }

  /* ---------- Appels ---------- */
  function call(method, path, body, o) {
    o = o || {};
    if (!BASE || !KEY) {
      var missing = new Error('Base de données non configurée : js/config.js est absent (voir .env.example).');
      missing.status = 0;
      missing.code = 'config';
      return Promise.reject(missing);
    }
    var t = o.anon ? Promise.resolve(null) : token();
    return t.then(function (tok) {
      var headers = { apikey: KEY, Accept: 'application/json' };
      if (body !== undefined) headers['Content-Type'] = 'application/json';
      if (tok) headers.Authorization = 'Bearer ' + tok;
      if (o.prefer) headers.Prefer = o.prefer;
      /* Délai d'abandon : 12 secondes, ou plus pour les gros échanges (o.timeout) */
      var limit = o.timeout || 12000, stop = window.AbortController ? new AbortController() : null, late = false;
      var timer = stop && setTimeout(function () { late = true; stop.abort(); }, limit);
      return fetch(BASE + path, { method: method, headers: headers, body: body === undefined ? undefined : JSON.stringify(body), signal: stop ? stop.signal : undefined }).then(function (r) {
        clearTimeout(timer);
        return r;
      }, function () {
        clearTimeout(timer);
        var err = new Error(late ? 'La base ne répond pas (plus de ' + Math.round(limit / 1000) + ' secondes) : vérifiez la connexion internet, puis réessayez.' : 'Connexion à la base impossible : vérifiez la connexion internet, puis réessayez.');
        err.status = 0;
        err.code = 'network';
        throw err;
      });
    }).then(function (r) {
      return r.text().then(function (txt) {
        var j = null;
        try { j = txt ? JSON.parse(txt) : null; } catch (e) {}
        if (!r.ok) throw failure(r.status, j);
        return j;
      });
    });
  }
  /* Jeton de l'équipe, renouvelé une minute avant expiration ; null pour un visiteur */
  function token() {
    var s = readSession();
    if (!s || !s.access_token) return Promise.resolve(null);
    if (s.expires_at * 1000 - 60000 > Date.now()) return Promise.resolve(s.access_token);
    if (!refreshing) {
      refreshing = call('POST', '/auth/v1/token?grant_type=refresh_token', { refresh_token: s.refresh_token }, { anon: true }).then(function (n) {
        refreshing = null;
        return writeSession(n).access_token;
      }, function (e) {
        refreshing = null;
        if (e.status && e.status < 500) clearSession();
        throw e;
      });
    }
    return refreshing;
  }
  /* API PHP : pas de temps réel, l'admin demande les nouveautés toutes les 20 secondes (page affichée seulement).
     Même forme d'avis que Supabase Realtime : { type: 'INSERT', table, record }. */
  function poll(tables, onChange) {
    var since = {}, timer = null, closed = false, busy = false;
    function latest(t) {
      return call('GET', '/rest/v1/' + t + '?select=created_at&order=created_at.desc&limit=1').then(function (r) {
        since[t] = r && r[0] ? r[0].created_at : '1970-01-01T00:00:00Z';
      });
    }
    function check() {
      if (closed || busy || document.hidden) return;
      busy = true;
      Promise.all(tables.map(function (t) {
        if (!since[t]) return latest(t).catch(function () {});
        return call('GET', '/rest/v1/' + t + '?select=*&created_at=gt.' + encodeURIComponent(since[t]) + '&order=created_at.asc&limit=50').then(function (rows) {
          (rows || []).forEach(function (r) {
            since[t] = r.created_at;
            try { onChange({ type: 'INSERT', table: t, record: r, schema: 'public' }); } catch (e) { try { console.error('[LYD] Nouveautés : ' + e.message); } catch (x) {} }
          });
        }).catch(function () {});
      })).then(function () { busy = false; }, function () { busy = false; });
    }
    check();
    timer = setInterval(check, 20000);
    document.addEventListener('visibilitychange', check);
    return { close: function () { closed = true; clearInterval(timer); document.removeEventListener('visibilitychange', check); } };
  }
  function q(v) { return '"' + String(v).replace(/"/g, '""') + '"'; }
  function back(path) { return encodeURIComponent(location.href.split('#')[0].split('?')[0].replace(/[^/]*$/, '') + (path || 'index.html')); }

  var DB = {
    url: BASE,
    session: readSession,
    token: token,

    signUp: function (email, password, name) {
      return call('POST', '/auth/v1/signup?redirect_to=' + back('index.html'), { email: email, password: password, data: { display_name: name } }, { anon: true }).then(function (r) {
        if (r && r.access_token) { writeSession(r, false); return { session: true, user: r.user }; }
        return { session: false, user: r && (r.user || r) };
      });
    },
    signIn: function (email, password, remember) {
      return call('POST', '/auth/v1/token?grant_type=password', { email: email, password: password }, { anon: true }).then(function (r) {
        return writeSession(r, !!remember);
      });
    },
    signOut: function () {
      var had = readSession();
      var done = had ? call('POST', '/auth/v1/logout', {}).catch(function () {}) : Promise.resolve();
      return done.then(clearSession, clearSession);
    },
    forget: clearSession,
    recover: function (email) {
      return call('POST', '/auth/v1/recover?redirect_to=' + back('index.html'), { email: email }, { anon: true });
    },
    user: function () {
      var s = readSession();
      if (s && s.user && s.user.id) return Promise.resolve(s.user);
      return call('GET', '/auth/v1/user').then(function (u) {
        var cur = readSession();
        if (cur) { cur.user = u; writeSession(cur); }
        return u;
      });
    },
    updateUser: function (patch) {
      return call('PUT', '/auth/v1/user', patch).then(function (u) {
        var s = readSession(); 
        if (s) { s.user = u; writeSession(s); }
        return u;
      });
    },

    fromLink: function () {
      var hash = location.hash.replace(/^#/, '');
      if (!/(^|&)(access_token|error)=/.test(hash)) return null;
      var p = new URLSearchParams(hash);
      history.replaceState(null, '', location.pathname + location.search);
      if (p.get('error')) return { error: MESSAGES[p.get('error_code')] || p.get('error_description') || 'Ce lien ne fonctionne pas.' };
      writeSession({ access_token: p.get('access_token'), refresh_token: p.get('refresh_token'), expires_at: +p.get('expires_at') || 0, expires_in: +p.get('expires_in') || 3600 }, false);
      return { type: p.get('type') || '' };
    },
    
    select: function (table, query, o) { return call('GET', '/rest/v1/' + table + '?' + (query || 'select=*'), undefined, o); },
    insert: function (table, rows, o) {
      o = o || {};
      return call('POST', '/rest/v1/' + table + (o.query ? '?' + o.query : ''), rows, { anon: o.anon, prefer: o.returning ? 'return=representation' : 'return=minimal' });
    },
    upsert: function (table, rows, onConflict) {
      return call('POST', '/rest/v1/' + table + '?on_conflict=' + encodeURIComponent(onConflict), rows, { prefer: 'resolution=merge-duplicates,return=minimal' });
    },
    update: function (table, filter, patch) { return call('PATCH', '/rest/v1/' + table + '?' + filter, patch, { prefer: 'return=minimal' }); },
    remove: function (table, filter) { return call('DELETE', '/rest/v1/' + table + '?' + filter, undefined, { prefer: 'return=minimal' }); },
    /* Temps réel (Supabase Realtime) : prévient dès qu'une ligne est ajoutée, modifiée ou supprimée dans ces tables.
       Les droits de lecture de la base s'appliquent : chacun ne reçoit que ce qu'il a le droit de voir.
       Se reconnecte tout seul après une coupure ; le jeton de connexion est renouvelé avant son expiration. */
    live: function (tables, onChange) {
      if (PHP) return poll(tables, onChange);
      var ws = null, ref = 0, beat = null, renew = null, closed = false, wait = 1000, sentToken = null, topic = 'realtime:lyd-' + tables.join('-');
      function send(msg) { if (ws && ws.readyState === 1) ws.send(JSON.stringify(msg)); }
      function connect() {
        if (closed || !BASE || !KEY || !window.WebSocket) return;
        token().then(function (tok) {
          sentToken = tok;
          ws = new WebSocket(BASE.replace(/^http/, 'ws') + '/realtime/v1/websocket?apikey=' + encodeURIComponent(KEY) + '&vsn=1.0.0');
          ws.onopen = function () {
            wait = 1000;
            send({ topic: topic, event: 'phx_join', ref: String(++ref), join_ref: '1', payload: {
              config: { broadcast: { self: false }, presence: { key: '' }, postgres_changes: tables.map(function (t) { return { event: '*', schema: 'public', table: t }; }) },
              access_token: tok || undefined
            } });
            beat = setInterval(function () { send({ topic: 'phoenix', event: 'heartbeat', payload: {}, ref: String(++ref) }); }, 25000);
            renew = setInterval(function () {
              token().then(function (t) { if (t && t !== sentToken) { sentToken = t; send({ topic: topic, event: 'access_token', payload: { access_token: t }, ref: String(++ref) }); } });
            }, 5 * 60000);
          };
          ws.onmessage = function (ev) {
            var d;
            try { d = JSON.parse(ev.data); } catch (e) { return; }
            if (d.event === 'postgres_changes' && d.payload && d.payload.data) {
              try { onChange(d.payload.data); } catch (e) { try { console.error('[LYD] Temps réel : ' + e.message); } catch (x) {} }
            }
          };
          ws.onclose = function () {
            clearInterval(beat); clearInterval(renew);
            if (!closed) setTimeout(connect, wait = Math.min(wait * 2, 30000));
          };
          ws.onerror = function () { try { ws.close(); } catch (e) {} };
        });
      }
      connect();
      return { close: function () { closed = true; clearInterval(beat); clearInterval(renew); try { ws.close(); } catch (e) {} } };
    },
    /* Fichiers (Supabase Storage), puis adresse du fichier.
       Sans option : dépôt anonyme dans un dossier autorisé (CV des candidats, espace privé « cv » : seul un membre
       de l'équipe connecté obtient un lien de lecture, voir signedUrl).
       o.auth : dépôt par un membre de l'équipe connecté (images de la Médiathèque, espace public « media »).
       o.cache : durée de garde dans les navigateurs, en secondes. Erreur e.code = 'exists' si le fichier existe déjà. */
    upload: function (bucket, path, file, o) {
      o = o || {};
      if (!BASE || !KEY) return Promise.reject(new Error('Base de données non configurée.'));
      var url = BASE + '/storage/v1/object/' + bucket + '/' + path.split('/').map(encodeURIComponent).join('/');
      return (o.auth ? token() : Promise.resolve(null)).then(function (tok) {
        var headers = { apikey: KEY, 'Content-Type': file.type || 'application/octet-stream', 'x-upsert': 'false' };
        if (tok) headers.Authorization = 'Bearer ' + tok;
        if (o.cache) headers['cache-control'] = 'max-age=' + o.cache;
        var stop = window.AbortController ? new AbortController() : null, late = false;
        var timer = stop && setTimeout(function () { late = true; stop.abort(); }, o.timeout || 120000);
        return fetch(url, { method: 'POST', headers: headers, body: file, signal: stop ? stop.signal : undefined }).then(function (r) {
          clearTimeout(timer);
          if (r.ok) return url;
          return r.text().then(function (t) {
            var exists = /duplicate|already exists/i.test(t);
            var e = new Error(exists ? 'Ce fichier existe déjà.' : r.status === 413 || /too large|maximum allowed size/i.test(t) ? 'Fichier trop lourd.' : r.status === 415 || /mime/i.test(t) ? 'Type de fichier refusé.' : r.status === 401 || r.status === 403 || /row-level security|unauthorized/i.test(t) ? "Votre compte ne permet pas d'envoyer ce fichier : reconnectez-vous." : 'Envoi du fichier impossible (' + r.status + ').');
            e.status = r.status;
            if (exists) e.code = 'exists';
            throw e;
          });
        }, function () {
          clearTimeout(timer);
          throw new Error(late ? "Envoi du fichier trop long : vérifiez la connexion internet, puis réessayez." : "Connexion impossible : le fichier n'a pas été envoyé.");
        });
      });
    },
    /* Adresse publique d'un fichier d'un espace public (ex. images de la Médiathèque) */
    publicUrl: function (bucket, path) {
      return BASE + '/storage/v1/object/public/' + bucket + '/' + String(path || '').split('/').map(encodeURIComponent).join('/');
    },
    signedUrl: function (bucket, path, seconds) {
      return call('POST', '/storage/v1/object/sign/' + bucket + '/' + path.split('/').map(encodeURIComponent).join('/'), { expiresIn: seconds || 300 }).then(function (r) {
        var u = r && (r.signedURL || r.signedUrl);
        if (!u) throw new Error('Lien du fichier indisponible.');
        return BASE + '/storage/v1' + u;
      });
    },
    inList: function (values) { return 'in.(' + values.map(function (v) { return encodeURIComponent(q(v)); }).join(',') + ')'; },
    eq: function (v) { return 'eq.' + encodeURIComponent(v); }
  };

  window.DB = DB;
})();
 