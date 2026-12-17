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

    // Explique comment réautoriser les notifications quand le navigateur les bloque :
    // il ne réaffiche plus la fenêtre d'autorisation, seul l'utilisateur peut lever le blocage.
    function messageNotificationsBloquees() {
        const ua = navigator.userAgent;
        let etapes;
        if (/iPhone|iPad|iPod/.test(ua)) {
            etapes = 'Réglages de l\'iPhone → Notifications → Dispromalt → activez « Autoriser les notifications ».';
        } else if (/Android/.test(ua)) {
            etapes = 'Touchez l\'icône à gauche de l\'adresse (ou ⋮ → Paramètres → Paramètres des sites) → Notifications → Autoriser.';
        } else if (/Firefox\//.test(ua)) {
            etapes = 'Cliquez sur l\'icône à gauche de l\'adresse → à côté de « Envoyer des notifications », retirez le blocage.';
        } else {
            etapes = 'Cliquez sur l\'icône à gauche de l\'adresse (cadenas ou réglages) → Notifications → Autoriser.';
        }
        return '🔕 Les notifications sont bloquées pour ce site dans votre navigateur.\n\n'
            + 'Pour les réactiver :\n' + etapes + '\n\n'
            + 'Rechargez ensuite la page, puis cliquez de nouveau sur « Activer les notifications ».';
    }

    // État visuel du bouton selon l'autorisation du navigateur.
    // Le bouton reste affiché tant que l'appareil n'est pas abonné : l'utilisateur
    // peut activer les notifications plus tard, même après les avoir bloquées.
    function afficherEtat(btn, permission) {
        btn.style.display = '';
        btn.disabled = false;
        if (permission === 'denied') {
            updateButton(btn, 'fas fa-bell-slash', 'Notifications bloquées — réactiver');
            btn.title = 'Les notifications sont bloquées dans votre navigateur : cliquez pour savoir comment les réactiver';
        } else {
            updateButton(btn, 'fas fa-bell', 'Activer les notifications');
            btn.title = '';
        }
    }

    function cacherBouton(btn) {
        btn.style.display = 'none';
    }

    let abonnementEnCours = false;

    // Fonction principale déclenchée au clic sur le bouton
    // silent = true : abonnement automatique (aucune alerte, ni en cas de succès ni d'échec)
    async function subscribeUser(btn, silent = false) {
        if (abonnementEnCours) return;
        abonnementEnCours = true;
        try {
            // 1. Demander la permission
            // Déjà bloquées : le navigateur refuserait sans rien afficher, on explique quoi faire.
            if (Notification.permission === 'denied') {
                afficherEtat(btn, 'denied');
                if (!silent) alert(messageNotificationsBloquees());
                return;
            }
            const permission = await Notification.requestPermission();
            if (permission === 'denied') {
                afficherEtat(btn, 'denied');
                if (!silent) alert(messageNotificationsBloquees());
                return;
            }
            if (permission !== 'granted') {
                // 'default' : fenêtre fermée sans répondre (ou masquée par le navigateur).
                afficherEtat(btn, 'default');
                if (!silent) {
                    alert('ℹ️ Vous n\'avez pas répondu à la demande d\'autorisation.\n\n'
                        + 'Cliquez de nouveau sur « Activer les notifications », puis choisissez « Autoriser ». '
                        + 'Si aucune fenêtre n\'apparaît, cherchez une petite icône de cloche barrée dans la barre d\'adresse.');
                }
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

            // 7. Succès : on cache le bouton
            cacherBouton(btn);
            if (!silent) alert('✅ Notifications activées avec succès !');

        } catch (err) {
            console.error('Erreur push :', err);
            // Le bouton reste disponible pour réessayer
            afficherEtat(btn, Notification.permission);
            if (silent) return;
            alert('❌ Erreur lors de l\'activation : ' + err.message);
        } finally {
            abonnementEnCours = false;
        }
    }

    // L'utilisateur a débloqué les notifications dans les réglages du navigateur
    // sans recharger la page : on l'abonne tout de suite, sans lui redemander.
    function surveillerAutorisation(btn) {
        let derniere = Notification.permission;

        const verifier = () => {
            const actuelle = Notification.permission;
            if (actuelle === derniere) return;
            derniere = actuelle;
            if (actuelle === 'granted') {
                subscribeUser(btn, true);
            } else {
                afficherEtat(btn, actuelle);
            }
        };

        // Chrome, Edge, Firefox : prévenus du changement d'autorisation
        if (navigator.permissions && navigator.permissions.query) {
            navigator.permissions.query({ name: 'notifications' })
                .then((status) => { status.onchange = verifier; })
                .catch(() => { /* non supporté (anciens Safari) : on se rabat sur le retour à la page */ });
        }
        // Tous les navigateurs : on revérifie quand l'utilisateur revient des réglages
        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState === 'visible') verifier();
        });
        window.addEventListener('focus', verifier);
    }

    // Au chargement de la page, on vérifie l'état actuel
    document.addEventListener('DOMContentLoaded', async () => {
        const btn = document.getElementById('enable-notifications');
        if (!btn) return;

        // Vérifier le support navigateur
        if (!('serviceWorker' in navigator) || !('PushManager' in window) || !('Notification' in window)) {
            btn.disabled = true;
            // ✅ CORRECTION SÉCURITÉ XSS ICI (utilisation de notre fonction sécurisée)
            updateButton(btn, 'fas fa-ban', 'Non supporté');
            // Sur iPhone/iPad, le push n'existe que dans l'application ajoutée à l'écran d'accueil.
            btn.title = /iPhone|iPad|iPod/.test(navigator.userAgent)
                ? 'Sur iPhone : touchez Partager → « Sur l\'écran d\'accueil », puis ouvrez Dispromalt depuis l\'écran d\'accueil'
                : 'Votre navigateur ne supporte pas les notifications push';
            return;
        }

        // Le clic reste toujours possible, quel que soit l'état de départ
        btn.addEventListener('click', () => subscribeUser(btn));
        surveillerAutorisation(btn);
        afficherEtat(btn, Notification.permission);

        // Déjà autorisées : on (ré)abonne cet appareil en silence
        if (Notification.permission !== 'granted') return;

        try {
            const registration = await navigator.serviceWorker.getRegistration('/');
            const sub = registration ? await registration.pushManager.getSubscription() : null;

            if (sub && await subscriptionMatchesServerKey(sub)) {
                // Abonnement valable : on le (ré)associe à l'utilisateur connecté
                // (poste partagé, base réinitialisée…) puis on cache le bouton.
                await sendSubscription(sub);
                cacherBouton(btn);
                return;
            }
            if (sub) {
                // La clé VAPID du serveur a changé : l'ancien abonnement ne peut plus
                // recevoir de messages. On le supprime avant de se réabonner.
                await sub.unsubscribe();
            }
        } catch (e) {
            console.warn('Erreur lors de la vérification de l\'abonnement :', e);
        }

        // Autorisées mais pas (ou plus) abonné : abonnement silencieux.
        // En cas d'échec, le bouton reste affiché pour réessayer.
        await subscribeUser(btn, true);
    });
})();
