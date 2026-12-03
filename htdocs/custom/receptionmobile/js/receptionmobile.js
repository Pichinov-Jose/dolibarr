/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * Pichinov — Mobile (module receptionmobile) : script COMMUN.
 * - pose sur le body les classes de la page prise en charge (rm-on, rm-obj-<objet>, rm-page-card|list|tab, rm-doc),
 *   d'après l'adresse : reception, order, supplierorder, invoice, supplierinvoice, shipment, product ;
 * - documents à lignes (rm-doc) : libellé de colonne sur chaque cellule de #tablelines (data-rm-label), ligne de
 *   saisie marquée rm-createrow, sous 600 px éditeur de description replié et bouton « Lignes » ;
 * - listes : une fiche par ligne (libellés, cellule principale rm-main, filtres derrière un bouton) ;
 * - popups contenant une page : plein écran ; réceptions : aides au scan ;
 * - couche commune (body.rm-shared) : blocs présents sur tous les objets — onglets Contacts, Fichiers joints, Notes,
 *   Événements, fichiers et derniers événements de la fiche, objets liés, formulaires d'ajout et de modification de
 *   ligne, boutons d'action, ligne de total et filtres complémentaires des listes. Un objet l'active depuis son script
 *   (window.PichinovMobile.shared = true, au chargement) ; les réceptions l'ont toujours ; ?rmshared=1 la prévisualise.
 * Fonctions exposées dans window.PichinovMobile pour les scripts par objet (js/rm-<objet>.js).
 * Chargé sur toutes les pages par Dolibarr (module_parts js) : ne fait rien hors des pages prises en charge.
 */
