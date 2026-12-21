/* Suivi des erreurs JavaScript. Chargé par templates/_sentry.html.twig. */
(function () {
    // Bloqueur de publicité ou CDN injoignable : la page continue sans suivi.
    if (!window.Sentry) return;

    var reglages = document.currentScript.dataset;

    // Les recherches (?q=, ?nom=) et les attributs title contiennent des noms de personnes :
    // on les retire de tous les textes envoyés.
    function nettoyer(valeur) {
        if (typeof valeur === 'string') {
            return valeur
                .replace(/((?:https?:\/\/|^\/)[^\s"'?#]*)\?[^\s"')]*/g, '$1')
                .replace(/\[(title|alt|aria-label)="[^"]*"\]/g, '[$1]');
        }
        if (Array.isArray(valeur)) return valeur.map(nettoyer);
        if (valeur && Object.getPrototypeOf(valeur) === Object.prototype) {
            Object.keys(valeur).forEach(function (cle) { valeur[cle] = nettoyer(valeur[cle]); });
        }
        return valeur;
    }

    var integrations = [
        Sentry.browserTracingIntegration(),
        Sentry.consoleLoggingIntegration({ levels: ['warn', 'error'] })
    ];

    // L'enregistrement contient l'adresse complète, impossible à filtrer : pas de replay
    // sur une page ouverte avec une recherche ou un filtre (l'erreur, elle, est envoyée).
    if (!window.location.search) {
        integrations.push(Sentry.replayIntegration({
            maskAllText: true,
            maskAllInputs: true,
            blockAllMedia: true,
            beforeAddRecordingEvent: nettoyer,
            // Le texte est masqué d'office, pas les attributs : ceux-ci portent des noms ou des jetons.
            maskAttributes: [
                'title', 'placeholder', 'aria-label', 'onclick', 'content',
                'data-nom', 'data-pg-prenom', 'data-utilisateur', 'data-agent', 'data-bon-employe',
                'data-initial', 'data-texte', 'data-recherche', 'data-libelle', 'data-devis-libelle',
                'data-token', 'data-jeton', 'data-csrf', 'data-prototype'
            ]
        }));
    }

    Sentry.init({
        dsn: reglages.dsn,
        environment: reglages.environnement,
        release: reglages.release || undefined,
        // Ignore les erreurs venant des extensions du navigateur.
        allowUrls: [window.location.origin],
        dataCollection: {
            userInfo: false,
            cookies: false,
            httpHeaders: false,
            httpBodies: [],
            urlQueryParams: false,
            stackFrameVariables: false
        },
        integrations: integrations,
        tracesSampleRate: Number(reglages.tauxTraces),
        // Une session n'est enregistrée que si une erreur survient.
        replaysSessionSampleRate: 0,
        replaysOnErrorSampleRate: 1,
        beforeSendSpan: nettoyer,
        beforeSendLog: nettoyer
    });

    // Erreurs et métadonnées des enregistrements passent toutes deux par ici.
    Sentry.addEventProcessor(function (evenement) {
        ['request', 'exception', 'breadcrumbs', 'urls'].forEach(function (cle) {
            if (evenement[cle]) evenement[cle] = nettoyer(evenement[cle]);
        });
        return evenement;
    });
})();
