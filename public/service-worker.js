// public/service-worker.js
// Service Worker — reçoit les notifications push et les affiche.
// Doit être servi à la racine du site pour avoir un scope global.

self.addEventListener('install', (event) => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(clients.claim());
});

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { body: event.data ? event.data.text() : 'Nouvelle notification' };
    }

    // ⚠️ Les métadonnées personnalisées (type, devisId, url…) sont dans data.data
    // côté serveur : Notification::create()->setData(['type' => ..., 'url' => ...]).
    // On accepte aussi data.url au niveau racine par tolérance (anciens payloads).
    const customData = (data && typeof data.data === 'object' && data.data !== null)
        ? data.data
        : {};

    const targetUrl = customData.url || data.url || '/dashboard';

    const title = data.title || 'Dispromalt';
    const options = {
        body: data.body || 'Vous avez une nouvelle alerte.',
        icon: data.icon || '/assets/images/logo.png',
        badge: data.badge || '/assets/images/icons/32.png',
        vibrate: data.vibrate || [200, 100, 200],
        tag: data.tag || 'dispromalt-notification',
        renotify: data.renotify !== undefined ? data.renotify : true,
        requireInteraction: data.requireInteraction === true,
        data: {
            ...customData,               // { type: 'devis_decaisse', devisId: 12, url: ... }
            url: targetUrl,              // URL normalisée, toujours présente
            timestamp: Date.now(),
        },
    };

    event.waitUntil(self.registration.showNotification(title, options));
});

self.addEventListener('notificationclick', (event) => {
    event.notification.close();

    const targetUrl = event.notification.data?.url || '/dashboard';

    event.waitUntil(
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then((clientList) => {
            // Si une fenêtre de l'app est déjà ouverte → focus + navigation
            for (const client of clientList) {
                if ('focus' in client) {
                    client.navigate(targetUrl);
                    return client.focus();
                }
            }
            // Sinon → ouvre une nouvelle fenêtre
            if (clients.openWindow) {
                return clients.openWindow(targetUrl);
            }
        })
    );
});