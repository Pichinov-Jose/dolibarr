/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * Pichinov — Mobile : script propre à l'objet « produit (fiche, onglets, liste) ». Chargé après js/receptionmobile.js (script commun) ;
 * utiliser window.PichinovMobile (small, text, titleText, page, labelLines, labelList, markCreateRow).
 * Un seul auteur par fichier : la session de cet objet.
 *
 * Pose seulement des classes ; la mise en forme est dans css/rm-product.css, sous 600 px de large :
 * - formulaires (fiche en modification, transfert / correction de stock, prix d'achat, TVA) : table.rm-pstack,
 *   cellules rm-plabel (libellé, au-dessus) et rm-pfield (champ, pleine largeur) ; le formulaire de création
 *   (action add) est laissé au module productquickcreate ;
 * - tableaux des onglets (stock par entrepôt, historique des prix, prix fournisseurs, événements, objets référents,
 *   marges, kits) : une fiche par ligne avec le moteur commun PichinovMobile.cards (table.rm-cards, filtres derrière
 *   un bouton) ; les tableaux étroits (prix par niveau) restent des tableaux tant qu'ils tiennent dans l'écran ;
 * - liste des produits : libellé pleine largeur, filtres sans champ masqués, recherche par réf. / libellé /
 *   code-barres pleine largeur ;
 * - graphiques des statistiques : table.rm-pgraph.
 * 1.3.0 : fichiers joints de la fiche, barre de filtres de la chronologie, onglets Fichiers joints, Événements et Notes :
 * couche commune (body.rm-shared), activée ci-dessous.
 */
(function () {
	'use strict';

	// Shared layer of the common script: to be set when this script loads, before the page is ready
	if (window.PichinovMobile) {
		window.PichinovMobile.shared = true;
	}

	var pm = null;

	function cellText(el) {
		return pm.text(el);
	}

	/* A field the user can type in or choose from (hidden inputs and buttons excluded) */
	function hasField(el) {
		return !!el.querySelector('input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="image"]), select, textarea');
	}

	/* ---------- Formulaires : libellé au-dessus du champ ---------- */

	function stackForms() {
		var tables = document.querySelectorAll('div.fiche form table.border, form[name="formprod"] table.border');
		Array.prototype.forEach.call(tables, function (table) {
			if (table.classList.contains('rm-pstack') || table.classList.contains('liste') || table.id === 'tablelines' || !hasField(table)) {
				return;
			}
			// The creation form (action add) belongs to the module productquickcreate, which lays it out itself
			var owner = table.closest('form');
			if (owner && owner.querySelector('input[name="action"][value="add"]')) {
				return;
			}
			table.classList.add('rm-pstack');
			Array.prototype.forEach.call(table.rows, function (tr) {
				if (tr.parentNode.parentNode !== table) {
					return;	// Row of a table nested in a cell
				}
				Array.prototype.forEach.call(tr.cells, function (td) {
					if (td.colSpan > 1 && !hasField(td)) {
						td.classList.add('rm-psection');
					} else if (hasField(td) || td.querySelector('.cke, .select2-container, textarea')) {
						td.classList.add('rm-pfield');
					} else {
						td.classList.add('rm-plabel');
					}
				});
			});
			var form = table.closest('form');
			if (form) {
				form.classList.add('rm-pform');
			}
		});
	}

	/* ---------- Tableaux des onglets : une fiche par ligne ---------- */

	/* Tables of the tabs that are wider than the screen: every list-like table of the page (a title row and
	   lines), the main fields table of the card and forms excepted */
	function cardTables() {
		var tables = document.querySelectorAll('div.fiche table.noborder, div.fiche table.liste, div.fiche table#tablelines');
		Array.prototype.forEach.call(tables, function (table) {
			if (table.classList.contains('rm-pstack') || table.classList.contains('formdoc') || table.closest('.rm-cards')) {
				return;
			}
			if (table.querySelector('.dolgraph, .nographyet')) {
				return;
			}
			if (!table.querySelector('tr.liste_titre') || !table.querySelector('tr.oddeven, tr.liste_titre_filter, tr.liste_total')) {
				return;
			}
			// Narrow tables (prices per level) stay tables while they fit in the screen
			var head = table.querySelector('tr.liste_titre:not(.liste_titre_filter)');
			var box = table.parentNode;
			var overflows = pm.small() && box && table.getBoundingClientRect().width > box.clientWidth + 1;
			if (!head || (head.cells.length < 4 && !overflows)) {
				return;
			}
			pm.cards(table);
		});
	}

	/* ---------- Statistiques : graphiques à la largeur de l'écran ---------- */

	function fitGraphs() {
		Array.prototype.forEach.call(document.querySelectorAll('div.fiche .dolgraph, div.fiche .nographyet'), function (graph) {
			var table = graph.closest('table');
			if (table) {
				table.classList.add('rm-pgraph');
			}
		});
	}

	/* ---------- Liste des produits ---------- */

	function tuneList() {
		var table = document.querySelector('table.liste');
		if (!table) {
			return;
		}
		var filter = table.querySelector('tr.liste_titre_filter');
		var labelcol = -1;
		if (filter) {
			Array.prototype.forEach.call(filter.cells, function (td, i) {
				if (td.querySelector('input[name="search_label"]')) {
					labelcol = i;
				}
				if (td.querySelector('input[name="search_ref"], input[name="search_label"], input[name="search_barcode"]')) {
					td.classList.add('rm-wide');	// The fields used most: the whole width
				} else if (td.querySelector('.button_search, button[name="button_search"], input[name="button_search"]')) {
					td.classList.add('rm-psearchcell');
				} else if (!hasField(td)) {
					td.classList.add('rm-empty');	// Column without a filter (photo, stock...)
				}
			});
		}
		if (labelcol < 0) {
			return;
		}
		Array.prototype.forEach.call(table.querySelectorAll('tr.oddeven'), function (tr) {
			var td = tr.cells[labelcol];
			if (td && !td.classList.contains('rm-empty')) {
				td.classList.add('rm-plabelcell');
			}
		});
	}

	function init() {
		pm = window.PichinovMobile;
		var page = pm ? pm.page() : null;
		if (!page || page.key !== 'product') {
			return;
		}
		if (page.type === 'list') {
			tuneList();
			return;
		}
		stackForms();
		cardTables();
		fitGraphs();
	}

	// After the common script, which registers its own DOMContentLoaded listener first
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
