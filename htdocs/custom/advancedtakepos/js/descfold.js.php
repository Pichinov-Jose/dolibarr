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
 * \file    js/descfold.js.php
 * \ingroup advancedtakepos
 * \brief   Description des lignes du panier repliee (ADVANCEDTAKEPOS_LINE_DESC_FOLD) : une pastille « D » juste apres le nom
 *          du produit, sur la meme ligne, la deplie sous le nom ou la replie. Avec TAKEPOS_SHOW_N_FIRST_LINES, le coeur ecrit la description en
 *          clair apres le premier <br> de la cellule du libelle : c'est ce bloc qui est replie (le numero de lot et les
 *          ajouts du module, comme le crayon, restent visibles). Les lignes depliees le restent apres un rendu du panier.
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

$langs->loadLangs(array('main', 'advancedtakepos@advancedtakepos'));
$t = array('label' => $langs->transnoentitiesnoconv('AdvTakeposDescFoldLabel'), 'letter' => $langs->transnoentitiesnoconv('AdvTakeposDescFoldLetter'));
?>
(function () {
	if (window.__advtpDescFold) { return; }
	window.__advtpDescFold = 1;
	var T = <?php echo json_encode($t); ?>;
	var open = window.advtpDescOpen = window.advtpDescOpen || {};

	function isKeep(n) {
		// Elements a laisser visibles : ajouts du module (crayon...), numero de lot du coeur.
		if (n.nodeType !== 1) { return false; }
		var c = typeof n.className === 'string' ? n.className : '';
		return /(^|\s)advtp-/.test(c) || (n.tagName === 'SPAN' && /(^|\s)opacitymedium(\s|$)/.test(c) && /:/.test(n.textContent || ''));
	}

	function fold(tr) {
		var td = tr.cells && tr.cells[0];
		if (!td || td.getAttribute('data-advtp-fold')) { return; }
		td.setAttribute('data-advtp-fold', '1');
		var nodes = Array.prototype.slice.call(td.childNodes);
		var br = -1;
		for (var i = 0; i < nodes.length; i++) {
			if (nodes[i].nodeType === 1 && nodes[i].tagName === 'BR') { br = i; break; }
		}
		if (br < 0) { return; }
		var part = [];
		for (var k = br + 1; k < nodes.length; k++) {
			var n = nodes[k];
			// Fin de la description : <br> suivi du numero de lot, ou ajout du module.
			if (n.nodeType === 1 && n.tagName === 'BR' && n.nextSibling && isKeep(n.nextSibling)) { break; }
			if (isKeep(n)) { break; }
			part.push(n);
		}
		var hasText = part.some(function (n) { return (n.textContent || '').replace(/\s+/g, '') !== ''; });
		if (!hasText) { return; }
		var box = document.createElement('div');
		box.className = 'advtp-ldesc';
		td.insertBefore(box, part[0]);
		part.forEach(function (n) { box.appendChild(n); });
		// Icone sur la ligne du nom : le <br> qui separait le nom de la description est retire (le bloc deplie est un div).
		var brn = nodes[br];
		var tg = document.createElement('span');
		// Pastille « D » (Description) : un « i » se confondait avec la fiche produit des vignettes.
		tg.className = 'advtp-ldesc-tg';
		tg.textContent = T.letter;
		tg.setAttribute('role', 'button');
		tg.tabIndex = 0;
		tg.title = T.label;
		tg.setAttribute('aria-label', T.label);
		td.insertBefore(tg, brn);
		brn.parentNode.removeChild(brn);
		var set = function (on) {
			box.hidden = !on;
			tg.classList.toggle('advtp-ldesc-on', on);
			tg.setAttribute('aria-expanded', on ? 'true' : 'false');
			if (on) { open[tr.id] = 1; } else { delete open[tr.id]; }
		};
		set(!!open[tr.id]);
		tg.addEventListener('click', function (e) { e.stopPropagation(); set(box.hidden); });
		tg.addEventListener('keydown', function (e) { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); set(box.hidden); } });
	}

	function run() {
		Array.prototype.forEach.call(document.querySelectorAll('#poslines tr.posinvoiceline'), function (tr) {
			if (/^\d+$/.test(tr.id)) { fold(tr); }
		});
	}
	window.advtpDescFoldRun = run;
	var pl = document.getElementById('poslines');
	if (pl && window.MutationObserver) { new MutationObserver(run).observe(pl, { childList: true }); }
	jQuery(document).ajaxComplete(function (e, x, st) { if (st && st.url && /invoice\.php/.test(st.url)) { setTimeout(run, 0); } });
	run();
})();
