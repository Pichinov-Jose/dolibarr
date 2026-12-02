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
 * \file    js/gvscan.js.php
 * \ingroup advancedtakepos
 * \brief   Bon d'achat scanne dans l'ecran de vente (ADVANCEDTAKEPOS_GIFTVOUCHER) : au lieu de partir dans la recherche
 *          d'articles, le bon est reconnu (ajax/giftvoucher.php action=identify) et une fenetre le montre (montant,
 *          validite, etat) avec « Encaisser avec ce bon », qui ouvre le Reglement le bon deja saisi.
 *          - Codes au format des bons (prefixe du masque GIFTVOUCHER_CODE_MASK, « BA… ») : reconnus toujours.
 *          - Codes de 1 a 4 chiffres (bons repris de Kezia) : seulement quand ils arrivent a la vitesse d'un lecteur, pour
 *            ne pas detourner une recherche tapee a la main.
 *          - Code inconnu comme bon : la recherche d'articles part normalement.
 *          Points d'entree : Entree dans le champ de recherche, et window.advtpGvScan(code, isScan) pour la capture de la
 *          douchette hors champ (js/scanwedge.js.php).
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

dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
$langs->loadLangs(array('main', 'advancedtakepos@advancedtakepos'));
// Prefixe des codes de bons : lettres du masque avant la premiere accolade (BA{yy}{mm}-{0000} -> BA).
$prefix = '';
if (preg_match('/^([A-Za-z]{1,6})/', getDolGlobalString('GIFTVOUCHER_CODE_MASK'), $m)) {
	$prefix = strtoupper($m[1]);
}
$cfg = array(
	'product' => getDolGlobalInt('GIFTVOUCHER_PRODUCT_ID'),
	'group' => getDolGlobalString('TAKEPOS_GROUP_SAME_PRODUCT') ? 1 : 0,
	'upline' => dol_buildpath('/advancedtakepos/ajax/updatepriceline.php', 1),
	'print' => dol_buildpath('/giftvoucher/giftvoucher_print.php', 1),
	'url' => dol_buildpath('/advancedtakepos/ajax/giftvoucher.php', 1),
	'token' => newToken(),
	'prefix' => $prefix,
	'cur' => $langs->getCurrencySymbol($conf->currency),
	'T' => array(
		'title' => $langs->transnoentitiesnoconv('AdvTakeposGvTitle'),
		'pay' => $langs->transnoentitiesnoconv('AdvTakeposGvScanPay'),
		'payForce' => $langs->transnoentitiesnoconv('AdvTakeposGvForce'),
		'close' => $langs->transnoentitiesnoconv('AdvTakeposGvClose'),
		'valid' => $langs->transnoentitiesnoconv('AdvTakeposGvValid'),
		'apply' => $langs->transnoentitiesnoconv('AdvTakeposGvApply'),
		'nosale' => $langs->transnoentitiesnoconv('AdvTakeposGvScanNoSale'),
		'search' => $langs->transnoentitiesnoconv('AdvTakeposGvScanSearch'),
		'menu' => $langs->transnoentitiesnoconv('AdvTakeposGvBtn'),
		'sell' => $langs->transnoentitiesnoconv('AdvTakeposGvSell'),
		'sellHint' => $langs->transnoentitiesnoconv('AdvTakeposGvSellHint'),
		'view' => $langs->transnoentitiesnoconv('AdvTakeposGvView'),
		'viewHint' => $langs->transnoentitiesnoconv('AdvTakeposGvViewHint'),
		'amount' => $langs->transnoentitiesnoconv('AdvTakeposGvAmount'),
		'other' => $langs->transnoentitiesnoconv('AdvTakeposGvOtherAmount'),
		'code' => $langs->transnoentitiesnoconv('AdvTakeposGvHint'),
		'unknown' => $langs->transnoentitiesnoconv('AdvTakeposGvUnknown'),
		'print' => $langs->transnoentitiesnoconv('AdvTakeposGvPrint'),
		'ok' => $langs->transnoentitiesnoconv('OK'),
		'emission' => $langs->transnoentitiesnoconv('AdvTakeposGvEmission'),
		'validUntil' => $langs->transnoentitiesnoconv('AdvTakeposGvValidUntil'),
		'orig' => $langs->transnoentitiesnoconv('AdvTakeposGvOrigValue'),
		'holder' => $langs->transnoentitiesnoconv('AdvTakeposGvHolder'),
	),
);
top_httphead('application/javascript');
?>
(function () {
	if (window.__advtpGvScan) { return; }
	window.__advtpGvScan = 1;
	var C = <?php echo json_encode($cfg, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
	var GAP = 50;
	var hold = null;	// code en cours d'identification : la recherche d'articles est retenue pendant ce temps

	function money(v) { return (Math.round(v * 100) / 100).toFixed(2).replace('.', ',') + (C.cur ? '\u00a0' + C.cur : ''); }
	function say(m) { if (window.advtpAlert) { window.advtpAlert(m); } else { window.alert(m); } }
	// Le code a-t-il l'allure d'un bon ? Prefixe du masque : toujours ; 1 a 4 chiffres : seulement au lecteur.
	function looksLike(code, isScan) {
		code = String(code || '').trim();
		if (C.prefix && code.toUpperCase().indexOf(C.prefix) === 0 && /^[A-Za-z]{1,6}[0-9-]{4,14}$/.test(code)) { return true; }
		return !!isScan && /^[0-9]{1,4}$/.test(code);
	}
	function searchProducts(code) {
		var s = document.getElementById('search');
		if (!s) { return; }
		s.value = code;
		hold = null;
		window.advtpEnterSearch = 1;
		if (typeof window.Search2 === 'function') { window.Search2('', null); }
	}
	function printVoucher(id) {
		var u = C.print + '?id=' + parseInt(id, 10);
		var fb = function () { jQuery.colorbox({href: u, width: '420px', height: '90%', transition: 'none', iframe: true}); };
		if (window.TPDP && typeof window.TPDP.printUrl === 'function') { window.TPDP.printUrl(u, fb); } else { fb(); }
	}
	function show(r) {
		var facid = parseInt(jQuery('#invoiceid').val() || '0', 10);
		var canPay = r.usable && facid > 0 && r.remain > 0.004;
		// Le bon en fiche, comme la page de scan du module (choix de Jose) : type, montant en gros, pastille d'etat, dates ;
		// ce qui empeche d'encaisser, lisible en dessous.
		var tone = r.state === 'valid' ? 'ok' : (r.state === 'used' ? 'used' : (r.state === 'expired' ? 'warn' : 'ko'));
		var info = [
			{cls: 'frame', tone: r.state === 'valid' ? 'ok' : 'off'},
			{cls: 'head', icon: 'fa-gift', text: r.ref + (r.type_label ? ' \u2014 ' + r.type_label : '')},
			// Solde du bon (GiftVoucher 1.2.0) ; un bon epuise garde l'affichage de sa valeur.
			{cls: 'big', text: money(r.state !== 'used' && typeof r.balance === 'number' ? r.balance : r.amount)},
			{cls: 'badge', tone: tone, text: r.status_label || r.state}
		];
		if (r.partial) { info.push({cls: 'kv', label: C.T.orig, text: money(r.amount)}); }
		if (r.holder_name) { info.push({cls: 'kv', label: C.T.holder, text: r.holder_name}); }
		if (r.emission) { info.push({cls: 'kv', label: C.T.emission, text: r.emission}); }
		if (r.validity) { info.push({cls: 'kv', label: C.T.validUntil, text: r.validity}); }
		if (r.message && r.state !== 'expired') { info.push({text: r.message, cls: 'warn'}); }
		if (r.other_holder && r.holder_msg) { info.push({text: r.holder_msg, cls: 'warn'}); }
		if (canPay) { info.push({text: C.T.apply + ' : ' + money(r.apply), cls: 'line'}); } else if (r.usable) { info.push({text: C.T.nosale, cls: 'warn'}); }
		var items = [{key: 'pay', label: (r.state === 'expired' ? C.T.payForce : C.T.pay), icon: 'fa-gift', disabled: !canPay}];
		if (r.printable && r.id) { items.push({key: 'print', label: C.T.print, icon: 'fa-print'}); }
		var after = function (k) {
			if (k === 'print') { printVoucher(r.id); return; }
			if (k !== 'pay') { return; }
			// Le Reglement (pay.php, iframe) lit ce code a son ouverture et ouvre la fenetre du bon, code deja saisi.
			window.advtpGvPending = r.ref;
			if (typeof window.CloseBill === 'function') { window.CloseBill(); }
		};
		if (typeof window.advtpChoose === 'function') {
			window.advtpChoose(C.T.title, items, after, info);
		} else {
			say(C.T.title + ' ' + r.ref + ' : ' + money(typeof r.balance === 'number' ? r.balance : r.amount) + '\n' + info.slice(1).map(function (l) { return l.text; }).join('\n'));
		}
	}
	// --- Bouton « Bon d'achat » : vendre un bon (montant au pave, ligne du produit bon d'achat) ou consulter un bon
	//     (scan ou numero : montant, validite, etat, Encaisser avec ce bon, Imprimer). ---
	function gvRows() {
		var out = [];
		jQuery('#poslines tr.posinvoiceline').each(function () {
			var c = this.querySelector('td.advtpppc');
			if (c && parseInt(c.getAttribute('data-advtp-product') || '0', 10) === C.product) {
				out.push({id: this.id, unit: parseFloat(c.getAttribute('data-advtp-unit') || '0')});
			}
		});
		return out;
	}
	function freshToken() { var m = (jQuery('#poslines').html() || '').match(/token=([a-f0-9]{32,})/); return m ? m[1] : C.token; }
	function sell(v) {
		var amount = Math.round(parseFloat(String(v).replace(',', '.')) * 100) / 100;
		if (!(amount > 0) || !C.product || typeof place === 'undefined') { return; }
		var rows = gvRows();
		var same = rows.filter(function (r) { return Math.abs(r.unit - amount) < 0.005; })[0];
		// Regroupement des articles identiques (TAKEPOS_GROUP_SAME_PRODUCT) : un bon d'un autre montant serait ajoute a la
		// ligne existante, a son prix. Un bon par montant et par ticket.
		if (C.group && rows.length && !same) { say(C.T.other); return; }
		var before = rows.map(function (r) { return r.id; });
		jQuery('#poslines').load('invoice.php?action=addline&token=' + freshToken() + '&place=' + encodeURIComponent(place) + '&idproduct=' + C.product, function () {
			if (C.group && same) { return; }	// meme montant : la quantite de la ligne existante augmente
			var nw = gvRows().filter(function (r) { return before.indexOf(r.id) < 0; })[0];
			if (!nw || Math.abs(nw.unit - amount) < 0.005) { return; }
			jQuery.getJSON(C.upline, {token: freshToken(), place: place, idline: nw.id, number: amount, remise: 0}, function (d) {
				if (d && d.ok) { if (typeof window.Refresh === 'function') { window.Refresh(); } } else { say((d && d.error) ? d.error : 'Error'); }
			});
		});
	}
	function codePrompt(title, cb) {
		if (!document.getElementById('advtpGvAsk')) {
			jQuery('body').append('<div id="advtpGvAsk" class="advtp-overlay"><div class="advtp-card" style="box-sizing:border-box;width:min(480px,94vw);max-width:94vw;"><h3 id="advtpGvAskT" style="margin-top:0;"></h3>'
				+ '<input type="text" id="advtpGvAskIn" autocomplete="off" style="font-size:1.4em;padding:10px;width:100%;box-sizing:border-box;text-align:center;">'
				+ '<div style="margin-top:12px;white-space:nowrap;"><button type="button" id="advtpGvAskOk" class="advtp-num advtp-ok"></button><button type="button" id="advtpGvAskNo" class="advtp-num"></button></div></div></div>');
		}
		var box = jQuery('#advtpGvAsk'), inp = jQuery('#advtpGvAskIn');
		var done = function (val) { box.hide(); inp.off('keydown.advtp'); if (val !== null && jQuery.trim(val) !== '') { cb(jQuery.trim(val)); } };
		jQuery('#advtpGvAskT').text(title);
		jQuery('#advtpGvAskOk').text(C.T.ok).off('click').on('click', function () { done(inp.val()); });
		jQuery('#advtpGvAskNo').text(C.T.close).off('click').on('click', function () { done(null); });
		inp.val('').off('keydown.advtp').on('keydown.advtp', function (e) {
			if (e.key === 'Enter') { e.preventDefault(); done(inp.val()); } else if (e.key === 'Escape') { e.preventDefault(); done(null); }
		});
		box.css('display', 'flex');
		setTimeout(function () { inp.trigger('focus'); }, 0);
	}
	function view(code) {
		jQuery.getJSON(C.url, {action: 'identify', token: C.token, code: code, facid: parseInt(jQuery('#invoiceid').val() || '0', 10)})
			.done(function (r) { if (r && r.ok && r.found) { show(r); } else { say(C.T.unknown.replace('%s', code)); } })
			.fail(function () { say('Error'); });
	}
	window.advtpGvMenu = function () {
		var items = [
			{key: 'sell', label: C.T.sell, icon: 'fa-plus', hint: C.T.sellHint, disabled: !C.product},
			{key: 'view', label: C.T.view, icon: 'fa-search', hint: C.T.viewHint}
		];
		var go = function (k) {
			if (k === 'sell') {
				if (typeof window.advtpEditBulk === 'function') { window.advtpEditBulk('p', C.T.amount, sell); } else { codePrompt(C.T.amount, sell); }
			} else if (k === 'view') {
				codePrompt(C.T.code, view);
			}
		};
		if (typeof window.advtpChoose === 'function') { window.advtpChoose(C.T.menu, items, go); } else { codePrompt(C.T.code, view); }
	};

	// Reconnaissance : rend true si le code est pris en charge (bon, ou verification en cours).
	window.advtpGvScan = function (code, isScan) {
		code = String(code || '').trim();
		if (!looksLike(code, isScan)) { return false; }
		hold = code;
		var s = document.getElementById('search');
		if (s) { s.value = ''; }
		jQuery.getJSON(C.url, {action: 'identify', token: C.token, code: code, facid: parseInt(jQuery('#invoiceid').val() || '0', 10)})
			.done(function (r) {
				if (r && r.ok && r.found) { hold = null; show(r); } else { searchProducts(code); }
			})
			.fail(function () { searchProducts(code); });
		return true;
	};

	// Recherche d'articles retenue pendant l'identification (la touche Entree relachee la relancerait).
	if (typeof window.Search2 === 'function' && !window.Search2.__advtpGv) {
		var o = window.Search2;
		window.Search2 = function () { if (hold !== null) { return; } return o.apply(this, arguments); };
		window.Search2.__advtpGv = 1;
	}

	// Entree dans le champ de recherche : la vitesse de frappe dit si c'est un scan.
	var burst = '', last = 0, fast = true;
	document.addEventListener('keydown', function (e) {
		if (!e.target || e.target.id !== 'search') { return; }
		var now = Date.now();
		if (e.key === 'Enter') {
			var code = e.target.value;
			var isScan = fast && burst !== '' && burst === code && (now - last) <= GAP * 3;
			burst = ''; fast = true;
			if (looksLike(code, isScan)) {
				e.preventDefault(); e.stopImmediatePropagation();
				if (typeof search2_timer !== 'undefined' && search2_timer) { clearTimeout(search2_timer); }
				window.advtpGvScan(code, isScan);
			}
			return;
		}
		if (!e.key || e.key.length !== 1) { return; }
		if (now - last > GAP) { burst = ''; fast = true; }
		if (burst !== '' && now - last > GAP) { fast = false; }
		burst += e.key;
		last = now;
	}, true);
})();
