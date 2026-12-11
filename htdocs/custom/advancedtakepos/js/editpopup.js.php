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
 * \file    js/editpopup.js.php
 * \ingroup advancedtakepos
 * \brief   Popup de saisie Quantite / Prix / Remise ligne pour TakePOS, sur le pattern de la
 *          modale vendeur : voile sombre, carte blanche centree, gros boutons. Remplace la
 *          saisie native qui ecrit la valeur dans la ligne selectionnee.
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

$langs->loadLangs(array('main', 'bills', 'cashdesk'));

$labels = array(
	'qty' => dol_escape_js($langs->transnoentitiesnoconv('Qty')),
	'p'   => dol_escape_js($langs->transnoentitiesnoconv('Price')),
	'r'   => dol_escape_js($langs->transnoentitiesnoconv('LineDiscountShort')).' (%)',
);
$hdr = array(
	'qty' => dol_escape_js($langs->transnoentitiesnoconv('Qty')),
	'r'   => dol_escape_js($langs->transnoentitiesnoconv('ReductionShort')),
	'ttc' => dol_escape_js($langs->transnoentitiesnoconv('TotalTTCShort')),
);
$ok = dol_escape_js($langs->transnoentitiesnoconv('Validate'));
$cancel = dol_escape_js($langs->transnoentitiesnoconv('Cancel'));
$langs->load('advancedtakepos@advancedtakepos');
$reset = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposInitialTariff'));
$decsep = dol_escape_js($langs->transnoentitiesnoconv('SeparatorDecimal'));
if ($decsep === '' || $decsep === 'SeparatorDecimal') {
	$decsep = ',';
}
$cursym = dol_escape_js($langs->getCurrencySymbol($conf->currency));
$token = newToken();
$pdmode = getDolGlobalInt('ADVANCEDTAKEPOS_PRICE_DISCOUNT_MODE', 1);
$uplineurl = dol_buildpath('/advancedtakepos/ajax/updatepriceline.php', 1);
$resetc = (getDolGlobalInt('ADVANCEDTAKEPOS_C_RESETS_LINE') == 1);
$reseturl = dol_buildpath('/advancedtakepos/ajax/resetline.php', 1);
// %s remplace par un repere : transnoentitiesnoconv() passe toujours par sprintf.
$resetmsg = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposResetLineConfirm', '__ADVTPLINE__'));
// Fenetres de message et de confirmation (advtpAlert, advtpConfirm) : couleurs du magasin si elles sont definies.
$dlg = array('primary' => '#1d2433', 'soft' => '#f3f5f8', 'accentdark' => '#2e7d32', 'border' => '#d5dbe3');
if (getDolGlobalInt('ADVANCEDTAKEPOS_BRAND_THEME') == 1 && getDolGlobalString('ADVANCEDTAKEPOS_BRAND_PRIMARY') !== '') {
	dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
	$bb = advtpBrand();
	$dlg = array('primary' => $bb['primary'], 'soft' => $bb['soft'], 'accentdark' => $bb['accentdark'], 'border' => $bb['border']);
}
// Messages du coeur qui demandent un client : la fenetre propose directement le choix du client.
$noclient = dol_escape_js($langs->transnoentitiesnoconv('NoClientErrorMessage'));
$choosecust = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposDlgChooseCustomer'));
$closelbl = dol_escape_js($langs->transnoentitiesnoconv('Close'));
if ($closelbl === 'Close' || $closelbl === 'Clôturer') {
	$closelbl = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposDlgClose'));
}
?>
(function () {
	if (window.__advtpEditPopupLoaded) { return; }
	window.__advtpEditPopupLoaded = 1;

	var LABELS = { qty: '<?php echo $labels['qty']; ?>', p: '<?php echo $labels['p']; ?>', r: '<?php echo $labels['r']; ?>' };
	var ACTIONS = { qty: 'updateqty', p: 'updateprice', r: 'updatereduction' };
	var TOKEN = '<?php echo $token; ?>';
	var HDR = { qty: '<?php echo $hdr['qty']; ?>', r: '<?php echo $hdr['r']; ?>', ttc: '<?php echo $hdr['ttc']; ?>' };
	var PDMODE = <?php echo (int) $pdmode; ?>;
	var UPLINE = '<?php echo $uplineurl; ?>'; // 0=garder la remise (natif), 1=remise a zero, 2=convertir en remise
	var RESETC = <?php echo $resetc ? 'true' : 'false'; ?>, RESETURL = '<?php echo $reseturl; ?>', RESETMSG = '<?php echo $resetmsg; ?>';
	var RESETLBL = '<?php echo $reset; ?>', DECSEP = '<?php echo $decsep; ?>', CURSYM = '<?php echo $cursym; ?>';
	function money(v) { return (Math.round(v * 100) / 100).toFixed(2).replace('.', DECSEP) + (CURSYM ? '\u00a0' + CURSYM : ''); }
	var open = false, kind = '', value = '', fresh = false, openR = 0, openUnit = 0;
	var editing = false;
	var bulkCb = null;	// saisie pour plusieurs lignes (js/multisel.js.php) : la valeur validee lui est rendue

	// --- Modale (pattern vendeur : voile + carte blanche centree) ---
	var html = '';
	// Bouton « Tarif initial » sur deux lignes (libelle + montant) : boutons centres verticalement sur la rangee.
	html += '<style>#advtpEdit .advtp-num{vertical-align:middle;}#advtpEditReset{padding:4px 10px;line-height:1.2;}</style>';
	html += '<div id="advtpEdit" class="advtp-overlay">';
	html += '<div class="advtp-card">';
	html += '<h3 id="advtpEditTitle" style="margin-top:0;"></h3>';
	html += '<div id="advtpEditLine" class="opacitymedium" style="margin-bottom:6px;white-space:pre-line;"></div>';
	html += '<div id="advtpEditVal" class="advtp-display">&nbsp;</div>';
	html += '<input id="advtpEditInp" type="text" inputmode="decimal" autocomplete="off" class="advtp-display" style="display:none;width:100%;box-sizing:border-box;text-align:center;">';
	html += '<div id="advtpEditHint" class="opacitymedium" style="font-size:.85em;margin-bottom:6px;min-height:1em;"></div>';
	html += '<div>';
	var rows = [['7','8','9'],['4','5','6'],['1','2','3'],['0','.','⌫']];
	for (var r = 0; r < rows.length; r++) {
		for (var c = 0; c < 3; c++) {
			html += '<button type="button" class="advtp-num" data-k="'+rows[r][c]+'">'+rows[r][c]+'</button>';
		}
		html += '<br>';
	}
	html += '</div>';
	html += '<div style="margin-top:12px;white-space:nowrap;">';
	html += '<button type="button" id="advtpEditOk" class="advtp-num advtp-ok"><?php echo $ok; ?></button>';
	html += '<button type="button" id="advtpEditCancel" class="advtp-num"><?php echo $cancel; ?></button>';
	html += '<button type="button" id="advtpEditReset" class="advtp-num"><?php echo $reset; ?></button>';
	html += '</div>';
	html += '</div></div>';
	jQuery('body').append(html);

	// Libelle de la ligne selectionnee en texte : entites decodees (« & » et non « &amp; »), produit et description
	// separes (sep) au lieu d'etre colles. DOMParser : le HTML n'est ni execute ni charge.
	function lineText(sep) {
		if (typeof selectedtext === 'undefined' || selectedtext === null) { return ''; }
		var h = String(selectedtext).replace(/<br\s*\/?>/gi, '\u0001');
		var t = new DOMParser().parseFromString('<body>' + h + '</body>', 'text/html').body.textContent || '';
		return t.split('\u0001').map(function (x) { return x.replace(/\s+/g, ' ').trim(); }).filter(function (x) { return x !== ''; }).join(sep);
	}
	function cellIdx(label) {
		var idx = -1;
		jQuery('#poslines table tr:first td').each(function (i) { if (idx < 0 && jQuery(this).text().indexOf(label) >= 0) { idx = i; } });
		return idx;
	}
	function num(s) {
		// Tous les blancs sautent AVANT le parse : l'espace des milliers ("2 999,99") coupait le
		// nombre au premier groupe et la popup Prix s'ouvrait sur "2".
		var m = String(s).replace(/[\s\u00a0\u202f]/g, '').replace(/,/g, '.').match(/-?\d+(\.\d+)?/);
		return m ? parseFloat(m[0]) : null;
	}
	// Prix de reference (PPC) de la ligne selectionnee, lu dans la colonne que pose le module.
	// C'est la seule valeur qui fasse foi : deduire le catalogue du prix unitaire et de la remise
	// donne un resultat faux des que la ligne n'est pas deja au prix de reference.
	function ppcOfSelected() {
		var row = document.getElementById(String(selectedline));
		if (!row) { return 0; }
		var el = row.querySelector('td.advtpppc .advtpppcval');
		if (!el) { return 0; }
		var v = num(el.textContent);
		return (v && v > 0) ? v : 0;
	}
	function currentVal(k) {
		var row = document.getElementById(String(selectedline));
		if (!row || !row.cells) { return ''; }
		var tds = row.cells;
		function at(label) { var i = cellIdx(label); return (i >= 0 && tds[i]) ? num(tds[i].textContent) : null; }
		// Valeurs brutes posees par le module sur la ligne (cellule PPC) : sures quel que soit l'ordre des colonnes ;
		// lecture des cellules par l'index de l'en-tete en repli seulement.
		var cv = row.querySelector('td.advtpppc');
		function attr(n) { return cv ? num(cv.getAttribute(n) || '') : null; }
		if (k === 'qty') { var aq = attr('data-advtp-qty'); if (aq !== null) { return String(aq); } var v = at(HDR.qty); return v === null ? '' : String(v); }
		if (k === 'r') { var ar = attr('data-advtp-remise'); if (ar !== null) { return String(Math.round(ar * 100) / 100); } var v = at(HDR.r); return v === null ? '' : String(v); }
		if (k === 'p') {
			// Valeur proposee = le prix ACTUEL de la ligne, pas le tarif du produit (demande de Jose du 26/11) : le
			// prix tarif est sur le bouton « Tarif initial ». Modes 1 et 2 (prix saisi converti en remise, ou remise
			// remise a zero) : prix NET unitaire TTC, total de la ligne divise par la quantite, pour qu'une validation
			// sans changement garde le prix paye. Mode natif 0 (la remise est gardee) : P.U. TTC avant remise.
			var c = row.querySelector('td.advtpppc');
			if (PDMODE === 0) {
				var au = attr('data-advtp-unit');
				if (au !== null && au > 0) { return String(Math.round(au * 100) / 100); }
			} else {
				var an = attr('data-advtp-netunit');
				if (an !== null && an > 0) { return String(Math.round(an * 100) / 100); }
			}
			var tot = at(HDR.ttc), q = at(HDR.qty);
			if (PDMODE === 0) {
				var pu0 = c ? num(c.getAttribute('data-advtp-puttc') || '') : null;
				if (pu0 !== null && pu0 > 0) { return String(Math.round(pu0 * 100) / 100); }
				var r0 = at(HDR.r);
				if (tot !== null && q && (r0 === null || r0 < 100)) { return String(Math.round((tot / q / (1 - (r0 || 0) / 100)) * 100) / 100); }
			}
			if (tot !== null && q) { return String(Math.round((tot / q) * 100) / 100); }
			if (tot !== null) { return String(tot); }
			// Repli sans colonne de total lisible : le tarif de la ligne (promo, sinon prix du client, sinon P.U.).
			var base = c ? num(c.getAttribute('data-advtp-basettc') || '') : null;
			var promo = c ? num(c.getAttribute('data-advtp-promottc') || '') : null;
			if (promo !== null && promo > 0 && (base === null || promo < base)) { return String(Math.round(promo * 100) / 100); }
			if (base !== null && base > 0) { return String(Math.round(base * 100) / 100); }
			var pu = c ? num(c.getAttribute('data-advtp-puttc') || '') : null;
			return (pu !== null && pu > 0) ? String(Math.round(pu * 100) / 100) : '';
		}
		return '';
	}
	function show(k) {
		kind = k; open = true;
		openR = parseFloat(currentVal('r')) || 0;
		openUnit = parseFloat(currentVal('p')) || 0;
		value = currentVal(k); fresh = (value !== '');
		window.__advtpDbg = { PDMODE: PDMODE, openR: openR, openUnit: openUnit, kind: k };
		jQuery('#advtpEditTitle').text(LABELS[k]);
		jQuery('#advtpEditLine').text(lineText('\n'));
		jQuery('#advtpEditHint').text(k === 'r' ? '100 % = gratuit' : '');
		// Bouton « Tarif initial » : il porte le prix officiel de la ligne (tarif du client, ou promotion), celui
		// qu'elle retrouve quand on le touche.
		var ti = (k !== 'qty') ? tarifInitial() : null;
		jQuery('#advtpEditReset').toggle(!!ti);
		if (ti) {
			jQuery('#advtpEditReset').html('<span style="font-size:.8em;">' + RESETLBL + '</span><br><b class="advtp-resetamt">' + money(ti.base * (1 - ti.remise / 100)) + '</b>');
		}
		editing = false;
		jQuery('#advtpEditInp').hide(); jQuery('#advtpEditVal').show();
		paint();
		jQuery('#advtpEdit').css('display', 'flex');
	}
	function close() {
		open = false; value = ''; bulkCb = null;
		jQuery('#advtpEdit').hide();
	}
	function paint() {
		if (editing) { jQuery('#advtpEditInp').val(value); return; }
		jQuery('#advtpEditVal').text(value === '' ? ' ' : value + (kind === 'r' ? ' %' : ''));
	}
	function sanitize(v) {
		v = String(v).replace(/,/g, '.').replace(/[^0-9.]/g, '');
		var i = v.indexOf('.');
		if (i >= 0) { v = v.slice(0, i + 1) + v.slice(i + 1).replace(/\./g, ''); }
		if (kind === 'r' && parseFloat(v) > 100) { v = '100'; }
		return v;
	}
	function enterEdit() {
		if (editing) { return; }
		editing = true; fresh = false;
		jQuery('#advtpEditVal').hide();
		var el = document.getElementById('advtpEditInp');
		el.value = value; el.style.display = '';
		el.focus(); el.select();
	}
	function exitEdit(commit) {
		if (!editing) { return; }
		var el = document.getElementById('advtpEditInp');
		if (commit) { value = sanitize(el.value); }
		editing = false;
		el.style.display = 'none';
		jQuery('#advtpEditVal').show();
		paint();
	}
	function append(k) {
		if (k === '⌫') { value = value.slice(0, -1); fresh = false; paint(); return; }
		if (fresh && (k === '.' || k === ',' || /^[0-9]$/.test(k))) { value = ''; fresh = false; }
		if (k === '.' || k === ',') {
			if (value.indexOf('.') >= 0) { return; }
			value = (value === '' ? '0' : value) + '.';
			paint(); return;
		}
		if (/^[0-9]$/.test(k)) {
			value += k;
			// Remise : jamais plus de 100 % (100 = gratuit)
			if (kind === 'r' && parseFloat(value) > 100) { value = '100'; }
			paint();
		}
	}
	function freshToken() {
		// Le jeton CSRF tourne a chaque requete : on prend toujours le plus recent, present dans le
		// fragment #poslines rendu par le dernier appel (URLs du module), sinon celui du chargement.
		var m = (jQuery('#poslines').html() || '').match(/token=([a-f0-9]{32,})/);
		return m ? m[1] : TOKEN;
	}
	function urlFor(k, val) {
		return 'invoice.php?action=' + ACTIONS[k] + '&token=' + freshToken() + '&place=' + place + '&idline=' + selectedline + '&number=' + encodeURIComponent(val);
	}
	function validate() {
		if (editing) { exitEdit(true); }
		if (bulkCb) { var cb = bulkCb, bv = value; close(); if (bv !== '') { cb(bv); } return; }
		if (value === '' || typeof selectedline === 'undefined' || !selectedline) { close(); return; }
		if (kind === 'p' && PDMODE === 2) {
			// Convertir : le prix catalogue reste, le prix saisi devient un % de remise.
			// La base est TOUJOURS le prix de reference (PPC) affiche sur la ligne. A defaut de
			// colonne PPC, on retombe sur l'ancien calcul : unitaire net de remise / (1 - r/100),
			// indeterminable si r = 100.
			// Base de conversion : le PU reel de la ligne d abord (mode "prix boutique fixe",
			// PecheCenter), sinon la colonne PPC (mode "ligne au PPC", Argonaute), sinon
			// reconstruction depuis le net et la remise.
			var catal = 0;
			var rowsel = document.getElementById(String(selectedline));
			var csel = rowsel ? rowsel.querySelector('td.advtpppc') : null;
			if (csel) { catal = num(csel.getAttribute('data-advtp-puttc') || '') || 0; }
			if (!catal) { catal = ppcOfSelected(); }
			if (!catal) {
				catal = (openR < 100 && openUnit > 0) ? (openUnit / (1 - openR / 100)) : 0;
			}
			var net = num(value);
			if (catal > 0 && net !== null && net > catal + 0.005) {
				// Prix AU-DESSUS du tarif (demande de Jose du 03/12 : augmenter un prix en caisse) : une remise ne peut pas
				// etre negative (la conversion retombait a 0 %, le prix ne bougeait pas). Le prix saisi devient le prix
				// unitaire de la ligne, remise a zero, en une requete ; « Tarif initial » le remet au prix de la fiche.
				jQuery.getJSON(UPLINE + '?token=' + freshToken() + '&place=' + place + '&idline=' + selectedline + '&number=' + encodeURIComponent(value) + '&remise=0', function (dd) {
					if (dd && dd.ok) { if (typeof Refresh === 'function') { Refresh(); } close(); }
					else { window.advtpAlert((dd && dd.error) ? dd.error : 'Error'); }
				});
				return;
			}
			if (catal > 0 && net !== null) {
				// 4 decimales, comme la remise auto du module : a 2 decimales, 590 sur un PPC de 649 donnait
				// 9,09 % et un net de 590,01. 2 decimales seulement quand le net retombe exactement sur le prix saisi.
				var nr = Math.min(100, Math.max(0, Math.round((1 - net / catal) * 1000000) / 10000));
				var nr2 = Math.round(nr * 100) / 100;
				if (Math.abs(catal * (1 - nr2 / 100) - net) < 0.005) { nr = nr2; }
				jQuery('#poslines').load(urlFor('r', String(nr)), function () { close(); });
				return;
			}
			// catalogue inconnu : repli sur le mode 1.
		}
		if (kind === 'p' && PDMODE >= 1 && openR > 0) {
			// Remise a zero : UNE seule requete (prix + remise ensemble), puis re-rendu natif.
			jQuery.getJSON(UPLINE + '?token=' + freshToken() + '&place=' + place + '&idline=' + selectedline + '&number=' + encodeURIComponent(value) + '&remise=0', function (dd) {
				if (dd && dd.ok) { if (typeof Refresh === 'function') { Refresh(); } close(); }
				else { window.advtpAlert((dd && dd.error) ? dd.error : 'Error'); }
			});
			return;
		}
		jQuery('#poslines').load(urlFor(kind, value), function () { close(); });
	}

	// Tarif initial de la ligne selectionnee : {base, remise} ou null si inconnu.
	function tarifInitial() {
		if (typeof selectedline === 'undefined' || !selectedline) { return null; }
		var row = document.getElementById(String(selectedline));
		var c = row ? row.querySelector('td.advtpppc') : null;
		if (!c) { return null; }
		var base = parseFloat(c.getAttribute('data-advtp-basettc') || '0');
		if (!(base > 0)) { return null; }
		var promo = parseFloat(c.getAttribute('data-advtp-promottc') || '0');
		// 4 decimales comme la remise auto du module : a 2 decimales le net retombe a cote (2589,90 au lieu de 2590).
		var r = (promo > 0 && promo < base) ? Math.round((1 - promo / base) * 1000000) / 10000 : 0;
		// Meme regle que l'ajout de ligne : 2 decimales quand le net retombe exactement sur la cible.
		var r2 = Math.round(r * 100) / 100;
		if (r > 0 && Math.abs(base * (1 - r2 / 100) - promo) < 0.005) { r = r2; }
		return { base: base, remise: r };
	}
	jQuery(document).on('click', '#advtpEditReset', function () {
		var t = tarifInitial();
		if (!t) { close(); return; }
		jQuery.getJSON(UPLINE + '?token=' + freshToken() + '&place=' + place + '&idline=' + selectedline + '&number=' + encodeURIComponent(String(t.base)) + '&remise=' + encodeURIComponent(String(t.remise)), function (dd) {
			if (dd && dd.ok) { if (typeof Refresh === 'function') { Refresh(); } close(); }
			else { window.advtpAlert((dd && dd.error) ? dd.error : 'Error'); }
		});
	});
	// Clavier physique : chiffres, point/virgule, retour arriere, Entree = valider, Echap = annuler.
	jQuery(document).on('keydown', function (e) {
		if (!open) { return; }
		if (e.target && e.target.id === 'advtpEditInp') { return; }
		var k = e.key;
		if (/^[0-9]$/.test(k)) { append(k); }
		else if (k === '.' || k === ',') { append('.'); }
		else if (k === 'Backspace') { append('\u232b'); }
		else if (k === 'Enter') { validate(); }
		else if (k === 'Escape') { close(); }
		else { return; }
		e.preventDefault(); e.stopPropagation();
	});
	jQuery(document).on('click', '#advtpEditVal', enterEdit);
	jQuery(document).on('input', '#advtpEditInp', function () {
		var v = sanitize(this.value);
		if (v !== this.value) { this.value = v; }
	});
	jQuery(document).on('keydown', '#advtpEditInp', function (e) {
		if (e.key === 'Enter') { e.preventDefault(); validate(); }
		else if (e.key === 'Escape') { e.preventDefault(); exitEdit(false); }
	});
	jQuery(document).on('click', '#advtpEdit .advtp-num[data-k]', function () { if (editing) { exitEdit(true); } append(jQuery(this).data('k')); });
	jQuery(document).on('click', '#advtpEditOk', validate);
	jQuery(document).on('click', '#advtpEditCancel', close);
	jQuery(document).on('click', '#advtpEdit', function (e) { if (e.target === this) { close(); } });

	// --- Confirmation stylee generique (remplace le confirm() natif, pattern vendeur) ---
	// Habillage commun des fenetres de message et de confirmation : pastille d'icone, texte lisible, boutons larges.
	function dlgCss() {
		if (document.getElementById('advtpDlgCss')) { return; }
		jQuery('head').append('<style id="advtpDlgCss">'
			+ '.advtp-card.advtp-dlg{box-sizing:border-box;max-width:460px;width:92%;padding:22px 24px 18px;border-radius:14px;}'
			+ '.advtp-dlg-ico{width:52px;height:52px;border-radius:50%;margin:0 auto 12px;display:flex;align-items:center;justify-content:center;font-size:24px;'
			+ 'background:<?php echo $dlg['soft']; ?>;color:<?php echo $dlg['accentdark']; ?>;border:2px solid <?php echo $dlg['border']; ?>;}'
			+ '.advtp-dlg-ico.advtp-warn{background:#fff4e5;color:#b45309;border-color:#f5d4a8;}'
			+ '.advtp-dlg-msg{margin:0 0 18px;font-size:1.15em;line-height:1.45;color:<?php echo $dlg['primary']; ?>;white-space:pre-line;overflow-wrap:anywhere;}'
			+ '.advtp-dlg-btns{display:flex;gap:10px;justify-content:center;flex-wrap:wrap;}'
			+ '.advtp-dlg-btns .advtp-num{min-width:140px;margin:0;padding:14px 18px;border-radius:8px;}'
			+ '</style>');
	}
	window.advtpConfirm = function (msg, onok) {
		dlgCss();
		if (!document.getElementById('advtpConfirmBox')) {
			jQuery('body').append('<div id="advtpConfirmBox" class="advtp-overlay"><div class="advtp-card advtp-dlg"><div class="advtp-dlg-ico"><span class="fa fa-question"></span></div><div id="advtpConfirmMsg" class="advtp-dlg-msg"></div><div class="advtp-dlg-btns"><button type="button" id="advtpConfirmOk" class="advtp-num advtp-ok"><?php echo $ok; ?></button><button type="button" id="advtpConfirmCancel" class="advtp-num"><?php echo $cancel; ?></button></div></div></div>');
			jQuery(document).on('click', '#advtpConfirmCancel', function () { jQuery('#advtpConfirmBox').hide(); });
			jQuery(document).on('click', '#advtpConfirmBox', function (e) { if (e.target === this) { jQuery(this).hide(); } });
		}
		jQuery('#advtpConfirmMsg').text(msg);
		jQuery('#advtpConfirmOk').off('click').on('click', function () { jQuery('#advtpConfirmBox').hide(); if (onok) { onok(); } });
		jQuery('#advtpConfirmBox').css('display', 'flex');
	};
	// --- Choix stylé (fenêtre de la caisse, jamais un dialogue natif) : items = [{key, label, icon, disabled, active,
	//     hint}] ; icon = classe Font Awesome (« fa-receipt ») ; callback(key) au choix, callback(null) a l'annulation
	//     (bouton Annuler, clic hors de la fenetre, Echap). Utilise par l'ecran client (takeposcustomerdisplay). ---
	window.advtpChoose = function (title, items, callback, info) {
		if (!document.getElementById('advtpChooseBox')) {
			// Carte bornee a l'ecran (largeur et hauteur), textes qui passent a la ligne : sur l'ELO, une carte a 92 % de la
			// largeur avec des libelles sur une ligne debordait de l'ecran.
			jQuery('body').append('<div id="advtpChooseBox" class="advtp-overlay"><div class="advtp-card advtp-choosecard"><h3 id="advtpChooseTitle"></h3><div id="advtpChooseInfo"></div><div id="advtpChooseList"></div><div class="advtp-choosefoot"><button type="button" id="advtpChooseCancel" class="advtp-num"><?php echo $cancel; ?></button></div></div></div>'
				+ '<style>#advtpChooseBox .advtp-choosecard{box-sizing:border-box;width:min(560px,94vw);max-width:94vw;max-height:90vh;overflow:auto;padding:18px 20px;text-align:left;}'
				+ '#advtpChooseTitle{margin:0 0 10px;text-align:center;font-size:1.2em;line-height:1.3;white-space:normal;overflow-wrap:anywhere;}'
				+ '#advtpChooseInfo{text-align:center;margin:0 0 10px;}#advtpChooseInfo:empty{display:none;}'
				+ '#advtpChooseInfo .advtp-big{display:block;font-size:2em;font-weight:700;line-height:1.15;}'
				+ '#advtpChooseInfo .advtp-line{display:block;font-size:1em;color:#333;margin-top:4px;white-space:normal;}'
				+ '#advtpChooseInfo .advtp-warn{display:block;margin-top:8px;padding:8px 10px;border-radius:8px;background:#fff4e5;color:#8a4b00;font-size:.95em;white-space:normal;}'
				+ '#advtpChooseInfo.advtp-framed{border:2px solid #4caf50;border-radius:10px;padding:12px 14px;}#advtpChooseInfo.advtp-framed-off{border-color:#c5ccd7;}'
				+ '#advtpChooseInfo .advtp-ihead{display:block;font-size:1.1em;font-weight:600;margin-bottom:4px;}#advtpChooseInfo .advtp-ihead .fa{margin-right:6px;color:#3949ab;}'
				+ '#advtpChooseInfo .advtp-badge{display:inline-block;margin:6px 0 8px;padding:4px 14px;border-radius:6px;color:#fff;font-weight:600;background:#43a047;}'
				+ '#advtpChooseInfo .advtp-badge-used{background:#8a94a6;}#advtpChooseInfo .advtp-badge-ko{background:#c62828;}#advtpChooseInfo .advtp-badge-warn{background:#ef6c00;}'
				+ '#advtpChooseInfo .advtp-kv{display:flex;justify-content:space-between;gap:12px;max-width:340px;margin:2px auto;font-size:.95em;}#advtpChooseInfo .advtp-kv .k{color:#5a6478;}#advtpChooseInfo .advtp-kv .v{font-weight:600;}'
				+ '#advtpChooseList .advtp-choice{box-sizing:border-box;display:flex;align-items:center;gap:12px;width:100%;height:auto !important;min-height:52px;margin:6px 0;padding:10px 14px;'
				+ 'font-size:1.1em;line-height:1.25;text-align:left;white-space:normal !important;overflow-wrap:anywhere;border:1px solid #ccc;border-radius:8px;background:#fff;color:#1d2433;cursor:pointer;float:none;}'
				+ '#advtpChooseList .advtp-choice>span:last-child{flex:1;min-width:0;}'
				+ '#advtpChooseList .advtp-choice .fa,#advtpChooseList .advtp-choice .fas,#advtpChooseList .advtp-choice .far{flex:0 0 1.4em;text-align:center;font-size:1.2em;}'
				+ '#advtpChooseList .advtp-choice.advtp-active{border-width:2px;border-color:currentColor;font-weight:700;}'
				+ '#advtpChooseList .advtp-choice[disabled]{background:#f3f5f8;color:#7a8394;cursor:not-allowed;}'
				+ '#advtpChooseList .advtp-hint{display:block;font-size:.85em;font-weight:400;color:#5a6478;margin-top:3px;white-space:normal;}'
				+ '#advtpChooseBox .advtp-choosefoot{clear:both;text-align:center;margin-top:12px;}</style>');
		}
		var box = jQuery('#advtpChooseBox'), list = jQuery('#advtpChooseList').empty(), inf = jQuery('#advtpChooseInfo').empty(), done = false;
		var finish = function (key) {
			if (done) { return; }
			done = true; box.hide(); jQuery(document).off('keydown.advtpChoose');
			if (typeof callback === 'function') { callback(key); }
		};
		jQuery('#advtpChooseTitle').text(title || '');
		// Bloc d'information facultatif au-dessus des choix : [{text, cls: 'head'|'big'|'badge'|'kv'|'line'|'warn', icon, tone,
		// label}] ; {cls: 'frame', tone: 'ok'|'off'} encadre le bloc (fiche d'un bon, comme la page de scan du module).
		inf.removeClass('advtp-framed advtp-framed-off');
		(info || []).forEach(function (l) {
			if (!l) { return; }
			if (l.cls === 'frame') { inf.addClass('advtp-framed' + (l.tone === 'off' ? ' advtp-framed-off' : '')); return; }
			if (!l.text) { return; }
			if (l.cls === 'head') {
				var hd = jQuery('<span class="advtp-ihead"></span>');
				if (l.icon) { hd.append(jQuery('<span></span>').addClass(/^fa-/.test(l.icon) ? 'fa ' + l.icon : l.icon)); }
				inf.append(hd.append(document.createTextNode(String(l.text))));
			} else if (l.cls === 'badge') {
				inf.append(jQuery('<span class="advtp-badge"></span>').addClass(l.tone ? 'advtp-badge-' + l.tone : '').text(String(l.text)));
			} else if (l.cls === 'kv') {
				inf.append(jQuery('<span class="advtp-kv"></span>').append(jQuery('<span class="k"></span>').text(String(l.label || ''))).append(jQuery('<span class="v"></span>').text(String(l.text))));
			} else {
				inf.append(jQuery('<span></span>').addClass('advtp-' + (l.cls === 'big' || l.cls === 'warn' ? l.cls : 'line')).text(String(l.text)));
			}
		});
		(items || []).forEach(function (it) {
			var b = jQuery('<button type="button" class="advtp-choice"></button>');
			var ic = String(it.icon || '');
			if (ic) { b.append(jQuery('<span></span>').addClass(/^fa-/.test(ic) ? 'fa ' + ic : ic)); }
			var txt = jQuery('<span></span>').text(String(it.label || it.key || ''));
			if (it.hint) { txt.append(jQuery('<span class="advtp-hint"></span>').text(String(it.hint))); }
			b.append(txt);
			if (it.active) { b.addClass('advtp-active'); }
			if (it.disabled) { b.prop('disabled', true); } else { b.on('click', function () { finish(it.key); }); }
			list.append(b);
		});
		jQuery('#advtpChooseCancel').off('click').on('click', function () { finish(null); });
		box.off('click.advtpChoose').on('click.advtpChoose', function (e) { if (e.target === this) { finish(null); } });
		jQuery(document).off('keydown.advtpChoose').on('keydown.advtpChoose', function (e) { if (e.key === 'Escape') { e.preventDefault(); finish(null); } });
		box.css('display', 'flex');
	};
	// --- Message simple (remplace alert()) : un alert() ou un confirm() natif fait sortir l'application installee du
	//     plein ecran sur les caisses Android (ELO), barres Chrome et Android visibles le temps du dialogue. ---
	//     opts = {label, fn} : bouton d'action en plus (OK devient alors « Fermer »). Messages en file : un second message
	//     arrive apres la fermeture du premier. Entree ou Echap ferment.
	var alertQueue = [], alertOpen = false;
	function alertShow(msg, opts) {
		dlgCss();
		if (!document.getElementById('advtpAlertBox')) {
			jQuery('body').append('<div id="advtpAlertBox" class="advtp-overlay"><div class="advtp-card advtp-dlg"><div class="advtp-dlg-ico advtp-warn"><span class="fa fa-exclamation"></span></div><div id="advtpAlertMsg" class="advtp-dlg-msg"></div><div class="advtp-dlg-btns"><button type="button" id="advtpAlertAct" class="advtp-num advtp-ok"></button><button type="button" id="advtpAlertOk" class="advtp-num advtp-ok">OK</button></div></div></div>');
		}
		alertOpen = true;
		jQuery('#advtpAlertMsg').text(String(msg));
		var act = jQuery('#advtpAlertAct'), okb = jQuery('#advtpAlertOk');
		if (opts && opts.label && typeof opts.fn === 'function') {
			act.text(opts.label).show().off('click').on('click', function () { alertClose(); opts.fn(); });
			okb.text('<?php echo $closelbl; ?>').removeClass('advtp-ok');
		} else {
			act.hide().off('click');
			okb.text('OK').addClass('advtp-ok');
		}
		okb.off('click').on('click', alertClose);
		jQuery(document).off('keydown.advtpAlert').on('keydown.advtpAlert', function (e) {
			if (e.key === 'Escape' || e.key === 'Enter') { e.preventDefault(); alertClose(); }
		});
		jQuery('#advtpAlertBox').css('display', 'flex');
		setTimeout(function () { (act.is(':visible') ? act : okb).trigger('focus'); }, 0);
	}
	function alertClose() {
		jQuery('#advtpAlertBox').hide();
		jQuery(document).off('keydown.advtpAlert');
		alertOpen = false;
		if (alertQueue.length) { var n = alertQueue.shift(); alertShow(n[0], n[1]); }
	}
	window.advtpAlert = function (msg, opts) {
		if (alertOpen) { alertQueue.push([msg, opts]); return; }
		alertShow(msg, opts);
	};
	// alert() natif de TakePOS (client obligatoire, clonage de ticket, imprimante...) remplace par la fenetre du module.
	// Le message « choisissez un client » propose directement la liste des clients. Les fenetres en iframe (Reglement,
	// liste des clients) gardent leur propre alert().
	if (!window.__advtpNativeAlert) {
		window.__advtpNativeAlert = window.alert;
		window.alert = function (m) {
			var s = String(m === undefined || m === null ? '' : m);
			if (s === '<?php echo $noclient; ?>' && typeof window.Customer === 'function') {
				window.advtpAlert(s, { label: '<?php echo $choosecust; ?>', fn: function () { window.Customer(); } });
			} else {
				window.advtpAlert(s);
			}
		};
	}

	// --- Saisie dans les cellules des lignes (js/linecells.js.php) : valeur actuelle et enregistrement par le
	//     meme chemin que la fenetre (conversion prix -> remise, remise remise a zero...). ---
	window.advtpLineValue = function (k) { return currentVal(k); };
	window.advtpLineApply = function (k, v) {
		if (typeof selectedline === 'undefined' || !selectedline || (k !== 'qty' && k !== 'p' && k !== 'r')) { return false; }
		kind = k; editing = false; open = true;
		openR = parseFloat(currentVal('r')) || 0;
		openUnit = parseFloat(currentVal('p')) || 0;
		value = sanitize(v);
		validate();
		// Requete partie : la fenetre (jamais ouverte ici) ne doit pas capter les touches suivantes.
		open = false;
		return true;
	};
	// Selection de plusieurs lignes (js/multisel.js.php) : meme fenetre et meme pave, pour un seul chiffre applique a
	// toutes les lignes choisies (sous-titre : nombre de lignes ; pas de « Tarif initial »).
	window.advtpEditBulk = function (k, subtitle, cb) {
		kind = k; open = true; openR = 0; openUnit = 0; value = ''; fresh = false; bulkCb = cb;
		jQuery('#advtpEditTitle').text(LABELS[k]);
		jQuery('#advtpEditLine').text(subtitle);
		jQuery('#advtpEditHint').text(k === 'r' ? '100 % = gratuit' : '');
		jQuery('#advtpEditReset').hide();
		editing = false;
		jQuery('#advtpEditInp').hide(); jQuery('#advtpEditVal').show();
		paint();
		jQuery('#advtpEdit').css('display', 'flex');
	};
	// Pave en mode natif (saisie au clic seule) : la fenetre n'est chargee que pour son enregistrement.
	if (window.__advtpEditApiOnly) { return; }

	// --- Surcharge de Edit() : qty/p/r ouvrent la modale ; pendant qu'elle est ouverte,
	//     le pave numerique principal alimente aussi la saisie. Le reste part au natif. ---
	var nativeEdit = window.Edit;
	window.Edit = function (k) {
		if (open) {
			if (k === 'c') { close(); return; }
			if (k === 'qty' || k === 'p' || k === 'r') { validate(); return; } // OK depuis le pave
			append(String(k));
			return;
		}
		// C (option) : remet la ligne selectionnee a ses valeurs d'ajout, apres confirmation. Sans ligne : natif.
		if (k === 'c' && RESETC && typeof selectedline !== 'undefined' && selectedline) {
			var lid = selectedline;
			var lt = lineText(' — ');
			window.advtpConfirm(RESETMSG.replace('__ADVTPLINE__', lt), function () {
				jQuery.getJSON(RESETURL + '?token=' + freshToken() + '&place=' + place + '&idline=' + lid, function (dd) {
					if (dd && dd.ok) { if (typeof nativeEdit === 'function') { nativeEdit('c'); } else if (typeof Refresh === 'function') { Refresh(); } }
					else { window.advtpAlert((dd && dd.error) ? dd.error : 'Error'); }
				});
			});
			return;
		}
		if (k === 'qty' || k === 'p' || k === 'r') {
			if (typeof selectedtext === 'undefined' || typeof selectedline === 'undefined' || !selectedline) {
				return; // pas de ligne selectionnee (comportement natif)
			}
			show(k);
			return;
		}
		if (typeof nativeEdit === 'function') { return nativeEdit(k); }
	};
})();
