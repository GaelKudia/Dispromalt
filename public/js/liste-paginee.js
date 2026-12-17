/**
 * Recherche et pagination pour les tableaux marqués data-liste-paginee="10".
 * Les lignes vides (« Aucun devis… ») portent data-ligne-vide et sont ignorées.
 */
(function () {
    'use strict';

    function normaliser(texte) {
        return texte.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function preparer(table) {
        const parPage = parseInt(table.dataset.listePaginee, 10) || 10;
        const lignes = Array.from(table.tBodies[0].rows).filter(l => !l.hasAttribute('data-ligne-vide'));
        if (lignes.length <= parPage) return; // liste courte : rien à ajouter

        const textes = lignes.map(l => normaliser(l.textContent));
        const ancre = table.closest('.table-responsive') || table;
        let page = 1;

        const recherche = document.createElement('input');
        recherche.type = 'search';
        recherche.className = 'form-control form-control-sm mb-2';
        recherche.style.maxWidth = '320px';
        recherche.placeholder = 'Rechercher (numéro, agent, objet…)';
        recherche.setAttribute('aria-label', 'Rechercher dans la liste');
        ancre.before(recherche);

        const barre = document.createElement('div');
        barre.className = 'd-flex justify-content-between align-items-center flex-wrap gap-2 mt-2';
        const info = document.createElement('small');
        info.className = 'text-muted';
        info.setAttribute('aria-live', 'polite');
        const boutons = document.createElement('div');
        boutons.className = 'd-flex gap-2';
        const creer = (texte, pas) => {
            const b = document.createElement('button');
            b.type = 'button';
            b.className = 'btn btn-sm btn-outline-secondary';
            b.textContent = texte;
            b.addEventListener('click', () => { page += pas; afficher(); });
            boutons.append(b);
            return b;
        };
        const precedent = creer('Précédent', -1);
        const suivant = creer('Suivant', 1);
        barre.append(info, boutons);
        ancre.after(barre);

        function afficher() {
            const mots = normaliser(recherche.value.trim());
            const trouvees = lignes.filter((l, i) => textes[i].includes(mots));
            const pages = Math.max(1, Math.ceil(trouvees.length / parPage));
            page = Math.min(Math.max(1, page), pages);
            const visibles = new Set(trouvees.slice((page - 1) * parPage, page * parPage));

            lignes.forEach(l => {
                if (visibles.has(l)) l.style.removeProperty('display');
                else l.style.setProperty('display', 'none', 'important');
            });
            info.textContent = trouvees.length === 0
                ? 'Aucun résultat'
                : `Page ${page} sur ${pages} — ${trouvees.length} devis`;
            precedent.disabled = page <= 1;
            suivant.disabled = page >= pages;
        }

        recherche.addEventListener('input', () => { page = 1; afficher(); });
        afficher();
    }

    document.addEventListener('DOMContentLoaded', () => {
        document.querySelectorAll('table[data-liste-paginee]').forEach(preparer);
    });
})();
