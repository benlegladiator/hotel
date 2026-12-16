const CACHE_NAME = 'alma-hotel-pwa-v14';

const ASSETS_TO_CACHE = [
  './login.php',
  './dashboard.php',
  './modules/checkin_checkout/express_checkin.php',
  './modules/checkin_checkout/checkout.php',
  './modules/checkin_checkout/bascule_sieste.php',
  './modules/comptabilite/add_depense.php',
  './modules/comptabilite/journal.php',
  './modules/comptabilite/print_journal.php',
  './modules/comptabilite/print_depense.php',
  './modules/comptabilite/transfert_boss.php',
  './modules/menage/tracabilite.php',
  './modules/chambres/list.php',
  './modules/facturation/print_ticket.php',
  './assets/css/style.css',
  './assets/css/print.css',
  './assets/js/main.js',
  './assets/js/hotel-offline-sync.js',
  './assets/img/pwa/logo-badge.png',
  './assets/img/pwa/logo.png',
  './assets/img/pwa/alma-hotel-icon-192.png',
  './assets/img/pwa/alma-hotel-icon-512.png',
  './assets/img/pwa/alma-hotel-maskable-192.png',
  './assets/img/pwa/alma-hotel-maskable-512.png',
  './assets/img/pwa/alma-hotel-favicon.png',
  './assets/img/pwa/icon-192.png',
  './assets/img/pwa/icon-512.png',
  './assets/img/pwa/favicon.png',
  './manifest.json',
  'https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&family=Inter:wght@400;500;600;700&display=swap'
];

// Supprime le drapeau `redirected` d'une réponse mise en cache (sinon Chrome/Edge affiche une page blanche en navigation PWA)
async function cleanResponse(response) {
  if (!response || !response.redirected) return response;
  const body = await response.blob();
  return new Response(body, {
    status: response.status,
    statusText: response.statusText,
    headers: response.headers
  });
}

self.addEventListener('install', (event) => {
  self.skipWaiting();
  event.waitUntil(
    caches.open(CACHE_NAME).then(async (cache) => {
      console.log('[Alma PWA SW v10] Pré-chargement des ressources hors-ligne...');
      await Promise.allSettled(
        ASSETS_TO_CACHE.map(async (url) => {
          try {
            const response = await fetch(url, { cache: 'reload' });
            // Ne jamais mettre en cache une redirection 302 (ex: vers login.php) sous l'URL d'une page protégée
            if (response && !response.redirected && (response.ok || response.type === 'opaque')) {
              await cache.put(url, response);
            }
          } catch (e) {
            console.warn('[Alma PWA SW] Ressource omise lors de l\'install:', url);
          }
        })
      );
    })
  );
});

self.addEventListener('activate', (event) => {
  event.waitUntil(
    caches.keys().then((keys) => {
      return Promise.all(
        keys.map((k) => {
          if (k !== CACHE_NAME) {
            console.log('[Alma PWA SW] Suppression ancien cache:', k);
            return caches.delete(k);
          }
        })
      );
    }).then(() => self.clients.claim())
  );
});

