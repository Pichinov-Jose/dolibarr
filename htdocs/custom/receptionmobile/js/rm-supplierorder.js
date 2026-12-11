/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * Pichinov — Mobile : script propre à l'objet « commande fournisseur ». Chargé après js/receptionmobile.js (script commun) ;
 * utiliser window.PichinovMobile (small, text, titleText, page, labelLines, labelList, markCreateRow, cards...).
 * Un seul auteur par fichier : la session de cet objet.
 *
 * - réception des produits (dispatch.php) : une fiche par ligne de commande (produit, quantités, quantité à recevoir,
 *   entrepôt), titres réduits aux commandes globales « Vider » et entrepôt « Forcer à » ; produits déjà reçus en fiches.
 * 1.3.0 : ligne en modification, fichiers joints et derniers événements de la fiche, liste (filtres complémentaires, total),
 * onglets Contacts, Fichiers joints, Événements : couche commune (body.rm-shared), activée ci-dessous.
 * Tout ne s'applique que sous 600 px (classes posées ici, règles dans css/rm-supplierorder.css sous @media).
 */
(function () {
	'use strict';

	// Shared layer of the common script: to be set when this script loads, before the page is ready
	if (window.PichinovMobile) {
		window.PichinovMobile.shared = true;
	}

	/* The responsive wrapper of a table turned into cards must not scroll any more */
	function markWrapper(table) {
		var wrapper = table.parentElement;
		if (wrapper && /div-table-responsive/.test(wrapper.className)) {
			wrapper.classList.add('rm-cardswrap');
		}
	}

	/* ---------- Réception des produits (dispatch.php) ---------- */

	function initDispatch(pm) {
		var reset = document.getElementById('autoreset');
		var table = reset ? reset.closest('table') : null;
		if (!table) {
			return;
		}
		table.classList.add('rm-so-dispatch');
		markWrapper(table);
		var head = reset.closest('tr');
		head.classList.add('rm-so-disphead');
		var labels = pm.headLabels(head);
		// Title row: keep only the global commands (« Vider », warehouse « Forcer à »)
		Array.prototype.forEach.call(head.cells, function (cell) {
			if (cell.querySelector('#autoreset')) {
				cell.classList.add('rm-so-dispreset');
			} else if (cell.querySelector('select')) {
				cell.classList.add('rm-so-dispwarehouse');
			} else {
				cell.classList.add('rm-so-empty');
			}
		});
		var current = null;
		Array.prototype.forEach.call(table.rows, function (tr) {
			if (tr === head) {
				return;
			}
			var pos = pm.columnsOf(tr);
			var form = !!tr.querySelector('input.qtydispatchinput, input[name^="lot_number"]');
			tr.classList.add(form ? 'rm-so-dispform' : 'rm-so-dispinfo');
			if (!form) {
				current = tr;
			} else if (current) {
				tr.classList.add('rm-so-dispfollow');
			}
			Array.prototype.forEach.call(tr.cells, function (td, i) {
				var label = labels[pos[i]] || '';
				if (!form && i === 0) {
					td.classList.add('rm-so-dispdesc');
					return;
				}
				// « This product does not use lot/serial numbers »: obvious, takes room on the card
				if (!form && td.classList.contains('dispatch_batch_number') && !td.querySelector('a, input')) {
					td.classList.add('rm-so-empty');
					return;
				}
				if (td.querySelector('input.qtydispatchinput')) {
					td.classList.add('rm-so-dispqty');
				} else if (td.querySelector('.splitbutton')) {
					td.classList.add('rm-so-dispsplit');
					return;
				} else if (td.querySelector('select[name^="entrepot"]')) {
					td.classList.add('rm-so-dispwh');
				}
				if (pm.isEmptyCell(td) || (form && td.colSpan > 1 && !td.querySelector('input:not([type="hidden"]), select'))) {
					td.classList.add('rm-so-empty');
					return;
				}
				if (form && !td.classList.contains('rm-so-dispqty') && !td.classList.contains('rm-so-dispwh')) {
					td.classList.add('rm-so-dispfield');	// lot number, sell-by / eat-by dates, price...
				}
				if (label !== '') {
					td.setAttribute('data-rm-label', label);
				}
			});
		});
		// Products already received (lines of receptions)
		pm.cards(document.getElementById('dispatch_received_products'));
	}

	function init() {
		var pm = window.PichinovMobile;
		var page = pm ? pm.page() : null;
		if (!page || page.key !== 'supplierorder') {
			return;
		}
		if (/\/dispatch\.php$/.test(window.location.pathname)) {
			initDispatch(pm);
		}
	}

	// After the common script, which registers its own DOMContentLoaded listener first
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