(function () {
	'use strict';

	var MAXWIDTH = 600;
	var en = ((document.documentElement.getAttribute('lang') || 'fr').substring(0, 2) === 'en');
	var T = {
		desc: en ? '+ Description' : '+ Description',
		deschide: en ? '- Hide the description' : '- Masquer la description',
		lines: en ? 'Lines' : 'Lignes',
		filters: en ? 'Filters' : 'Filtres',
		filtershide: en ? 'Hide the filters' : 'Masquer les filtres'
	};

	function small() {
		return !!(window.matchMedia && window.matchMedia('(max-width: ' + MAXWIDTH + 'px)').matches);
	}

	function text(el) {
		return (el.textContent || '').replace(/\s+/g, ' ').trim();
	}

	/* Label of a column title: its visible text only, never the column selector, a script or a form control */
	function titleText(cell) {
		if (cell.querySelector('script, select, input, .dropdown, dl, ul')) {
			return '';
		}
		var label = text(cell);
		return (label.length <= 40 ? label : '');
	}

	/* ---------- Page prise en charge ---------- */

	// The supplier pages come first: /fourn/commande/card.php also ends with /commande/card.php
	var OBJECTS = [
		{key: 'supplierorder', re: /\/fourn\/commande\/(card|list|dispatch|contact|note|document|info|agenda|messaging)\.php$/, doc: true, link: '/fourn/commande/card.php'},
		{key: 'supplierinvoice', re: /\/fourn\/facture\/(card|list|contact|note|document|info|paiement|agenda|messaging)\.php$/, doc: true, link: '/fourn/facture/card.php'},
		{key: 'order', re: /\/commande\/(card|list|contact|note|document|info|agenda|messaging)\.php$/, doc: true, link: '/commande/card.php'},
		{key: 'invoice', re: /\/compta\/facture\/(card|list|contact|note|document|info|agenda|messaging)\.php$/, doc: true, link: '/compta/facture/card.php'},
		// Payment of a customer invoice (button « Saisir règlement »): a page of its own, without the line rules
		{key: 'invoice', re: /\/compta\/(paiement)\.php$/, doc: false, link: '/compta/facture/card.php'},
		{key: 'shipment', re: /\/expedition\/(card|list|shipment|contact|note|document|info|agenda|messaging)\.php$/, doc: true, link: '/expedition/card.php'},
		{key: 'reception', re: /\/reception\/(card|list|contact|note|document|info|agenda|messaging)\.php$/, doc: true, link: '/reception/card.php'},
		{key: 'product', re: /\/product\/(card|list|price|price_suppliers|fournisseurs|note|document|agenda|messaging|stats\/[a-z_]+|stock\/product|composition\/card)\.php$/, doc: false, link: '/product/card.php'},
		// Margins tab of a product (outside /product/)
		{key: 'product', re: /\/margin\/tabs\/(productMargins)\.php$/, doc: false, link: '/product/card.php'}
	];
	var PAGE = null;

	function detectPage() {
		var path = window.location.pathname;
		for (var i = 0; i < OBJECTS.length; i++) {
			var m = path.match(OBJECTS[i].re);
			if (m) {
				var file = m[1];
				return {
					key: OBJECTS[i].key,
					doc: OBJECTS[i].doc,
					link: OBJECTS[i].link,
					type: (file === 'card' ? 'card' : (file === 'list' ? 'list' : 'tab'))
				};
			}
		}
		return null;
	}

	function markBody(page) {
		var cl = document.body.classList;
		cl.add('rm-on', 'rm-obj-' + page.key, 'rm-page-' + page.type);
		if (page.doc) {
			cl.add('rm-doc');
		}
	}

	/* ---------- Fiche réception ---------- */

	/* The add line row: Dolibarr gives it the class liste_titre_create only when the reception already has
	   lines (objectline_create.tpl.php), so mark it ourselves from its Add button, first line included */
	function markCreateRow() {
		var table = document.getElementById('tablelines');
		if (!table) {
			return;
		}
		var row = table.querySelector('tr.liste_titre_create');
		if (!row) {
			var button = table.querySelector('#addline, input[name="addline"]');
			row = button ? button.closest('tr') : null;
		}
		if (row) {
			row.classList.add('rm-createrow');
		}
	}

	function labelReceptionLines() {
		var table = document.getElementById('tablelines');
		if (!table) {
			return;
		}
		var head = table.querySelector('tr.liste_titre');
		var labels = {};
		if (head) {
			Array.prototype.forEach.call(head.cells, function (cell) {
				var label = titleText(cell);
				Array.prototype.forEach.call(cell.classList, function (cl) {
					if (/^linecol/.test(cl) && label !== '') {
						labels[cl] = label;
					}
					// objectline_title.tpl.php gives the supplier ref title the class linerefsupplier (no "col"), while
					// the cells of the lines have linecolrefsupplier (supplier orders and invoices, 24.0.3)
					if (cl === 'linerefsupplier' && label !== '' && !labels.linecolrefsupplier) {
						labels.linecolrefsupplier = label;
					}
				});
			});
		}
		// The add line form names the buying price column linecoluht
		if (labels.linecolcostprice && !labels.linecoluht) {
			labels.linecoluht = labels.linecolcostprice;
		}
		// Validated shipment (expedition/card.php 24.0.3): the title of the shipped quantity is linecolqtyshipped,
		// its cells keep linecolqtytoship
		if (labels.linecolqtyshipped && !labels.linecolqtytoship) {
			labels.linecolqtytoship = labels.linecolqtyshipped;
		}
		Array.prototype.forEach.call(table.rows, function (tr) {
			if (tr.classList.contains('liste_titre')) {
				return;
			}
			var isform = tr.classList.contains('rm-createrow');
			if (tr.querySelector('input[name="save"], input[name="cancel"]')) {
				tr.classList.add('rm-editrow');
				isform = true;
			}
			Array.prototype.forEach.call(tr.cells, function (td) {
				if (td.classList.contains('linecoldescription')) {
					return;
				}
				// Saved line: an empty cell (no lot, no supplier ref...) takes no place in the card
				if (!isform && text(td) === '' && !td.querySelector('a, img, input, select, span[class*="fa"]')) {
					td.classList.add('rm-empty');
					return;
				}
				for (var cl in labels) {
					if (Object.prototype.hasOwnProperty.call(labels, cl) && td.classList.contains(cl)) {
						td.setAttribute('data-rm-label', labels[cl]);
						break;
					}
				}
			});
		});
	}

	function collapseLineDescription(tries) {
		var row = document.querySelector('#tablelines tr.rm-createrow');
		if (!row) {
			return;
		}
		var cell = row.querySelector('td.linecoldescription');
		if (!cell || cell.querySelector('a.rm-desctoggle')) {
			return;
		}
		var textarea = cell.querySelector('textarea#dp_desc, textarea[name="dp_desc"]');
		// CKEditor replaces the textarea a little after the page load
		var editor = cell.querySelector('#cke_dp_desc');
		if (!editor && textarea && window.CKEDITOR && (tries || 0) < 30) {
			setTimeout(function () { collapseLineDescription((tries || 0) + 1); }, 100);
			return;
		}
		var block = editor || textarea;
		if (!block) {
			return;
		}
		if (textarea && textarea.value.replace(/<[^>]*>/g, '').trim() !== '') {
			return;	// A description was already typed: keep it visible
		}
		block.classList.add('rm-deschidden');
		var link = document.createElement('a');
		link.href = '#';
		link.className = 'rm-desctoggle';
		link.textContent = T.desc;
		link.addEventListener('click', function (e) {
			e.preventDefault();
			var hidden = block.classList.toggle('rm-deschidden');
			link.textContent = hidden ? T.desc : T.deschide;
		});
		block.parentNode.insertBefore(link, block);
	}

	function addLinesButton() {
		var table = document.getElementById('tablelines');
		if (!table || document.querySelector('a.rm-golines')) {
			return;
		}
		var target = table.querySelector('tr.rm-createrow') || table;
		var button = document.createElement('a');
		button.href = '#';
		button.className = 'rm-golines';
		button.textContent = T.lines;
		button.addEventListener('click', function (e) {
			e.preventDefault();
			target.scrollIntoView({behavior: 'smooth', block: 'start'});
		});
		document.body.appendChild(button);
		if ('IntersectionObserver' in window) {
			new IntersectionObserver(function (entries) {
				button.style.display = entries[0].isIntersecting ? 'none' : '';
			}).observe(table);
		}
	}

	/* Scanned code: one result = selected at once, then the cursor goes to the quantity */
	function bindScanHelpers() {
		if (!window.jQuery) {
			return;
		}
		var $ = window.jQuery;
		var input = $('#search_idprodfournprice');
		if (!input.length) {
			return;
		}
		input.on('autocompleteresponse', function (event, ui) {
			if (!small()) {
				return;
			}
			var term = String(input.val() || '').trim();
			if (!/^[0-9]{8,14}$/.test(term) || !ui || !ui.content || ui.content.length !== 1 || ui.content[0].disabled) {
				return;
			}
			var inst = null;
			try { inst = input.autocomplete('instance'); } catch (e) { inst = null; }
			if (!inst) {
				return;
			}
			inst._trigger('select', event, {item: ui.content[0]});
			input.val(ui.content[0].value);
			setTimeout(function () { inst.close(); }, 0);
		});
		$('#idprodfournprice').on('change', function () {
			var hidden = $(this);
			var value = String(hidden.val() || '');
			// Receptions only, all screens: a reception has no currency, so objectline_create.tpl.php wrongly finds a
			// multicurrency price (undefined == null) and never copies the buying price into the line.
			// Copy it when a supplier price (numeric id) was chosen and the field stayed empty. Not on supplier
			// orders and invoices: in a foreign currency the core fills the currency price and leaves price_ht empty.
			setTimeout(function () {
				if (!PAGE || PAGE.key !== 'reception') {
					return;
				}
				var up = hidden.attr('data-up-locale') || hidden.attr('data-up');
				var price = $('#tablelines tr.rm-createrow input[name="price_ht"]');
				if (/^[0-9]+$/.test(value) && up && price.length && price.val() === '') {
					price.val(up);
				}
			}, 100);
			if (!small() || value === '') {
				return;
			}
			// Dolibarr puts the focus on the description, folded here: go to the quantity
			setTimeout(function () {
				var qty = $('#tablelines tr.rm-createrow input[name="qty"]');
				if (qty.length) {
					qty.trigger('focus');
					qty.get(0).select();
				}
			}, 150);
		});
	}

	/*
	 * Mass entry on small screens: after « Ajouter », the cursor goes back to the product search of the add-line
	 * form, ready for the next code. A mark in sessionStorage on the submit, read on the next load of the same card.
	 */
	var REFOCUS_KEY = 'pichinovMobileRefocus';

	function cardKey() {
		var m = window.location.search.match(/[?&](id|facid)=([0-9]+)/);
		return window.location.pathname + '|' + (m ? m[2] : '');
	}

	function bindRefocusAfterAdd() {
		var row = document.querySelector('#tablelines tr.rm-createrow');
		var form = row ? row.closest('form') : null;
		if (!form) {
			return;
		}
		form.addEventListener('submit', function () {
			if (!small()) {
				return;
			}
			try { window.sessionStorage.setItem(REFOCUS_KEY, cardKey()); } catch (e) { /* private mode */ }
		});
		var mark = null;
		try { mark = window.sessionStorage.getItem(REFOCUS_KEY); } catch (e) { mark = null; }
		if (mark === null) {
			// Draft reception opened on a small screen (DT50): the cursor waits in the product search, so the first
			// scan needs no tap. No scroll: the header stays in view, the scan then goes to the quantity of the line.
			// Not while an action is running (line edited, confirmation, date or header field edited).
			if (small() && PAGE && PAGE.key === 'reception' && !/[?&]action=/.test(window.location.search)) {
				focusProductSearch(row, false);
			}
			return;
		}
		try { window.sessionStorage.removeItem(REFOCUS_KEY); } catch (e) { /* private mode */ }
		if (mark !== cardKey() || !small()) {
			return;
		}
		focusProductSearch(row, true);
	}

	/* The ajax search field when there is one, otherwise the product list; after the select2/autocomplete setup.
	   Nothing is taken from a field the user already went to. */
	function focusProductSearch(row, scroll) {
		setTimeout(function () {
			var active = document.activeElement;
			if (!scroll && active && active !== document.body && active !== document.documentElement) {
				return;
			}
			var target = row.querySelector('input[id^="search_idprod"]') || row.querySelector('select[name^="idprod"]') || row.querySelector('input[name="qty"]');
			if (!target) {
				return;
			}
			if (scroll) {
				row.scrollIntoView({block: 'start'});
			}
			try { target.focus({preventScroll: true}); } catch (e) { target.focus(); }
		}, 300);
	}

	/*
	 * Receptions on small screens (DT50):
	 * - a date field opens the calendar when touched, without the keyboard (Dolibarr opens its calendar from the
	 *   small icon only, and the Android keyboard covered the field);
	 * - the quantity fields (add and edit line, creation from an order) open the numeric keypad.
	 */
	function bindReceptionInputs() {
		if (!small() || !PAGE || PAGE.key !== 'reception') {
			return;
		}
		Array.prototype.forEach.call(document.querySelectorAll('input[name="qty"], input[name^="qtyl"]'), function (input) {
			if ((input.type === 'text' || input.type === '') && !input.hasAttribute('inputmode')) {
				input.setAttribute('inputmode', 'decimal');
			}
		});
		// Before any focus (pointerdown), so the keyboard does not open. Every date field of the page, not only the one
		// touched: the calendar icon (img.ui-datepicker-trigger, the usual way) also gives the focus to its field
		// (jQuery UI _showDatepicker → input.trigger('focus')), which opened the keyboard over the calendar in 1.3.2.
		// Calendars set up after this script included.
		document.addEventListener('pointerdown', function () {
			Array.prototype.forEach.call(document.querySelectorAll('input.hasDatepicker:not([inputmode])'), function (input) {
				input.setAttribute('inputmode', 'none');
			});
		}, true);
		document.addEventListener('click', function (event) {
			var input = event.target;
			if (!input || input.tagName !== 'INPUT' || !input.classList.contains('hasDatepicker') || input.disabled || !window.jQuery) {
				return;
			}
			try { window.jQuery(input).datepicker('show'); } catch (e) { /* no calendar */ }
		});
	}

	/*
	 * Add-line form of a reception on small screens (DT50), after a scan the cursor is in the quantity and the numeric
	 * keypad covers the bottom of the screen:
	 * - Enter on the keypad adds the line (same as « Ajouter »); a barcode read into the quantity (7 digits or more) is
	 *   not taken as a quantity, with Enter or with « Ajouter »: the field is emptied and flashes, the quantity has to
	 *   be typed again.
	 * - while the keypad is open, the page scrolls so that « Ajouter » (just under the quantity, see the CSS) stays in
	 *   view above it.
	 */
	function bindReceptionAddLine() {
		if (!small() || !PAGE || PAGE.key !== 'reception') {
			return;
		}
		var row = document.querySelector('#tablelines tr.rm-createrow');
		var qty = row ? row.querySelector('input[name="qty"]') : null;
		var button = row ? row.querySelector('#addline, input[name="addline"]') : null;
		if (!qty || !button) {
			return;
		}
		qty.setAttribute('enterkeyhint', 'go');
		var sent = false;
		var isCode = function () {
			return /^[0-9]{7,}$/.test(String(qty.value || '').trim());
		};
		var refuse = function () {
			qty.value = '';
			qty.classList.add('rm-qtyrefused');
			setTimeout(function () { qty.classList.remove('rm-qtyrefused'); }, 1500);
			try { qty.focus(); } catch (e) { /* hidden */ }
		};
		qty.addEventListener('focus', function () {
			keepAddVisible(qty, button);
		});
		// Same check when « Ajouter » is touched (a scanner set without Enter after the code). Before the other submit
		// listeners of the module (the mark of bindRefocusAfterAdd is not set for an add that does not leave).
		var form = qty.form || row.closest('form');
		if (form) {
			form.addEventListener('submit', function (event) {
				if (event.submitter === button && isCode()) {
					event.preventDefault();
					event.stopImmediatePropagation();
					sent = false;
					refuse();
				}
			});
		}
		qty.addEventListener('keydown', function (event) {
			if (event.key !== 'Enter' && event.keyCode !== 13) {
				return;
			}
			event.preventDefault();
			var value = String(qty.value || '').trim();
			if (isCode()) {
				refuse();
				return;
			}
			if (sent || !/^[0-9]+([.,][0-9]+)?$/.test(value) || parseFloat(value.replace(',', '.')) <= 0) {
				return;
			}
			// One add at a time (two Enter in a row would add the line twice); free again if the page did not leave
			sent = true;
			setTimeout(function () { sent = false; }, 3000);
			button.click();
		});
	}

	/* The visible part of the page (visualViewport) shrinks when the keypad opens: bring the button above it, without
	   pushing the field itself out of view. */
	function keepAddVisible(field, button) {
		var vv = window.visualViewport;
		var adjust = function () {
			if (document.activeElement !== field) {
				return;
			}
			var top = vv ? vv.offsetTop : 0;
			var bottom = top + (vv ? vv.height : window.innerHeight) - 8;
			var delta = button.getBoundingClientRect().bottom - bottom;
			if (delta <= 0) {
				return;
			}
			delta = Math.min(delta, field.getBoundingClientRect().top - top - 8);
			if (delta > 0) {
				window.scrollBy(0, delta);
			}
		};
		[150, 400, 800].forEach(function (ms) { setTimeout(adjust, ms); });
		if (vv) {
			var onResize = function () { adjust(); };
			vv.addEventListener('resize', onResize);
			field.addEventListener('blur', function () { vv.removeEventListener('resize', onResize); }, {once: true});
		}
	}

	/* Popups that hold a page (product creation, supplier prices): full screen */
	function bindFullscreenDialogs() {
		if (!window.jQuery) {
			return;
		}
		window.jQuery(document).on('dialogopen', function (event) {
			if (!small()) {
				return;
			}
			var dialog = window.jQuery(event.target).closest('.ui-dialog');
			if (dialog.find('iframe').length) {
				dialog.addClass('rm-fullscreen');
			}
		});
	}

	/* ==================== Couche commune : blocs présents sur tous les objets ==================== */

	var API = {};

	/* Shared layer on: receptions (no script of their own), an object whose script set PichinovMobile.shared = true
	   at load (its own copies of these blocks are gone), or a preview with ?rmshared=1 in the address */
	function sharedOn() {
		return !!(PAGE && (PAGE.key === 'reception' || API.shared === true || /[?&]rmshared=1(&|$)/.test(window.location.search)));
	}

	function pageFile() {
		return (window.location.pathname.match(/\/([a-zA-Z_]+)\.php$/) || [])[1] || '';
	}

	/* Column of each cell, colspans counted */
	function columnsOf(tr) {
		var cols = [];
		var col = 0;
		Array.prototype.forEach.call(tr.cells, function (cell) {
			cols.push(col);
			col += cell.colSpan || 1;
		});
		return cols;
	}

	/* Text of a column title before its first line break (« Qté à ventiler <br> Vider »), form controls left out */
	function firstText(cell) {
		var out = '';
		for (var n = cell.firstChild; n; n = n.nextSibling) {
			if (n.nodeName === 'BR') {
				break;
			}
			if (n.nodeType === 3) {
				out += n.nodeValue;
			} else if (n.nodeType === 1 && !n.matches('script, select, input, a, .select2, button')) {
				out += n.textContent;
			}
		}
		out = out.replace(/\s+/g, ' ').trim();
		return (out.length <= 40 ? out : '');
	}

	/* Label of each column (by position) from a title row */
	function headLabels(head) {
		var labels = {};
		if (!head) {
			return labels;
		}
		var cols = columnsOf(head);
		Array.prototype.forEach.call(head.cells, function (cell, i) {
			var label = firstText(cell) || titleText(cell);
			if (label !== '') {
				labels[cols[i]] = label;
			}
		});
		return labels;
	}

	/* A field the user can type in or choose from (hidden inputs and buttons excluded) */
	function hasField(el) {
		return !!el.querySelector('input:not([type="hidden"]):not([type="submit"]):not([type="button"]):not([type="image"]), select, textarea');
	}

	function isEmptyCell(td) {
		return text(td) === '' && !td.querySelector('a, img, input:not([type="hidden"]), select, textarea, button, span.badge, span[class*="fa-"]');
	}

	var ACTIONLINKS = 'a .fa-pencil-alt, a .fa-pen, a .fa-edit, a .fa-trash, a .fa-trash-alt, a .fa-unlink, a .fa-clone, a .fa-sync, ' +
		'a.editfielda, a img[src*="edit"], a img[src*="delete"], a[href*="action=delete"], a[href*="action=deletecontact"]';

	/* Only pictos to edit, delete, unlink...: the buttons go to the bottom of the card */
	function isActionsCell(td) {
		return text(td) === '' && (td.classList.contains('actionbuttons') || !!td.querySelector(ACTIONLINKS));
	}

	/* A filter is in use when its value is not an empty one: '', -1, 0, or an option without text (-5 for the
	   status of the orders list) */
	function filterSet(el) {
		if (el.type === 'checkbox') {
			return el.checked;
		}
		if (el.tagName === 'SELECT') {
			if (el.multiple) {
				return el.selectedOptions.length > 0;
			}
			var opt = el.options[el.selectedIndex];
			if (!opt || (opt.text || '').replace(/\s+/g, ' ').trim() === '') {
				return false;
			}
		}
		var v = el.value;
		return v !== '' && v !== '-1' && v !== '0';
	}

	function markWrapper(table) {
		var wrapper = table.parentElement;
		if (wrapper && /div-table-responsive/.test(wrapper.className)) {
			wrapper.classList.add('rm-cardswrap');
		}
	}

	/* Filter row of a table in cards: behind a « Filtres » button, shown at once when a filter is in use */
	function foldFilterRow(table, row) {
		if (!small()) {
			return;	// The button would do nothing on a computer
		}
		var wrapper = table.closest('.div-table-responsive, .div-table-responsive-no-min') || table;
		if (!wrapper.parentNode) {
			return;
		}
		var active = Array.prototype.some.call(row.querySelectorAll('input[type="text"], input:not([type]), select'), filterSet);
		var link = document.createElement('a');
		link.href = '#';
		link.className = 'rm-cardsfilter button smallpaddingimp';
		link.textContent = active ? T.filtershide : T.filters;
		if (active) {
			table.classList.add('rm-cards-showfilters');
		}
		link.addEventListener('click', function (e) {
			e.preventDefault();
			var shown = table.classList.toggle('rm-cards-showfilters');
			link.textContent = shown ? T.filtershide : T.filters;
		});
		wrapper.parentNode.insertBefore(link, wrapper);
	}

	/* Default head of a card: a link to an object (a user, author or owner, never leads the card) */
	function defaultMain(td) {
		var link = td.querySelector('a[href*="card.php"]:not([href*="/user/"])');
		return !!(link && text(link) !== '');
	}

	/*
	 * A table shown as one card per row (contacts, files, events, tables of the tabs): label of each cell from the
	 * column titles (data-rm-label), head of the card rm-main, long texts rm-wide, pictos rm-actions (bottom of the card),
	 * empty cells rm-empty, filter row rm-filterrow behind a button. opts.main(td, column): the head of the card.
	 */
	function cards(table, opts) {
		opts = opts || {};
		// Blocks with a layout of their own (latest events, attached files of the card) are left as they are
		if (!table || table.classList.contains('rm-cards') || table.classList.contains('rm-events') || table.classList.contains('rm-formdoc')) {
			return;
		}
		var rows = Array.prototype.filter.call(table.rows, function (tr) {
			return tr.closest('table') === table;	// not the rows of a table nested in a cell
		});
		var head = null;
		rows.some(function (tr) {
			if (tr.classList.contains('liste_titre') && !tr.classList.contains('liste_titre_filter')) {
				head = tr;
				return true;
			}
			return false;
		});
		var labels = headLabels(head);
		var main = opts.main || defaultMain;
		table.classList.add('rm-cards');
		markWrapper(table);
		rows.forEach(function (tr) {
			if (tr === head) {
				return;
			}
			var cols = columnsOf(tr);
			if (tr.classList.contains('liste_titre_filter')) {
				tr.classList.add('rm-filterrow');
				Array.prototype.forEach.call(tr.cells, function (td, i) {
					if (td.querySelector('.button_search, button[name^="button_search"], .button_removefilter, button[name^="button_removefilter"]')) {
						td.classList.add('rm-searchcell');
						return;
					}
					if (!hasField(td)) {
						td.classList.add('rm-empty');
						return;
					}
					if (td.querySelectorAll('input[type="text"], input:not([type]), select').length > 1) {
						td.classList.add('rm-wide');	// date from / to...
					}
					if (labels[cols[i]]) {
						td.setAttribute('data-rm-label', labels[cols[i]]);
					}
				});
				foldFilterRow(table, tr);
				return;
			}
			if (tr.classList.contains('liste_titre')) {
				return;
			}
			var single = tr.cells.length === 1;
			var mainset = false;
			Array.prototype.forEach.call(tr.cells, function (td, i) {
				if (single || td.colSpan > 2) {
					td.classList.add('rm-wide');	// « Aucun », « Pas de fichier », a total label...
					return;
				}
				if (text(td) === '' && td.querySelector('input.checkforselect')) {
					td.classList.add('rm-empty');	// Mass actions are not used on the terminal
					return;
				}
				if (isActionsCell(td)) {
					td.classList.add('rm-actions');
					return;
				}
				if (isEmptyCell(td)) {
					td.classList.add('rm-empty');
					return;
				}
				if (!mainset && main(td, cols[i])) {
					td.classList.add('rm-main');
					mainset = true;
					return;
				}
				if (labels[cols[i]]) {
					td.setAttribute('data-rm-label', labels[cols[i]]);
				}
				if (text(td).length > 28) {
					td.classList.add('rm-wide');
				}
			});
			// No link to an object (files, price history, totals): the first filled cell heads the card
			if (!mainset && !single) {
				Array.prototype.some.call(tr.cells, function (td) {
					if (!td.classList.contains('rm-empty') && !td.classList.contains('rm-actions')) {
						td.classList.add('rm-main');
						td.classList.remove('rm-wide');
						td.removeAttribute('data-rm-label');
						return true;
					}
					return false;
				});
			}
		});
	}

	/* ----- Fiche : formulaires de ligne ----- */

	// Field of the add / edit line form => class of the column title that names it
	var FIELDCOLS = {
		tva_tx: 'linecolvat',
		price_ht: 'linecoluht',
		multicurrency_subprice: 'linecoluht_currency',
		price_ht_devise: 'linecoluht_currency',
		price_ttc: 'linecoluttc',
		multicurrency_price_ttc: 'linecoluttc_currency',
		qty: 'linecolqty',
		units: 'linecoluseunit',
		remise_percent: 'linecoldiscount',
		fournprice_predef: 'linecolmargin1',
		fournprice: 'linecolmargin1',
		buying_price: 'linecolmargin1'
	};

	function fieldOf(td) {
		return td.querySelector('input[name]:not([type="hidden"]):not([type="radio"]):not([type="submit"]):not([type="checkbox"]), select[name]');
	}

	/* Line being edited: objectline_edit.tpl.php (24.0.3) gives no linecol* class to the VAT, price, quantity and unit
	   cells, unlike the view and add templates (fixed upstream, Dolibarr PR #43477). Add it from the field inside. */
	function fixEditRow() {
		var save = document.querySelector('#tablelines input[name="save"]');
		var tr = save ? save.closest('tr') : null;
		if (!tr) {
			return;
		}
		Array.prototype.forEach.call(tr.cells, function (td) {
			if (/\blinecol/.test(td.className)) {
				return;
			}
			var field = fieldOf(td);
			var cl = field ? FIELDCOLS[field.getAttribute('name')] : null;
			if (cl && cl !== 'linecolmargin1') {
				td.classList.add(cl);
			}
		});
	}

	/* Cells of the add / edit forms still without a label (buying price, discount...): found by their field */
	function labelFormCells() {
		var table = document.getElementById('tablelines');
		var head = table ? table.querySelector('tr.liste_titre') : null;
		if (!head) {
			return;
		}
		var labels = {};
		Array.prototype.forEach.call(head.cells, function (cell) {
			var label = titleText(cell);
			Array.prototype.forEach.call(cell.classList, function (cl) {
				if (/^linecol/.test(cl) && label !== '') {
					labels[cl] = label;
				}
			});
		});
		Array.prototype.forEach.call(table.querySelectorAll('tr.rm-createrow, tr.rm-editrow'), function (tr) {
			Array.prototype.forEach.call(tr.cells, function (td) {
				if (td.hasAttribute('data-rm-label') || td.classList.contains('linecoldescription')) {
					return;
				}
				var field = fieldOf(td);
				var cl = field ? FIELDCOLS[field.getAttribute('name')] : null;
				if (cl && labels[cl]) {
					td.setAttribute('data-rm-label', labels[cl]);
				}
			});
		});
	}

	/* Free line: its description is needed, so unfold it when a line type is chosen */
	function bindFreeLineDescription() {
		var row = document.querySelector('#tablelines tr.rm-createrow');
		if (!window.jQuery || !row) {
			return;
		}
		window.jQuery('#select_type').on('change', function () {
			var value = String(window.jQuery(this).val() || '');
			if (!small() || value === '' || value === '-1') {
				return;
			}
			var link = row.querySelector('a.rm-desctoggle');
			if (link && row.querySelector('td.linecoldescription .rm-deschidden')) {
				link.click();
			}
		});
	}

	/* ----- Fiche : fichiers joints, derniers événements ----- */

	/* « Fichiers joints » block (FormFile::showdocuments): each file on its own small card, name first */
	function markFormdoc() {
		Array.prototype.forEach.call(document.querySelectorAll('table.formdoc'), function (table) {
			table.classList.add('rm-formdoc');
			markWrapper(table);
			Array.prototype.forEach.call(table.rows, function (tr) {
				if (tr.closest('table') !== table || tr.classList.contains('liste_titre')) {
					return;
				}
				if (!tr.querySelector('a.documentdownload, a.documentpreview')) {
					return;
				}
				tr.classList.add('rm-docrow');
				var last = tr.cells.length - 1;
				Array.prototype.forEach.call(tr.cells, function (td, i) {
					if (i === 0) {
						td.classList.add('rm-main');
					} else if (isEmptyCell(td)) {
						td.classList.add('rm-empty');
					} else if (td.querySelector('input[type="text"]')) {
						td.classList.add('rm-wide');	// Public share link
					} else if (i === last || isActionsCell(td)) {
						td.classList.add('rm-actions');
					}
				});
			});
		});
	}

	/* « Derniers événements » block (FormActions::showactions: Ref, Date, By, type, Title, status) */
	function cardEvents() {
		Array.prototype.forEach.call(document.querySelectorAll('.div-table-responsive-no-min > table.noborder'), function (table) {
			if (table.classList.contains('rm-cards') || table.querySelector('tr.liste_titre_filter')) {
				return;
			}
			if (table.querySelector('tr.oddeven > td:first-child a[href*="/comm/action/card.php"]')) {
				table.classList.add('rm-events');
				markWrapper(table);
			}
		});
	}

	/* ----- Onglets ----- */

	/* Contacts (core/tpl/contacts.tpl.php): add forms in a div table under a title row, then the list of contacts */
	function contactTab() {
		var box = document.querySelector('.tableforcontact');
		if (box) {
			markWrapper(box);
			var head = box.querySelector(':scope > .tagtr.liste_titre');
			var labels = [];
			if (head) {
				head.classList.add('rm-contacthead');
				Array.prototype.forEach.call(head.querySelectorAll(':scope > .tagtd'), function (cell, i) {
					labels[i] = titleText(cell);
				});
			}
			Array.prototype.forEach.call(box.querySelectorAll(':scope > .tagtr:not(.liste_titre)'), function (row) {
				row.classList.add('rm-contactadd');
				Array.prototype.forEach.call(row.querySelectorAll(':scope > .tagtd'), function (cell, i) {
					if (isEmptyCell(cell)) {
						cell.classList.add('rm-empty');
					} else if (cell.querySelector('input[type="submit"], button')) {
						cell.classList.add('rm-submit');
					} else if (labels[i]) {
						cell.setAttribute('data-rm-label', labels[i]);
					}
				});
			});
		}
		Array.prototype.forEach.call(document.querySelectorAll('#searchFormList table.liste, table.tagtable.liste'), function (table) {
			cards(table);
		});
	}

	/* Attached files (FormFile::list_of_documents, a table the core also names #tablelines) and linked files */
	function documentTab() {
		Array.prototype.forEach.call(document.querySelectorAll('div.fiche table.liste, table#tablelines.liste'), function (table) {
			cards(table);
		});
	}

	/* Events, history, messages: lists of events in cards, filters behind a button; filter bar of the timeline */
	function eventsTab() {
		Array.prototype.forEach.call(document.querySelectorAll('table.liste, .div-table-responsive-no-min > table.noborder'), function (table) {
			if (table.querySelector('tr.liste_titre') && table.querySelector('tr.oddeven')) {
				cards(table);
			}
		});
		Array.prototype.forEach.call(document.querySelectorAll('form.listactionsfilter table'), function (table) {
			if (!table.classList.contains('rm-cards') && table.rows.length === 1) {
				table.classList.add('rm-filterbar');
			}
		});
	}

	/* Notes (core/tpl/notes.tpl.php): label above the note, the note and its editor on the whole width */
	function notesTab() {
		Array.prototype.forEach.call(document.querySelectorAll('.tagtable.tableforfield'), function (table) {
			if (table.querySelector('.tagtdnote')) {
				table.classList.add('rm-notes');
			}
		});
	}

	function sharedBlocks() {
		var file = pageFile();
		if (PAGE.type === 'card') {
			markFormdoc();
			cardEvents();
		} else if (PAGE.type === 'tab') {
			if (file === 'contact') {
				contactTab();
			} else if (file === 'document') {
				documentTab();
			} else if (file === 'note') {
				notesTab();
			} else if (file === 'info' || file === 'agenda' || file === 'messaging') {
				eventsTab();
			}
		}
	}

	/* ---------- Listes ---------- */

	/* Shared layer: total row labelled like the cards (Total, then each amount under its column title) */
	function labelListTotal(table) {
		var labels = headLabels(table.querySelector('tr.liste_titre:not(.liste_titre_filter)'));
		Array.prototype.forEach.call(table.querySelectorAll('tr.liste_total'), function (tr) {
			var cols = columnsOf(tr);
			Array.prototype.forEach.call(tr.cells, function (td, i) {
				if (i === 0) {
					td.classList.add('rm-main');
				} else if (text(td) === '') {
					td.classList.add('rm-empty');
				} else if (labels[cols[i]]) {
					td.setAttribute('data-rm-label', labels[cols[i]]);
				}
			});
		});
	}

	function labelList(mainlink) {
		var table = document.querySelector('table.liste');
		if (!table) {
			return;
		}
		var head = table.querySelector('tr.liste_titre:not(.liste_titre_filter)');
		var labels = [];
		if (head) {
			Array.prototype.forEach.call(head.cells, function (cell, i) {
				labels[i] = titleText(cell);
			});
		}
		var filter = table.querySelector('tr.liste_titre_filter');
		if (filter) {
			Array.prototype.forEach.call(filter.cells, function (td, i) {
				if (labels[i]) {
					td.setAttribute('data-rm-label', labels[i]);
				}
				// A filter with several fields (date from / to...) takes the whole width
				if (td.querySelectorAll('input[type="text"], input:not([type]), select').length > 1) {
					td.classList.add('rm-wide');
				}
			});
		}
		Array.prototype.forEach.call(table.querySelectorAll('tr.oddeven'), function (tr) {
			var mainset = false;
			Array.prototype.forEach.call(tr.cells, function (td, i) {
				if (td.querySelector('input.checkforselect, input[type="checkbox"]')) {
					td.classList.add('rm-hide');	// Mass actions are not used on the terminal
					return;
				}
				if (!mainset && mainlink && td.querySelector('a[href*="' + mainlink + '"]')) {
					td.classList.add('rm-main');
					mainset = true;
					return;
				}
				if (text(td) === '' && !td.querySelector('img, span.badge, input, select')) {
					td.classList.add('rm-empty');
					return;
				}
				if (labels[i]) {
					td.setAttribute('data-rm-label', labels[i]);
				}
			});
		});
		var shared = sharedOn();
		if (shared) {
			labelListTotal(table);
		}
		if (!filter || document.querySelector('a.rm-filtertoggle') || !small()) {
			return;	// The button only makes sense when the filters are folded (under 600 px)
		}
		// Shared layer: the extra filters above the list (categories, sales representative, product...) follow the button
		var more = shared ? document.querySelector('div.liste_titre_bydiv') : null;
		var fields = Array.prototype.slice.call(filter.querySelectorAll('input[type="text"], select'));
		if (more) {
			fields = fields.concat(Array.prototype.slice.call(more.querySelectorAll('input[type="text"], select, input[type="checkbox"]')));
		}
		var link = document.createElement('a');
		link.href = '#';
		link.className = 'rm-filtertoggle button smallpaddingimp';
		var show = function (on) {
			table.classList.toggle('rm-showfilters', on);
			if (more) {
				document.body.classList.toggle('rm-morefilters', on);
			}
			link.textContent = on ? T.filtershide : T.filters;
		};
		show(fields.some(filterSet));
		link.addEventListener('click', function (e) {
			e.preventDefault();
			show(!table.classList.contains('rm-showfilters'));
		});
		var wrapper = table.closest('.div-table-responsive') || table;
		if (more) {
			document.body.classList.add('rm-bydiv');
			if (more.compareDocumentPosition(wrapper) & Node.DOCUMENT_POSITION_FOLLOWING) {
				more.parentNode.insertBefore(link, more);	// The extra filters come first: the button above them
				return;
			}
		}
		wrapper.parentNode.insertBefore(link, wrapper);
	}

	function init() {
		var body = document.body;
		if (!body) {
			return;
		}
		PAGE = detectPage();
		if (!PAGE) {
			return;
		}
		markBody(PAGE);
		var shared = sharedOn();
		if (shared) {
			body.classList.add('rm-shared');
		}
		bindFullscreenDialogs();
		bindReceptionInputs();
		if (PAGE.doc && PAGE.type === 'card') {
			markCreateRow();
			if (shared) {
				fixEditRow();
			}
			labelReceptionLines();
			if (shared) {
				labelFormCells();
				bindFreeLineDescription();
			}
			// Supplier price search (#search_idprodfournprice): receptions, supplier orders and invoices
			if (PAGE.key === 'reception' || PAGE.key === 'supplierorder' || PAGE.key === 'supplierinvoice') {
				bindScanHelpers();
			}
			bindReceptionAddLine();
			if (small()) {
				collapseLineDescription(0);
				addLinesButton();
			}
			bindRefocusAfterAdd();
		} else if (PAGE.type === 'list') {
			labelList(PAGE.link);
		}
		if (shared) {
			sharedBlocks();
		}
	}

	// For the scripts of each object (js/rm-<objet>.js, loaded after this one). An object that uses the shared layer
	// sets window.PichinovMobile.shared = true when its script loads (before the page is ready).
	API.shared = false;
	API.small = small;
	API.text = text;
	API.titleText = titleText;
	API.firstText = firstText;
	API.page = function () { return PAGE; };
	API.isShared = function () { return document.body.classList.contains('rm-shared'); };
	API.labelLines = labelReceptionLines;
	API.labelList = labelList;
	API.markCreateRow = markCreateRow;
	API.columnsOf = columnsOf;
	API.headLabels = headLabels;
	API.hasField = hasField;
	API.isEmptyCell = isEmptyCell;
	API.isActionsCell = isActionsCell;
	API.filterSet = filterSet;
	API.cards = cards;
	window.PichinovMobile = API;

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