self.addEventListener('fetch', (event) => {
  if (event.request.method !== 'GET') return;
  if (!event.request.url.startsWith('http')) return;

  const url = new URL(event.request.url);
  const pathLower = url.pathname.toLowerCase();
  const isStaticAsset = /\.(css|js|png|jpg|jpeg|webp|ico|svg|woff2?|ttf|json)$/i.test(pathLower) ||
    url.hostname.includes('fonts.googleapis.com') ||
    url.hostname.includes('fonts.gstatic.com');

  // Cache-First ultra-rapide pour les ressources statiques (CSS, JS, Images, Polices)
  if (isStaticAsset) {
    event.respondWith(
      caches.match(event.request, { ignoreSearch: true }).then((cached) => {
        if (cached) {
          // Rafraîchissement silencieux en arrière-plan uniquement si en ligne
          if (navigator.onLine) {
            fetch(event.request).then((netRes) => {
              if (netRes && (netRes.status === 200 || netRes.type === 'opaque') && !netRes.redirected) {
                caches.open(CACHE_NAME).then((cache) => cache.put(event.request, netRes));
              }
            }).catch(() => {});
          }
          return cached;
        }
        return fetch(event.request).then((netRes) => {
          if (netRes && (netRes.status === 200 || netRes.type === 'opaque') && !netRes.redirected) {
            const clone = netRes.clone();
            caches.open(CACHE_NAME).then((cache) => cache.put(event.request, clone));
          }
          return netRes;
        });
      })
    );
    return;
  }

  event.respondWith(
    fetch(event.request)
      .then((networkResponse) => {
        // Enregistrement dynamique au fur et à mesure de la navigation (uniquement les réponses directes 200, sans redirection)
        if (networkResponse && networkResponse.status === 200 && !networkResponse.redirected) {
          const resClone = networkResponse.clone();
          caches.open(CACHE_NAME).then((cache) => {
            cache.put(event.request, resClone);
          });
        }
        return networkResponse;
      })
      .catch(async () => {
        const isHtml = event.request.mode === 'navigate' || 
          (event.request.headers.get('accept') && event.request.headers.get('accept').includes('text/html'));
        const path = url.pathname.toLowerCase();

        // Point d'entrée PWA (index.php ou racine /) : servir directement dashboard.php (ou login.php) sans redirection
        if (isHtml && (path.endsWith('/') || path.endsWith('/index.php'))) {
          const dash = await caches.match('./dashboard.php', { ignoreSearch: true });
          if (dash) return cleanResponse(dash);
          const login = await caches.match('./login.php', { ignoreSearch: true });
          if (login) return cleanResponse(login);
        }

        // Échec réseau : bascule vers le cache local
        const cached = await caches.match(event.request, { ignoreSearch: true });
        if (cached) return cleanResponse(cached);
        
        if (isHtml) {
          // Fallbacks contextuels intelligents selon l'URL demandée
          if (path.includes('checkout')) {
            const fb = await caches.match('./modules/checkin_checkout/checkout.php', { ignoreSearch: true });
            if (fb) return cleanResponse(fb);
          }
          if (path.includes('depense') || path.includes('transfert')) {
            const fb = await caches.match('./modules/comptabilite/add_depense.php', { ignoreSearch: true });
            if (fb) return cleanResponse(fb);
          }
          if (path.includes('menage') || path.includes('nettoyage')) {
            const fb = await caches.match('./modules/menage/tracabilite.php', { ignoreSearch: true });
            if (fb) return cleanResponse(fb);
          }
          if (path.includes('bascule')) {
            const fb = await caches.match('./modules/checkin_checkout/bascule_sieste.php', { ignoreSearch: true });
            if (fb) return cleanResponse(fb);
          }
          if (path.includes('express_checkin') || path.includes('checkin')) {
            const fb = await caches.match('./modules/checkin_checkout/express_checkin.php', { ignoreSearch: true });
            if (fb) return cleanResponse(fb);
          }

          // Fallback global Dashboard puis Login
          const dashFallback = await caches.match('./dashboard.php', { ignoreSearch: true });
          if (dashFallback) return cleanResponse(dashFallback);
          const loginFallback = await caches.match('./login.php', { ignoreSearch: true });
          if (loginFallback) return cleanResponse(loginFallback);
        }

        return new Response(
          '<!DOCTYPE html><html lang="fr"><head><meta charset="utf-8"><title>Hors-Ligne Alma Hotel</title><style>body{font-family:sans-serif;text-align:center;padding:40px;color:#1e1b4b;background:#f8fafc;}h2{color:#e11d48;}</style></head><body><h2>🔴 Mode Hors-Ligne Actif</h2><p>Cette page n\'a pas encore été mise en cache lors de votre précédente connexion.</p><p><a href="./dashboard.php" style="background:#1e1b4b;color:#fff;padding:10px 20px;border-radius:8px;text-decoration:none;font-weight:bold;">← Retour au Tableau de bord</a></p></body></html>',
          { status: 503, headers: { 'Content-Type': 'text/html; charset=utf-8' } }
        );
      })
  );
});
