/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * Pichinov — Mobile : script propre à l'objet « commande client ». Chargé après js/receptionmobile.js (script commun) ;
 * utiliser window.PichinovMobile (small, text, titleText, page, labelLines, labelList, markCreateRow, cards...).
 * Un seul auteur par fichier : la session de cet objet.
 *
 * 1.3.0 : la commande client utilise la couche commune (body.rm-shared) : libellés des formulaires de ligne, derniers
 * événements, onglets Contacts / Fichiers joints / Notes, filtres repliés de la liste (état vide -5 compris) et filtres
 * complémentaires derrière le même bouton. Il n'y a plus rien de propre à la commande client.
 */
(function () {
	'use strict';

	// Shared layer of the common script: to be set when this script loads, before the page is ready
	if (window.PichinovMobile) {
		window.PichinovMobile.shared = true;
	}
})();
