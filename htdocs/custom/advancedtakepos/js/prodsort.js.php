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
 * \file    js/prodsort.js.php
 * \ingroup advancedtakepos
 * \brief   Tri des produits de la caisse (ADVANCEDTAKEPOS_PRODUCT_SORT) : bouton « Trier » a droite du fil d'Ariane des
 *          categories (sinon en haut de la zone produits), fenetre de choix, choix retenu par l'appareil (la caisse).
 *          Les appels du coeur sont completes au vol : les produits d'une categorie passent par ajax/products.php quand
 *          un tri est choisi, la recherche recoit le tri en parametre (exact d'abord, puis le tri : hook du module).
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
dol_include_once('/advancedtakepos/class/actions_advancedtakepos.class.php');

top_httphead('application/javascript');

$langs->loadLangs(array('main', 'advancedtakepos@advancedtakepos'));
// Libelle du tri par defaut selon le reglage de TakePOS (champ de tri croissant).
$deffield = getDolGlobalString('TAKEPOS_SORTPRODUCTFIELD', 'rowid');
$defkey = array('label' => 'AdvTakeposSortDefaultLabel', 'ref' => 'AdvTakeposSortDefaultRef');
$options = array();
foreach (ActionsAdvancedtakepos::productSortCodes() as $code) {
	$key = ($code == 'default') ? (isset($defkey[$deffield]) ? $defkey[$deffield] : 'AdvTakeposSortDefault') : 'AdvTakeposSort_'.$code;
	$options[] = array('code' => $code, 'label' => $langs->transnoentitiesnoconv($key));
}
$t = array(
	'title' => $langs->transnoentitiesnoconv('AdvTakeposSortTitle'),
	'close' => $langs->transnoentitiesnoconv('Close'),
);
$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
?>
(function () {
	if (window.__advtpProdSort) { return; }
	window.__advtpProdSort = 1;
	var OPTS = <?php echo json_encode($options, $flags); ?>;
	var T = <?php echo json_encode($t, $flags); ?>;
	var CORE = <?php echo json_encode(DOL_URL_ROOT.'/takepos/ajax/ajax.php', $flags); ?>;
	var EP = <?php echo json_encode(dol_buildpath('/advancedtakepos/ajax/products.php', 1), $flags); ?>;
	var KEY = 'advtpProdSort';

	function cur() {
		var v = 'default';
		try { v = window.localStorage.getItem(KEY) || 'default'; } catch (e) { /* stockage indisponible : tri par defaut */ }
		return OPTS.some(function (o) { return o.code === v; }) ? v : 'default';
	}
	function save(v) { try { window.localStorage.setItem(KEY, v); } catch (e) { /* tri garde jusqu'au rechargement seulement */ } }
	var mem = cur();
	function current() { return mem; }
	function label(code) { var o = OPTS.filter(function (x) { return x.code === code; })[0]; return o ? o.label : code; }

	/* Appels du coeur : produits d'une categorie et recherche. */
	jQuery.ajaxPrefilter(function (opts) {
		var u = String(opts.url || ''), p = u.indexOf(CORE + '?');
		if (p < 0) { return; }
		var s = current();
		if (/[?&]action=getProducts(&|$)/.test(u)) {
			if (s !== 'default') { opts.url = u.slice(0, p) + EP + u.slice(p + CORE.length) + '&advtpsort=' + encodeURIComponent(s); }
		} else if (/[?&]action=search(&|$)/.test(u)) {
			opts.url = u + '&advtpsort=' + encodeURIComponent(s);
		}
	});

	/* Bouton : a droite du fil d'Ariane des categories, sinon en haut de la zone produits. */
	function paintBtn() {
		var b = document.getElementById('advtpSortBtn');
		if (!b) {
			var crumb = document.getElementById('advtpCrumb');
			var host = crumb ? crumb.parentNode : document.querySelector('.div5');
			if (!host) { return; }
			b = document.createElement('button');
			b.type = 'button';
			b.id = 'advtpSortBtn';
			b.className = 'advtp-sortbtn' + (crumb ? ' advtp-sortbtn-crumb' : '');
			b.addEventListener('click', function (e) { e.preventDefault(); e.stopPropagation(); openMenu(); });
			host.appendChild(b);
			host.classList.add('advtp-hassort');
		}
		// Cale sur le fil d'Ariane lui-meme : la colonne des categories a une marge interieure (10 px chez le coeur).
		var cr = document.getElementById('advtpCrumb');
		if (cr && cr.parentNode === b.parentNode && cr.offsetHeight) {
			b.style.top = Math.round(cr.offsetTop + (cr.offsetHeight - b.offsetHeight) / 2) + 'px';
			b.style.right = Math.max(0, Math.round(b.parentNode.clientWidth - cr.offsetLeft - cr.offsetWidth + 4)) + 'px';
		}
		b.title = T.title;
		b.classList.toggle('advtp-sort-on', current() !== 'default');
		b.innerHTML = '<span class="fa fa-sort-amount-down"></span> ';
		b.appendChild(document.createTextNode(label(current())));
	}
	function openMenu() {
		var ov = document.getElementById('advtpSortBox');
		if (!ov) {
			ov = document.createElement('div');
			ov.id = 'advtpSortBox';
			ov.className = 'advtp-overlay';
			ov.innerHTML = '<div class="advtp-card advtp-sortcard"><h3 style="margin-top:0;"></h3><div class="advtp-sortlist"></div></div>';
			ov.addEventListener('click', function (e) { if (e.target === ov) { ov.style.display = 'none'; } });
			document.body.appendChild(ov);
			document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && ov.style.display === 'flex') { ov.style.display = 'none'; } });
		}
		ov.querySelector('h3').textContent = T.title;
		var list = ov.querySelector('.advtp-sortlist');
		list.innerHTML = '';
		OPTS.forEach(function (o) {
			var it = document.createElement('button');
			it.type = 'button';
			it.className = 'advtp-sortopt' + (o.code === current() ? ' advtp-sortopt-on' : '');
			it.textContent = o.label;
			it.addEventListener('click', function () { ov.style.display = 'none'; choose(o.code); });
			list.appendChild(it);
		});
		ov.style.display = 'flex';
	}
	function choose(code) {
		if (code === current()) { return; }
		mem = code;
		save(code);
		paintBtn();
		// Liste affichee rechargee avec le nouveau tri, depuis sa premiere page.
		var q = jQuery('#search').val();
		if (q && typeof window.Search2 === 'function') { window.Search2('', null); return; }
		if (typeof window.currentcat !== 'undefined' && window.currentcat !== null && typeof window.MoreProducts === 'function') {
			window.pageproducts = 1;
			window.MoreProducts('less');
		}
	}

	paintBtn();
	window.addEventListener('resize', function () { setTimeout(paintBtn, 150); });
	// Le fil d'Ariane peut arriver apres ce script : le bouton le rejoint des qu'il existe.
	jQuery(document).ajaxComplete(function () {
		var b = document.getElementById('advtpSortBtn');
		if (b && !b.classList.contains('advtp-sortbtn-crumb') && document.getElementById('advtpCrumb')) { b.parentNode.classList.remove('advtp-hassort'); b.parentNode.removeChild(b); }
		paintBtn();
	});
})();
