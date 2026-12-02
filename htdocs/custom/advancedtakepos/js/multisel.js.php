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
 * \file    js/multisel.js.php
 * \ingroup advancedtakepos
 * \brief   Selection de plusieurs lignes du panier (ADVANCEDTAKEPOS_LINE_MULTISELECT).
 *          Ctrl-clic (ou Cmd-clic) sur un poste a souris, appui long sur un ecran tactile : la ligne entre dans la
 *          selection ; tant qu'une selection est en cours, un simple clic ajoute ou retire une ligne, Maj-clic ajoute
 *          une plage. Des 2 lignes : Qte, Prix et Description sont grises, « Remise ligne » applique le meme % a toutes
 *          les lignes choisies et la corbeille les supprime apres confirmation. Chaque ligne passe par l'action du coeur
 *          (invoice.php updatereduction / deleteline), l'une apres l'autre : memes droits, meme controle du prix
 *          minimum, memes messages d'erreur qu'une ligne seule. Touche C ou Echap : la selection est abandonnee.
 *          Vente deja reglee (option ADVANCEDTAKEPOS_LOCK_PAID_LINES) : pas de selection.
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
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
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

$langs->loadLangs(array('main', 'advancedtakepos@advancedtakepos'));
// %s remplace par un repere : transnoentitiesnoconv() passe toujours par sprintf.
$t = array(
	'count'   => $langs->transnoentitiesnoconv('AdvTakeposMultiCount', '__N__'),
	'one'     => $langs->transnoentitiesnoconv('AdvTakeposMultiCountOne'),
	'clear'   => $langs->transnoentitiesnoconv('AdvTakeposMultiClear'),
	'del'     => $langs->transnoentitiesnoconv('AdvTakeposMultiDeleteConfirm', '__N__'),
	'disc'    => $langs->transnoentitiesnoconv('AdvTakeposMultiDiscount', '__N__'),
	'hint'    => $langs->transnoentitiesnoconv('AdvTakeposMultiHint'),
	'grey'    => $langs->transnoentitiesnoconv('AdvTakeposMultiGreyed'),
);
?>
(function () {
	if (window.__advtpMultiSel) { return; }
	window.__advtpMultiSel = 1;
	var T = <?php echo json_encode($t, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
	var TOKEN = <?php echo json_encode(currentToken()); ?>;
	var sel = [];		// identifiants des lignes choisies, dans l'ordre du choix
	var anchor = '';	// derniere ligne choisie (Maj-clic : plage depuis celle-ci)
	var inv = '';		// vente sur laquelle porte la selection
	var busy = false;	// lot en cours d'envoi
	var press = null;	// appui long en cours : {tr, x, y, timer}
	var pressedAt = 0;	// fin d'un appui long : le clic qui suit est ignore

	function rows() { return Array.prototype.filter.call(document.querySelectorAll('#poslines tr.posinvoiceline'), function (tr) { return /^\d+$/.test(tr.id); }); }
	function invoiceId() { var i = document.getElementById('invoiceid'); return i ? String(i.value || '') : ''; }
	function tok() {
		// Jeton le plus recent : celui des liens du panier rendu en dernier, sinon celui du chargement de ce script.
		var m = (jQuery('#poslines').html() || '').match(/token=([a-f0-9]{32,})/);
		return m ? m[1] : TOKEN;
	}
	function multi() { return sel.length >= 2; }

	/* Etat visuel : lignes cochees, bandeau, touches grisees, compteur sur Remise ligne et la corbeille. */
	function paint() {
		var present = {};
		rows().forEach(function (tr) { present[tr.id] = 1; });
		sel = sel.filter(function (id) { return present[id]; });
		rows().forEach(function (tr) {
			var on = sel.indexOf(tr.id) >= 0;
			tr.classList.toggle('advtp-msel', on);
			// Pendant une selection, chaque ligne choisie porte aussi la classe « selected » du coeur : le module
			// vendeur (couleur de marge posee en ligne) la repeint alors comme la ligne selectionnee habituelle.
			if (sel.length) { tr.classList.toggle('selected', on); }
		});
		if (sel.length === 1 && String(window.selectedline) !== sel[0]) {
			// Une seule ligne : c'est la ligne selectionnee du coeur, toutes les touches restent utilisables.
			window.selectedline = sel[0];
			window.selectedtext = jQuery(document.getElementById(sel[0])).find('td:first').html();
		}
		if (typeof window.tpvColorRows === 'function') { try { window.tpvColorRows(); } catch (x) { /* module vendeur absent ou ancien */ } }
		document.body.classList.toggle('advtp-msel-on', sel.length > 0);
		document.body.classList.toggle('advtp-msel-multi', multi());
		['reduction', 'delete'].forEach(function (id) { var b = document.getElementById(id); if (b) { if (multi()) { b.setAttribute('data-advtp-n', String(sel.length)); } else { b.removeAttribute('data-advtp-n'); } } });
		var bar = document.getElementById('advtpMselBar');
		if (!sel.length) { if (bar) { bar.parentNode.removeChild(bar); } return; }
		if (!bar) {
			bar = document.createElement('div');
			bar.id = 'advtpMselBar';
			bar.className = 'advtp-mselbar';
			bar.innerHTML = '<span class="advtp-mselbar-n"></span><span class="advtp-mselbar-hint"></span><button type="button" class="advtp-mselbar-x"></button>';
			bar.querySelector('.advtp-mselbar-x').addEventListener('click', function (e) { e.stopPropagation(); clear(); });
		}
		var tb = document.querySelector('#poslines table');
		if (tb && bar.nextSibling !== tb) { tb.parentNode.insertBefore(bar, tb); }
		bar.querySelector('.advtp-mselbar-n').textContent = sel.length === 1 ? T.one : T.count.replace('__N__', sel.length);
		bar.querySelector('.advtp-mselbar-hint').textContent = T.hint;
		bar.querySelector('.advtp-mselbar-x').textContent = '✕ ' + T.clear;
	}
	function clear() {
		if (sel.length) { jQuery('#poslines tr.posinvoiceline').removeClass('selected'); window.selectedline = 0; }
		sel = []; anchor = ''; inv = '';
		paint();
	}
	function toggle(tr) {
		if (window.advtpLocked) { return; }
		var cur = invoiceId();
		if (inv && inv !== cur) { sel = []; }
		inv = cur;
		// Premiere ligne ajoutee a la main : la ligne deja selectionnee par le coeur fait partie du lot.
		if (!sel.length && window.selectedline && String(window.selectedline) !== tr.id && document.getElementById(String(window.selectedline))) {
			sel.push(String(window.selectedline));
		}
		var i = sel.indexOf(tr.id);
		if (i >= 0) { sel.splice(i, 1); } else { sel.push(tr.id); }
		anchor = tr.id;
		if (!sel.length) { jQuery('#poslines tr.posinvoiceline').removeClass('selected'); window.selectedline = 0; }
		paint();
	}
	function range(tr) {
		var all = rows().map(function (r) { return r.id; });
		var a = all.indexOf(anchor || String(window.selectedline || '')), b = all.indexOf(tr.id);
		if (a < 0) { toggle(tr); return; }
		inv = invoiceId();
		all.slice(Math.min(a, b), Math.max(a, b) + 1).forEach(function (id) { if (sel.indexOf(id) < 0) { sel.push(id); } });
		anchor = tr.id;
		paint();
	}

	/* Lot : chaque ligne passe par l'action du coeur, l'une apres l'autre (le panier est rendu a chaque fois). */
	function run(action, number) {
		var ids = sel.slice(), invid = invoiceId(), i = 0;
		busy = true;
		document.body.classList.add('advtp-msel-busy');
		(function next() {
			if (i >= ids.length) {
				busy = false;
				document.body.classList.remove('advtp-msel-busy');
				clear();
				if (action === 'deleteline' && typeof window.ClearSearch === 'function') { window.ClearSearch(false); }
				return;
			}
			var id = ids[i++];
			var url = 'invoice.php?action=' + action + '&token=' + tok() + '&place=' + encodeURIComponent(window.place || 0) + '&idline=' + encodeURIComponent(id)
				+ (number === null ? '' : '&number=' + encodeURIComponent(number)) + '&invoiceid=' + encodeURIComponent(invid);
			jQuery('#poslines').load(url, function () { next(); });
		})();
	}
	function bulkDiscount() {
		var n = sel.length, title = T.disc.replace('__N__', n);
		var go = function (v) { v = String(v).replace(',', '.'); if (v !== '' && !isNaN(parseFloat(v))) { run('updatereduction', String(Math.min(100, Math.max(0, parseFloat(v))))); } };
		if (typeof window.advtpEditBulk === 'function') { window.advtpEditBulk('r', title, go); return; }
		var v = window.prompt(title + ' (%)', '');
		if (v !== null) { go(v); }
	}
	function bulkDelete() {
		var msg = T.del.replace('__N__', sel.length);
		if (typeof window.advtpConfirm === 'function') { window.advtpConfirm(msg, function () { run('deleteline', null); }); return; }
		if (window.confirm(msg)) { run('deleteline', null); }
	}

	/* Clics : interceptes AVANT le coeur (phase de capture) quand ils concernent la selection. */
	document.addEventListener('click', function (e) {
		var t = e.target;
		if (!t || !t.closest) { return; }
		if (busy && t.closest('#poslines, .div2')) { e.preventDefault(); e.stopPropagation(); return; }
		var tr = t.closest('#poslines tr.posinvoiceline');
		if (tr && /^\d+$/.test(tr.id)) {
			if (Date.now() - pressedAt < 700) { e.preventDefault(); e.stopPropagation(); return; }
			if (t.closest('.advtp-ldesc-tg, .advtp-ldesc, input, a')) { return; }	// pastille D, description depliee, saisie
			if (e.shiftKey && (sel.length || window.selectedline)) { e.preventDefault(); e.stopPropagation(); range(tr); return; }
			if (e.ctrlKey || e.metaKey || sel.length) { e.preventDefault(); e.stopPropagation(); toggle(tr); return; }
			return;
		}
		if (!sel.length) { return; }
		var b = t.closest('.div2 button');
		if (!b) { return; }
		var popup = document.getElementById('advtpEdit');
		if (popup && popup.style.display === 'flex') { return; }	// fenetre de saisie ouverte : ses touches passent
		if (/Edit\(\s*'c'\s*\)/.test(b.getAttribute('onclick') || '')) { e.preventDefault(); e.stopPropagation(); clear(); return; }
		if (!multi()) { return; }
		if (b.id === 'reduction') { e.preventDefault(); e.stopPropagation(); bulkDiscount(); return; }
		if (b.id === 'delete') { e.preventDefault(); e.stopPropagation(); bulkDelete(); return; }
		if (b.id === 'qty' || b.id === 'price' || b.id === 'advtpDescBtn') { e.preventDefault(); e.stopPropagation(); b.title = T.grey; }
	}, true);
	// Double clic (description de la ligne) : sans objet pendant une selection.
	document.addEventListener('dblclick', function (e) { if (sel.length && e.target && e.target.closest && e.target.closest('#poslines tr.posinvoiceline')) { e.preventDefault(); e.stopPropagation(); } }, true);

	/* Appui long (ecran tactile ou stylet) : la ligne entre dans la selection. */
	document.addEventListener('pointerdown', function (e) {
		if (e.pointerType === 'mouse' || busy || window.advtpLocked || !e.target || !e.target.closest) { return; }
		var tr = e.target.closest('#poslines tr.posinvoiceline');
		if (!tr || !/^\d+$/.test(tr.id) || e.target.closest('.advtp-ldesc-tg, input')) { return; }
		var p = { tr: tr, x: e.clientX, y: e.clientY };
		p.timer = setTimeout(function () {
			press = null;
			pressedAt = Date.now();
			if (navigator.vibrate) { try { navigator.vibrate(25); } catch (x) { /* sans vibreur */ } }
			toggle(tr);
		}, 550);
		press = p;
	}, true);
	function endPress() { if (press) { clearTimeout(press.timer); press = null; } }
	document.addEventListener('pointerup', endPress, true);
	document.addEventListener('pointercancel', endPress, true);
	document.addEventListener('pointermove', function (e) { if (press && (Math.abs(e.clientX - press.x) > 10 || Math.abs(e.clientY - press.y) > 10)) { endPress(); } }, true);
	document.addEventListener('contextmenu', function (e) { if (Date.now() - pressedAt < 1000 && e.target && e.target.closest && e.target.closest('#poslines')) { e.preventDefault(); } }, true);
	document.addEventListener('keydown', function (e) {
		if (e.key !== 'Escape' || !sel.length) { return; }
		var popup = document.getElementById('advtpEdit');
		if (popup && popup.style.display === 'flex') { return; }
		clear();
	});

	/* Chaque rendu du panier : la selection est reportee sur les nouvelles lignes, abandonnee si la vente a change. */
	function rerender() {
		if (!sel.length) { return; }
		if (!busy && inv && invoiceId() && inv !== invoiceId()) { clear(); return; }
		if (window.advtpLocked) { clear(); return; }
		paint();
	}
	var pl = document.getElementById('poslines');
	if (pl && window.MutationObserver) { new MutationObserver(function () { rerender(); }).observe(pl, { childList: true }); }
	jQuery(document).ajaxComplete(function (ev, x, st) { if (st && st.url && /invoice\.php/.test(st.url)) { setTimeout(rerender, 0); } });
	window.advtpMulti = { ids: function () { return sel.slice(); }, clear: clear };
})();
