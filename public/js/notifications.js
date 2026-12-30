/*
 * Notifications Dispromalt — une seule cloche par page.
 *
 * Configuration : <div id="central-notifications" data-csrf="…" data-floating="1|0">
 *   - data-floating="1" : cloche flottante (pages sans cloche dans la barre du haut)
 *   - data-floating="0" : la cloche de la barre du haut est utilisée ; elle contient
 *                         les éléments marqués ci-dessous.
 *
 * Éléments reconnus n'importe où dans la page :
 *   [data-notif-badge]        compteur (data-base = alertes déjà comptées côté serveur)
 *   [data-notif-list]         zone où la liste des notifications est affichée
 *   [data-notif-read-all]     bouton « Tout lire »
 *   [data-notif-sound-toggle] bouton son activé / coupé
 *   [data-notif-open]         bouton qui ouvre la cloche (recharge la liste)
 *
 * À l'arrivée d'une nouvelle notification : son, vibration (téléphone) et bandeau.
 */
(function () {
    'use strict';

    const POLL_MS = 15000;
    const RELANCES_SAUTEES = 4;   // session expirée : un essai sur 4, soit un par minute
    const SOUND_KEY = 'dispromalt-notif-sound';
    // Version de ce script (le ?v=… de son adresse), comparée à celle du serveur.
    const VERSION = document.currentScript ? new URL(document.currentScript.src).searchParams.get('v') : null;

    document.addEventListener('DOMContentLoaded', function () {
        const root = document.getElementById('central-notifications');
        if (!root) return;

        const csrf = root.dataset.csrf || '';
        const floating = root.dataset.floating !== '0';
        const all = (selector) => Array.from(document.querySelectorAll(selector));

        // Plus grand identifiant déjà vu, mémorisé d'une page à l'autre (null = jamais venu sur cet appareil) :
        // une notification arrivée pendant un changement de page déclenche quand même le bandeau.
        const CLE_VU = 'dispromalt-notif-vu-' + (root.dataset.utilisateur || 'anonyme');
        function lireVu() {
            try {
                const v = parseInt(localStorage.getItem(CLE_VU) || '', 10);
                return Number.isNaN(v) ? null : v;
            } catch (e) { return null; }
        }
        function noterVu(id) {
            try { localStorage.setItem(CLE_VU, String(id)); } catch (e) { /* stockage indisponible */ }
        }
        let lastSeenId = lireVu();
        let loading = false;
        let sessionExpiree = false;   // vrai après un 401 : on espace les relances automatiques
        let relances = 0;

        // ─────────────────────────────────────────────────────────
        // SON — petit carillon généré par le navigateur (aucun fichier)
        // ─────────────────────────────────────────────────────────
        let audioCtx = null;

        function soundEnabled() {
            return localStorage.getItem(SOUND_KEY) !== 'off';
        }

        function unlockAudio() {
            // Les navigateurs n'autorisent le son qu'après une interaction de l'utilisateur.
            try {
                if (!audioCtx) {
                    const Ctx = window.AudioContext || window.webkitAudioContext;
                    if (Ctx) audioCtx = new Ctx();
                }
                if (audioCtx && audioCtx.state === 'suspended') audioCtx.resume();
            } catch (e) { /* son indisponible */ }
        }
        ['pointerdown', 'keydown', 'touchstart'].forEach(function (evt) {
            document.addEventListener(evt, unlockAudio, { passive: true });
        });

        function playChime() {
            if (!soundEnabled() || !audioCtx || audioCtx.state !== 'running') return;
            const now = audioCtx.currentTime;
            // Deux notes ascendantes, brèves, style « message reçu »
            [[880, 0], [1318.5, 0.13]].forEach(function (note) {
                const osc = audioCtx.createOscillator();
                const gain = audioCtx.createGain();
                osc.type = 'sine';
                osc.frequency.value = note[0];
                const start = now + note[1];
                gain.gain.setValueAtTime(0.0001, start);
                gain.gain.exponentialRampToValueAtTime(0.35, start + 0.015);
                gain.gain.exponentialRampToValueAtTime(0.0001, start + 0.35);
                osc.connect(gain).connect(audioCtx.destination);
                osc.start(start);
                osc.stop(start + 0.4);
            });
        }

        function refreshSoundToggles() {
            all('[data-notif-sound-toggle]').forEach(function (btn) {
                const on = soundEnabled();
                btn.replaceChildren();
                const icon = document.createElement('i');
                icon.className = on ? 'fas fa-volume-up' : 'fas fa-volume-mute';
                btn.appendChild(icon);
                btn.title = on ? 'Son activé — cliquer pour couper' : 'Son coupé — cliquer pour activer';
                btn.setAttribute('aria-label', btn.title);
            });
        }

        // ─────────────────────────────────────────────────────────
        // BANDEAU « nouveau message »
        // ─────────────────────────────────────────────────────────
        function showToast(item, extra) {
            let host = document.getElementById('notif-toast-host');
            if (!host) {
                host = document.createElement('div');
                host.id = 'notif-toast-host';
                document.body.appendChild(host);
            }

            const toast = document.createElement('div');
            toast.className = 'notif-toast notif-toast-' + (item.type || 'info');
            toast.setAttribute('role', 'status');

            const icon = document.createElement('div');
            icon.className = 'notif-toast-icon';
            const i = document.createElement('i');
            i.className = 'fas fa-bell';
            icon.appendChild(i);

            const body = document.createElement('div');
            body.className = 'notif-toast-body';
            const entete = document.createElement('div');
            entete.className = 'notif-toast-entete';
            const app = document.createElement('span');
            app.textContent = 'Dispromalt';
            const quand = document.createElement('span');
            quand.textContent = 'maintenant';
            entete.append(app, quand);
            const title = document.createElement('strong');
            title.textContent = item.title + (extra > 0 ? '  (+' + extra + ')' : '');
            const msg = document.createElement('span');
            msg.textContent = item.message;
            body.append(entete, title, msg);

            const close = document.createElement('button');
            close.type = 'button';
            close.className = 'notif-toast-close';
            close.setAttribute('aria-label', 'Fermer');
            close.textContent = '×';

            toast.append(icon, body, close);
            host.appendChild(toast);

            const remove = () => {
                if (toast.classList.contains('notif-toast-sortie')) return;
                toast.classList.add('notif-toast-sortie');
                window.setTimeout(() => toast.remove(), 280);
            };
            close.addEventListener('click', function (e) { e.stopPropagation(); remove(); });
            toast.addEventListener('click', function () {
                if (item.url && item.url.startsWith('/') && !item.url.startsWith('//')) {
                    markAsRead(item.id).finally(function () { window.location.href = item.url; });
                } else {
                    remove();
                }
            });
            window.setTimeout(remove, 7000);
        }

        // ─────────────────────────────────────────────────────────
        // AFFICHAGE
        // ─────────────────────────────────────────────────────────
        function setBadges(unread) {
            all('[data-notif-badge]').forEach(function (badge) {
                const value = (Number(badge.dataset.base) || 0) + (Number(unread) || 0);
                badge.textContent = value > 99 ? '99+' : String(value);
                badge.hidden = value < 1;
            });
        }

        function addText(parent, tag, className, content) {
            const element = document.createElement(tag);
            if (className) element.className = className;
            element.textContent = content;
            parent.appendChild(element);
            return element;
        }

        function formatDate(value) {
            try {
                return new Date(value).toLocaleString('fr-FR', {
                    day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit'
                });
            } catch (e) {
                return '';
            }
        }

        function renderList(list, notifications) {
            list.replaceChildren();

            if (!notifications.length) {
                addText(list, 'p', 'central-notif-empty', 'Aucune notification pour le moment.');
                return;
            }

            notifications.forEach(function (item) {
                const card = document.createElement('div');
                card.className = 'central-notif-item' + (item.read ? '' : ' unread');

                const title = addText(card, 'strong', 'central-notif-title', item.title);
                title.title = item.title;
                addText(card, 'p', 'central-notif-message', item.message);
                addText(card, 'small', 'central-notif-date', formatDate(item.createdAt));

                const actions = document.createElement('div');
                actions.className = 'central-notif-actions';

                if (!item.read) {
                    const mark = document.createElement('button');
                    mark.type = 'button';
                    mark.className = 'btn btn-sm btn-outline-primary';
                    mark.textContent = 'Marquer comme lue';
                    mark.addEventListener('click', function (e) {
                        e.stopPropagation();
                        markAsRead(item.id);
                    });
                    actions.appendChild(mark);
                }

                if (item.url && item.url.startsWith('/') && !item.url.startsWith('//')) {
                    const link = document.createElement('a');
                    link.className = 'btn btn-sm btn-link';
                    link.href = item.url;
                    link.textContent = 'Consulter';
                    link.addEventListener('click', function () {
                        if (!item.read) markAsRead(item.id);
                    });
                    actions.appendChild(link);
                }

                card.appendChild(actions);
                list.appendChild(card);
            });
        }

        // ─────────────────────────────────────────────────────────
        // API
        // ─────────────────────────────────────────────────────────
        // X-Requested-With : sans session, le serveur répond 401 au lieu de rediriger vers la page
        // de connexion, et ne retient pas l'adresse de l'API comme page à ouvrir après connexion.
        const ENTETES = { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' };

        function afficherSessionExpiree() {
            sessionExpiree = true;
            // Le dernier compteur connu n'est plus à jour : « ! » le signale sans ouvrir la cloche.
            all('[data-notif-badge]').forEach(function (badge) {
                badge.textContent = '!';
                badge.hidden = false;
            });
            all('[data-notif-list]').forEach(function (list) {
                list.replaceChildren();
                addText(list, 'p', 'central-notif-error', 'Votre session a expiré.');
                const lien = addText(list, 'a', 'btn btn-sm btn-link', 'Se reconnecter');
                lien.href = window.location.pathname + window.location.search;
            });
        }

        // Après une mise en ligne, une page restée ouverte garde l'ancienne version : elle se recharge
        // seule quand on ne la regarde pas, sauf si une saisie ou un formulaire refusé serait perdu.
        let saisie = false;
        ['input', 'change'].forEach(function (type) {
            document.addEventListener(type, function () { saisie = true; }, true);
        });

        function mettreAJour(version) {
            if (!VERSION || !version || version === VERSION) return;
            if (document.visibilityState !== 'hidden' || saisie) return;
            if (document.querySelector('.is-invalid, .modal.show, canvas.bat-signature')) return;
            window.location.replace(window.location.pathname + window.location.search);
        }

        async function loadNotifications() {
            if (loading) return;
            loading = true;
            try {
                const response = await fetch('/api/notifications', {
                    credentials: 'same-origin',
                    headers: ENTETES
                });
                if (response.status === 401) {
                    afficherSessionExpiree();
                    return;
                }
                if (!response.ok) throw new Error('HTTP ' + response.status);

                const data = await response.json();
                sessionExpiree = false;
                const notifications = data.notifications || [];
                setBadges(data.unread);
                all('[data-notif-list]').forEach(function (list) { renderList(list, notifications); });

                // Nouvelles notifications depuis le dernier chargement → son + bandeau
                const maxId = notifications.reduce(function (m, n) { return Math.max(m, n.id); }, 0);
                const vuAilleurs = lireVu();   // un autre onglet a peut-être déjà affiché le bandeau
                if (vuAilleurs !== null && vuAilleurs > (lastSeenId || 0)) lastSeenId = vuAilleurs;
                if (lastSeenId !== null) {
                    const fresh = notifications.filter(function (n) { return n.id > lastSeenId && !n.read; });
                    if (fresh.length) {
                        playChime();
                        if (navigator.vibrate) navigator.vibrate([180, 80, 180]);
                        showToast(fresh[0], fresh.length - 1);
                    }
                }
                lastSeenId = Math.max(lastSeenId || 0, maxId);
                noterVu(lastSeenId);
                mettreAJour(data.version);
            } catch (error) {
                console.error('[Notifications] Chargement impossible :', error);
                all('[data-notif-list]').forEach(function (list) {
                    list.replaceChildren();
                    addText(list, 'p', 'central-notif-error', 'Impossible de charger les notifications.');
                });
            } finally {
                loading = false;
            }
        }

        async function post(url) {
            const response = await fetch(url, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { ...ENTETES, 'X-CSRF-TOKEN': csrf }
            });
            if (!response.ok) throw new Error('HTTP ' + response.status);
        }

        async function markAsRead(id) {
            try {
                await post('/api/notifications/' + encodeURIComponent(id) + '/read');
                await loadNotifications();
            } catch (error) {
                console.error('[Notifications] Lecture impossible :', error);
            }
        }

        // ─────────────────────────────────────────────────────────
        // ÉVÉNEMENTS
        // ─────────────────────────────────────────────────────────
        all('[data-notif-read-all]').forEach(function (btn) {
            btn.addEventListener('click', async function (e) {
                e.stopPropagation();
                try {
                    await post('/api/notifications/read-all');
                    await loadNotifications();
                } catch (error) {
                    console.error('[Notifications] Action impossible :', error);
                }
            });
        });

        all('[data-notif-sound-toggle]').forEach(function (btn) {
            btn.addEventListener('click', function (e) {
                e.stopPropagation();
                localStorage.setItem(SOUND_KEY, soundEnabled() ? 'off' : 'on');
                refreshSoundToggles();
                unlockAudio();
                playChime();
            });
        });
        refreshSoundToggles();

        all('[data-notif-open]').forEach(function (btn) {
            btn.addEventListener('click', function () { loadNotifications(); });
        });

        if (floating) {
            const button = document.getElementById('central-notifications-button');
            const panel = document.getElementById('central-notifications-panel');
            if (button && panel) {
                button.addEventListener('click', function () {
                    const isOpen = panel.hidden;
                    panel.hidden = !isOpen;
                    button.setAttribute('aria-expanded', String(isOpen));
                });
                document.addEventListener('click', function (event) {
                    if (!root.contains(event.target)) {
                        panel.hidden = true;
                        button.setAttribute('aria-expanded', 'false');
                    }
                });
            }
        }

        // Message envoyé par le service worker à l'arrivée d'un push → mise à jour immédiate
        if ('serviceWorker' in navigator) {
            navigator.serviceWorker.addEventListener('message', function (event) {
                if (event.data && event.data.type === 'dispromalt:new-notification') {
                    loadNotifications();
                }
            });
        }

        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState === 'visible') loadNotifications();
        });

        loadNotifications();
        window.setInterval(function () {
            // Session expirée : on continue plus lentement, l'utilisateur a pu se reconnecter dans une autre fenêtre.
            relances++;
            if (!sessionExpiree || relances % RELANCES_SAUTEES === 0) loadNotifications();
        }, POLL_MS);
    });
})();
