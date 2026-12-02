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
 * \file    js/sav.js.php
 * \ingroup advancedtakepos
 * \brief   Dossiers SAV en caisse (option ADVANCEDTAKEPOS_SAV, module SAV) :
 *          - fenetre « SAV » : recherche d'un dossier (n°, code-barres, nom du client), mise de ses lignes dans le
 *            ticket, nouveau depot (fiche du module SAV en fenetre, puis bon de depot a imprimer) ;
 *          - code SAV-… scanne dans la recherche de la caisse (douchette ou appareil photo) : dossier mis dans le ticket ;
 *          - clic sur Payer : alerte si un dossier du ticket n'est pas termine ; sur un avoir, question « Le client
 *            rend-il la piece ? » qui pose sav_reprise sur ses lignes SAV.
 *          Tout passe par le point d'entree du module SAV (custom/sav/ajax/takepos.php), qui retrouve la vente par la
 *          place et la caisse de la session. Le contexte de la vente (window.advtpSavCtx) est pose par l'en-tete du
 *          panier a chaque rendu (savCtxJs).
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

if (getDolGlobalInt('ADVANCEDTAKEPOS_SAV') != 1 || !isModEnabled('sav') || !$user->hasRight('sav', 'savdossier', 'read')) {
	print '/* advancedtakepos: SAV disabled */';
	exit;
}

