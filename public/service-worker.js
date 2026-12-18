// public/service-worker.js
// Service Worker — reçoit les notifications push et les affiche.
// Doit être servi à la racine du site pour avoir un scope global.

self.addEventListener('install', () => {
    self.skipWaiting();
});

self.addEventListener('activate', (event) => {
    event.waitUntil(clients.claim());
});

// Les notifications non lues s'empilent dans une seule notification, comme une conversation :
// « 3 nouvelles notifications » avec les derniers titres. Chacune garde son lien et son jeton.
const PILE_MAX = 5;

self.addEventListener('push', (event) => {
    let data = {};
    try {
        data = event.data ? event.data.json() : {};
    } catch (e) {
        data = { body: event.data ? event.data.text() : 'Nouvelle notification' };
    }

    // Les métadonnées personnalisées (type, url…) sont dans data.data ;
    // data.url au niveau racine est accepté par tolérance (anciens payloads).
    const customData = (data && typeof data.data === 'object' && data.data !== null) ? data.data : {};
    const nouvelle = {
        titre: data.title || 'Dispromalt',
        message: data.body || 'Vous avez une nouvelle alerte.',
        url: customData.url || data.url || '/dashboard',
        id: customData.notificationId || null,
        jeton: customData.jeton || null,
    };
    const tag = data.tag || ('dispromalt-' + Date.now());

    event.waitUntil((async () => {
        // Reprendre la pile déjà affichée sur l'appareil (même étiquette)
        const affichees = await self.registration.getNotifications({ tag });
        const pile = [nouvelle].concat(
            affichees.length && Array.isArray(affichees[0].data?.pile) ? affichees[0].data.pile : []
        ).slice(0, PILE_MAX);
        const total = (affichees.length ? (affichees[0].data?.total || 1) : 0) + 1;

        const titre = total > 1 ? total + ' nouvelles notifications' : nouvelle.titre;
        const corps = total > 1
            ? pile.slice(0, 3).map((n) => '• ' + n.titre).join('\n') + (total > 3 ? '\n+ ' + (total - 3) + ' autre(s)' : '')
            : nouvelle.message;

        const actions = [{ action: 'ouvrir', title: 'Ouvrir' }];
        if (pile.some((n) => n.id && n.jeton)) actions.push({ action: 'lu', title: 'Marquer comme lu' });

        await self.registration.showNotification(titre, {
            body: corps,
            icon: data.icon || '/images/icons/app-192.png',
            badge: data.badge || '/images/icons/badge-96.png',
            // Vibration courte-courte, comme un message entrant
            vibrate: data.vibrate || [180, 80, 180],
            tag,
            renotify: true,
            silent: false,
            requireInteraction: data.requireInteraction === true,
            timestamp: Date.now(),
            actions,
            data: {
                ...customData,
                // Une seule : son lien ; plusieurs : la cloche du tableau de bord
                url: total > 1 ? '/dashboard' : nouvelle.url,
                pile,
                total,
            },
        });

        // Prévenir les onglets ouverts : la cloche se met à jour et joue le son tout de suite.
        const fenetres = await clients.matchAll({ type: 'window', includeUncontrolled: true });
        fenetres.forEach((client) => client.postMessage({ type: 'dispromalt:new-notification' }));
    })());
});

async function marquerCommeLues(pile) {
    await Promise.all(pile.filter((n) => n.id && n.jeton).map((n) =>
        fetch('/api/notifications/' + encodeURIComponent(n.id) + '/lu-depuis-push', {
            method: 'POST',
            credentials: 'include',
            headers: { 'X-Notification-Jeton': n.jeton, Accept: 'application/json' },
        }).catch(() => null)
    ));
    const fenetres = await clients.matchAll({ type: 'window', includeUncontrolled: true });
    fenetres.forEach((client) => client.postMessage({ type: 'dispromalt:new-notification' }));
}

self.addEventListener('notificationclick', (event) => {
    event.notification.close();
    const donnees = event.notification.data || {};

    // « Marquer comme lu » : sans ouvrir l'application
    if (event.action === 'lu') {
        event.waitUntil(marquerCommeLues(donnees.pile || []));
        return;
    }

    const targetUrl = donnees.url || '/dashboard';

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
