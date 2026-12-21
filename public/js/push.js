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

    // Faux si l'abonnement a été créé avec une autre clé VAPID que celle du serveur.
    function memeCle(subscription, publicKey) {
        const current = subscription.options && subscription.options.applicationServerKey;
        if (!current) return true; // navigateur qui n'expose pas la clé : on ne peut pas comparer
        const expected = urlBase64ToUint8Array(publicKey);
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

    // État annoncé à la page (carte d'invitation, lignes de la cloche) :
    // en-cours, attente, actives, inactives, bloquees, desactivees, erreur
    function annoncer(etat, message) {
        document.dispatchEvent(new CustomEvent('dispromalt:push', { detail: { etat, message } }));
    }

    // Au-delà, on rend la main à l'utilisateur au lieu de le laisser devant un bouton muet.
    const DELAI_MS = 20000;
    let tentative = 0; // seule la dernière tentative peut annoncer un échec

    async function abonner() {
        const registration = await registerServiceWorker();
        await navigator.serviceWorker.ready;
        const publicKey = await fetchPublicKey();

        let subscription = await registration.pushManager.getSubscription();
        // Un abonnement lié à une ancienne clé empêche d'en créer un nouveau.
        if (subscription && !memeCle(subscription, publicKey)) {
            await subscription.unsubscribe();
            subscription = null;
        }
        if (!subscription) {
            subscription = await registration.pushManager.subscribe({
                userVisibleOnly: true,
                applicationServerKey: urlBase64ToUint8Array(publicKey),
            });
        }
        await sendSubscription(subscription);
    }

    // silent = true : réabonnement automatique (aucun message en cas d'échec)
    async function subscribeUser(silent = false) {
        const numero = ++tentative;
        let minuteur = null;
        try {
            if (!silent) annoncer('en-cours');

            // La fenêtre du navigateur peut rester sans réponse, ou être masquée par lui.
            if (Notification.permission === 'default') {
                minuteur = window.setTimeout(() => {
                    if (numero === tentative) annoncer('attente');
                }, DELAI_MS);
            }
            const permission = await Notification.requestPermission();
            window.clearTimeout(minuteur);
            if (permission !== 'granted') {
                annoncer(permission === 'denied' ? 'bloquees' : 'inactives');
                return;
            }

            // Un succès tardif, après le délai, est quand même annoncé.
            const abonnement = abonner().then(() => annoncer('actives'));
            await Promise.race([abonnement, new Promise((_, rejeter) => {
                minuteur = window.setTimeout(
                    () => rejeter(new Error('le service de notifications ne répond pas')), DELAI_MS);
            })]);
        } catch (err) {
            console.error('Erreur push :', err);
            if (!silent && numero === tentative) annoncer('erreur', err.message);
        } finally {
            window.clearTimeout(minuteur);
        }
    }

    async function unsubscribeUser() {
        try {
            const registration = await navigator.serviceWorker.getRegistration('/');
            const subscription = registration && await registration.pushManager.getSubscription();
            if (subscription) {
                await fetch('/api/push/unsubscribe', {
                    method: 'DELETE',
                    credentials: 'same-origin',
                    headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
                    body: JSON.stringify({ endpoint: subscription.endpoint }),
                }).catch((e) => console.warn('Désabonnement côté serveur :', e));
                await subscription.unsubscribe();
            }
            annoncer('desactivees');
        } catch (err) {
            console.error('Erreur push :', err);
            annoncer('actives');
        }
    }

    // La carte d'invitation et le menu de la cloche passent par ici
    window.DispromaltPush = { activer: () => subscribeUser(), desactiver: unsubscribeUser };

    // Au chargement : l'abonnement de cet appareil est-il encore valable ?
    document.addEventListener('DOMContentLoaded', async () => {
        if (!('serviceWorker' in navigator) || !('PushManager' in window)) return;
        try {
            const registration = await navigator.serviceWorker.getRegistration('/');
            if (!registration || Notification.permission !== 'granted') return;
            const sub = await registration.pushManager.getSubscription();
            if (!sub) return;
            if (memeCle(sub, await fetchPublicKey())) {
                // (Ré)associe l'abonnement à l'utilisateur connecté (poste partagé, base réinitialisée…)
                await sendSubscription(sub);
                annoncer('actives');
            } else {
                await subscribeUser(true);
            }
        } catch (e) {
            console.warn('Erreur lors de la vérification de l\'abonnement :', e);
        }
    });
})();
