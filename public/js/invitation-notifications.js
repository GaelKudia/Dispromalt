// public/js/invitation-notifications.js
// Invite à activer les notifications (reçues même application fermée) et à installer
// Dispromalt sur l'appareil. Tant qu'elles ne sont pas actives : un point orange sur la
// cloche, une ligne « désactivées » dans son menu, et une carte qui revient tous les 3 jours.
(function () {
    'use strict';

    const CLE_REPORT = 'dispromalt-invitation-report';
    const TROIS_JOURS = 3 * 24 * 60 * 60 * 1000;

    const ios = /iphone|ipad|ipod/i.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);
    const installee = window.matchMedia('(display-mode: standalone)').matches || navigator.standalone === true;
    const pushPossible = 'serviceWorker' in navigator && 'PushManager' in window && 'Notification' in window;

    let demandeInstallation = null;

    document.addEventListener('DOMContentLoaded', function () {
        const carte = document.getElementById('pgInvitation');
        const texte = carte && carte.querySelector('[data-pg-invitation-texte]');
        const boutonActiver = carte && carte.querySelector('.pg-invitation-actions [data-pg-activer]');
        const lignesOff = document.querySelectorAll('[data-pg-notif-off]');
        const lignesOn = document.querySelectorAll('[data-pg-notif-on]');
        const boutonsActiver = document.querySelectorAll('[data-pg-activer]');
        const lignesInstaller = document.querySelectorAll('[data-pg-installer]');

        function reportee() {
            return Number(localStorage.getItem(CLE_REPORT) || 0) > Date.now();
        }

        function montrerCarte(message, libelleBouton) {
            if (!carte || reportee()) return;
            if (message) texte.textContent = message;
            if (boutonActiver) {
                boutonActiver.hidden = !libelleBouton;
                if (libelleBouton) boutonActiver.textContent = libelleBouton;
            }
            carte.hidden = false;
            requestAnimationFrame(function () { carte.classList.add('pg-visible'); });
        }

        function cacherCarte() {
            if (!carte) return;
            carte.classList.remove('pg-visible');
            window.setTimeout(function () { carte.hidden = true; }, 250);
        }

        // Bouton grisé pendant l'activation : le clic est pris en compte et ne peut pas être doublé
        function occuper(oui) {
            boutonsActiver.forEach(function (b) {
                b.disabled = oui;
                b.textContent = oui ? 'Activation…' : 'Activer';
            });
        }

        function appliquer(etat) {
            const off = etat !== 'actives';
            lignesOn.forEach(function (l) { l.hidden = off; });
            document.body.classList.toggle('pg-notif-off', off && etat !== 'impossible');
            lignesOff.forEach(function (l) {
                l.hidden = !off || etat === 'impossible';
                const libelle = l.querySelector('span');
                const bouton = l.querySelector('button');
                if (etat === 'bloquees') {
                    libelle.textContent = 'Notifications bloquées dans ce navigateur';
                    bouton.hidden = true;
                } else {
                    libelle.textContent = 'Notifications désactivées sur cet appareil';
                    bouton.hidden = false;
                }
            });
            if (!off) { cacherCarte(); return; }
            if (etat === 'bloquees') {
                montrerCarte('Les notifications sont bloquées pour Dispromalt. Autorisez-les dans les réglages du site (le cadenas à gauche de l\'adresse), puis rechargez la page.', null);
            } else if (etat === 'iphone') {
                montrerCarte('Sur iPhone, installez d\'abord Dispromalt : touchez Partager, puis « Sur l\'écran d\'accueil ». Ouvrez-la depuis cette icône et activez les notifications.', null);
            } else if (etat === 'inactives') {
                montrerCarte('Une notification s\'affiche sur votre téléphone ou votre ordinateur, comme un message. Quand le navigateur le demande, choisissez « Autoriser ».', 'Activer');
            }
        }

        async function etatActuel() {
            if (!pushPossible) return ios && !installee ? 'iphone' : 'impossible';
            if (Notification.permission === 'denied') return 'bloquees';
            if (Notification.permission !== 'granted') return 'inactives';
            try {
                const reg = await navigator.serviceWorker.getRegistration('/');
                const abonnement = reg && await reg.pushManager.getSubscription();
                return abonnement ? 'actives' : 'inactives';
            } catch (e) {
                return 'inactives';
            }
        }

        boutonsActiver.forEach(function (b) {
            b.addEventListener('click', function (e) { e.stopPropagation(); window.DispromaltPush.activer(); });
        });
        document.querySelectorAll('[data-pg-desactiver]').forEach(function (b) {
            b.addEventListener('click', function (e) { e.stopPropagation(); window.DispromaltPush.desactiver(); });
        });
        if (carte) {
            carte.querySelector('[data-pg-plus-tard]').addEventListener('click', function () {
                localStorage.setItem(CLE_REPORT, String(Date.now() + TROIS_JOURS));
                cacherCarte();
            });
        }
        document.addEventListener('dispromalt:push', function (e) {
            occuper(e.detail.etat === 'en-cours');
            if (e.detail.etat === 'en-cours') return;
            if (e.detail.etat === 'attente') {
                localStorage.removeItem(CLE_REPORT);
                montrerCarte('Le navigateur attend votre réponse : choisissez « Autoriser » en haut de la page, ou touchez la cloche ou le cadenas près de l\'adresse.', 'Réessayer');
                return;
            }
            if (e.detail.etat === 'erreur') {
                localStorage.removeItem(CLE_REPORT);
                montrerCarte('L\'activation n\'a pas abouti : ' + e.detail.message + '. Réessayez dans un instant.', 'Réessayer');
                return;
            }
            appliquer(e.detail.etat);
        });

        // ── Installation sur l'appareil
        function montrerInstaller(visible) {
            lignesInstaller.forEach(function (l) { l.hidden = !visible; });
        }
        lignesInstaller.forEach(function (l) {
            l.querySelector('[data-pg-installer-btn]').addEventListener('click', async function (e) {
                e.stopPropagation();
                if (demandeInstallation) {
                    demandeInstallation.prompt();
                    const choix = await demandeInstallation.userChoice;
                    demandeInstallation = null;
                    if (choix.outcome === 'accepted') montrerInstaller(false);
                } else if (ios) {
                    localStorage.removeItem(CLE_REPORT);
                    montrerCarte('Pour installer Dispromalt sur iPhone : touchez Partager, puis « Sur l\'écran d\'accueil ».', null);
                }
            });
        });
        window.addEventListener('beforeinstallprompt', function (e) {
            e.preventDefault();
            demandeInstallation = e;
            if (!installee) montrerInstaller(true);
        });
        window.addEventListener('appinstalled', function () { montrerInstaller(false); });
        if (ios && !installee) montrerInstaller(true);

        // La carte arrive un peu après la page, pour ne pas couper la lecture
        etatActuel().then(function (etat) {
            window.setTimeout(function () { appliquer(etat); }, 1500);
        });
    });

    // L'événement peut arriver avant DOMContentLoaded
    window.addEventListener('beforeinstallprompt', function (e) { e.preventDefault(); demandeInstallation = e; });
})();
