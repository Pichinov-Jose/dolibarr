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
 * \file    js/posui.js.php
 * \ingroup advancedtakepos
 * \brief   Ecran principal de TakePOS : grille d'actions et touche C.
 *          - Couleurs de marque (ADVANCEDTAKEPOS_BRAND_THEME) : « Règlement » devient « Encaisser » + reste dû, sur deux
 *            cases en bas a droite (sur toute la largeur s'il reste 9 boutons ou moins sur une seule page), visible sur
 *            les deux pages ; « Supprimer la vente » passe en haut a droite (loin
 *            d'Encaisser) ; Suivant / Précédent toujours en bas a gauche.
 *          - Sans couleurs de marque : seules les fonctions de caisse (Mouvements, Rapport, Clôturer) sont regroupees en
 *            deuxieme page quand il y en a deux.
 *          - Touche C : sous-titre « Rétablir » (ADVANCEDTAKEPOS_C_RESETS_LINE avec la saisie par fenetre) ou « Effacer ».
 *          Les ids action1..N sont reattribues dans l'ordre affiche : MoreActions() du coeur bascule toujours par id.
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
$pay = (getDolGlobalInt('ADVANCEDTAKEPOS_BRAND_THEME') == 1 && getDolGlobalString('ADVANCEDTAKEPOS_BRAND_PRIMARY') !== '');
$resetc = (getDolGlobalInt('ADVANCEDTAKEPOS_C_RESETS_LINE') == 1 && getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2) >= 2);
dol_include_once('/advancedtakepos/lib/advancedtakepos_buttons.lib.php');
// Disposition des boutons de droite pour la caisse de la session (variante de la caisse, sinon la commune) et boutons
// releves a la derniere ouverture (renvoyes a ajax/buttons.php seulement s'ils ont change).
$btnterm = isset($_SESSION['takeposterminal']) ? (int) $_SESSION['takeposterminal'] : 0;
$btnlayout = advtpButtonsLayout($btnterm);
$btnseen = $btnterm > 0 ? advtpButtonsSeen($btnterm) : array('at' => 0, 'items' => array());
$btncfg = array(
	'term' => $btnterm,
	'items' => $btnlayout['items'],
	'custom' => $btnlayout['custom'],
	'seen' => $btnseen['items'],
	'url' => dol_buildpath('/advancedtakepos/ajax/buttons.php', 1),
	'token' => newToken(),
	'nodisplay' => $langs->transnoentitiesnoconv('AdvTakeposBtnNoDisplay'),
	'noproduct' => $langs->transnoentitiesnoconv('AdvTakeposBtnNoProduct'),
);
$t = array(
	'pay' => $langs->transnoentitiesnoconv('AdvTakeposPayBtn'),
	'ckey' => $langs->transnoentitiesnoconv($resetc ? 'AdvTakeposCKeyReset' : 'AdvTakeposCKeyClear'),
	'ctitle' => $langs->transnoentitiesnoconv($resetc ? 'AdvTakeposCKeyResetTitle' : 'AdvTakeposCKeyClearTitle'),
	'next' => $langs->transnoentitiesnoconv('Next'),
	'prev' => $langs->transnoentitiesnoconv('Previous'),
);
?>
(function () {
	if (window.__advtpPosUi) { return; }
	window.__advtpPosUi = 1;
	var PAY = <?php echo $pay ? 'true' : 'false'; ?>;
	var T = <?php echo json_encode($t); ?>;
	var BTN = <?php echo json_encode($btncfg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;

	function fn(b) { var m = (b.getAttribute('onclick') || '').match(/^\s*([A-Za-z_$][\w$.]*)\s*\(/); return m ? m[1] : ''; }
	function esc(s) { var d = document.createElement('div'); d.textContent = s; return d.innerHTML; }

	/* --- Boutons de droite reglables (admin/buttons.php) --- */
	// Cle stable d'un bouton : premiere fonction appelee par son onclick (if / window / function ignores), plus son
	// premier argument texte s'il en a un (ModalBox('ModalNote') -> ModalBox:ModalNote).
	function bkey(b) {
		var oc = b.getAttribute('onclick') || '', re = /([A-Za-z_$][\w$]*)\s*\(\s*(['"]([\w .$-]{1,60})['"])?/g, m;
		while ((m = re.exec(oc)) !== null) {
			if (m[1] === 'if' || m[1] === 'window' || m[1] === 'function' || m[1] === 'return') { continue; }
			return m[1] + (m[3] ? ':' + m[3] : '');
		}
		return '';
	}
	function bicon(b) { var i = b.querySelector('span.fa, span.fas, span.far, span.fab'); if (!i) { return ''; } var c = (i.className.match(/\bfa[srb]?\b/) || ['fa'])[0], n = (i.className.match(/\bfa-[a-z0-9-]+/) || [''])[0]; return n ? c + ' ' + n : ''; }
	function blabel(b) { var t = b.querySelector('.trunc'); return ((t ? t.textContent : b.textContent) || '').replace(/\s+/g, ' ').trim(); }
	// Releve des boutons d'origine pour la page de reglage, envoye seulement quand la liste a change.
	function report(all) {
		if (!BTN.term) { return; }
		var list = [];
		all.forEach(function (b) { var k = bkey(b); if (k && k !== 'CloseBill' && k.indexOf('advtpBtnRun') !== 0) { list.push({k: k, l: blabel(b), i: bicon(b)}); } });
		var sig = function (a) { return JSON.stringify(a.map(function (x) { return [x.k, x.l, x.i]; })); };
		if (!list.length || sig(list) === sig(BTN.seen || [])) { return; }
		jQuery.post(BTN.url, {action: 'seen', token: BTN.token, items: JSON.stringify(list)});
	}
	// Texte noir ou blanc selon la couleur de fond.
	function ink(hex) { var r = parseInt(hex.substr(1, 2), 16), g = parseInt(hex.substr(3, 2), 16), b = parseInt(hex.substr(5, 2), 16); return (0.299 * r + 0.587 * g + 0.114 * b) > 150 ? '#000' : '#fff'; }
	// Disposition : libelle / icone / couleur remplaces, boutons masques retires, ordre de la disposition (les boutons
	// qu'elle ne connait pas encore suivent, dans leur ordre d'origine). Rend null sans disposition.
	function applyLayout(all) {
		if (!BTN.items || !BTN.items.length) { return null; }
		var conf = {}, order = {};
		BTN.items.forEach(function (it, n) { conf[it.k] = it; order[it.k] = n; });
		var kept = [];
		all.forEach(function (b, n) {
			var k = bkey(b), it = conf[k];
			b.__advtpOrd = (k in order) ? order[k] : 1000 + n;
			if (it && it.h) { b.parentNode && b.parentNode.removeChild(b); return; }
			if (it && (it.l || it.i)) {
				var lab = it.l || blabel(b), ic = it.i || bicon(b);
				b.innerHTML = (ic ? '<span class="' + esc(ic.indexOf('fa-') === 0 ? 'fa ' + ic : ic) + ' paddingrightonly"></span>' : '') + '<div class="trunc">' + esc(lab) + '</div>';
			}
			if (it && it.c) { b.style.setProperty('background-color', it.c, 'important'); b.style.setProperty('color', ink(it.c), 'important'); b.__advtpColored = true; }
			kept.push(b);
		});
		kept.sort(function (a, b) { return a.__advtpOrd - b.__advtpOrd; });
		return kept;
	}
	// Bouton ajoute : ouvrir une page (fenetre par-dessus la caisse, ou nouvel onglet) ou afficher un modele sur l'ecran
	// client (module takeposcustomerdisplay, window.tcdSetMode ; la fiche produit prend la ligne selectionnee du coeur).
	window.advtpBtnRun = function (id) {
		var c = (BTN.custom || []).filter(function (x) { return x.id === id; })[0];
		if (!c) { return; }
		var say = function (m) { if (window.advtpAlert) { window.advtpAlert(m); } else { window.alert(m); } };
		if (c.t === 'page') {
			if (c.w) { window.open(c.u, '_blank', 'noopener'); return; }
			if (jQuery.colorbox) { jQuery.colorbox({href: c.u, iframe: true, width: '92%', height: '92%', transition: 'none', title: c.l}); } else { window.open(c.u, '_blank', 'noopener'); }
			return;
		}
		if (typeof window.tcdSetMode !== 'function') { say(BTN.nodisplay); return; }
		if (c.m === 'product' && (typeof selectedline === 'undefined' || !selectedline)) { say(BTN.noproduct); return; }
		window.tcdSetMode(c.m);
	};

	/* --- Touche C : dire ce qu'elle fait --- */
	function ckey() {
		var c = document.querySelector('.div2 button.calcbutton.poscolorblue');
		if (!c || c.getAttribute('data-advtp-ckey')) { return; }
		c.setAttribute('data-advtp-ckey', '1');
		c.innerHTML = '<span class="advtp-ck">C</span><span class="advtp-cs">' + esc(T.ckey) + '</span>';
		c.title = T.ctitle;
		c.setAttribute('aria-label', 'C, ' + T.ckey);
	}

	/* --- Grille d'actions --- */
	function grid() {
		var host = document.querySelector('.div3');
		if (!host || host.getAttribute('data-advtp-grid')) { return; }
		var all = Array.prototype.filter.call(host.querySelectorAll('button.actionbutton'), function (b) { return /^action\d+$/.test(b.id); });
		if (!all.length) { return; }
		report(all);
		var laid = applyLayout(all.filter(function (b) { return fn(b) !== 'CloseBill'; }));
		if (laid) {
			var payl = all.filter(function (b) { return fn(b) === 'CloseBill'; })[0];
			all = payl ? laid.concat([payl]) : laid;
		}
		var rank = function (b) { var f = fn(b); return f === 'advtpCashMoves' || /advtpCashMoves/.test(b.getAttribute('onclick') || '') ? 1 : (f === 'CashReport' ? 2 : (f === 'CloseCashFence' ? 3 : 0)); };
		var cash = all.filter(function (b) { return rank(b) > 0; }).sort(function (a, b) { return rank(a) - rank(b); });
		var next = document.getElementById('actionnext'), prev = document.getElementById('actionprevious');

		if (!PAY && laid) {
			// Sans couleurs de marque, avec une disposition : son ordre, 11 boutons par page (+ Suivant), sans regroupement.
			var n1 = 0, total = all.length, first = host.querySelector('button.actionbutton');
			var anchor = document.createComment('advtp-grid');
			host.insertBefore(anchor, first);
			if (next && prev && total > 12) {
				all.slice(0, 11).forEach(function (b) { b.id = 'action' + (++n1); b.style.display = ''; host.insertBefore(b, anchor); });
				next.style.display = ''; host.insertBefore(next, anchor);
				all.slice(11).forEach(function (b) { b.id = 'action' + (++n1); b.style.display = 'none'; host.insertBefore(b, anchor); });
				prev.style.display = 'none'; host.insertBefore(prev, anchor);
				next.setAttribute('onclick', 'MoreActions(' + n1 + ')'); prev.setAttribute('onclick', 'MoreActions(' + n1 + ')');
			} else {
				all.forEach(function (b) { b.id = 'action' + (++n1); b.style.display = ''; host.insertBefore(b, anchor); });
				if (next) { next.parentNode.removeChild(next); } if (prev) { prev.parentNode.removeChild(prev); }
			}
			host.setAttribute('data-advtp-grid', '1');
			return;
		}
		if (!PAY) {
			// Sans couleurs de marque : regroupement des fonctions de caisse en deuxieme page, comme avant.
			if (!next || !prev || !cash.length) { return; }
			var sale0 = all.filter(function (b) { return rank(b) === 0; });
			var p1 = sale0.slice(0, 11), p2 = cash.concat(sale0.slice(11)), n0 = 0;
			p1.forEach(function (b) { b.id = 'action' + (++n0); b.style.display = ''; host.insertBefore(b, next); });
			p2.forEach(function (b) { b.id = 'action' + (++n0); b.style.display = 'none'; });
			var after0 = prev;
			p2.forEach(function (b) { after0.insertAdjacentElement('afterend', b); after0 = b; });
			next.style.display = ''; prev.style.display = 'none';
			host.setAttribute('data-advtp-grid', '1');
			return;
		}

		var payb = all.filter(function (b) { return fn(b) === 'CloseBill'; })[0];
		if (!payb) { return; }
		// Avec une disposition, son ordre est garde tel quel : pas de fonctions de caisse en deuxieme page.
		if (laid) { cash = []; }
		var sale = all.filter(function (b) { return (laid ? true : rank(b) === 0) && b !== payb; });
		// Supprimer la vente en haut a droite (3e case), loin d'Encaisser ; rouge doux au lieu du rouge plein.
		var del = sale.filter(function (b) { return fn(b) === 'DeleteSale' || /d9534f/i.test(b.getAttribute('style') || ''); })[0];
		if (del && laid && del.__advtpColored) {
			del = null;	// couleur choisie dans la disposition : gardee telle quelle
		} else if (del && laid) {
			del.classList.add('advtp-danger');
			del.style.removeProperty('background-color');
			del.style.removeProperty('color');
		} else if (del) {
			sale.splice(sale.indexOf(del), 1);
			sale.splice(Math.min(2, sale.length), 0, del);
			del.classList.add('advtp-danger');
			del.style.removeProperty('background-color');
			del.style.removeProperty('color');
		}
		var items = sale.concat(cash);
		var two = items.length > 10;
		// Une seule page et 9 boutons au plus : la derniere rangee est libre, Encaisser la prend en entier.
		var wide = !two && items.length <= 9;
		var page1 = two ? sale.slice(0, 9) : items;
		var page2 = two ? cash.concat(sale.slice(9)) : [];
		var gap = function () {
			var g = document.createElement('button');
			g.type = 'button'; g.className = 'actionbutton advtp-gap'; g.tabIndex = -1; g.disabled = true;
			g.setAttribute('aria-hidden', 'true');
			return g;
		};
		var fill = function (list, size) { list = list.slice(); while (list.length < size) { list.push(gap()); } return list; };
		page1 = fill(page1, (two || wide) ? 9 : 10);
		if (two) { page2 = fill(page2, 9); }
		// Tout est replace a l'endroit du premier bouton d'action : ce qui suit la grille dans .div3 ne bouge pas.
		var mark = document.createComment('advtp-grid');
		host.insertBefore(mark, host.querySelector('button.actionbutton'));
		var put = function (b) { host.insertBefore(b, mark); };
		var n = 0;
		var place = function (b, shown) { b.id = 'action' + (++n); b.style.display = shown ? '' : 'none'; put(b); };
		if (two && !next) {
			next = document.createElement('button'); next.type = 'button'; next.id = 'actionnext'; next.className = 'actionbutton';
			prev = document.createElement('button'); prev.type = 'button'; prev.id = 'actionprevious'; prev.className = 'actionbutton';
		}
		page1.forEach(function (b) { place(b, true); });
		if (two) {
			next.style.display = ''; put(next);
			page2.forEach(function (b) { place(b, false); });
			prev.style.display = 'none'; put(prev);
			next.setAttribute('onclick', 'MoreActions(' + n + ')');
			prev.setAttribute('onclick', 'MoreActions(' + n + ')');
			next.innerHTML = esc(T.next) + ' <span class="fa fa-angle-right"></span>';
			prev.innerHTML = '<span class="fa fa-angle-left"></span> ' + esc(T.prev);
			next.classList.add('advtp-nav'); prev.classList.add('advtp-nav');
		} else if (next) {
			next.parentNode.removeChild(next); prev.parentNode.removeChild(prev);
		}
		payb.id = 'advtpPay';
		payb.style.display = '';
		payb.classList.add('advtp-pay');
		payb.classList.toggle('advtp-pay-wide', wide);
		payb.innerHTML = '<span class="advtp-pay-l"><span class="far fa-money-bill-alt"></span> ' + esc(T.pay) + '</span><span class="advtp-pay-amt"></span>';
		put(payb);
		host.setAttribute('data-advtp-grid', '1');
		amount();
	}

	/* --- Reste du : lu dans l'en-tete des lignes, recopie sur Encaisser --- */
	function amount() {
		var el = document.querySelector('#advtpPay .advtp-pay-amt');
		if (!el) { return; }
		var th = document.querySelector('#poslines th.linecolht') || document.querySelector('#poslines .linecolht');
		var txt = th ? th.textContent.replace(/\s+/g, ' ').trim() : '';
		var m = txt.match(/(-?\d[\d\s  .]*,\d{2}\s*\S*)\s*$/) || txt.match(/(-?\d[\d\s  ,]*\.\d{2}\s*\S*)\s*$/);
		var v = m ? m[1].trim() : '';
		var zero = !v || /^-?0+([.,]0+)?\s*\D*$/.test(v.replace(/[\s  ]/g, ''));
		el.textContent = zero ? '' : v;
		document.getElementById('advtpPay').classList.toggle('advtp-pay-empty', zero);
	}

	/* --- Libelles des boutons d'action dans des cases trop basses (fenetre reduite, ecran a fort zoom) : l'icone passe a
	   cote du texte, puis la police reduit, jusqu'a ce que le texte tienne dans la case (sinon il deborde par le bas). --- */
	var FIT = ['advtp-fit1', 'advtp-fit2', 'advtp-fit3'];
	// Debordement VISIBLE : le texte sort du bouton (sa marge interne peut etre entamee, le contenu restant centre).
	function over(b) {
		var r = b.getBoundingClientRect(), g = document.createRange();
		g.selectNodeContents(b);
		var t = g.getBoundingClientRect();
		return t.height > 0 && (t.bottom - r.bottom > 0.5 || r.top - t.top > 0.5 || t.right - r.right > 0.5 || r.left - t.left > 0.5);
	}
	function fit() {
		Array.prototype.forEach.call(document.querySelectorAll('.div3 button.actionbutton:not(.advtp-pay), .div2 button'), function (b) {
			if (!b.offsetHeight) { return; }
			FIT.forEach(function (c) { b.classList.remove(c); });
			for (var i = 0; i < FIT.length && over(b); i++) { b.classList.add(FIT[i]); }
		});
	}
	var fitTimer = null;
	function fitSoon() { clearTimeout(fitTimer); fitTimer = setTimeout(fit, 120); }

	function boot() {
		ckey();
		try { grid(); } catch (e) {}
		// Grille rangee (ou rien a ranger) : elle devient visible (masquee au chargement par addHtmlHeader).
		var host3 = document.querySelector('.div3');
		if (host3) { host3.setAttribute('data-advtp-ready', '1'); }
		fit();
		if (!window.__advtpFit) {
			window.__advtpFit = 1;
			window.addEventListener('resize', fitSoon);
			// Deuxieme page des fonctions de caisse : ses boutons n'ont une taille qu'une fois affiches.
			jQuery(document).on('click', '.div3 button.actionbutton', fitSoon);
		}
		var pl = document.getElementById('poslines');
		if (pl && PAY && !pl.__advtpPayObs && window.MutationObserver) {
			pl.__advtpPayObs = new MutationObserver(function () { amount(); });
			pl.__advtpPayObs.observe(pl, {childList: true, subtree: true, characterData: true});
		}
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
