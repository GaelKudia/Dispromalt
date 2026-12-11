// public/service-worker.js
// Service Worker — reçoit les notifications push et les affiche.
// Doit être servi à la racine du site pour avoir un scope global.

self.addEventListener('install', () => {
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

    // Les métadonnées personnalisées (type, url…) sont dans data.data ;
    // data.url au niveau racine est accepté par tolérance (anciens payloads).
    const customData = (data && typeof data.data === 'object' && data.data !== null)
        ? data.data
        : {};

    const targetUrl = customData.url || data.url || '/dashboard';
    const title = data.title || 'Dispromalt';

    const options = {
        body: data.body || 'Vous avez une nouvelle alerte.',
        icon: data.icon || '/images/icons/192.png',
        badge: data.badge || '/images/icons/32.png',
        // Vibration courte-courte, comme un message entrant
        vibrate: data.vibrate || [180, 80, 180],
        // Une étiquette par message : les notifications s'empilent comme des messages
        // au lieu de se remplacer les unes les autres.
        tag: data.tag || ('dispromalt-' + Date.now()),
        renotify: true,
        silent: false,
        requireInteraction: data.requireInteraction === true,
        timestamp: Date.now(),
        data: {
            ...customData,
            url: targetUrl,
            timestamp: Date.now(),
        },
    };

    event.waitUntil(Promise.all([
        self.registration.showNotification(title, options),
        // Prévenir les onglets ouverts : la cloche se met à jour et joue le son tout de suite.
        clients.matchAll({ type: 'window', includeUncontrolled: true }).then((list) => {
            list.forEach((client) => client.postMessage({ type: 'dispromalt:new-notification' }));
        }),
    ]));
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
