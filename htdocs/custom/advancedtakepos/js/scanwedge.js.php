<?php
/* Copyright (C) 2026 Jose Martinez <jose.martinez@pichinov.com>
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
 * \file    js/scanwedge.js.php
 * \ingroup advancedtakepos
 * \brief   Lecteur de code-barres (douchette en mode clavier) : la recherche se lance toute seule
 *          (ADVANCEDTAKEPOS_SCAN_ANYWHERE).
 *          - Champ de recherche hors focus (on vient de toucher un bouton, une ligne...) : une rafale de touches rapides
 *            (moins de 50 ms entre deux caracteres, au moins 4, terminee par Entree ; ou au moins 8 sans Entree) est
 *            reconnue comme un scan, recopiee dans la recherche et lancee. La frappe humaine, plus lente, n'est jamais
 *            prise. Rien n'est capte quand une fenetre est ouverte (colorbox, fenetres du module) ou quand un autre champ
 *            a le focus.
 *          - Champ de recherche avec le focus mais saisie sans evenement clavier (lecteur Android en mode « texte »,
 *            collage) : la recherche est lancee a l'evenement input.
 *          Un code SAV-... passe d'abord par l'interception SAV (js/sav.js.php).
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
?>
(function () {
	if (window.__advtpScanWedge) { return; }
	window.__advtpScanWedge = 1;
	var GAP = 50, MIN = 4, MINNOENTER = 8;
	var buf = '', last = 0, first = 0, timer = null;

	function editable(el) {
		if (!el) { return false; }
		var t = (el.tagName || '').toLowerCase();
		return t === 'input' || t === 'textarea' || t === 'select' || !!el.isContentEditable;
	}
	function blocked() {
		// Fenetre de repli de l'ecran client (takeposcustomerdisplay, sans advtpChoose) : pas de classe .advtp-overlay.
		if (jQuery('#colorbox').is(':visible') || jQuery('#tcdChooser').is(':visible')) { return true; }
		return jQuery('.advtp-overlay').filter(function () { return jQuery(this).css('display') !== 'none'; }).length > 0;
	}
	function launch(code) {
		var s = document.getElementById('search');
		if (!s) { return; }
		if (typeof window.advtpScanIntercept === 'function' && window.advtpScanIntercept(code)) { return; }
		// Bon d'achat (js/gvscan.js.php) : reconnu avant la recherche d'articles.
		if (typeof window.advtpGvScan === 'function' && window.advtpGvScan(code, true)) { return; }
		s.value = code;
		try { s.focus({preventScroll: true}); } catch (e) { try { s.focus(); } catch (e2) {} }
		window.advtpEnterSearch = 1;	// meme suite qu'une recherche validee par Entree (texte selectionne pour le scan suivant)
		if (typeof window.Search2 === 'function') { window.Search2('', null); }
	}

	// 1. Lecteur hors du champ de recherche.
	document.addEventListener('keydown', function (e) {
		if (e.ctrlKey || e.altKey || e.metaKey) { buf = ''; return; }
		if (editable(document.activeElement) || blocked()) { buf = ''; return; }
		var now = Date.now();
		if (e.key === 'Enter') {
			clearTimeout(timer);
			// Code court (bons Kezia de 1 a 3 chiffres) : accepte seulement si toute la rafale tient en moins de 120 ms.
			var shortScan = buf.length >= 1 && buf.length < MIN && /^[0-9]+$/.test(buf) && (now - first) <= 120;
			if ((buf.length >= MIN || shortScan) && now - last <= GAP * 3) {
				e.preventDefault(); e.stopPropagation();
				var c = buf; buf = '';
				launch(c);
			} else {
				buf = '';
			}
			return;
		}
		if (!e.key || e.key.length !== 1) { return; }
		if (now - last > GAP) { buf = ''; }
		if (buf === '') { first = now; }
		buf += e.key;
		last = now;
		clearTimeout(timer);
		// Lecteur sans suffixe Entree : la rafale s'arrete, le code part s'il est assez long.
		timer = setTimeout(function () {
			if (buf.length >= MINNOENTER) { var c = buf; buf = ''; launch(c); } else { buf = ''; }
		}, 150);
	}, true);

	// 2. Saisie dans le champ sans evenement clavier : la recherche du coeur (minuterie de 500 ms) est relancee.
	jQuery(document).on('input', '#search', function () {
		if (typeof window.Search2 === 'function') { window.Search2('', null); }
	});
})();
