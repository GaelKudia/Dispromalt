// public/js/push.js
// Gère l'abonnement aux notifications push côté navigateur.

(function () {
    'use strict';

    // Convertit la clé VAPID Base64 en Uint8Array (requis par l'API Push)
    function urlBase64ToUint8Array(base64String) {
        const padding = '='.repeat((4 - (base64String.length % 4)) % 4);
        const base64 = (base64String + padding).replace(/-/g, '+').replace(/_/g, '/');
        const rawData = window.atob(base64);
        const outputArray = new Uint8Array(rawData.length);
        for (let i = 0; i < rawData.length; ++i) {
            outputArray[i] = rawData.charCodeAt(i);
        }
        return outputArray;
    }

    // Enregistre le Service Worker
    async function registerServiceWorker() {
        if (!('serviceWorker' in navigator)) {
            throw new Error('Service Worker non supporté par ce navigateur.');
        }
        return navigator.serviceWorker.register('/service-worker.js');
    }

    // Met à jour le bouton de manière sécurisée (sans innerHTML)
    function updateButton(btn, iconClass, textContent) {
        // 1. On vide le bouton proprement
        btn.textContent = '';
        
        // 2. On crée l'icône
        const icon = document.createElement('i');
        icon.className = iconClass;
        
        // 3. On crée le texte
        const text = document.createTextNode(' ' + textContent);
        
        // 4. On assemble le tout
        btn.appendChild(icon);
        btn.appendChild(text);
    }

    async function fetchPublicKey() {
        const resp = await fetch('/api/push/public-key', {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        if (!resp.ok) {
            throw new Error('Impossible de récupérer la clé publique (' + resp.status + ')');
        }
        const { publicKey } = await resp.json();
        if (!publicKey) {
            throw new Error('Clé VAPID absente côté serveur (WEBPUSH_PUBLIC_KEY).');
        }
        return publicKey;
    }

    async function subscriptionMatchesServerKey(subscription) {
        const current = subscription.options && subscription.options.applicationServerKey;
        if (!current) return true; // navigateur qui n'expose pas la clé : on ne peut pas comparer
        const expected = urlBase64ToUint8Array(await fetchPublicKey());
        const actual = new Uint8Array(current);
        return actual.length === expected.length && actual.every((v, i) => v === expected[i]);
    }

    async function sendSubscription(subscription) {
        const sendResp = await fetch('/api/push/subscribe', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                'Content-Type': 'application/json',
                Accept: 'application/json',
            },
            body: JSON.stringify(subscription.toJSON()),
        });

        if (!sendResp.ok) {
            const err = await sendResp.text();
            throw new Error('Erreur serveur : ' + sendResp.status + ' — ' + err);
        }
    }

    // Fonction principale déclenchée au clic sur le bouton
    // silent = true : réabonnement automatique (pas d'alerte en cas de succès)
    // État annoncé à la page (carte d'invitation, point sur la cloche)
    function annoncer(etat, message) {
        document.dispatchEvent(new CustomEvent('dispromalt:push', { detail: { etat, message } }));
    }

    async function subscribeUser(btn, silent = false) {
        try {
            // 1. Demander la permission
            const permission = await Notification.requestPermission();
            if (permission !== 'granted') {
                annoncer(permission === 'denied' ? 'bloquees' : 'inactives');
                return;
            }

            // 2. Enregistrer le Service Worker
            const registration = await registerServiceWorker();
            await navigator.serviceWorker.ready;

            // 3. Vérifier si déjà abonné
            let subscription = await registration.pushManager.getSubscription();

            // 4. Récupérer la clé publique VAPID depuis l'API Symfony
            const publicKey = await fetchPublicKey();

            // 5. S'abonner si pas déjà fait
            if (!subscription) {
                subscription = await registration.pushManager.subscribe({
                    userVisibleOnly: true,
                    applicationServerKey: urlBase64ToUint8Array(publicKey),
                });
            }

            // 6. Envoyer l'abonnement au serveur Symfony
            await sendSubscription(subscription);

            // 7. Succès : le bouton disparaît, la page est prévenue
            if (btn) btn.style.display = 'none';
            annoncer('actives');

        } catch (err) {
            console.error('Erreur push :', err);
            if (silent) return;
            annoncer('erreur', err.message);
        }
    }

    // Au chargement de la page, on vérifie l'état actuel
    document.addEventListener('DOMContentLoaded', async () => {
        const btn = document.getElementById('enable-notifications');
        if (!btn) return;
        // La carte d'invitation et le menu de la cloche passent par ici
        window.DispromaltPush = { activer: () => subscribeUser(btn) };

        // Vérifier le support navigateur
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) {
            btn.disabled = true;
            // ✅ CORRECTION SÉCURITÉ XSS ICI (utilisation de notre fonction sécurisée)
            updateButton(btn, 'fas fa-ban', 'Non supporté');
            btn.title = 'Votre navigateur ne supporte pas les notifications push';
            return;
        }

        // Vérifier si le navigateur est déjà abonné, et si cet abonnement est encore valable
        try {
            const registration = await navigator.serviceWorker.getRegistration('/');

            if (registration && Notification.permission === 'granted') {
                const sub = await registration.pushManager.getSubscription();
                if (sub) {
                    if (await subscriptionMatchesServerKey(sub)) {
                        // Abonnement valable : on le (ré)associe à l'utilisateur connecté
                        // (poste partagé, base réinitialisée…) puis on cache le bouton.
                        await sendSubscription(sub);
                        btn.style.display = 'none';
                        annoncer('actives');
                        return;
                    }
                    // La clé VAPID du serveur a changé : l'ancien abonnement ne peut plus
                    // recevoir de messages. On le supprime puis on se réabonne en silence.
                    await sub.unsubscribe();
                    await subscribeUser(btn, true);
                    return;
                }
            }
        } catch (e) {
            console.warn('Erreur lors de la vérification de l\'abonnement :', e);
        }

        // Si on arrive ici, l'utilisateur n'est pas encore abonné, on attache l'événement clic
        btn.addEventListener('click', () => subscribeUser(btn));
    });
})();