$langs->loadLangs(array('main', 'bills'));
$langs->load('advancedtakepos@advancedtakepos');
$T = array();
foreach (array('AdvTakeposSavTitle', 'AdvTakeposSavHint', 'AdvTakeposSavNew', 'AdvTakeposSavAdd', 'AdvTakeposSavNone', 'AdvTakeposSavSearching',
	'AdvTakeposSavFinished', 'AdvTakeposSavNotFinished', 'AdvTakeposSavAdded', 'AdvTakeposSavAddedNotFinished', 'AdvTakeposSavPayNotFinished',
	'AdvTakeposSavPayNotFinishedMany', 'AdvTakeposSavPayAnyway', 'AdvTakeposSavReprise', 'AdvTakeposSavRepriseHelp', 'AdvTakeposSavRepriseYes',
	'AdvTakeposSavRepriseNo', 'AdvTakeposSavDeposited', 'AdvTakeposSavListReady', 'AdvTakeposSavListCustomer', 'AdvTakeposSavNoneReady',
	'AdvTakeposSavNoneCustomer', 'AdvTakeposSavReplace', 'AdvTakeposSavReturnAsk', 'AdvTakeposSavReturnAskMany', 'AdvTakeposSavReturnYes',
	'AdvTakeposSavReturnNo', 'Cancel') as $k) {
	// Marqueurs __1__ et __2__ : sans parametre, trans() remplace les %s par une chaine vide.
	$T[$k] = $langs->transnoentitiesnoconv($k, '__1__', '__2__');
}
$C = array(
	'ep' => dol_buildpath('/sav/ajax/takepos.php', 1),
	'card' => dol_buildpath('/sav/savdossier_card.php', 1),
	// Jeton CSRF : $_SESSION['newtoken'] n'est genere qu'une fois par session et devient $_SESSION['token'] a la page
	// suivante ; il reste donc valable pour le point d'entree SAV (NOTOKENRENEWAL, compare a currentToken()). Il part
	// aussi sur les GET : avec MAIN_SECURITY_CSRF_WITH_TOKEN >= 3, tout GET portant « action » exige le jeton.
	'token' => newToken(),
	'cur' => $langs->getCurrencySymbol($conf->currency),
	'canwrite' => $user->hasRight('sav', 'savdossier', 'write') ? 1 : 0,
);
$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP | JSON_UNESCAPED_UNICODE;
?>
(function () {
	if (window.__advtpSavLoaded) { return; }
	window.__advtpSavLoaded = 1;

	var $ = jQuery;
	var C = <?php echo json_encode($C, $flags); ?>;
	var T = <?php echo json_encode($T, $flags); ?>;
	// N° de dossier scanne : « SAV-012345 » ou « SAV012345 ». Un nombre seul reste une recherche de produit.
	var RE = /^\s*SAV-?\s*\d{1,9}\s*$/i;

	function esc(s) {
		return String(s === null || s === undefined ? '' : s).replace(/[&<>"']/g, function (c) {
			return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
		});
	}
	// Texte d'un libelle de ligne qui peut contenir du HTML : DOMParser n'execute ni script ni gestionnaire d'evenement.
	function text(s) {
		try { return new DOMParser().parseFromString(String(s || ''), 'text/html').body.textContent || ''; } catch (e) { return String(s || ''); }
	}
	function money(n) {
		var v = parseFloat(n);
		return isNaN(v) ? '' : v.toFixed(2).replace('.', ',') + ' ' + C.cur;
	}
	function tr(k) {
		var s = T[k] || k;
		for (var i = 1; i < arguments.length; i++) { s = s.split('__' + i + '__').join(String(arguments[i])); }
		return s;
	}
	function curPlace() { return (typeof place !== 'undefined' && place !== null && place !== '') ? String(place) : '0'; }
	function refresh() { if (typeof Refresh === 'function') { Refresh(); } }

	// --- Message bref en bas de l'ecran (vert : fait ; orange : a surveiller ou refuse) ---
	function toast(msg, warn) {
		var t = $('#advtpSavToast');
		if (!t.length) {
			$('body').append('<div id="advtpSavToast" role="status" style="display:none;position:fixed;left:50%;bottom:24px;transform:translateX(-50%);z-index:100100;color:#fff;padding:12px 18px;border-radius:8px;font-size:1.15em;max-width:90%;box-shadow:0 4px 16px rgba(0,0,0,.35);"></div>');
			t = $('#advtpSavToast');
		}
		t.text(msg).css('background', warn ? '#c75000' : '#2e7d32').stop(true, true).fadeIn(150);
		clearTimeout(toast.tm);
		toast.tm = setTimeout(function () { t.fadeOut(300); }, warn ? 6000 : 3500);
	}

	// --- Fenetre SAV : recherche, resultats, nouveau depot ---
	function box() {
		if (document.getElementById('advtpSav')) { return; }
		var h = '<div id="advtpSav" class="advtp-overlay"><div class="advtp-card" style="max-width:720px;width:94%;text-align:left;">';
		h += '<h3 style="margin-top:0;text-align:center;">' + esc(T.AdvTakeposSavTitle) + '</h3>';
		h += '<input type="text" id="advtpSavQ" autocomplete="off" style="font-size:1.3em;padding:8px;width:100%;box-sizing:border-box;" placeholder="' + esc(T.AdvTakeposSavHint) + '">';
		h += '<div id="advtpSavMsg" style="margin:8px 0;min-height:1.3em;"></div>';
		h += '<div id="advtpSavRes" style="max-height:50vh;overflow:auto;"></div>';
		h += '<div style="text-align:center;margin-top:12px;white-space:nowrap;">';
		if (C.canwrite) { h += '<button type="button" id="advtpSavNew" class="advtp-num" style="padding:14px 16px;">' + esc(T.AdvTakeposSavNew) + '</button>'; }
		// « Annuler » : ferme la fenetre sans rien changer (« Close » se traduit « Clôturer », pris pour la cloture du depot).
		h += '<button type="button" id="advtpSavClose" class="advtp-num" style="padding:14px 16px;">' + esc(T.Cancel) + '</button>';
		h += '</div></div></div>';
		$('body').append(h);
	}
	var seq = 0, timer = null;
	function openBox(q) {
		box();
		seq++;
		$('#advtpSavRes').empty();
		$('#advtpSavMsg').text('');
		var inp = $('#advtpSavQ').val(q || '');
		$('#advtpSav').css('display', 'flex');
		setTimeout(function () { inp.trigger('focus'); if (q) { search(q); } else { list(); } }, 0);
	}
	function close() { seq++; clearTimeout(timer); $('#advtpSav').hide(); }
	window.advtpSav = function () { openBox(''); };

	function render(list, title, none) {
		var res = $('#advtpSavRes').empty();
		if (!list.length) { $('#advtpSavMsg').text(none || T.AdvTakeposSavNone); return; }
		$('#advtpSavMsg').text(title || '');
		list.forEach(function (d) {
			var badge = '<span style="display:inline-block;margin-left:6px;padding:1px 8px;border-radius:10px;color:#fff;font-size:.85em;background:' + (d.finished ? '#2e7d32' : '#c75000') + ';">'
				+ esc(d.finished ? T.AdvTakeposSavFinished : T.AdvTakeposSavNotFinished) + '</span>';
			var meta = [d.date, d.statuslabel].filter(function (x) { return x; }).map(esc).join(', ');
			var h = '<div style="flex:1 1 auto;min-width:0;"><b>' + esc(d.ref) + '</b>' + badge + '<br>' + esc(d.client)
				+ (meta ? ' <span class="opacitymedium">' + meta + '</span>' : '') + '</div>';
			h += '<div style="white-space:nowrap;font-weight:bold;">' + esc(money(d.total_ttc)) + '</div>';
			if (C.canwrite) {
				h += '<button type="button" class="advtp-num advtp-ok advtp-savadd" data-id="' + (parseInt(d.id, 10) || 0) + '" style="min-width:0;margin:0;padding:10px 12px;font-size:1em;">' + esc(T.AdvTakeposSavAdd) + '</button>';
			}
			res.append($('<div style="display:flex;align-items:center;gap:10px;padding:8px 4px;border-bottom:1px solid #e5e5e5;"></div>').html(h));
		});
	}
	function search(q, cb) {
		var my = ++seq;
		$('#advtpSavMsg').text(T.AdvTakeposSavSearching);
		$.getJSON(C.ep, { action: 'search', q: q, token: C.token }).done(function (d) {
			if (my !== seq) { return; }
			if (!d || !d.ok) { $('#advtpSavRes').empty(); $('#advtpSavMsg').text((d && d.error) ? d.error : 'Error'); return; }
			render(d.results || []);
			if (cb) { cb(d.results || []); }
		}).fail(function (x) { if (my === seq) { $('#advtpSavMsg').text('Error ' + x.status); } });
	}
	// Rien de tape : dossiers en cours du client de la vente (prets d'abord) ; sans client (client par defaut de la
	// caisse), tous les dossiers prets a restituer.
	function list() {
		var my = ++seq;
		var socid = parseInt((window.advtpSavCtx || {}).socid, 10) || 0;
		$('#advtpSavMsg').text(T.AdvTakeposSavSearching);
		$.getJSON(C.ep, { action: 'search', q: '', socid: socid, token: C.token }).done(function (d) {
			if (my !== seq) { return; }
			if (!d || !d.ok) { $('#advtpSavRes').empty(); $('#advtpSavMsg').text((d && d.error) ? d.error : 'Error'); return; }
			if (d.mode === 'customer') {
				render(d.results || [], tr('AdvTakeposSavListCustomer', d.client || ''), tr('AdvTakeposSavNoneCustomer', d.client || ''));
			} else {
				render(d.results || [], T.AdvTakeposSavListReady, T.AdvTakeposSavNoneReady);
			}
		}).fail(function (x) { if (my === seq) { $('#advtpSavMsg').text('Error ' + x.status); } });
	}
	$(document).on('input', '#advtpSavQ', function () {
		clearTimeout(timer);
		var q = $.trim(this.value);
		if (!q.length) { list(); return; }
		if (q.length < 2) { seq++; $('#advtpSavRes').empty(); $('#advtpSavMsg').text(''); return; }
		timer = setTimeout(function () { search(q); }, 300);
	});
	// Entree (ou douchette) : recherche immediate ; un n° de dossier qui ne trouve qu'un dossier le met dans le ticket.
	$(document).on('keydown', '#advtpSavQ', function (e) {
		if (e.key === 'Escape') { e.preventDefault(); close(); return; }
		if (e.key !== 'Enter' && e.keyCode !== 13) { return; }
		e.preventDefault();
		clearTimeout(timer);
		var q = $.trim(this.value);
		if (!q) { return; }
		search(q, function (list) { if (RE.test(q) && list.length === 1 && C.canwrite) { add(list[0].id); } });
	});
	$(document).on('click', '#advtpSavClose', close);
	$(document).on('click', '#advtpSav', function (e) { if (e.target === this) { close(); } });
	$(document).on('click', '.advtp-savadd', function () { add(parseInt($(this).attr('data-id'), 10)); });
	$(document).on('click', '#advtpSavNew', function () { newDeposit(); });

	// --- Lignes du dossier dans le ticket de la place (le module SAV met aussi le client du dossier sur la vente) ---
	var adding = false;
	function fail(m) {
		if ($('#advtpSav').is(':visible')) { $('#advtpSavMsg').text(m); } else { toast(m, true); }
	}
	// force : le client deja choisi sur la vente peut etre remplace par celui du dossier (apres la question).
	function add(id, force) {
		if (adding || !id) { return; }
		adding = true;
		$('.advtp-savadd').prop('disabled', true);
		$.post(C.ep, { action: 'addtoinvoice', id: id, place: curPlace(), force: force ? 1 : 0, token: C.token }, null, 'json').done(function (d) {
			if (d && d.ok) {
				close();
				toast(d.finished ? tr('AdvTakeposSavAdded', d.ref, d.added) : tr('AdvTakeposSavAddedNotFinished', d.ref, d.added), !d.finished);
				refresh();
			} else if (d && d.confirm === 'othercustomer') {
				// La vente est deja au nom d'un autre client : on ne le remplace que si le vendeur le confirme.
				ask({ title: d.question, a: T.Cancel, b: T.AdvTakeposSavReplace, primary: 'a', onb: function () { add(id, 1); } });
			} else {
				fail((d && d.error) ? d.error : 'Error');
			}
		}).fail(function (x) { fail('Error ' + x.status); }).always(function () {
			adding = false;
			$('.advtp-savadd').prop('disabled', false);
		});
	}

	// --- Code SAV-… scanne dans la recherche de la caisse : le champ est vide tout de suite (la recherche produits du
	//     coeur, lancee au relachement de la touche, part a vide), puis le dossier va dans le ticket. ---
	function scan(code) {
		var q = $.trim(String(code));
		$.getJSON(C.ep, { action: 'search', q: q, token: C.token }).done(function (d) {
			var list = (d && d.ok && d.results) ? d.results : [];
			if (list.length === 1 && C.canwrite) { add(list[0].id); return; }
			if (!list.length) { toast(((d && d.error) ? d.error : T.AdvTakeposSavNone) + ' (' + q + ')', true); return; }
			openBox(q);
		}).fail(function (x) { toast('Error ' + x.status, true); });
	}
	$(document).on('keydown', '#search', function (e) {
		if (e.key !== 'Enter' && e.keyCode !== 13) { return; }
		var v = this.value;
		if (!RE.test(v)) { return; }
		e.preventDefault();
		this.value = '';
		window.advtpEnterSearch = 0;
		scan(v);
	});
	// Appareil photo (js/camscan.js.php) : meme chemin qu'a la douchette.
	window.advtpScanIntercept = (function (prev) {
		return function (code) {
			if (RE.test(String(code || ''))) { scan(code); return true; }
			return prev ? prev(code) : false;
		};
	})(window.advtpScanIntercept);

	// --- Nouveau depot : fiche du module SAV dans la fenetre de la caisse, client et vendeur de la vente en cours.
	//     A l'enregistrement, la fiche appelle advtpSavDone (ou poste un message) : le bon de depot s'affiche a la place
	//     de la fiche et l'impression est demandee (une fenetre ouverte sans clic serait bloquee par le navigateur). ---
	function newDeposit() {
		var c = window.advtpSavCtx || {};
		var url = C.card + '?action=create&takepos=1&dol_hide_topmenu=1&dol_hide_leftmenu=1'
			+ (c.socid ? '&socid=' + encodeURIComponent(c.socid) : '')
			+ (c.vendeur ? '&fk_user_vendeur=' + encodeURIComponent(c.vendeur) : '');
		close();
		$.colorbox({ href: url, width: '90%', height: '90%', transition: 'none', iframe: 'true', title: '' });
	}
	window.advtpSavDone = function (ref, id, printurl) {
		toast(tr('AdvTakeposSavDeposited', ref), false);
		if (!printurl) { try { $.colorbox.close(); } catch (e) {} return; }
		// document.php envoie le PDF en piece jointe (telechargement) sauf avec attachment=0 : il doit s'afficher ici.
		if (!/[?&]attachment=/.test(printurl)) { printurl += (printurl.indexOf('?') >= 0 ? '&' : '?') + 'attachment=0'; }
		$.colorbox({ href: printurl, width: '90%', height: '90%', transition: 'none', iframe: 'true', title: esc(ref),
			onComplete: function () {
				setTimeout(function () {
					try { var f = document.querySelector('#cboxLoadedContent iframe'); if (f && f.contentWindow) { f.contentWindow.focus(); f.contentWindow.print(); } } catch (e) {}
				}, 900);
			}
		});
	};
	window.addEventListener('message', function (ev) {
		if (ev.origin !== window.location.origin) { return; }
		var d = ev.data;
		if (d && d.type === 'sav-created') { window.advtpSavDone(d.ref, d.id, d.printurl); }
	});

	// --- Question a deux boutons (le bouton principal a le focus : Entree le choisit). Echap ou clic hors de la carte :
	//     rien n'est fait, la vente reste ouverte. ---
	function ask(o) {
		var b = $('#advtpSavAsk');
		if (!b.length) {
			$('body').append('<div id="advtpSavAsk" class="advtp-overlay"><div class="advtp-card" style="max-width:520px;">'
				+ '<h3 id="advtpSavAskT" style="margin-top:0;"></h3><div id="advtpSavAskX" style="margin-bottom:14px;"></div>'
				+ '<div style="white-space:nowrap;"><button type="button" id="advtpSavAskA" class="advtp-num" style="padding:14px 16px;"></button>'
				+ '<button type="button" id="advtpSavAskB" class="advtp-num" style="padding:14px 16px;"></button></div></div></div>');
			$(document).on('click', '#advtpSavAsk', function (e) { if (e.target === this) { $(this).hide(); } });
			$(document).on('keydown', '#advtpSavAsk', function (e) { if (e.key === 'Escape') { e.preventDefault(); $('#advtpSavAsk').hide(); } });
			b = $('#advtpSavAsk');
		}
		$('#advtpSavAskT').text(o.title);
		$('#advtpSavAskX').html(o.html || '');
		var a = $('#advtpSavAskA'), bb = $('#advtpSavAskB');
		a.text(o.a).toggleClass('advtp-ok', o.primary === 'a').off('click').on('click', function () { b.hide(); if (o.ona) { o.ona(); } });
		bb.text(o.b).toggleClass('advtp-ok', o.primary === 'b').off('click').on('click', function () { b.hide(); if (o.onb) { o.onb(); } });
		b.css('display', 'flex');
		setTimeout(function () { (o.primary === 'a' ? a : bb).trigger('focus'); }, 0);
	}

	// --- Clic sur Payer : controle SAV seulement quand le ticket a des lignes SAV (contexte du dernier rendu). Si le
	//     module SAV ne repond pas, le paiement continue (la caisse ne doit pas rester bloquee). La vente affichee part
	//     aussi par son id (facid) : un avoir TakePOS est un brouillon « (PROV<id>) », pas le ticket de la place. ---
	function setReprise(ids, value, go) {
		$.post(C.ep, { action: 'setreprise', place: curPlace(), facid: (window.advtpSavCtx && window.advtpSavCtx.facid) || 0, lines: ids.join(','), value: value, token: C.token }, null, 'json').done(function (d) {
			if (d && d.ok) { go(); } else { toast((d && d.error) ? d.error : 'Error', true); }
		}).fail(function (x) { toast('Error ' + x.status, true); });
	}
	function askReprise(lines, go) {
		var ids = lines.map(function (l) { return parseInt(l.lineid, 10); }).filter(function (x) { return x > 0; });
		var h = '<div class="opacitymedium" style="margin-bottom:10px;">' + esc(T.AdvTakeposSavRepriseHelp) + '</div><div style="text-align:left;">';
		lines.forEach(function (l) { h += '<div><b>' + esc(l.dossierref) + '</b> : ' + esc(text(l.label)) + ' × ' + esc(l.qty) + '</div>'; });
		h += '</div>';
		// « Non » d'abord et par defaut : la piece ne revient en stock que si le client la rend.
		ask({ title: T.AdvTakeposSavReprise, html: h, a: T.AdvTakeposSavRepriseNo, b: T.AdvTakeposSavRepriseYes, primary: 'a',
			ona: function () { setReprise(ids, 0, go); }, onb: function () { setReprise(ids, 1, go); } });
	}
	function wrapPay() {
		if (window.__advtpSavPay || typeof window.CloseBill !== 'function') { return; }
		window.__advtpSavPay = 1;
		var orig = window.CloseBill;
		window.CloseBill = function () {
			var self = this, args = arguments;
			var go = function () { return orig.apply(self, args); };
			var c = window.advtpSavCtx || {};
			if (!c.sav) { return go(); }
			$.getJSON(C.ep, { action: 'checkinvoice', place: curPlace(), facid: (window.advtpSavCtx && window.advtpSavCtx.facid) || 0, token: C.token }).done(function (d) {
				if (!d || !d.ok) { go(); return; }
				if (parseInt(d.invoicetype, 10) === 2) {
					if (d.reprise && d.reprise.length) { askReprise(d.reprise, go); } else { go(); }
					return;
				}
				// « Marquer comme restitue » : le dossier passe en restitue quand le ticket est encaisse (sinon il reste a rendre)
				var returnAsk = function () {
					var refs = (d.dossiers || []).map(function (x) { return x.ref; });
					if (!refs.length || !C.canwrite) { go(); return; }
					var answer = function (v) {
						$.post(C.ep, { action: 'setreturn', place: curPlace(), value: v, token: C.token }, null, 'json').always(go);
					};
					ask({ title: refs.length > 1 ? tr('AdvTakeposSavReturnAskMany', refs.join(', ')) : tr('AdvTakeposSavReturnAsk', refs[0]),
						a: T.AdvTakeposSavReturnNo, b: T.AdvTakeposSavReturnYes, primary: 'b', ona: function () { answer(0); }, onb: function () { answer(1); } });
				};
				var pendingCheck = function () {
					var pending = (d.dossiers || []).filter(function (x) { return !x.finished; }).map(function (x) { return x.ref; });
					if (!pending.length) { returnAsk(); return; }
					ask({ title: pending.length > 1 ? tr('AdvTakeposSavPayNotFinishedMany', pending.join(', ')) : tr('AdvTakeposSavPayNotFinished', pending[0]),
						a: T.Cancel, b: T.AdvTakeposSavPayAnyway, primary: 'a', onb: returnAsk });
				};
				// Client de la vente change apres la mise du dossier dans le ticket : question avant d'encaisser.
				if (d.othercustomer) {
					ask({ title: d.othercustomer, a: T.Cancel, b: T.AdvTakeposSavPayAnyway, primary: 'a', onb: pendingCheck });
					return;
				}
				pendingCheck();
			}).fail(function () { go(); });
		};
	}
	wrapPay();
})();
