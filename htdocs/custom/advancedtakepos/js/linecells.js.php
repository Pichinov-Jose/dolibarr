<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    js/linecells.js.php
 * \ingroup advancedtakepos
 * \brief   Lignes de vente modifiables au clic, pour les postes a souris et clavier (ADVANCEDTAKEPOS_LINE_CLICK_EDIT).
 *          Un clic sur la quantite, la remise ou le prix (colonne P.U TTC, sinon colonne PPC, et le total de la ligne,
 *          qui ouvre le prix unitaire) d'une ligne ouvre la saisie dans la cellule : Entree ou Tab enregistre (Tab passe a la cellule suivante), Echap ou un clic
 *          ailleurs annule. Un double clic sur le libelle ouvre la description de la ligne (option description).
 *          L'infobulle du coeur sur le total (taux de TVA, prix unitaire HT, totaux) est retiree : le clic modifie.
 *          L'enregistrement passe par js/editpopup.js.php (advtpLineApply) : memes regles que les touches Qte / Prix /
 *          Remise ligne (conversion du prix en remise, remise remise a zero...).
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}

// Load Dolibarr environment
$res = 0;
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if ($i > 0 && !empty($tmp[$i - 1]) && $tmp[$i - 1] == '/' && $j > 0) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && !empty($tmp[$i]) && $tmp[$i] == '/') {
	$res = @include substr($tmp, 0, $i)."/main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res && file_exists("../../../../main.inc.php")) {
	$res = @include "../../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

top_httphead('application/javascript');

$langs->loadLangs(array('main', 'bills', 'cashdesk', 'advancedtakepos@advancedtakepos'));
$t = array(
	'hqty' => $langs->transnoentitiesnoconv('Qty'),
	'hr' => $langs->transnoentitiesnoconv('ReductionShort'),
	'hpu' => $langs->transnoentitiesnoconv('PriceUTTC'),
	'tqty' => $langs->transnoentitiesnoconv('AdvTakeposCellQty'),
	'tp' => $langs->transnoentitiesnoconv('AdvTakeposCellPrice'),
	'tr' => $langs->transnoentitiesnoconv('AdvTakeposCellDiscount'),
	'tdesc' => $langs->transnoentitiesnoconv('AdvTakeposCellDesc'),
	'hint' => $langs->transnoentitiesnoconv('AdvTakeposCellHint'),
);
// Pave en mode natif : la fenetre de saisie n'est chargee que pour son enregistrement (pas de surcharge de Edit).
$apionly = (getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2) < 2);
$popupurl = dol_buildpath('/advancedtakepos/js/editpopup.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/editpopup.js.php'));
$descedit = (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_EDIT') == 1);
?>
(function () {
	if (window.__advtpLineCells) { return; }
	window.__advtpLineCells = 1;
	var T = <?php echo json_encode($t); ?>;
	var DESC = <?php echo $descedit ? 'true' : 'false'; ?>;
	var ORDER = ['p', 'r', 'qty'];
	var cur = null;	// saisie ouverte : {k, lid, td, html, inp}
	var pending = null;	// cellule a rouvrir apres l'enregistrement (Tab) : {lid, k, old}

	if (!window.__advtpEditPopupLoaded) {
		<?php if ($apionly) { ?>window.__advtpEditApiOnly = 1;<?php } ?>
		jQuery.getScript(<?php echo json_encode($popupurl); ?>);
	}

	/* Colonnes des lignes, reperees par l'en-tete (memes libelles que la fenetre de saisie). */
	function columns() {
		var c = { qty: -1, r: -1, p: -1, tot: [] };
		var head = document.querySelector('#poslines tr.liste_titre');
		if (!head) { return c; }
		// Totaux de la ligne (TTC, et HT s'il est affiche) : le clic ouvre le prix unitaire.
		Array.prototype.forEach.call(head.cells, function (td, i) { if (td.classList.contains('linecolht')) { c.tot.push(i); } });
		Array.prototype.forEach.call(head.cells, function (td, i) {
			var x = (td.textContent || '').replace(/\s+/g, ' ').trim();
			if (c.qty < 0 && x === T.hqty) { c.qty = i; }
			else if (c.r < 0 && x === T.hr) { c.r = i; }
			else if (c.p < 0 && x === T.hpu) { c.p = i; }
		});
		if (c.p < 0) {
			Array.prototype.forEach.call(head.cells, function (td, i) { if (c.p < 0 && td.classList.contains('advtpppc')) { c.p = i; } });
		}
		return c;
	}
	function kindOf(td) {
		var tr = td.parentNode, c = columns();
		var i = Array.prototype.indexOf.call(tr.cells, td);
		if (i === c.qty) { return 'qty'; }
		if (i === c.r) { return 'r'; }
		if (i === c.p || c.tot.indexOf(i) >= 0) { return 'p'; }
		return '';
	}
	function title(k) { return k === 'qty' ? T.tqty : (k === 'p' ? T.tp : T.tr); }

	/* Repere les cellules modifiables apres chaque rendu du panier (curseur, bulle). */
	function mark() {
		var c = columns();
		jQuery('#poslines tr.posinvoiceline').each(function () {
			if (!/^\d+$/.test(this.id)) { return; }
			var tr = this;
			['qty', 'r', 'p'].forEach(function (k) {
				var td = c[k] >= 0 ? tr.cells[c[k]] : null;
				if (td && !td.classList.contains('advtp-cell')) { td.classList.add('advtp-cell'); td.title = title(k); }
			});
			c.tot.forEach(function (i) {
				var td = tr.cells[i];
				if (!td || td.classList.contains('advtp-cell')) { return; }
				// Infobulle du coeur (classfortooltip + title, initialisee par lib_foot.js) retiree avant ou apres son
				// initialisation.
				try { if (jQuery(td).tooltip && jQuery(td).tooltip('instance')) { jQuery(td).tooltip('destroy'); } } catch (e) { /* pas d'infobulle */ }
				td.classList.remove('classfortooltip');
				td.classList.add('advtp-cell');
				td.title = title('p');
			});
			if (DESC && tr.cells[0] && !tr.cells[0].classList.contains('advtp-celldesc')) {
				tr.cells[0].classList.add('advtp-celldesc');
				tr.cells[0].title = T.tdesc;
				// Crayon : ouvre l'editeur de description de la ligne (le double clic sur le libelle aussi).
				var pen = document.createElement('span');
				pen.className = 'advtp-descbtn fa fa-pen';
				pen.title = T.tdesc;
				tr.cells[0].appendChild(pen);
			}
		});
		// Apres l'execution des scripts du panier rendu (dont « var selectedline=0 »).
		if (pending) { setTimeout(function () { if (pending) { reopen(); } }, 0); }
	}

	function close(restore) {
		if (!cur) { return; }
		var c = cur;
		cur = null;
		if (restore && c.td.isConnected) { c.td.innerHTML = c.html; c.td.classList.remove('advtp-celledit'); }
	}

	function open(td, k) {
		var tr = td.parentNode;
		if (!tr || !/^\d+$/.test(tr.id) || typeof window.advtpLineApply !== 'function') { return; }
		close(true);
		// Selection de la ligne comme le fait le coeur (selectedline, selectedtext, classe selected) : apres un rendu du
		// panier, invoice.php remet selectedline a 0 et ne rebranche son clic de ligne qu'un peu plus tard (jQuery ready).
		jQuery('#poslines .posinvoiceline').removeClass('selected');
		jQuery(tr).addClass('selected');
		window.selectedline = tr.id;
		window.selectedtext = jQuery(tr).find('td:first').html();
		var v = window.advtpLineValue ? window.advtpLineValue(k) : '';
		var inp = document.createElement('input');
		inp.type = 'text';
		// noborderfocus : le theme impose sinon une bordure grise de 1 px au champ qui a le focus.
		inp.className = 'advtp-cellinp noborderfocus';
		inp.setAttribute('inputmode', 'decimal');
		inp.setAttribute('autocomplete', 'off');
		inp.value = String(v).replace('.', ',');
		inp.title = T.hint;
		cur = { k: k, lid: tr.id, td: td, html: td.innerHTML, inp: inp };
		td.classList.add('advtp-celledit');
		td.innerHTML = '';
		td.appendChild(inp);
		inp.focus();
		inp.select();
	}

	function save(next) {
		if (!cur) { return; }
		var c = cur, v = c.inp.value.replace(/[\s  ]/g, '');
		// Douchette lue dans la cellule (8 chiffres ou plus, sans virgule) : le code part dans la recherche.
		if (/^\d{8,}$/.test(v)) {
			close(true);
			jQuery('#search').val(v).focus().trigger('keyup');
			return;
		}
		if (v === '' || v === String(window.advtpLineValue(c.k)).replace('.', ',')) {
			close(true);
			if (next) { openNext(c.lid, c.k, next); }
			return;
		}
		cur = null;
		c.inp.disabled = true;
		if (next) { pending = { lid: c.lid, k: nextKind(c.k, next), old: document.getElementById(c.lid) }; }
		window.advtpLineApply(c.k, v.replace(',', '.'));
	}

	function nextKind(k, dir) {
		var c = columns(), order = ORDER.filter(function (x) { return c[x] >= 0; });
		var i = order.indexOf(k);
		return order[(i + (dir > 0 ? 1 : order.length - 1)) % order.length];
	}
	function openNext(lid, k, dir) {
		var tr = document.getElementById(lid), c = columns(), nk = nextKind(k, dir);
		if (tr && c[nk] >= 0 && tr.cells[c[nk]]) { open(tr.cells[c[nk]], nk); }
	}
	/* Apres l'enregistrement, le panier est rendu a nouveau : la saisie suivante s'ouvre sur la nouvelle ligne. */
	function reopen() {
		var p = pending, tr = document.getElementById(p.lid);
		if (!tr || tr === p.old) { return; }
		pending = null;
		var c = columns();
		if (c[p.k] >= 0 && tr.cells[c[p.k]]) { open(tr.cells[c[p.k]], p.k); }
	}

	jQuery(document).on('click', '#poslines td.advtp-cell', function () {
		if (cur && cur.td === this) { return; }
		var k = kindOf(this);
		if (k) { open(this, k); }
	});
	function openDesc(tr) {
		if (!tr || !/^\d+$/.test(tr.id)) { return; }
		close(true);
		jQuery('#poslines .posinvoiceline').removeClass('selected');
		jQuery(tr).addClass('selected');
		window.selectedline = tr.id;
		window.selectedtext = jQuery(tr).find('td:first').html();
		if (typeof window.advtpEditDesc === 'function') { window.advtpEditDesc(); }
		else if (document.getElementById('advtpDescBtn')) { jQuery('#advtpDescBtn').trigger('click'); }
	}
	jQuery(document).on('dblclick', '#poslines td.advtp-celldesc', function () { openDesc(this.parentNode); });
	jQuery(document).on('click', '#poslines .advtp-descbtn', function (e) { e.stopPropagation(); openDesc(jQuery(this).closest('tr')[0]); });
	jQuery(document).on('keydown', '#poslines input.advtp-cellinp', function (e) {
		if (e.key === 'Enter') { e.preventDefault(); e.stopPropagation(); save(0); }
		else if (e.key === 'Tab') { e.preventDefault(); e.stopPropagation(); save(e.shiftKey ? -1 : 1); }
		else if (e.key === 'Escape') { e.preventDefault(); e.stopPropagation(); close(true); }
		else { e.stopPropagation(); }
	});
	jQuery(document).on('input', '#poslines input.advtp-cellinp', function () {
		var v = this.value.replace(/[^0-9,.\s]/g, '');
		if (v !== this.value) { this.value = v; }
	});
	// Clic ailleurs : la saisie est abandonnee (rien n'est enregistre sans Entree ou Tab).
	jQuery(document).on('focusout', '#poslines input.advtp-cellinp', function () {
		var inp = this;
		setTimeout(function () { if (cur && cur.inp === inp && document.activeElement !== inp) { close(true); } }, 150);
	});
	// Chaque rendu du panier (ajout, modification, changement de vente) : reperage des cellules.
	jQuery(document).ajaxComplete(function (e, x, st) {
		if (st && st.url && /invoice\.php/.test(st.url)) { setTimeout(mark, 0); }
	});
	var pl = document.getElementById('poslines');
	if (pl && window.MutationObserver) { new MutationObserver(function () { mark(); }).observe(pl, { childList: true }); }
	mark();
})();
