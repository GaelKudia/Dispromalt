/* Télécharge en CSV (Excel français : « ; » et accents) les lignes affichées d'un tableau. */
function exporterTableau(selecteur, nom) {
    const tableau = document.querySelector(selecteur);
    if (!tableau) return;

    const cellule = (c) => {
        let texte = c.innerText.replace(/\s+/g, ' ').trim();
        // Un nom commençant par = + @ ou - serait exécuté comme une formule par Excel.
        if (/^[=+@-]/.test(texte) && !/^[+-]?[\d\s.,]*$/.test(texte)) texte = "'" + texte;
        return '"' + texte.replace(/"/g, '""') + '"';
    };
    const csv = Array.from(tableau.rows)
        .filter((ligne) => getComputedStyle(ligne).display !== 'none')
        .map((ligne) => Array.from(ligne.cells).map(cellule).join(';'))
        .join('\r\n');

    const jour = new Date();
    const date = [jour.getFullYear(), jour.getMonth() + 1, jour.getDate()].map((n) => String(n).padStart(2, '0')).join('-');
    const lien = document.createElement('a');
    lien.href = URL.createObjectURL(new Blob(['\uFEFF' + csv], { type: 'text/csv;charset=utf-8' }));
    lien.download = nom + '_' + date + '.csv';
    document.body.append(lien);
    lien.click();
    lien.remove();
    setTimeout(() => URL.revokeObjectURL(lien.href), 1000);
}
