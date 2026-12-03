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
 * \file    js/orderdeposit.js.php
 * \ingroup advancedtakepos
 * \brief   Commande + acompte en caisse (option ADVANCEDTAKEPOS_ORDER_DEPOSIT), version A :
 *          - bouton « Commande + acompte » : client obligatoire, lignes sans stock cochees d'office, acompte propose ;
 *            les lignes cochees partent dans une commande, l'acompte est prepare (ajax/orderdeposit.php), puis la
 *            fenetre Reglement de TakePOS s'ouvre sur le total ticket + acompte (crochet completePayment du module) ;
 *          - panier (advtpOdRender, contexte window.advtpOdCtx pose a chaque rendu par le crochet d'en-tete) :
 *            pastille rouge sur les lignes que le stock de la caisse ne couvre pas, lignes de la commande grisees,
 *            ligne d'acompte sous le ticket ; une fois l'acompte regle, ligne d'information et impression du recu.
 *          L'acompte reste une facture AC... a part : dans le ticket, c'est une ligne AFFICHEE, pas une ligne facturee.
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

dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');

top_httphead('application/javascript');

if (!AdvtpOrderDeposit::enabled() || !AdvtpOrderDeposit::userCan($user)) {
	print '/* advancedtakepos: order + deposit disabled */';
	exit;
}

$langs->loadLangs(array('main', 'bills', 'orders'));
$langs->load('advancedtakepos@advancedtakepos');
$T = array();
foreach (array('AdvTakeposOdTitle', 'AdvTakeposOdCustomer', 'AdvTakeposOdCustomerDefault', 'AdvTakeposOdChooseCustomer', 'AdvTakeposOdLines',
	'AdvTakeposOdLinesHelp', 'AdvTakeposOdStock', 'AdvTakeposOdNotOrderable', 'AdvTakeposOdDeposit', 'AdvTakeposOdFree', 'AdvTakeposOdTakeAway',
	'AdvTakeposOdOrderTotal', 'AdvTakeposOdDepositNow', 'AdvTakeposOdPayNow', 'AdvTakeposOdRestPickup', 'AdvTakeposOdCreate', 'AdvTakeposOdNoLine',
	'AdvTakeposOdAmountBad', 'AdvTakeposOdWorking', 'AdvTakeposOdErrNotDraft', 'AdvTakeposOdReasoncredit', 'AdvTakeposOdReasonspecial',
	'AdvTakeposOdReasonvoucher', 'AdvTakeposOdReasonsav', 'AdvTakeposOdReasonpickup', 'AdvTakeposOdCancelOrder', 'AdvTakeposOdCancelOrderAsk', 'AdvTakeposOdDepositLine',
	'AdvTakeposOdChipOos', 'AdvTakeposOdLineOrdered', 'AdvTakeposOdLineOrderedDraft', 'AdvTakeposOdChipDeposit', 'AdvTakeposOdChipDepositDraft',
	'AdvTakeposOdLinePaid', 'AdvTakeposOdPrintDeposit', 'Cancel', 'AdvTakeposOdDocPaid', 'AdvTakeposOdDocUnpaid', 'AdvTakeposOdDocOrder',
	'AdvTakeposOdPrintOrder', 'AdvTakeposOdSendDocs', 'AdvTakeposSend', 'AdvTakeposOdPrintAll', 'AdvTakeposOdNoDeposit', 'AdvTakeposOdCreateNoDep',
	'AdvTakeposOdNoDepLine', 'AdvTakeposOdNoDepDone', 'AdvTakeposOdAmountBadNoDep', 'AdvTakeposOdErrPendingOrder', 'AdvTakeposOdCancelOrderNoDepAsk',
	'AdvTakeposPuClose') as $k) {
	// Marqueurs __1__.. : sans parametre, trans() remplace les %s par une chaine vide.
	$T[$k] = $langs->transnoentitiesnoconv($k, '__1__', '__2__', '__3__');
}
$C = array(
	'ep' => dol_buildpath('/advancedtakepos/ajax/orderdeposit.php', 1),
	'inv' => DOL_URL_ROOT.'/takepos/invoice.php',
	'receipt' => DOL_URL_ROOT.'/takepos/receipt.php',
	'send' => dol_buildpath('/advancedtakepos/ajax/sendchoice.php', 1),
	// Jeton CSRF : $_SESSION['newtoken'] est stable pour la session (voir js/sav.js.php) ; le point d'entree du module
	// est en NOTOKENRENEWAL.
	'token' => newToken(),
	'cur' => $langs->getCurrencySymbol($conf->currency),
);
$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
?>
(function () {
	if (window.__advtpOdLoaded) { return; }
	window.__advtpOdLoaded = 1;

	var $ = jQuery;
	var C = <?php echo json_encode($C, $flags); ?>;
	var T = <?php echo json_encode($T, $flags); ?>;
	var S = null;         // dernier etat recu (ajax/orderdeposit.php, action state)
	var F = null;         // fenetre Commande : { pick: {lineid: bool}, def: n, pct: n, custom: centimes|null, none: bool (sans acompte) }

	function esc(s) {
		return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	function tr(k) {
		var s = T[k] || k;
		for (var i = 1; i < arguments.length; i++) { s = s.split('__' + i + '__').join(String(arguments[i])); }
		return s;
	}
	function cents(v) { var n = parseFloat(v); return isNaN(n) ? 0 : Math.round(n * 100); }
	function dec(c) { return (c / 100).toFixed(2); }
	function money(c) { return (c / 100).toFixed(2).replace('.', ',') + ' ' + C.cur; }
	function num(v) { return String(Math.round(parseFloat(v || 0) * 1000) / 1000).replace('.', ','); }
	function parseMoney(s) {
		var n = parseFloat(String(s || '').replace(/\s/g, '').replace(',', '.'));
		return isFinite(n) ? Math.round(n * 100) : null;
	}
	function curPlace() { return (typeof place !== 'undefined' && place !== null && place !== '') ? String(place) : '0'; }
	function curInvoice() {
		var v = parseInt($('#invoiceid').val(), 10);
		if (!v && window.advtpOdCtx) { v = parseInt(window.advtpOdCtx.facid, 10); }
		return v || 0;
	}
	function toast(msg, warn) {
		var t = $('#advtpOdToast');
		if (!t.length) {
			$('body').append('<div id="advtpOdToast" role="status" style="display:none;position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:100100;color:#fff;padding:12px 18px;border-radius:8px;font-size:1.15em;max-width:90%;box-shadow:0 4px 16px rgba(0,0,0,.35);"></div>');
			t = $('#advtpOdToast');
		}
		t.text(msg).css('background', warn ? '#c75000' : '#2e7d32').stop(true, true).fadeIn(150);
		clearTimeout(toast.tm);
		toast.tm = setTimeout(function () { t.fadeOut(300); }, warn ? 7000 : 3500);
	}
	function errOf(d, x) { return (d && d.error) ? d.error : ('Error ' + (x ? x.status : '')); }

	if (!$('#advtpOdStyle').length) {
		$('head').append('<style id="advtpOdStyle">'
			+ '.advtpOdChip{display:inline-block;margin-left:6px;padding:1px 8px;border-radius:10px;font-size:.78em;font-weight:700;line-height:1.5;white-space:nowrap;vertical-align:middle;}'
			+ '.advtpOdChipKo{background:#fde9e1;color:#b93a12;}.advtpOdChipOk{background:#e1f3e9;color:#13774a;}.advtpOdChipInfo{background:#ebf1f7;color:#0a1f54;}'
			+ 'tr.advtpOdOrdered td{opacity:.5;}tr.advtpOdDep td{background:#e1f3e9 !important;color:#13774a;}'
			+ '.advtpOdDocsRefs{font-size:85%;}.advtpOdDocRef{white-space:nowrap;}.advtpOdDocRef:before{content:\"\\00a0\\00b7\\00a0\";}'
			+ 'tr.advtpOdRow td{padding-top:6px;padding-bottom:6px;}tr.advtpOdRow button{margin-left:8px;padding:3px 10px;border-radius:6px;border:1px solid #13774a;background:#fff;color:#13774a;cursor:pointer;font-size:.85em;}'
			+ '</style>');
	}

	// --- Etat de la vente affichee ---
	function getState(cb) {
		$.getJSON(C.ep, { action: 'state', place: curPlace(), invoiceid: curInvoice(), token: C.token }).done(function (d) {
			if (!d || !d.ok) { toast(errOf(d), true); return; }
			S = d;
			cb(d);
		}).fail(function (x) { toast(errOf(null, x), true); });
	}
	function post(action, data, cb) {
		$.ajax({ url: C.ep, type: 'POST', dataType: 'json', data: $.extend({ action: action, place: curPlace(), invoiceid: curInvoice(), token: C.token }, data || {}) })
			.done(function (d) { cb(d && d.ok ? null : errOf(d), d); })
			.fail(function (x) { cb(errOf(null, x), null); });
	}
	// Fenetre Reglement de TakePOS (le crochet completePayment du module y ajoute l'acompte).
	function openPay() {
		if (typeof CloseBill === 'function') { CloseBill(); }
	}

	// --- Fenetre commune ---
	function shell(id, wide) {
		$('#advtpOd').remove();
		$('body').append('<div id="advtpOd" class="advtp-overlay" style="display:flex"><div class="advtp-card" id="' + id + '" style="max-width:' + (wide ? 720 : 560) + 'px;width:94%;text-align:left;"></div></div>');
		return $('#' + id);
	}
	function close() { $('#advtpOd').remove(); F = null; }
	function sumRow(label, val, big) {
		return '<div style="display:flex;justify-content:space-between;gap:10px;' + (big ? 'font-size:1.3em;font-weight:700;' : '') + '"><span>' + esc(label) + '</span><span style="white-space:nowrap;font-variant-numeric:tabular-nums;">' + esc(val) + '</span></div>';
	}
	function badge(txt, ok) {
		return '<span style="display:inline-block;margin-left:6px;padding:1px 8px;border-radius:10px;color:#fff;font-size:.8em;background:' + (ok ? '#2e7d32' : '#c75000') + ';">' + esc(txt) + '</span>';
	}

	// =====================================================================================================
	// Fenetre « Commande + acompte »
	// =====================================================================================================
	window.advtpOrderDeposit = function () {
		getState(function (d) {
			// Acompte deja prepare sur cette vente et pas encore regle : il s'encaisse dans la fenetre Reglement.
			if (d.deposit && !d.deposit.paid) { openPay(); return; }
			if (d.ticket.status !== 0) { toast(T.AdvTakeposOdErrNotDraft, true); return; }
			// Commande sans acompte deja passee pendant cette vente : une seule commande par vente (l'annuler depuis le panier).
			if (d.order && d.order.nodeposit) { toast(T.AdvTakeposOdErrPendingOrder, true); return; }
			var def = parseInt(d.percent, 10) || 30;
			F = { pick: {}, def: def, pct: def, custom: null, none: false };
			(d.lines || []).forEach(function (l) { if (l.eligible && l.suggest) { F.pick[l.id] = true; } });
			renderCreate();
		});
	};
	function calcCreate() {
		var order = 0, total = 0;
		(S.lines || []).forEach(function (l) { var c = cents(l.total_ttc); total += c; if (F.pick[l.id]) { order += c; } });
		// Sans acompte (bouton, ou 0 saisi en montant libre) : la commande est validee tout de suite, rien a encaisser pour elle.
		var dep = F.none ? 0 : (F.custom !== null ? F.custom : Math.round(order * F.pct / 100));
		return { order: order, now: total - order, dep: dep, ok: order > 0 && dep >= 0 && dep <= order };
	}
	function renderCreate() {
		var box = shell('advtpOdCreate', true);
		var d = S, c = calcCreate();
		var h = '<h3 style="margin:0 0 10px;text-align:center;">' + esc(T.AdvTakeposOdTitle) + '</h3>';
		// Client : obligatoire, pas le client par defaut de la caisse.
		h += '<div style="margin-bottom:10px;"><div class="opacitymedium" style="font-size:.85em;">' + esc(T.AdvTakeposOdCustomer) + '</div>';
		if (d.customer.isdefault) {
			h += '<div style="padding:8px 10px;border-radius:6px;background:#fdeee6;color:#a33a0b;">' + esc(T.AdvTakeposOdCustomerDefault) + '</div>';
			h += '<div style="text-align:center;margin-top:10px;"><button type="button" class="advtp-num advtp-ok" id="advtpOdCust" style="padding:12px 16px;">' + esc(T.AdvTakeposOdChooseCustomer) + '</button>';
			h += '<button type="button" class="advtp-num" id="advtpOdClose" style="padding:12px 16px;">' + esc(T.Cancel) + '</button></div>';
			box.html(h);
			return;
		}
		h += '<div style="padding:8px 10px;border:1px solid #ddd;border-radius:6px;"><b>' + esc(d.customer.name) + '</b>' + (d.customer.phone ? ' · ' + esc(d.customer.phone) : '') + '</div></div>';
		// Lignes
		h += '<div class="opacitymedium" style="font-size:.85em;">' + esc(T.AdvTakeposOdLines) + '</div><div style="max-height:34vh;overflow:auto;">';
		(d.lines || []).forEach(function (l) {
			var st = '';
			if (l.stock !== null && l.stock !== undefined) { st = badge(tr('AdvTakeposOdStock', String(l.stock).replace('.', ',')), parseFloat(l.stock) >= parseFloat(l.qty)); }
			var why = l.eligible ? '' : '<div class="opacitymedium" style="font-size:.85em;">' + esc(T.AdvTakeposOdNotOrderable) + ' ' + esc(T['AdvTakeposOdReason' + l.reason] || '') + '</div>';
			h += '<label style="display:flex;align-items:center;gap:10px;padding:8px 6px;border-bottom:1px solid #eee;' + (l.eligible ? 'cursor:pointer;' : 'opacity:.55;') + '">';
			h += '<input type="checkbox" class="advtpOdPick" data-id="' + (parseInt(l.id, 10) || 0) + '"' + (F.pick[l.id] ? ' checked' : '') + (l.eligible ? '' : ' disabled') + ' style="width:22px;height:22px;flex:0 0 auto;">';
			h += '<span style="flex:1 1 auto;min-width:0;"><b>' + esc(l.label) + '</b>' + st + why + '</span>';
			h += '<span style="white-space:nowrap;">' + esc(String(l.qty).replace('.', ',')) + ' × </span><span style="white-space:nowrap;font-weight:600;">' + esc(money(cents(l.total_ttc))) + '</span></label>';
		});
		h += '</div><div class="opacitymedium" style="font-size:.8em;margin:4px 0 10px;">' + esc(T.AdvTakeposOdLinesHelp) + '</div>';
		// Acompte : le pourcentage du reglage, 50 et 100 %. Les boutons partent toujours du pourcentage du reglage (F.def),
		// jamais du choix en cours : sinon choisir 50 % faisait disparaitre le bouton 30 %.
		var pcts = [F.def, 50, 100].filter(function (v, i, a) { return v > 0 && v <= 100 && a.indexOf(v) === i; }).sort(function (a, b) { return a - b; });
		h += '<div class="opacitymedium" style="font-size:.85em;">' + esc(T.AdvTakeposOdDeposit) + '</div><div style="display:flex;flex-wrap:wrap;gap:6px;align-items:center;margin-bottom:10px;">';
		pcts.forEach(function (p) {
			var on = !F.none && F.custom === null && F.pct === p;
			h += '<button type="button" class="advtp-num advtpOdPct' + (on ? ' advtp-ok' : '') + '" data-pct="' + p + '" style="min-width:70px;margin:0;padding:10px 12px;">' + p + ' %</button>';
		});
		// Sans acompte : au choix du vendeur (bons clients, certains produits).
		h += '<button type="button" class="advtp-num advtpOdNone' + (F.none ? ' advtp-ok' : '') + '" style="margin:0;padding:10px 12px;">' + esc(T.AdvTakeposOdNoDeposit) + '</button>';
		h += '<input type="text" inputmode="decimal" id="advtpOdFree" placeholder="' + esc(T.AdvTakeposOdFree) + '" value="' + (F.custom !== null && F.custom >= 0 ? esc(dec(F.custom).replace('.', ',')) : '') + '" style="font-size:1.15em;padding:9px;width:150px;box-sizing:border-box;"></div>';
		// Recapitulatif
		h += '<div id="advtpOdSum" style="background:#f3f6f9;border-radius:8px;padding:10px;display:grid;gap:4px;">' + sumCreate(c) + '</div>';
		h += '<div id="advtpOdMsg" style="min-height:1.3em;margin-top:6px;color:#a33a0b;"></div>';
		h += '<div style="text-align:center;margin-top:6px;white-space:nowrap;"><button type="button" class="advtp-num advtp-ok" id="advtpOdGo" style="padding:14px 16px;"' + (c.ok ? '' : ' disabled') + '>' + esc(c.dep === 0 ? T.AdvTakeposOdCreateNoDep : T.AdvTakeposOdCreate) + '</button>';
		h += '<button type="button" class="advtp-num" id="advtpOdClose" style="padding:14px 16px;">' + esc(T.Cancel) + '</button></div>';
		box.html(h);
		$('#advtpOdMsg').text(c.order <= 0 ? T.AdvTakeposOdNoLine : (c.ok ? '' : T.AdvTakeposOdAmountBadNoDep));
	}
	function sumCreate(c) {
		return sumRow(T.AdvTakeposOdTakeAway, money(c.now)) + sumRow(T.AdvTakeposOdOrderTotal, money(c.order))
			+ sumRow(T.AdvTakeposOdDepositNow, c.dep === 0 ? T.AdvTakeposOdNoDeposit : money(c.dep))
			+ sumRow(T.AdvTakeposOdPayNow, money(c.now + Math.max(0, c.dep)), true) + sumRow(T.AdvTakeposOdRestPickup, money(Math.max(0, c.order - Math.max(0, c.dep))));
	}
	function refreshCreate() {
		var c = calcCreate();
		$('#advtpOdSum').html(sumCreate(c));
		$('#advtpOdGo').prop('disabled', !c.ok).text(c.dep === 0 ? T.AdvTakeposOdCreateNoDep : T.AdvTakeposOdCreate);
		$('#advtpOdMsg').text(c.order <= 0 ? T.AdvTakeposOdNoLine : (c.ok ? '' : T.AdvTakeposOdAmountBadNoDep));
	}
	$(document).on('change', '.advtpOdPick', function () { F.pick[$(this).attr('data-id')] = this.checked; refreshCreate(); });
	$(document).on('click', '.advtpOdPct', function () { F.pct = parseInt($(this).attr('data-pct'), 10); F.custom = null; F.none = false; renderCreate(); });
	$(document).on('click', '.advtpOdNone', function () { F.none = true; F.custom = null; renderCreate(); });
	$(document).on('input', '#advtpOdFree', function () {
		var v = $.trim(this.value);
		F.custom = v === '' ? null : parseMoney(v);
		if (F.custom === null && v !== '') { F.custom = -1; }
		F.none = false;
		$('.advtpOdPct, .advtpOdNone').removeClass('advtp-ok');
		if (F.custom === null) { $('.advtpOdPct[data-pct="' + F.pct + '"]').addClass('advtp-ok'); }
		refreshCreate();
	});
	$(document).on('click', '#advtpOdCust', function () { close(); if (typeof Customer === 'function') { Customer(); } });
	$(document).on('click', '#advtpOdClose', close);
	$(document).on('click', '#advtpOd', function (e) { if (e.target === this) { close(); } });
	$(document).on('click', '#advtpOdGo', function () {
		var c = calcCreate();
		if (!c.ok) { return; }
		var ids = Object.keys(F.pick).filter(function (k) { return F.pick[k]; });
		var inv = curInvoice();
		$(this).prop('disabled', true);
		$('#advtpOdMsg').css('color', '').text(T.AdvTakeposOdWorking);
		post('create', { lines: ids.join(','), amount: dec(c.dep) }, function (err, d) {
			if (err) { $('#advtpOdMsg').css('color', '#a33a0b').text(err); $('#advtpOdGo').prop('disabled', false); return; }
			close();
			if (d && d.nodeposit) {
				// Commande validee sans acompte : panier recharge (lignes grisees, ligne de la commande), bon de commande a imprimer.
				$('#poslines').load(C.inv + '?place=' + encodeURIComponent(curPlace()) + '&invoiceid=' + inv, function () { doneNoDep(d); });
				return;
			}
			// Panier recharge (lignes grisees, ligne d'acompte, reste du = ticket + acompte), puis fenetre Reglement.
			$('#poslines').load(C.inv + '?place=' + encodeURIComponent(curPlace()) + '&invoiceid=' + inv, function () { openPay(); });
		});
	});
	function doneNoDep(d) {
		var box = shell('advtpOdDone', false);
		var h = '<div style="font-size:1.15em;text-align:center;margin:6px 0 16px;">' + esc(tr('AdvTakeposOdNoDepDone', d.order || '')) + '</div>';
		h += '<div style="text-align:center;white-space:nowrap;"><button type="button" class="advtp-num advtp-ok" id="advtpOdDonePrint" data-id="' + (parseInt(d.orderid, 10) || 0) + '" style="padding:12px 16px;">' + esc(T.AdvTakeposOdPrintOrder) + '</button>';
		h += '<button type="button" class="advtp-num" id="advtpOdClose" style="padding:12px 16px;">' + esc(T.AdvTakeposPuClose) + '</button></div>';
		box.html(h);
	}
	$(document).on('click', '#advtpOdDonePrint', function () {
		var id = parseInt($(this).attr('data-id'), 10);
		close();
		if (id > 0) { printOrder(id); }
	});

	// =====================================================================================================
	// Panier : pastilles, lignes de la commande, ligne d'acompte (version A : ligne AFFICHEE, l'acompte est la facture
	// AC... a part ; son montant compte dans le « Total TTC restant du » et dans la fenetre Reglement).
	// =====================================================================================================
	window.advtpOdRender = function () {
		var x = window.advtpOdCtx || {}, tb = $('#tablelines');
		$('#tablelines tr.advtpOdRow').remove();
		$('#tablelines .advtpOdChip').remove();
		$('#tablelines .advtpOdDocs').remove();
		if (!tb.length) { return; }
		// Lignes que le stock de l'entrepot de la caisse ne couvre pas (brouillon seulement).
		$.each(x.oos || {}, function (id, st) {
			var td = $('#tablelines tr.posinvoiceline').filter(function () { return this.id === String(id); }).children('td').first();
			if (td.length) { td.append('<span class="advtpOdChip advtpOdChipKo">' + esc(tr('AdvTakeposOdChipOos', num(st))) + '</span>'); }
		});
		// Vente validee : acompte et commande lies, en haut de la vente a cote du ticket, avec leurs impressions et l'envoi
		// de l'ensemble des documents (fenetre Envoyer du module).
		var dc = x.docs;
		if (dc && (dc.dep || dc.order)) {
			var head = $('#tablelines td').filter(function () { return $(this).find('#buttonprint, #buttonsend, .amountremaintopay').length > 0; }).first();
			if (!head.length) { head = $('#tablelines tr').first().children('td').first(); }
			// Sur la ligne de la vente (lien getNomUrl + etat), a la suite : l'acompte, la commande, et le ticket quand la vente
			// affichee est l'acompte lui-meme (rouvert depuis l'historique).
			var refs = '';
			['ticket', 'dep', 'order'].forEach(function (k) {
				var o = dc[k];
				if (!o || !o.link || (k !== 'order' && parseInt(o.id, 10) === parseInt(x.facid, 10))) { return; }
				refs += '<span class="advtpOdDocRef">' + o.link + (o.statusHtml ? ' - ' + o.statusHtml : '') + '</span>';
			});
			var refspan = head.children('span').first();
			if (refs && refspan.length) { refspan.append('<span class="advtpOdDocs advtpOdDocsRefs">' + refs + '</span>'); }
			// Boutons a la suite de ceux du ticket.
			var bt = '';
			if (dc.dep) {
				bt += ' <button type="button" class="advtpOdDocBtn" data-act="dep" data-id="' + (parseInt(dc.dep.id, 10) || 0) + '">' + esc(T.AdvTakeposOdPrintDeposit) + '</button>';
			}
			if (dc.order) {
				bt += ' <button type="button" class="advtpOdDocBtn" data-act="order" data-id="' + (parseInt(dc.order.id, 10) || 0) + '">' + esc(T.AdvTakeposOdPrintOrder) + '</button>';
			}
			bt += ' <button type="button" class="advtpOdDocBtn" data-act="send" data-id="' + (parseInt(x.facid, 10) || 0) + '">' + esc(T.AdvTakeposOdSendDocs) + '</button>';
			// Tout imprimer : ticket, recu d'acompte, bon de commande. En impression directe (takeposdirectprint), envois a la suite ;
			// par le navigateur, une fenetre d'impression apres l'autre (la suivante s'ouvre quand la precedente est fermee).
			var tk = dc.ticket ? parseInt(dc.ticket.id, 10) : (x.isdep ? 0 : parseInt(x.facid, 10));
			bt += ' <button type="button" class="advtpOdDocBtn" data-act="all" data-tk="' + (tk || 0) + '" data-dep="' + (dc.dep ? (parseInt(dc.dep.id, 10) || 0) : 0)
				+ '" data-order="' + (dc.order ? (parseInt(dc.order.id, 10) || 0) : 0) + '" data-id="1">' + esc(T.AdvTakeposOdPrintAll) + '</button>';
			if (head.length) { head.append('<span class="advtpOdDocs advtpOdDocsBtns">' + bt + '</span>'); }
			// Infobulles des liens ajoutes (le coeur ne les initialise qu'au chargement du panier).
			try {
				if (typeof window.initTooltips === 'function') { window.initTooltips(head); }
				if (typeof window.initAjaxTooltips === 'function') { window.initAjaxTooltips(head); }
			} catch (e) {}
			// Acompte rouvert (historique) : pas de clone (il creerait un nouvel acompte en caisse) ni d'avoir depuis la caisse
			// (regle : l'acompte reste un credit du client, rembourse par avoir sur decision du responsable, en back-office).
			if (x.isdep) {
				$('#tablelines #buttonclone').hide();
				$('#tablelines button').filter(function () { return /ModalCreditNote/.test(this.getAttribute('onclick') || ''); }).hide();
			}
		}
		var d = x.dep;
		if (!d && !x.ord) { return; }
		var ncol = 2;
		tb.find('tr').each(function () {
			var n = 0;
			$(this).children('td,th').each(function () { if (this.style.display !== 'none') { n += parseInt(this.getAttribute('colspan') || '1', 10) || 1; } });
			if (n > ncol) { ncol = n; }
		});
		var row = function (cls, label, amt) {
			return '<tr class="advtpOdRow ' + cls + '"><td colspan="' + (ncol - 1) + '" class="left">' + label + '</td><td class="right nowraponall">' + amt + '</td></tr>';
		};
		if (!d) {
			// Commande sans acompte passee pendant la vente : lignes grisees et ligne de la commande (rien a encaisser pour elle).
			var w = x.ord, wr = '';
			(w.lines || []).forEach(function (l) {
				wr += row('advtpOdOrdered', esc(num(l.qty)) + ' × ' + esc(l.label) + '<span class="advtpOdChip advtpOdChipInfo">' + esc(tr('AdvTakeposOdLineOrdered', w.ref)) + '</span>', esc(money(cents(l.total))));
			});
			wr += row('advtpOdDep advtpOdNoDep', ICON_ORD + '<b>' + esc(tr('AdvTakeposOdNoDepLine', w.ref)) + '</b>'
				+ '<button type="button" class="advtpOdDocBtn" data-act="order" data-id="' + (parseInt(w.id, 10) || 0) + '">' + esc(T.AdvTakeposOdPrintOrder) + '</button>'
				+ (w.cancellable ? '<button type="button" class="advtpOdCancel">' + esc(T.AdvTakeposOdCancelOrder) + '</button>' : ''), '');
			tb.append(wr);
			return;
		}
		var o = d.order, rows = '';
		var lab = $.trim(tr('AdvTakeposOdDepositLine', d.pct, o && o.ref ? o.ref : ''));
		if (!d.paid) {
			if (o) {
				(o.lines || []).forEach(function (l) {
					rows += row('advtpOdOrdered', esc(num(l.qty)) + ' × ' + esc(l.label) + '<span class="advtpOdChip advtpOdChipInfo">' + esc(o.ref ? tr('AdvTakeposOdLineOrdered', o.ref) : T.AdvTakeposOdLineOrderedDraft) + '</span>', esc(money(cents(l.total))));
				});
			}
			var chip = d.ref ? tr('AdvTakeposOdChipDeposit', d.ref) : T.AdvTakeposOdChipDepositDraft;
			var cancel = d.cancellable ? '<button type="button" class="advtpOdCancel">' + esc(T.AdvTakeposOdCancelOrder) + '</button>' : '';
			rows += row('advtpOdDep', ICON_DEP + '<b>' + esc(lab) + '</b><span class="advtpOdChip advtpOdChipOk">' + esc(chip) + '</span>' + cancel, '<b>' + esc(money(cents(d.total))) + '</b>');
		} else {
			rows += row('advtpOdDep advtpOdDepPaid', ICON_DEP + '<b>' + esc(tr('AdvTakeposOdLinePaid', d.ref)) + '</b><span class="advtpOdChip advtpOdChipOk">' + esc(lab) + '</span>'
				+ '<button type="button" class="advtpOdPrintDep" data-id="' + (parseInt(d.id, 10) || 0) + '">' + esc(T.AdvTakeposOdPrintDeposit) + '</button>', esc(money(cents(d.total))));
		}
		tb.append(rows);
	};
	// Picto devant la ligne d'acompte, a la place du picto produit des lignes du panier (structure les lignes).
	var ICON_DEP = '<span class="fas fa-file-invoice-dollar paddingrightonly" style="color:#13774a;" aria-hidden="true"></span>';
	var ICON_ORD = '<span class="fas fa-clipboard-list paddingrightonly" style="color:#13774a;" aria-hidden="true"></span>';
	// Impressions et envoi des documents de la vente (ligne du haut).
	function directPrint() {
		try {
			var c = (window.TPDP && typeof window.TPDP.config === 'function') ? window.TPDP.config() : null;
			return !!(c && c.mode && c.mode !== 'print');
		} catch (e) { return false; }
	}
	// Impression navigateur d'une page dans un cadre cache ; la promesse se resout quand la fenetre d'impression est fermee
	// (afterprint, sinon 2 min) : la page suivante de « Tout imprimer » ne s'ouvre qu'apres.
	function printPage(url) {
		return new Promise(function (resolve) {
			var f = document.createElement('iframe'), finished = false;
			f.setAttribute('aria-hidden', 'true');
			f.tabIndex = -1;
			f.style.cssText = 'position:fixed;left:-20000px;top:0;border:0;pointer-events:none;width:420px;height:300px;';
			function finish() {
				if (finished) { return; }
				finished = true;
				setTimeout(function () { if (f.parentNode) { f.parentNode.removeChild(f); } }, 1000);
				resolve();
			}
			f.onload = function () {
				var w = f.contentWindow;
				try { w.addEventListener('afterprint', function () { setTimeout(finish, 300); }); } catch (e) {}
				// Laisse le temps aux images (logo) de s'afficher.
				setTimeout(function () {
					try { w.focus(); w.print(); } catch (e) { finish(); return; }
					setTimeout(finish, 120000);
				}, 700);
			};
			f.src = url;
			document.body.appendChild(f);
		});
	}
	function printOrder(id) {
		var url = C.ep + '?doc=orderticket&id=' + id;
		var fb = function () { $.colorbox({ href: url + '&autoprint=1', width: '40%', height: '90%', transition: 'none', iframe: true, title: T.AdvTakeposOdPrintOrder }); };
		if (window.TPDP && typeof window.TPDP.printUrl === 'function') { window.TPDP.printUrl(url, fb); } else { fb(); }
	}
	$(document).on('click', '.advtpOdDocBtn', function (e) {
		e.stopPropagation();
		var id = parseInt($(this).attr('data-id'), 10), act = $(this).attr('data-act');
		if (!(id > 0)) { return; }
		if (act === 'dep' && typeof PrintByBrowser === 'function') { PrintByBrowser(id); }
		if (act === 'order') { printOrder(id); }
		if (act === 'send') { $.colorbox({ href: C.send + '?facid=' + id, width: '70%', height: '70%', transition: 'none', iframe: true, title: T.AdvTakeposSend }); }
		if (act === 'all') {
			var jobs = [], tk = parseInt($(this).attr('data-tk'), 10), dp = parseInt($(this).attr('data-dep'), 10), od = parseInt($(this).attr('data-order'), 10);
			if (directPrint()) {
				// Impression directe : chaque envoi a l'imprimante de la caisse est asynchrone, 4 s entre deux envois.
				if (tk > 0 && typeof PrintByBrowser === 'function') { jobs.push(function () { PrintByBrowser(tk); }); }
				if (dp > 0 && typeof PrintByBrowser === 'function') { jobs.push(function () { PrintByBrowser(dp); }); }
				if (od > 0) { jobs.push(function () { printOrder(od); }); }
				jobs.forEach(function (j, i) { setTimeout(j, i * 4000); });
				return;
			}
			// Par le navigateur : les pages a imprimer, une par une (ticket et recu d'acompte = ticket TakePOS standard, sans
			// ouverture automatique ; bon de commande = page du module).
			if (tk > 0) { jobs.push(C.receipt + '?facid=' + tk + '&forcenoautoopen=1'); }
			if (dp > 0) { jobs.push(C.receipt + '?facid=' + dp + '&forcenoautoopen=1'); }
			if (od > 0) { jobs.push(C.ep + '?doc=orderticket&id=' + od); }
			var btn = $(this).prop('disabled', true);
			jobs.reduce(function (p, url) { return p.then(function () { return printPage(url); }); }, Promise.resolve())
				.then(function () { btn.prop('disabled', false); });
		}
	});
	$(document).on('click', '.advtpOdPrintDep', function (e) {
		e.stopPropagation();
		var id = parseInt($(this).attr('data-id'), 10);
		if (id > 0 && typeof PrintByBrowser === 'function') { PrintByBrowser(id); }
	});
	$(document).on('click', '.advtpOdCancel', function (e) {
		e.stopPropagation();
		var go = function () {
			post('cancel', {}, function (err) {
				if (err) { toast(err, true); return; }
				if (typeof Refresh === 'function') { Refresh(); }
			});
		};
		// Fenetre de confirmation du module (js/editpopup.js.php) ; sans elle, confirmation du navigateur.
		var ask = (window.advtpOdCtx && window.advtpOdCtx.ord && !window.advtpOdCtx.dep) ? T.AdvTakeposOdCancelOrderNoDepAsk : T.AdvTakeposOdCancelOrderAsk;
		if (typeof window.advtpConfirm === 'function') { window.advtpConfirm(ask, go); } else if (window.confirm(ask)) { go(); }
	});
	window.advtpOdRender();
})();
