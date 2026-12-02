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
 * \file    js/pickup.js.php
 * \ingroup advancedtakepos
 * \brief   Retrait commande en caisse (phase 3 de Commande + acompte, option ADVANCEDTAKEPOS_ORDER_DEPOSIT) :
 *          - bouton « Retrait commande » : colis prets par la logistique (expedition « Retrait en magasin » en brouillon)
 *            du client de la vente, ou de tous les clients si la vente est au client par defaut (recherche) ;
 *            commande du magasin : « Mettre dans le ticket » (articles au prix de la commande, acompte deduit, reste a
 *            encaisser dans la fenetre Reglement de TakePOS) ; commande du site payee en ligne : « Remis au client » ;
 *          - panier (advtpPuRender, contexte window.advtpPuCtx pose a chaque rendu par le crochet d'en-tete) : ligne du
 *            colis a remettre avec « Retirer du ticket », pastilles des articles retires et des acomptes deduits.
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

dol_include_once('/advancedtakepos/lib/advancedtakepos_pickup.lib.php');

top_httphead('application/javascript');

if (!AdvtpPickup::enabled() || !AdvtpPickup::userCan($user)) {
	print '/* advancedtakepos: pickup disabled */';
	exit;
}

$langs->loadLangs(array('main', 'bills', 'orders', 'sendings'));
$langs->load('advancedtakepos@advancedtakepos');
$T = array();
foreach (array('AdvTakeposPuTitle', 'AdvTakeposPuSearch', 'AdvTakeposPuForCustomer', 'AdvTakeposPuAllCustomers', 'AdvTakeposPuNone', 'AdvTakeposPuWeb',
	'AdvTakeposPuShop', 'AdvTakeposPuKezia', 'AdvTakeposPuTotal', 'AdvTakeposPuCredit', 'AdvTakeposPuToPay', 'AdvTakeposPuWebPaid', 'AdvTakeposPuLoad',
	'AdvTakeposPuLoaded', 'AdvTakeposPuUnload', 'AdvTakeposPuUnloadAsk', 'AdvTakeposPuElsewhere', 'AdvTakeposPuHandOver', 'AdvTakeposPuHandOverAsk',
	'AdvTakeposPuHandedOver', 'AdvTakeposPuValidatedShop', 'AdvTakeposPuLoadedOk', 'AdvTakeposPuRowParcel', 'AdvTakeposPuRowParcelDone',
	'AdvTakeposPuChipPicked', 'AdvTakeposPuChipDeducted', 'AdvTakeposPuNotDraft', 'AdvTakeposPuWorking', 'AdvTakeposPuOrdered', 'AdvTakeposPuClose',
	'AdvTakeposPuLoadedOkNoCredit') as $k) {
	// Marqueurs __1__.. : sans parametre, trans() remplace les %s par une chaine vide.
	$T[$k] = $langs->transnoentitiesnoconv($k, '__1__', '__2__', '__3__');
}
$C = array(
	'ep' => dol_buildpath('/advancedtakepos/ajax/pickup.php', 1),
	'inv' => DOL_URL_ROOT.'/takepos/invoice.php',
	// Jeton CSRF stable pour la session (voir js/orderdeposit.js.php) ; le point d'entree est en NOTOKENRENEWAL.
	'token' => newToken(),
	'cur' => $langs->getCurrencySymbol($conf->currency),
);
$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
?>
(function () {
	if (window.__advtpPuLoaded) { return; }
	window.__advtpPuLoaded = 1;

	var $ = jQuery;
	var C = <?php echo json_encode($C, $flags); ?>;
	var T = <?php echo json_encode($T, $flags); ?>;
	var L = null;         // derniere liste recue (ajax/pickup.php, action list)
	var Q = '';           // recherche (vente au client par defaut)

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
	function money(c) { return (c / 100).toFixed(2).replace('.', ',') + ' ' + C.cur; }
	function num(v) { return String(Math.round(parseFloat(v || 0) * 1000) / 1000).replace('.', ','); }
	function curPlace() { return (typeof place !== 'undefined' && place !== null && place !== '') ? String(place) : '0'; }
	function curInvoice() {
		var v = parseInt($('#invoiceid').val(), 10);
		if (!v && window.advtpPuCtx) { v = parseInt(window.advtpPuCtx.facid, 10); }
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
		toast.tm = setTimeout(function () { t.fadeOut(300); }, warn ? 7000 : 4000);
	}
	function errOf(d, x) { return (d && d.error) ? d.error : ('Error ' + (x ? x.status : '')); }
	function ask(msg, go) {
		// Fenetre de confirmation du module (js/editpopup.js.php) ; sans elle, confirmation du navigateur.
		if (typeof window.advtpConfirm === 'function') { window.advtpConfirm(msg, go); } else if (window.confirm(msg)) { go(); }
	}
	function post(action, data, cb) {
		$.ajax({ url: C.ep, type: 'POST', dataType: 'json', data: $.extend({ action: action, place: curPlace(), invoiceid: curInvoice(), token: C.token }, data || {}) })
			.done(function (d) { cb(d && d.ok ? null : errOf(d), d); })
			.fail(function (x) { cb(errOf(null, x), null); });
	}
	function reloadLines(inv, cb) {
		$('#poslines').load(C.inv + '?place=' + encodeURIComponent(curPlace()) + (inv ? '&invoiceid=' + inv : ''), function () { if (cb) { cb(); } });
	}

	if (!$('#advtpPuStyle').length) {
		$('head').append('<style id="advtpPuStyle">'
			+ '.advtpPuChip{display:inline-block;margin-left:6px;padding:1px 8px;border-radius:10px;font-size:.78em;font-weight:700;line-height:1.5;white-space:nowrap;vertical-align:middle;}'
			+ '.advtpPuChipInfo{background:#ebf1f7;color:#0a1f54;}.advtpPuChipOk{background:#e1f3e9;color:#13774a;}.advtpPuChipKo{background:#fde9e1;color:#b93a12;}'
			+ 'tr.advtpPuRow td{background:#ebf1f7 !important;color:#0a1f54;padding-top:6px;padding-bottom:6px;}'
			+ 'tr.advtpPuRow button{margin-left:8px;padding:3px 10px;border-radius:6px;border:1px solid #0a1f54;background:#fff;color:#0a1f54;cursor:pointer;font-size:.85em;}'
			+ '.advtpPuCard{border:1px solid #dde3ea;border-radius:8px;padding:10px;margin-bottom:10px;}'
			+ '.advtpPuCard .advtp-num{margin:6px 6px 0 0;padding:10px 14px;}'
			+ '</style>');
	}

	// --- Fenetre « Retrait commande » ---
	function shell() {
		$('#advtpPu').remove();
		$('body').append('<div id="advtpPu" class="advtp-overlay" style="display:flex"><div class="advtp-card" id="advtpPuBox" style="max-width:760px;width:94%;text-align:left;"></div></div>');
		return $('#advtpPuBox');
	}
	function close() { $('#advtpPu').remove(); L = null; }
	function sumRow(label, val, big) {
		return '<div style="display:flex;justify-content:space-between;gap:10px;' + (big ? 'font-size:1.2em;font-weight:700;' : '') + '"><span>' + esc(label) + '</span><span style="white-space:nowrap;font-variant-numeric:tabular-nums;">' + esc(val) + '</span></div>';
	}
	function list(cb) {
		$.getJSON(C.ep, { action: 'list', place: curPlace(), invoiceid: curInvoice(), q: Q, token: C.token }).done(function (d) {
			if (!d || !d.ok) { toast(errOf(d), true); return; }
			L = d;
			cb(d);
		}).fail(function (x) { toast(errOf(null, x), true); });
	}
	window.advtpPickup = function () {
		Q = '';
		list(function (d) {
			if (d.ticket.id && !d.ticket.draft) { toast(T.AdvTakeposPuNotDraft, true); return; }
			render();
		});
	};
	function render() {
		var d = L, box = $('#advtpPuBox').length ? $('#advtpPuBox') : shell();
		var h = '<h3 style="margin:0 0 10px;text-align:center;">' + esc(T.AdvTakeposPuTitle) + '</h3>';
		if (d.ticket.isdefault) {
			h += '<div class="opacitymedium" style="font-size:.85em;margin-bottom:4px;">' + esc(T.AdvTakeposPuAllCustomers) + '</div>';
			h += '<input type="search" id="advtpPuQ" value="' + esc(Q) + '" placeholder="' + esc(T.AdvTakeposPuSearch) + '" style="font-size:1.15em;padding:9px;width:100%;box-sizing:border-box;margin-bottom:10px;">';
		} else {
			h += '<div style="padding:8px 10px;border:1px solid #ddd;border-radius:6px;margin-bottom:10px;">' + esc(tr('AdvTakeposPuForCustomer', d.ticket.customer)) + '</div>';
		}
		h += '<div id="advtpPuList" style="max-height:56vh;overflow:auto;">' + cards(d) + '</div>';
		h += '<div id="advtpPuMsg" style="min-height:1.3em;margin-top:6px;color:#a33a0b;"></div>';
		h += '<div style="text-align:center;margin-top:6px;"><button type="button" class="advtp-num" id="advtpPuClose" style="padding:12px 16px;">' + esc(T.AdvTakeposPuClose) + '</button></div>';
		box.html(h);
	}
	function cards(d) {
		if (!d.parcels || !d.parcels.length) { return '<div class="opacitymedium" style="padding:12px;">' + esc(T.AdvTakeposPuNone) + '</div>'; }
		var h = '';
		d.parcels.forEach(function (p) {
			var o = p.order || {}, kind = p.web ? T.AdvTakeposPuWeb : (p.kezia ? T.AdvTakeposPuKezia : T.AdvTakeposPuShop);
			h += '<div class="advtpPuCard" data-id="' + (parseInt(p.id, 10) || 0) + '">';
			h += '<div style="display:flex;justify-content:space-between;gap:8px;flex-wrap:wrap;"><span><b>' + esc(o.ref) + '</b> · ' + esc(o.date)
				+ '<span class="advtpPuChip ' + (p.web ? 'advtpPuChipOk' : 'advtpPuChipInfo') + '">' + esc(kind) + '</span>'
				+ (p.ref ? '<span class="advtpPuChip advtpPuChipInfo">' + esc(p.ref) + '</span>' : '') + '</span>';
			if (d.ticket.isdefault && p.customer) {
				h += '<span><b>' + esc(p.customer.name) + '</b>' + (p.customer.phone ? ' · ' + esc(p.customer.phone) : '') + '</span>';
			}
			h += '</div><div style="margin:6px 0;">';
			(p.lines || []).forEach(function (l) {
				var part = parseFloat(l.qty) < parseFloat(l.ordered) ? ' <span class="opacitymedium">' + esc(tr('AdvTakeposPuOrdered', num(l.ordered))) + '</span>' : '';
				h += '<div style="display:flex;justify-content:space-between;gap:10px;padding:2px 0;"><span>' + esc(num(l.qty)) + ' × ' + esc(l.label) + part + '</span><span style="white-space:nowrap;">' + esc(money(cents(l.total))) + '</span></div>';
			});
			h += '</div><div style="background:#f3f6f9;border-radius:8px;padding:8px;display:grid;gap:2px;">' + sumRow(T.AdvTakeposPuTotal, money(cents(p.total)));
			if (p.web) {
				h += sumRow(T.AdvTakeposPuWebPaid, '', true);
			} else {
				if (cents(p.credit) > 0) { h += sumRow(tr('AdvTakeposPuCredit', (p.deposits || []).join(', ')), '- ' + money(cents(p.credit))); }
				h += sumRow(T.AdvTakeposPuToPay, money(cents(p.topay)), true);
			}
			h += '</div><div>';
			if (p.loaded) {
				h += '<span class="advtpPuChip advtpPuChipOk">' + esc(T.AdvTakeposPuLoaded) + '</span><button type="button" class="advtp-num advtpPuUnload" data-id="' + (parseInt(p.id, 10) || 0) + '" data-order="' + esc(o.ref) + '">' + esc(T.AdvTakeposPuUnload) + '</button>';
			} else if (p.elsewhere) {
				h += '<span class="advtpPuChip advtpPuChipKo">' + esc(T.AdvTakeposPuElsewhere) + '</span>';
			} else if (!p.can) {
				h += '<span class="advtpPuChip advtpPuChipKo">' + esc(tr('AdvTakeposPuValidatedShop', p.ref)) + '</span>';
			} else if (p.web) {
				h += '<button type="button" class="advtp-num advtp-ok advtpPuHand" data-id="' + (parseInt(p.id, 10) || 0) + '" data-order="' + esc(o.ref) + '" data-cust="' + esc(p.customer ? p.customer.name : '') + '">' + esc(T.AdvTakeposPuHandOver) + '</button>';
			} else {
				h += '<button type="button" class="advtp-num advtp-ok advtpPuLoad" data-id="' + (parseInt(p.id, 10) || 0) + '">' + esc(T.AdvTakeposPuLoad) + '</button>';
			}
			h += '</div></div>';
		});
		return h;
	}
	$(document).on('input', '#advtpPuQ', function () {
		Q = $.trim(this.value);
		clearTimeout(render.tm);
		render.tm = setTimeout(function () { list(function (d) { $('#advtpPuList').html(cards(d)); }); }, 300);
	});
	$(document).on('click', '#advtpPuClose', close);
	$(document).on('click', '#advtpPu', function (e) { if (e.target === this) { close(); } });
	$(document).on('click', '.advtpPuLoad', function () {
		var id = parseInt($(this).attr('data-id'), 10);
		$('#advtpPuList .advtp-num').prop('disabled', true);
		$('#advtpPuMsg').css('color', '').text(T.AdvTakeposPuWorking);
		post('load', { shipid: id }, function (err, d) {
			if (err) { $('#advtpPuMsg').css('color', '#a33a0b').text(err); $('#advtpPuList .advtp-num').prop('disabled', false); return; }
			close();
			// Panier recharge : articles du colis, acompte deduit, client de la vente (en-tete relu par invoice.php).
			reloadLines(d.invoiceid, function () { toast(cents(d.credit) > 0 ? tr('AdvTakeposPuLoadedOk', d.order, money(cents(d.credit))) : tr('AdvTakeposPuLoadedOkNoCredit', d.order)); });
		});
	});
	function unload(id, ref, done) {
		ask(tr('AdvTakeposPuUnloadAsk', ref), function () {
			post('unload', { shipid: id }, function (err) {
				if (err) { toast(err, true); return; }
				if (done) { done(); }
				reloadLines(curInvoice());
			});
		});
	}
	$(document).on('click', '.advtpPuUnload', function (e) {
		e.stopPropagation();
		unload(parseInt($(this).attr('data-id'), 10), $(this).attr('data-order'), close);
	});
	$(document).on('click', '.advtpPuHand', function () {
		var id = parseInt($(this).attr('data-id'), 10), ref = $(this).attr('data-order'), cust = $(this).attr('data-cust') || (L ? L.ticket.customer : '');
		ask(tr('AdvTakeposPuHandOverAsk', ref, cust), function () {
			$('#advtpPuList .advtp-num').prop('disabled', true);
			$('#advtpPuMsg').css('color', '').text(T.AdvTakeposPuWorking);
			post('handover', { shipid: id }, function (err, d) {
				if (err) { $('#advtpPuMsg').css('color', '#a33a0b').text(err); $('#advtpPuList .advtp-num').prop('disabled', false); return; }
				toast(tr('AdvTakeposPuHandedOver', d.order, d.shipment));
				list(function (x) { $('#advtpPuMsg').text(''); $('#advtpPuList').html(cards(x)); });
			});
		});
	});

	// --- Panier : colis a remettre, articles retires, acomptes deduits ---
	window.advtpPuRender = function () {
		var x = window.advtpPuCtx || {}, tb = $('#tablelines');
		$('#tablelines tr.advtpPuRow').remove();
		$('#tablelines .advtpPuChip').remove();
		if (!tb.length) { return; }
		var line = function (id) { return $('#tablelines tr.posinvoiceline').filter(function () { return this.id === String(id); }).children('td').first(); };
		$.each(x.deducted || {}, function (id, ref) {
			var td = line(id);
			if (!td.length) { return; }
			var h = td.html();
			if (h.indexOf('(DEPOSIT)') >= 0) { td.html(h.replace('(DEPOSIT)', esc(tr('AdvTakeposPuChipDeducted', ref)))); } else { td.append('<span class="advtpPuChip advtpPuChipOk">' + esc(tr('AdvTakeposPuChipDeducted', ref)) + '</span>'); }
		});
		$.each(x.picked || {}, function (id, ref) {
			var td = line(id);
			if (td.length) { td.append('<span class="advtpPuChip advtpPuChipInfo">' + esc(tr('AdvTakeposPuChipPicked', ref)) + '</span>'); }
		});
		if (!x.parcels || !x.parcels.length) { return; }
		var ncol = 2;
		tb.find('tr').each(function () {
			var n = 0;
			$(this).children('td,th').each(function () { if (this.style.display !== 'none') { n += parseInt(this.getAttribute('colspan') || '1', 10) || 1; } });
			if (n > ncol) { ncol = n; }
		});
		var rows = '';
		x.parcels.forEach(function (p) {
			var draft = parseInt(p.status, 10) === 0;
			var txt = draft ? tr('AdvTakeposPuRowParcel', p.order) : tr('AdvTakeposPuRowParcelDone', p.order, p.ref);
			var btn = (draft && x.draft) ? '<button type="button" class="advtpPuRowUnload" data-id="' + (parseInt(p.id, 10) || 0) + '" data-order="' + esc(p.order) + '">' + esc(T.AdvTakeposPuUnload) + '</button>' : '';
			rows += '<tr class="advtpPuRow"><td colspan="' + ncol + '" class="left"><span class="fa fa-box-open paddingrightonly"></span><b>' + esc(txt) + '</b>' + btn + '</td></tr>';
		});
		tb.append(rows);
	};
	$(document).on('click', '.advtpPuRowUnload', function (e) {
		e.stopPropagation();
		unload(parseInt($(this).attr('data-id'), 10), $(this).attr('data-order'));
	});
	window.advtpPuRender();
})();
