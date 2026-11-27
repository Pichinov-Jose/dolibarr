/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * Pichinov — Mobile : script propre à l'objet « facture fournisseur ». Chargé après js/receptionmobile.js (script commun) ;
 * utiliser window.PichinovMobile (small, text, titleText, page, labelLines, labelList, markCreateRow, cards...).
 * Un seul auteur par fichier : la session de cet objet.
 * Pose des classes et des libellés (data-rm-label) mis en forme sous 600 px par css/rm-supplierinvoice.css ;
 * sur ordinateur, aucune règle ne les utilise.
 * - fiche : règlements en fiches.
 * 1.3.0 : ligne en modification, fichiers joints, description dépliée pour une ligne libre, ligne de total de la liste,
 * onglets Contacts et Fichiers joints : couche commune (body.rm-shared), activée ci-dessous.
 */
(function () {
	'use strict';

	// Shared layer of the common script: to be set when this script loads, before the page is ready
	if (window.PichinovMobile) {
		window.PichinovMobile.shared = true;
	}

	/* Card, payments table (validated invoice): each payment (ref, date, type, bank account, delete, amount) becomes
	   a small card; the total rows (already paid, billed, remainder) stay label / amount. Only when there are payments. */
	function labelPayments(pm) {
		var table = document.querySelector('table.paymenttable');
		if (!table) {
			return;
		}
		var head = table.querySelector('tr.liste_titre');
		var labels = [];
		if (head) {
			Array.prototype.forEach.call(head.cells, function (cell, i) {
				labels[i] = pm.titleText(cell);
			});
		}
		var rows = Array.prototype.filter.call(table.querySelectorAll('tr.oddeven'), function (tr) {
			return !!tr.querySelector('a[href*="/fourn/paiement/card.php"]');
		});
		if (!rows.length) {
			return;
		}
		table.classList.add('rm-paycards');
		rows.forEach(function (tr) {
			tr.classList.add('rm-payrow');
			var last = tr.cells.length - 1;
			Array.prototype.forEach.call(tr.cells, function (td, i) {
				if (i === 0) {
					td.classList.add('rm-payref');
				} else if (i === last) {
					td.classList.add('rm-payamount');
				} else if (td.querySelector('a[href*="action=deletepayment"]')) {
					td.classList.add('rm-paydelete');
				} else if (pm.text(td) === '') {
					td.classList.add('rm-empty');
				} else if (labels[i]) {
					td.setAttribute('data-rm-label', labels[i]);
				}
			});
		});
	}

	function init() {
		var pm = window.PichinovMobile;
		var page = pm ? pm.page() : null;
		if (!page || page.key !== 'supplierinvoice') {
			return;
		}
		if (page.type === 'card') {
			labelPayments(pm);
		}
	}

	// After the common script, which registers its own DOMContentLoaded listener first
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
