/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * Pichinov — Mobile : script propre à l'objet « facture client ». Chargé après js/receptionmobile.js (script commun) ;
 * utiliser window.PichinovMobile (small, text, titleText, page, labelLines, labelList, markCreateRow, cards...).
 * Un seul auteur par fichier : la session de cet objet.
 * - saisie d'un règlement (compta/paiement.php) : liste des factures à régler en fiches.
 * 1.3.0 : libellés des formulaires de ligne, derniers événements, ligne de total de la liste, onglets Contacts,
 * Fichiers joints et Événements : couche commune (body.rm-shared), activée ci-dessous.
 * Rendu sous 600 px par css/rm-invoice.css ; sur ordinateur, les classes posées ici ne changent rien.
 */
(function () {
	'use strict';

	// Shared layer of the common script: to be set when this script loads, before the page is ready
	if (window.PichinovMobile) {
		window.PichinovMobile.shared = true;
	}

	/* Column title of each cell position, colspans counted */
	function columnLabels(pm, row) {
		var labels = [];
		if (!row) {
			return labels;
		}
		Array.prototype.forEach.call(row.cells, function (cell) {
			var label = pm.titleText(cell);
			for (var k = 0; k < (cell.colSpan || 1); k++) {
				labels.push(k === 0 ? label : '');
			}
		});
		return labels;
	}

	/* Label each cell of the rows from the column titles; empty cells take no place */
	function labelRows(pm, rows, labels, keepempty) {
		Array.prototype.forEach.call(rows, function (tr) {
			var col = 0;
			Array.prototype.forEach.call(tr.cells, function (td) {
				var label = labels[col] || '';
				col += (td.colSpan || 1);
				if (!keepempty && pm.text(td) === '' && !td.querySelector('a, img, input, select, textarea, span.badge, span[class*="fa"]')) {
					td.classList.add('rm-empty');
					return;
				}
				if (label !== '' && !td.hasAttribute('data-rm-label')) {
					td.setAttribute('data-rm-label', label);
				}
			});
		});
	}

	/* Payment (compta/paiement.php): the invoices to pay, one card each, the amount to pay in full width */
	function labelPayment(pm) {
		document.body.classList.add('rm-inv-payment');
		var table = document.getElementById('customer-invoices-paiments-list');
		if (!table) {
			return;
		}
		table.classList.add('rm-paylist');
		var labels = columnLabels(pm, table.querySelector('tr.liste_titre'));
		var rows = Array.prototype.filter.call(table.rows, function (tr) {
			return !tr.classList.contains('liste_titre');
		});
		labelRows(pm, rows, labels, false);
		rows.forEach(function (tr) {
			var ref = tr.querySelector('td a[href*="/compta/facture/card.php"]');
			if (ref) {
				ref.closest('td').classList.add('rm-main');
			}
			Array.prototype.forEach.call(tr.cells, function (td) {
				if (td.querySelector('input[type="text"], input:not([type])')) {
					td.classList.add('rm-payinput');
				}
			});
		});
	}

	function init() {
		var pm = window.PichinovMobile;
		var page = pm ? pm.page() : null;
		if (!page || page.key !== 'invoice') {
			return;
		}
		if (/\/compta\/paiement\.php$/.test(window.location.pathname)) {
			labelPayment(pm);
		}
	}

	// After the common script, which registers its own DOMContentLoaded listener first
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
