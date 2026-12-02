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
 * \file    js/cashclose.js.php
 * \ingroup advancedtakepos
 * \brief   Ouverture et cloture de caisse facon Kezia (ADVANCEDTAKEPOS_CLOSING_AID), dans les fenetres du coeur
 *          (compta/cashcontrol/cashcontrol_card.php, ouvertes par TakePOS en iframe colorbox). Les deux fenetres ont la
 *          meme coque : en-tete (titre, date, caisses), cartes, barre d'action fixe en bas (resultat + bouton principal).
 *          Le formulaire du coeur reste en coulisse : c'est lui qui enregistre (ouverture, cloture legale, blockedlog).
 *          - Ouverture : l'etape de choix (module, caisse, date) est passee ; grille des billets et pieces preremplie
 *            avec le fond laisse a la derniere cloture du tiroir ; son total devient le montant d'ouverture.
 *          - Cloture (le menu TakePOS ouvre directement le formulaire) : decompte des especes (colonnes Ouverture et
 *            Laisse, fond laisse, remise en coffre), pointage cartes et cheques, autres modes, recapitulatif et montants
 *            enregistres par caisse. Tiroir commun (ADVANCEDTAKEPOS_DRAWER_GROUP) : une cloture pour toutes les caisses
 *            du tiroir, les autres declarent leur theorique, la caisse principale porte l'ecart.
 *          - Fiche cloturee : rappel du resultat et impression du decompte.
 *          Essai a blanc depuis la console de la caisse : window.advtpCCDry = 1 (rien n'est enregistre ni cloture).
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

$langs->loadLangs(array('main', 'bills', 'companies', 'cashdesk', 'advancedtakepos@advancedtakepos'));
$t = array();
foreach (array('AdvTakeposCCTitle', 'AdvTakeposCCTitleOne', 'AdvTakeposCCHint', 'AdvTakeposCCCash', 'AdvTakeposCCNotes', 'AdvTakeposCCCoins',
	'AdvTakeposCCCounted', 'AdvTakeposCCTheo', 'AdvTakeposCCReal', 'AdvTakeposCCGap', 'AdvTakeposCCOpening', 'AdvTakeposCCCashIn', 'AdvTakeposCCKept',
	'AdvTakeposCCToSafe', 'AdvTakeposCCCards', 'AdvTakeposCCCheques', 'AdvTakeposCCOthers', 'AdvTakeposCCChecked', 'AdvTakeposCCCheckAll',
	'AdvTakeposCCNone', 'AdvTakeposCCSummary', 'AdvTakeposCCPrint', 'AdvTakeposCCAuto', 'AdvTakeposCCStatusOpen', 'AdvTakeposCCStatusClosed',
	'AdvTakeposCCStatusNone', 'AdvTakeposCCMainGap', 'AdvTakeposCCNoCount', 'AdvTakeposCCYes', 'AdvTakeposCCNo', 'AdvTakeposCCLoadError',
	'AdvTakeposCCDry', 'AdvTakeposCCDenom', 'AdvTakeposCCAtOpening', 'AdvTakeposCCCountedCol', 'AdvTakeposCCKeptCol', 'AdvTakeposCCCoinsFromOpening',
	'AdvTakeposCCOpenTitle', 'AdvTakeposCCOpenHint', 'AdvTakeposCCPrevKept', 'AdvTakeposCCPrevGap', 'AdvTakeposCCOpenGo', 'AdvTakeposCCCloseGo',
	'AdvTakeposCCCloseGoDrawer', 'AdvTakeposCCCancel', 'AdvTakeposCCFund', 'AdvTakeposCCZeroFund', 'AdvTakeposCCCashGap', 'AdvTakeposCCAllGap',
	'AdvTakeposCCPlan', 'AdvTakeposCCClosedTitle', 'AdvTakeposCCCloseWin', 'AdvTakeposCCFundHint', 'AdvTakeposCCPlanHint', 'AdvTakeposCCDrawerOpenHint',
	'AdvTakeposCCLastClose', 'AdvTakeposCCNoLastClose', 'AdvTakeposCCClosedBy',
	'AdvTakeposCMTitle', 'AdvTakeposCMHint', 'AdvTakeposCMIn', 'AdvTakeposCMOut', 'AdvTakeposCMExp', 'AdvTakeposCMInHelp', 'AdvTakeposCMOutHelp',
	'AdvTakeposCMExpHelp', 'AdvTakeposCMAmount', 'AdvTakeposCMReason', 'AdvTakeposCMCategory', 'AdvTakeposCMNew', 'AdvTakeposCMToday', 'AdvTakeposCMNone',
	'AdvTakeposCMNet', 'AdvTakeposCMSaveIn', 'AdvTakeposCMSaveOut', 'AdvTakeposCMSaveExp', 'AdvTakeposCMSaved', 'AdvTakeposCMUndo', 'AdvTakeposCMUndoAsk',
	'AdvTakeposCMUndone', 'AdvTakeposCMClosedMsg', 'AdvTakeposCMNoSafe', 'AdvTakeposCMReasonPh', 'AdvTakeposCMFromSafe', 'AdvTakeposCMToSafe',
	'AdvTakeposCMCancelled', 'AdvTakeposCMToSafeAuto', 'AdvTakeposCMToSafeDone', 'AdvTakeposCMTheoMoves', 'AdvTakeposCMDetail', 'AdvTakeposCMDetailHide',
	'AdvTakeposCMDetailHint', 'AdvTakeposCCCashAmount', 'AdvTakeposCCFundAmount', 'AdvTakeposCCKeptAmount', 'AdvTakeposCCModeDetail', 'AdvTakeposCCModeGlobal',
	'AdvTakeposCCTermPick', 'AdvTakeposCCTermClosed', 'AdvTakeposCCTermTodo', 'AdvTakeposCCResetCount', 'AdvTakeposPmBtn', 'AdvTakeposPmCashList',
	'AdvTakeposRpTitle', 'AdvTakeposZPrintX', 'AdvTakeposZPrintZ', 'AdvTakeposZTickets', 'AdvTakeposZTotalTTC', 'AdvTakeposZTotalHT', 'AdvTakeposZTotalVAT',
	'AdvTakeposZSales', 'AdvTakeposZPayments', 'AdvTakeposZCash', 'AdvTakeposRpPayList', 'AdvTakeposRpCount', 'AdvTakeposRpCashTheo', 'AdvTakeposPmOtherList',
	'AdvTakeposRpSellers', 'AdvTakeposRpSellerPrint', 'AdvTakeposZPeriodBtn', 'AdvTakeposZPeriodPick', 'AdvTakeposZThisMonth', 'AdvTakeposZLastMonth', 'AdvTakeposZThisYear', 'AdvTakeposZLastYear', 'AdvTakeposZBasket',
	'AdvTakeposZInvoiced', 'AdvTakeposRpDepositChip', 'AdvTakeposZPayDeposits') as $k) {
	$t[$k] = $langs->transnoentitiesnoconv($k);
}
// %s remplace par un repere : transnoentitiesnoconv() passe toujours par sprintf.
foreach (array('AdvTakeposCCUnchecked', 'AdvTakeposCCConfirm', 'AdvTakeposCCClosing', 'AdvTakeposCCFailed', 'AdvTakeposCCPrefilled', 'AdvTakeposCCQtyOf', 'AdvTakeposCCKeptAmountHint', 'AdvTakeposCCTermOpen', 'AdvTakeposRpHint', 'AdvTakeposZCredits', 'AdvTakeposZVatRate', 'AdvTakeposZFixes',
	'AdvTakeposZDepositsIn', 'AdvTakeposZDepositsOut') as $k) {
	$t[$k] = $langs->transnoentitiesnoconv($k, '__X__');
}
foreach (array('Total', 'Hour', 'Ref', 'Customer', 'Amount', 'PaymentMode', 'Cash', 'Error', 'Terminal') as $k) {
	$t[$k] = $langs->transnoentitiesnoconv($k);
}
$url = dol_buildpath('/advancedtakepos/ajax/cashclose.php', 1);
$moveurl = dol_buildpath('/advancedtakepos/ajax/cashmove.php', 1);
$term = empty($_SESSION['takeposterminal']) ? 0 : (int) $_SESSION['takeposterminal'];
$card = DOL_URL_ROOT.'/compta/cashcontrol/cashcontrol_card.php';
$posindex = DOL_URL_ROOT.'/takepos/index.php';
$cur = $langs->getCurrencySymbol($conf->currency);
dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
$brand = advtpBrand();
?>
(function () {
	if (window.__advtpCashClose) { return; }
	window.__advtpCashClose = 1;

	var URL = <?php echo json_encode($url); ?>, CARD = <?php echo json_encode($card); ?>, CUR = <?php echo json_encode($cur); ?>;
	var POSINDEX = <?php echo json_encode($posindex); ?>;
	var TOKEN = <?php echo json_encode(newToken()); ?>;
	var MOVEURL = <?php echo json_encode($moveurl); ?>, TERM = <?php echo (int) $term; ?>, MOVES_ON = <?php echo getDolGlobalInt('ADVANCEDTAKEPOS_CASH_MOVES') == 1 ? 1 : 0; ?>;
	var CLOSING_ON = <?php echo getDolGlobalInt('ADVANCEDTAKEPOS_CLOSING_AID') == 1 ? 1 : 0; ?>;
	// Changer le mode de paiement depuis la cloture (js/paymode.js.php, charge par la caisse) : bouton sur chaque paiement.
	var PAYFIX = <?php echo (getDolGlobalInt('ADVANCEDTAKEPOS_PAYMODE_FIX', 1) == 1 && $user->hasRight('facture', 'creer')) ? 1 : 0; ?>;
	function chgBtn(p) {
		return PAYFIX && p.fid ? '<button type="button" class="cc-b xs" data-chg="' + p.id + '" data-fac="' + p.fid + '" title="' + esc(T.AdvTakeposPmBtn) + '" aria-label="' + esc(T.AdvTakeposPmBtn + ' ' + p.ref) + '"><span class="fa fa-random" aria-hidden="true"></span></button>' : '';
	}
	// Especes : decompte des billets et pieces, ou montant global. Mode par defaut = ADVANCEDTAKEPOS_CASH_COUNT_DETAIL ;
	// le caissier bascule dans la fenetre (bouton), son dernier choix est garde sur ce poste.
	var GLOBAL_DEFAULT = <?php echo getDolGlobalInt('ADVANCEDTAKEPOS_CASH_COUNT_DETAIL', 1) == 1 ? 'false' : 'true'; ?>;
	var GLOBAL = (function () { try { var v = window.localStorage.getItem('advtpCCMode'); if (v === 'g') { return true; } if (v === 'd') { return false; } } catch (e) {} return GLOBAL_DEFAULT; })();
	function modeBtn() { return '<button type="button" class="cc-b sm" id="ccModeSw"></button>'; }
	// Remise a zero du decompte des billets et pieces (ouverture et cloture), visible en mode detaille seulement.
	function resetBtn() { return '<button type="button" class="cc-b sm cc-mode-d" id="ccResetDen">' + esc(T.AdvTakeposCCResetCount) + '</button> '; }
	// Applique le mode a la fenetre : blocs visibles et libelle du bouton.
	function paintMode(panel) {
		panel.classList.toggle('cc-global', GLOBAL);
		var b = panel.querySelector('#ccModeSw');
		if (b) { b.textContent = GLOBAL ? T.AdvTakeposCCModeDetail : T.AdvTakeposCCModeGlobal; }
	}
	function setMode(panel, g) {
		GLOBAL = !!g;
		try { window.localStorage.setItem('advtpCCMode', GLOBAL ? 'g' : 'd'); } catch (e) {}
		paintMode(panel);
	}
	var T = <?php echo json_encode($t, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
	var NOTES = [500, 200, 100, 50, 20, 10, 5], COINS = [2, 1, 0.5, 0.2, 0.1, 0.05, 0.02, 0.01];
	var KEYS = {cash: 'LIQ', card: 'CB', cheque: 'CHQ'};

	function r2(n) { n = +n || 0; return Math.round((n + (n >= 0 ? 1e-9 : -1e-9)) * 100) / 100; }
	function fmt(n) {
		n = r2(n);
		var s = Math.abs(n).toFixed(2).split('.');
		s[0] = s[0].replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
		return (n < 0 ? '−' : '') + s[0] + ',' + s[1] + ' ' + CUR;
	}
	function sfmt(n) { n = r2(n); return (n > 0 ? '+' : '') + fmt(n); }
	function num(v) {
		v = String(v == null ? '' : v).replace(/[\s  ]/g, '').replace(',', '.');
		var f = parseFloat(v);
		return isNaN(f) ? 0 : f;
	}
	function dec(n) { return r2(n).toFixed(2).replace('.', ','); }
	function esc(s) {
		return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) { return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[c]; });
	}
	function denLabel(v) { return v >= 1 ? (v + ' ' + CUR) : (Math.round(v * 100) + ' c'); }
	function gapCls(g) { return r2(g) === 0 ? 'ok' : 'ko'; }
	function gapHtml(g) { return '<span class="cc-gap ' + gapCls(g) + '">' + sfmt(g) + '</span>'; }
	function isDry() { return !!window.advtpCCDry; }

	/* --- Style commun des fenetres d'ouverture et de cloture --- */
	// Couleurs de marque (reglages Advanced TakePOS) : principale pour les boutons, accent pour les icones et le focus.
	var BR = <?php echo json_encode($brand); ?>;
	var CSS = ':root{--cc-ink:#1d2433;--cc-mute:#5a6478;--cc-line:#dde2ea;--cc-wash:#f3f5f8;--cc-paper:#fff;--cc-sea:' + BR.primary + ';--cc-sea2:' + BR.primary2 + ';'
		+ '--cc-accent:' + BR.accentdark + ';--cc-soft:' + (BR.set ? BR.soft : '#e8f3f7') + ';--cc-onsea:' + BR.onprimary + ';'
		+ '--cc-ok:#1f7a4a;--cc-ko:#b3261e;--cc-okbg:#e7f4ec;--cc-ring:' + BR.ring + '}'
		+ 'body.advtp-cc-on .fiche>.tabs,body.advtp-cc-on .fiche>.tabBar,body.advtp-cc-on .fiche>.tabsAction,body.advtp-cc-on .fiche>table.table-fiche-title,'
		+ 'body.advtp-cc-on form.advtp-cc-core{display:none !important}'
		+ 'body.advtp-cc-hold{visibility:hidden}'
		// #id-right est une cellule de tableau qui se reduit a son contenu : pleine largeur pour nos ecrans.
		+ 'body.advtp-cc-on #id-right{display:block !important;width:auto !important}body.advtp-cc-on .fiche{margin:0 6px !important}'
		+ '#advtpCC{color:var(--cc-ink);font-size:15px;line-height:1.35;max-width:1180px;margin:0 auto}'
		+ '#advtpCC *{box-sizing:border-box}'
		+ '#advtpCC.cc-global .cc-mode-d,#advtpCC:not(.cc-global) .cc-mode-g{display:none !important}'
		+ '#advtpCC .cc-hd{display:flex;justify-content:space-between;align-items:flex-start;gap:12px;padding:2px 2px 12px;margin-bottom:14px;border-bottom:1px solid var(--cc-line)}'
		+ '#advtpCC h2{font-size:21px;font-weight:600;margin:0;display:flex;align-items:center;gap:10px;color:var(--cc-ink)}'
		+ '#advtpCC h2 .fa{color:var(--cc-accent);font-size:19px}'
		+ '#advtpCC .cc-date{color:var(--cc-mute);font-size:14px;white-space:nowrap;padding-top:5px}'
		+ '#advtpCC .cc-chips{display:flex;flex-wrap:wrap;gap:6px;margin-top:9px}'
		+ '#advtpCC .cc-chip{display:inline-flex;align-items:baseline;gap:6px;border:1px solid var(--cc-line);border-radius:999px;padding:3px 11px;font-size:13px;background:var(--cc-paper)}'
		+ '#advtpCC .cc-chip b{font-weight:600}#advtpCC .cc-chip span{color:var(--cc-mute)}#advtpCC .cc-chip.main{border-color:var(--cc-sea)}'
		+ '#advtpCC .cc-chip i{font-style:normal;color:var(--cc-accent);font-size:12px}'
		+ '#advtpCC .cc-hint{color:var(--cc-mute);font-size:13px;margin-top:7px;max-width:72ch}'
		+ '#advtpCC .cc-terms-l{flex-basis:100%;color:var(--cc-mute);font-size:12px;margin-top:2px}'
		+ '#advtpCC .cc-terms{flex-basis:100%;display:flex;flex-wrap:wrap;gap:8px}'
		+ '#advtpCC .cc-term-b{font:inherit;display:flex;flex-direction:column;align-items:flex-start;justify-content:center;gap:3px;min-width:140px;min-height:56px;'
		+ 'padding:7px 14px;border:1px solid #c5ccd7;border-radius:10px;background:var(--cc-paper);color:var(--cc-ink);cursor:pointer;text-align:left}'
		+ '#advtpCC .cc-term-b b{font-size:15px;font-weight:600;display:flex;align-items:center;gap:7px}#advtpCC .cc-term-b b .fa{color:var(--cc-accent);font-size:13px}'
		+ '#advtpCC .cc-term-b .st{font-size:12px;color:var(--cc-mute);display:inline-flex;align-items:center;gap:6px}'
		+ '#advtpCC .cc-term-b .st::before{content:"";width:8px;height:8px;border-radius:50%;background:#c5ccd7;flex:none}'
		+ '#advtpCC .cc-term-b.st-open .st::before{background:var(--cc-ok)}#advtpCC .cc-term-b.st-closed .st::before{background:var(--cc-mute)}'
		+ '#advtpCC .cc-term-b.on{border:2px solid var(--cc-sea);background:var(--cc-soft);padding:6px 13px;cursor:default}'
		+ '#advtpCC .cc-term-b.on .st::before{background:var(--cc-accent)}#advtpCC .cc-term-b.busy{opacity:.6}'
		+ '#advtpCC .cc-term-b:not(.on):hover{border-color:var(--cc-sea)}#advtpCC .cc-term-b:focus-visible{outline:3px solid var(--cc-ring);outline-offset:1px}'
		+ '@media (max-width:600px){#advtpCC .cc-term-b{min-width:calc(50% - 4px);flex:1 1 calc(50% - 4px)}}'
		+ '#advtpCC .cc-grid{display:grid;grid-template-columns:minmax(330px,1fr) minmax(330px,1.15fr);gap:14px;align-items:start}'
		+ '#advtpCC .cc-grid.one{grid-template-columns:minmax(0,640px)}'
		+ '#advtpCC .cc-col{display:flex;flex-direction:column;gap:14px;min-width:0}'
		+ '#advtpCC .cc-card{background:var(--cc-paper);border:1px solid var(--cc-line);border-radius:10px;padding:12px 14px}'
		+ '#advtpCC h3{font-size:15px;font-weight:600;margin:0 0 10px;display:flex;justify-content:space-between;align-items:center;gap:8px;color:var(--cc-ink)}'
		+ '#advtpCC table{border-collapse:collapse;width:100%}'
		+ '#advtpCC td,#advtpCC th{padding:4px 5px;text-align:left;font-weight:normal;vertical-align:middle;border-bottom:1px solid #eef1f5}'
		+ '#advtpCC th{color:var(--cc-mute);font-size:12px}'
		+ '#advtpCC .r{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}#advtpCC .c{text-align:center}'
		+ '#advtpCC tr.cc-grp td{color:var(--cc-mute);font-size:12px;padding-top:10px;border-bottom:1px solid var(--cc-line)}'
		+ '#advtpCC .cc-dt td.cc-v{font-weight:600;white-space:nowrap}#advtpCC .cc-dt td.cc-ref{color:var(--cc-mute)}#advtpCC .cc-dt td.sub{color:var(--cc-mute);font-size:13px}'
		+ '#advtpCC .cc-dt input{width:66px;height:44px;text-align:center;font-size:18px;font-variant-numeric:tabular-nums;border:1px solid #c5ccd7;border-radius:8px;background:var(--cc-paper);color:var(--cc-ink)}'
		+ '#advtpCC .cc-dt input.cc-keep{background:var(--cc-wash)}#advtpCC .cc-dt input.cc-man{border-color:var(--cc-sea);background:var(--cc-paper)}'
		+ '#advtpCC .cc-sum td{border-bottom:0;padding:3px 5px}#advtpCC tr.cc-tot td{border-top:1px solid var(--cc-line);font-weight:600;padding-top:7px}'
		+ '#advtpCC .cc-gap.ok{color:var(--cc-ok);font-weight:600}#advtpCC .cc-gap.ko{color:var(--cc-ko);font-weight:600}'
		+ '#advtpCC .cc-muted{color:var(--cc-mute);font-size:13px}'
		+ '#advtpCC .cc-list{max-height:260px;overflow:auto;border:1px solid #eef1f5;border-radius:8px}'
		+ '#advtpCC .cc-list tr{cursor:pointer}#advtpCC .cc-list tr.on{background:var(--cc-okbg)}#advtpCC .cc-list td{height:42px}'
		+ '#advtpCC .cc-list input{width:22px;height:22px;margin:0;cursor:pointer;accent-color:var(--cc-accent)}'
		+ '#advtpCC .cc-term{color:var(--cc-mute);font-size:12px}'
		+ '#advtpCC input.cc-amt{width:104px;height:40px;text-align:right;font-size:16px;padding:0 8px;border:1px solid #c5ccd7;border-radius:8px;font-variant-numeric:tabular-nums}'
		+ '#advtpCC .cc-b{font:inherit;font-size:16px;min-height:46px;padding:0 18px;border-radius:8px;border:1px solid #c5ccd7;background:var(--cc-paper);color:var(--cc-ink);cursor:pointer;white-space:nowrap}'
		+ '#advtpCC .cc-b.go{background:var(--cc-sea);border-color:var(--cc-sea);color:var(--cc-onsea);font-weight:600}#advtpCC .cc-b.go:hover{background:var(--cc-sea2)}'
		+ '#advtpCC .cc-b.sm{min-height:34px;font-size:13px;padding:0 12px}'
		+ '#advtpCC .cc-b.xs{min-height:34px;min-width:40px;font-size:14px;padding:0 10px;color:var(--cc-accent)}'
		+ '#advtpCC .cc-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:10px;margin-bottom:14px}'
		+ '#advtpCC .cc-kpi{background:var(--cc-wash);border:1px solid var(--cc-line);border-radius:10px;padding:10px 12px;display:flex;flex-direction:column;gap:4px;min-width:0}'
		+ '#advtpCC .cc-kpi span{color:var(--cc-mute);font-size:13px}#advtpCC .cc-kpi b{font-size:22px;font-weight:700;font-variant-numeric:tabular-nums;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}'
		+ '#advtpCC .cc-kpi.main{background:var(--cc-sea);border-color:var(--cc-sea)}#advtpCC .cc-kpi.main span,#advtpCC .cc-kpi.main b{color:var(--cc-onsea)}'
		+ '#advtpCC .cc-modebar{display:flex;height:10px;border-radius:5px;overflow:hidden;background:var(--cc-wash);margin:2px 0 10px}#advtpCC .cc-modebar i{display:block;height:100%}'
		+ '#advtpCC .cc-dot{display:inline-block;width:10px;height:10px;border-radius:3px;margin-right:7px;vertical-align:middle}'
		+ '@media (max-width:700px){#advtpCC .cc-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}#advtpCC .cc-kpi b{font-size:19px}}'
		+ '#advtpCC details.cc-cashtk>summary{cursor:pointer;font-size:15px;font-weight:600;min-height:32px;display:flex;align-items:center;gap:8px}'
		+ '#advtpCC details.cc-cashtk[open]>summary{margin-bottom:8px}'
		+ '#advtpCC input:focus-visible,#advtpCC .cc-b:focus-visible,#advtpCCOv button:focus-visible{outline:3px solid var(--cc-ring);outline-offset:1px}'
		+ '#advtpCC .cc-foot{position:sticky;bottom:0;z-index:5;margin-top:16px;background:var(--cc-paper);border-top:2px solid var(--cc-line);'
		+ 'padding:10px 4px calc(10px + env(safe-area-inset-bottom));display:flex;align-items:center;gap:14px 22px;flex-wrap:wrap}'
		+ '#advtpCC .cc-verdict .l{display:block;font-size:12px;color:var(--cc-mute)}'
		+ '#advtpCC .cc-verdict .v{display:block;font-size:27px;font-weight:700;line-height:1.1;font-variant-numeric:tabular-nums}'
		+ '#advtpCC .cc-verdict .v.ok{color:var(--cc-ok)}#advtpCC .cc-verdict .v.ko{color:var(--cc-ko)}'
		+ '#advtpCC .cc-figs{display:flex;gap:6px 20px;flex-wrap:wrap}#advtpCC .cc-figs div{font-size:12px;color:var(--cc-mute)}'
		+ '#advtpCC .cc-figs b{display:block;font-size:15px;color:var(--cc-ink);font-weight:600;font-variant-numeric:tabular-nums}'
		+ '#advtpCC .cc-actions{margin-left:auto;display:flex;flex-wrap:wrap;justify-content:flex-end;gap:10px}'
		+ '#advtpCC a.cc-b{display:inline-flex;align-items:center;justify-content:center;text-decoration:none}#advtpCC a.cc-b:hover{text-decoration:none;background:var(--cc-wash)}'
		+ '#advtpCC .cc-done{display:flex;align-items:center;gap:14px 22px;flex-wrap:wrap}'
		+ '#advtpCC .cc-seg{display:grid;grid-template-columns:repeat(3,1fr);gap:8px;margin-bottom:12px}'
		+ '#advtpCC .cc-seg button{font:inherit;font-size:15px;min-height:56px;border-radius:10px;border:1px solid #c5ccd7;background:var(--cc-paper);color:var(--cc-ink);cursor:pointer;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:2px}'
		+ '#advtpCC .cc-seg button .fa{font-size:17px;color:var(--cc-mute)}#advtpCC .cc-seg button[aria-pressed=true]{border:2px solid var(--cc-sea);background:var(--cc-soft);font-weight:600}'
		+ '#advtpCC .cc-seg button[aria-pressed=true] .fa{color:var(--cc-accent)}#advtpCC .cc-seg button:disabled{opacity:.45;cursor:not-allowed}'
		+ '#advtpCC .cc-field{display:block;margin:0 0 12px}#advtpCC .cc-field>span{display:block;font-size:13px;color:var(--cc-mute);margin-bottom:4px}'
		+ '#advtpCC .cc-field input,#advtpCC .cc-field select{width:100%;height:46px;font:inherit;font-size:17px;padding:0 12px;border:1px solid #c5ccd7;border-radius:8px;background:var(--cc-paper);color:var(--cc-ink);box-sizing:border-box}'
		+ '#advtpCC .cc-field input.cc-big{font-size:26px;height:56px;font-weight:600;text-align:right;font-variant-numeric:tabular-nums}'
		+ '#advtpCC .cc-note{font-size:13px;color:var(--cc-mute);background:var(--cc-wash);border-radius:8px;padding:8px 10px;margin:0 0 12px}'
		+ '#advtpCC .cc-msg{font-size:14px;border-radius:8px;padding:8px 10px;margin:0 0 12px}#advtpCC .cc-msg.ok{background:var(--cc-okbg);color:var(--cc-ok)}#advtpCC .cc-msg.ko{background:#fbe9e7;color:var(--cc-ko)}'
		+ '#advtpCC .cc-mv td{height:44px}#advtpCC .cc-mv tr.del td{color:#9aa3b2;text-decoration:line-through}#advtpCC .cc-tag{display:inline-block;font-size:12px;border-radius:999px;padding:1px 8px;background:var(--cc-wash);color:var(--cc-mute)}'
		+ '#advtpCC .cc-x{font:inherit;width:40px;height:40px;border-radius:8px;border:1px solid #c5ccd7;background:var(--cc-paper);color:var(--cc-mute);cursor:pointer}#advtpCC .cc-x:hover{color:var(--cc-ko);border-color:var(--cc-ko)}'
		+ '#advtpCMHost{padding:12px 16px 0}'
		+ 'input.advtp-cc-auto{background:#eef2f7 !important;font-weight:bold}'
		+ '#advtpCCOv{position:fixed;left:0;top:0;right:0;bottom:0;background:rgba(20,26,36,.45);display:flex;align-items:center;justify-content:center;z-index:10000}'
		+ '#advtpCCOv .box{background:#fff;border-radius:12px;padding:18px 20px;max-width:440px;width:calc(100% - 32px);box-shadow:0 12px 32px rgba(0,0,0,.28);font-size:16px;color:#1d2433}'
		+ '#advtpCCOv .msg{margin:0 0 16px;white-space:pre-line;line-height:1.45}'
		+ '#advtpCCOv .btns{display:flex;justify-content:flex-end;gap:10px;flex-wrap:wrap}'
		+ '#advtpCCOv button{font:inherit;font-size:16px;min-height:44px;padding:0 16px;border-radius:8px;border:1px solid #c5ccd7;background:#fff;cursor:pointer}'
		+ '#advtpCCOv button.go{background:var(--cc-sea);border-color:var(--cc-sea);color:var(--cc-onsea);font-weight:600}'
		// Petits ecrans (caisses mobiles) : une colonne, client masque dans les listes, barre d'action en pleine largeur ;
		// tableaux du coeur restes visibles (fiche, secours) empiles au lieu de deborder.
		+ '@media (max-width:760px){#advtpCC .cc-grid{grid-template-columns:minmax(0,1fr)}}'
		+ '@media (max-width:640px){#advtpCC{font-size:14px}#advtpCC h2{font-size:18px}#advtpCC .cc-card{padding:10px}'
		+ '#advtpCC .cc-hd{flex-direction:column;gap:4px}#advtpCC .cc-date{padding-top:0}'
		+ '#advtpCC .cc-cust{display:none}#advtpCC .cc-dt input{width:54px;height:44px;font-size:17px}#advtpCC input.cc-amt{width:84px}'
		+ '#advtpCC .cc-list{max-height:none}#advtpCC .cc-chip{border-radius:10px}'
		+ '#advtpCC .cc-foot{gap:8px 16px;padding-top:8px}#advtpCC .cc-verdict .v{font-size:21px}#advtpCC .cc-figs div:nth-child(n+2){display:none}'
		+ '#advtpCC .cc-actions{width:100%;margin-left:0}#advtpCC .cc-actions .cc-b{flex:1;min-height:44px}'
		+ '#advtpCC .cc-actions.many .cc-b{flex:1 1 calc(50% - 5px);white-space:normal;text-align:center}#advtpCC .cc-actions.many .cc-go{order:-1;flex-basis:100%}'
		+ 'table.advtp-rt,table.advtp-rt>tbody,table.advtp-rt>tbody>tr,table.advtp-rt>tbody>tr>td{display:block !important;width:auto !important}'
		+ 'table.advtp-rt tr.liste_titre{display:none !important}table.advtp-rt>tbody>tr{border-bottom:1px solid #e3e7ee;padding:6px 0}'
		+ 'table.advtp-rt>tbody>tr>td{display:flex !important;flex-wrap:wrap;justify-content:flex-end;align-items:center;column-gap:6px;padding:3px 8px !important;text-align:right !important;border:0 !important;height:auto !important}'
		+ 'table.advtp-rt>tbody>tr>td>br{display:none}'
		+ 'table.advtp-rt>tbody>tr>td::before{content:attr(data-label);color:#5a6478;font-size:12px;text-align:left;margin-right:auto;padding-right:8px}'
		+ 'table.advtp-rt>tbody>tr>td:first-child{font-weight:bold;justify-content:flex-start}table.advtp-rt>tbody>tr>td:first-child::before{content:none}'
		+ 'table.advtp-rt>tbody>tr>td.advtp-rt-empty{display:none !important}'
		+ 'table.advtp-rt>tbody>tr>td.advtp-rt-btns{justify-content:flex-end}table.advtp-rt>tbody>tr>td.advtp-rt-btns::before{content:none}}'
		+ '@media (prefers-reduced-motion:no-preference){#advtpCC .cc-verdict .v{transition:color .2s}}';

	/* --- Fenetres du coeur : accroche de l'iframe colorbox a chaque chargement --- */
	function hook() {
		var f = jQuery('#colorbox iframe').get(0);
		if (!f) { return; }
		if (!f.advtpCCLoad) { f.advtpCCLoad = 1; f.addEventListener('load', function () { attach(f); }); }
		if (f.contentDocument && f.contentDocument.readyState === 'complete') { attach(f); }
	}
	jQuery(document).on('cbox_complete', hook);
	hook();

	// Menu « Cloturer la caisse » de TakePOS : formulaire de cloture direct (la fiche, avec Supprimer a cote, est evitee).
	if (typeof window.CloseCashFence === 'function' && !window.CloseCashFence.__advtpCC) {
		window.CloseCashFence = function (rowid) {
			jQuery.colorbox({href: CARD + '?id=' + parseInt(rowid, 10) + '&action=close&token=' + encodeURIComponent(TOKEN) + '&contextpage=takepos',
				width: '90%', height: '90%', transition: 'none', iframe: 'true', title: T.AdvTakeposCCTitleOne});
		};
		window.CloseCashFence.__advtpCC = 1;
	}

	function attach(f) {
		var d, w, p;
		try { d = f.contentDocument; w = f.contentWindow; p = w.location.pathname; } catch (e) { return; }
		if (!d || !d.body || d.advtpCC) { return; }
		// Rapport de caisse du coeur (bouton Rapport de caisse de TakePOS) : redessine avec les donnees de la cloture.
		if (/\/compta\/cashcontrol\/report\.php$/.test(p)) {
			var rid = (/[?&]id=(\d+)/.exec(w.location.search || '') || [])[1];
			if (!rid) { return; }
			d.advtpCC = 1;
			style(d);
			jQuery.getJSON(URL, {cc: 'data', id: rid}).done(function (D) { if (D && D.ok) { renderReport(f, d, D); } });
			return;
		}
		if (!/\/compta\/cashcontrol\/cashcontrol_card\.php$/.test(p)) { return; }
		var forms = [].slice.call(d.forms), byAction = function (a) {
			return forms.filter(function (x) { var i = x.querySelector('input[name=action]'); return i && i.value === a; })[0];
		};
		var inTakepos = !!d.querySelector('input[name=contextpage][value=takepos]') || /[?&]contextpage=takepos/.test(w.location.search || '');
		// 1. Etape de choix de l'ouverture (module, caisse, date) : passee d'office, une fois par fenetre.
		var fc = byAction('start');
		if (fc && inTakepos && !f.advtpCCAutoStart) {
			var pn = fc.querySelector('[name=posnumber]');
			if (pn && /^[0-9]+$/.test(String(pn.value)) && !d.querySelector('.error, .jnotify-container .jnotify-notification-error')) {
				d.advtpCC = 1;
				f.advtpCCAutoStart = 1;
				d.body.classList.add('advtp-cc-hold');
				fc.submit();
				return;
			}
		}
		// 2. Ouverture : montant du fond.
		var fo = forms.filter(function (x) { var a = x.querySelector('input[name=action]'); return a && a.value === 'add' && x.querySelector('input[name=opening]'); })[0];
		// Fenetre masquee par l'ouverture directe (addHtmlHeader) : rendue visible des que la page est dessinee.
		var unwait = function () { try { jQuery('#colorbox').removeClass('advtp-cc-wait'); } catch (e) {} };
		if (!fo) { unwait(); }
		if (fo) {
			var ps = fo.querySelector('[name=posnumber]'), term = ps ? String(ps.value) : '';
			if (!/^[0-9]+$/.test(term)) { return; }
			d.advtpCC = 1;
			style(d);
			jQuery.getJSON(URL, {cc: 'openprefill', term: term}).always(function (P) {
				try { renderOpen(f, d, fo, term, (P && P.ok) ? P : {}); } finally { unwait(); }
			});
			return;
		}
		// 3. Cloture.
		var form = d.querySelector('form[name=formclose]');
		var act = form && form.querySelector('input[name=action]');
		var idin = form && form.querySelector('input[name=id]');
		if (form && act && act.value === 'valid' && idin) {
			d.advtpCC = 1;
			style(d);
			responsiveCoreTable(form);
			jQuery.getJSON(URL, {cc: 'data', id: idin.value}).done(function (D) {
				if (D && D.ok) { render(f, d, form, D); } else { banner(d, form, T.AdvTakeposCCLoadError); }
			}).fail(function () { banner(d, form, T.AdvTakeposCCLoadError); });
			return;
		}
		// 4. Fiche d'une ouverture : rappel du resultat et impression quand elle est cloturee avec un decompte.
		var m = /[?&]id=(\d+)/.exec(w.location.search || ''), va = (/[?&]action=([a-z]+)/.exec(w.location.search || '') || [])[1];
		if (!form && m && (!va || va === 'reopen')) {
			d.advtpCC = 1;
			// Apres une cloture ou une reouverture, la fenetre affiche la fiche : le panier (et la pastille de statut de la
			// caisse dans l'en-tete) est rafraichi tout de suite, sans attendre la fermeture de la fenetre.
			if (typeof window.Refresh === 'function') { window.Refresh(); }
			jQuery.getJSON(URL, {cc: 'data', id: m[1]}).done(function (D) { if (D && D.ok && D.detail) { style(d); renderView(f, d, D); } });
		}
	}

	function style(d) {
		if (d.getElementById('advtpCCStyle')) { return; }
		var s = d.createElement('style');
		s.id = 'advtpCCStyle';
		s.textContent = CSS;
		d.head.appendChild(s);
	}
	function banner(d, form, msg) {
		var div = d.createElement('div');
		div.className = 'warning';
		div.textContent = msg;
		form.parentNode.insertBefore(div, form);
	}
	// Taille de la fenetre : large d'office (la mesure du contenu, faite dans une fenetre etroite, ferait passer la
	// mise en page en une colonne), hauteur au contenu dans la limite de l'ecran.
	function resize(f) {
		try {
			var W = Math.min(Math.round(window.innerWidth * 0.96), 1240), H = Math.round(window.innerHeight * 0.92);
			jQuery.colorbox.resize({innerWidth: W, innerHeight: H});
			setTimeout(function () {
				var h = f.contentDocument.documentElement.scrollHeight + 10;
				jQuery.colorbox.resize({innerWidth: W, innerHeight: Math.min(H, Math.max(320, h))});
			}, 80);
		} catch (e) {}
	}
	function closeWin() { try { jQuery.colorbox.close(); } catch (e) {} }

	// Tableaux du formulaire du coeur : chaque cellule recoit le nom de sa colonne (data-label) pour l'affichage empile.
	function responsiveCoreTable(form) {
		[].slice.call(form.querySelectorAll('table.noborder')).forEach(function (tb) {
			if (tb.classList.contains('advtp-rt')) { return; }
			var heads = [].slice.call(tb.rows).filter(function (r) { return r.classList.contains('liste_titre'); });
			if (!heads.length) { return; }
			var expand = function (r) {
				var a = [];
				[].slice.call(r.cells).forEach(function (c) {
					var t = ((c.childNodes[0] && c.childNodes[0].textContent) || '').replace(/\(.*$/, '').trim();
					for (var i = 0; i < (c.colSpan || 1); i++) { a.push(t); }
				});
				return a;
			};
			var h2 = expand(heads[heads.length - 1]), h1 = heads.length > 1 ? expand(heads[0]) : [];
			var labels = h2.map(function (t, i) {
				var twice = h2.filter(function (x) { return x === t; }).length > 1;
				return (t && twice && h1[i] && h1[i] !== t) ? t + ' – ' + h1[i] : t;
			});
			[].slice.call(tb.rows).forEach(function (r) {
				if (r.classList.contains('liste_titre')) { return; }
				var col = 0;
				[].slice.call(r.cells).forEach(function (c) {
					c.setAttribute('data-label', labels[col] || '');
					col += c.colSpan || 1;
					if (c.querySelector('input[type=submit],button')) {
						c.classList.add('advtp-rt-btns');
					} else if (!c.textContent.trim() && !c.querySelector('input:not([type=hidden]),select')) {
						c.classList.add('advtp-rt-empty');
					}
				});
			});
			tb.classList.add('advtp-rt');
		});
	}

	/* --- Boite de confirmation dans l'iframe --- */
	function ask(d, msg, yes, no, cb) {
		var ov = d.getElementById('advtpCCOv');
		if (ov) { ov.parentNode.removeChild(ov); }
		ov = d.createElement('div');
		ov.id = 'advtpCCOv';
		ov.setAttribute('role', 'dialog');
		ov.setAttribute('aria-modal', 'true');
		ov.innerHTML = '<div class="box"><div class="msg"></div><div class="btns">' + (no ? '<button type="button" class="no"></button>' : '') + (yes ? '<button type="button" class="go"></button>' : '') + '</div></div>';
		ov.querySelector('.msg').textContent = msg;
		if (no) { ov.querySelector('.no').textContent = no; ov.querySelector('.no').onclick = function () { ov.parentNode.removeChild(ov); }; }
		if (yes) { ov.querySelector('.go').textContent = yes; ov.querySelector('.go').onclick = function () { ov.parentNode.removeChild(ov); cb(); }; }
		d.body.appendChild(ov);
		var b = ov.querySelector('.go') || ov.querySelector('.no');
		if (b) { b.focus(); }
		return ov;
	}
	function busy(d, msg) {
		var ov = d.getElementById('advtpCCOv');
		if (!ov || !ov.advtpBusy) { ov = ask(d, msg, null, null, null); ov.advtpBusy = 1; } else { ov.querySelector('.msg').textContent = msg; }
	}
	function unbusy(d) { var ov = d.getElementById('advtpCCOv'); if (ov && ov.advtpBusy) { ov.parentNode.removeChild(ov); } }

	/* --- Coque commune : en-tete, corps, barre d'action fixe --- */
	function shell(d, o) {
		var panel = d.createElement('div');
		panel.id = 'advtpCC';
		panel.innerHTML = '<div class="cc-hd"><div><h2><span class="fa ' + o.icon + '" aria-hidden="true"></span>' + esc(o.title) + '</h2>'
			+ (o.chips ? '<div class="cc-chips">' + o.chips + '</div>' : '') + (o.hint ? '<div class="cc-hint">' + esc(o.hint) + '</div>' : '') + '</div>'
			+ '<div class="cc-date">' + esc(o.date || '') + '</div></div>'
			+ '<div class="cc-body"></div>'
			+ '<div class="cc-foot" role="region"><div class="cc-verdict"><span class="l"></span><span class="v"></span></div><div class="cc-figs"></div>'
			+ '<div class="cc-actions"><button type="button" class="cc-b cc-cancel">' + esc(T.AdvTakeposCCCancel) + '</button>'
			+ '<button type="button" class="cc-b go cc-go">' + esc(o.go) + '</button></div></div>';
		return {panel: panel, body: panel.querySelector('.cc-body'), foot: panel.querySelector('.cc-foot'),
			verdict: function (label, value, cls) {
				panel.querySelector('.cc-verdict .l').textContent = label;
				var v = panel.querySelector('.cc-verdict .v');
				v.textContent = value;
				v.className = 'v' + (cls ? ' ' + cls : '');
			},
			figs: function (list) {
				panel.querySelector('.cc-figs').innerHTML = list.map(function (x) { return '<div>' + esc(x[0]) + '<b>' + esc(x[1]) + '</b></div>'; }).join('');
			}};
	}
	// Le corps remplace la page du coeur, dont le formulaire reste en coulisse pour l'enregistrement.
	function mount(d, form, sh) {
		form.parentNode.insertBefore(sh.panel, form);
		form.classList.add('advtp-cc-core');
		d.body.classList.add('advtp-cc-on');
		sh.panel.querySelector('.cc-cancel').addEventListener('click', closeWin);
	}
	// Choix de la caisse a l'ouverture : un bouton par caisse avec son etat du jour ; une autre caisse recharge la caisse sur
	// celle-ci (setterminal du coeur), qui propose a son tour son ouverture si elle n'est pas encore ouverte.
	function termPicker(list, cur) {
		return '<div class="cc-terms-l">' + esc(T.AdvTakeposCCTermPick) + '</div><div class="cc-terms" role="group" aria-label="' + esc(T.AdvTakeposCCTermPick) + '">'
			+ list.map(function (t) {
				var on = String(t.n) === String(cur), state = on ? 'todo' : t.state;
				var st = state === 'open' ? T.AdvTakeposCCTermOpen.replace('__X__', t.at || '') : (state === 'closed' ? T.AdvTakeposCCTermClosed : T.AdvTakeposCCTermTodo);
				return '<button type="button" class="cc-term-b st-' + esc(state) + (on ? ' on' : '') + '" data-term="' + (parseInt(t.n, 10) || 0) + '" aria-pressed="' + (on ? 'true' : 'false') + '">'
					+ '<b>' + (on ? '<span class="fa fa-check" aria-hidden="true"></span>' : '') + esc(t.name) + '</b><span class="st">' + esc(st) + '</span></button>';
			}).join('') + '</div>';
	}
	function bindTermPicker(panel) {
		[].forEach.call(panel.querySelectorAll('.cc-term-b'), function (b) {
			b.addEventListener('click', function () {
				var n = parseInt(b.getAttribute('data-term'), 10);
				if (!n || b.classList.contains('on')) { return; }
				[].forEach.call(panel.querySelectorAll('.cc-term-b'), function (x) { x.disabled = true; });
				b.classList.add('busy');
				window.location.href = POSINDEX + '?setterminal=' + n;
			});
		});
	}
	function chip(name, sub, extra, main) {
		return '<span class="cc-chip' + (main ? ' main' : '') + '"><b>' + esc(name) + '</b>' + (sub ? '<span>' + esc(sub) + '</span>' : '') + (extra ? '<i>' + esc(extra) + '</i>' : '') + '</span>';
	}

	/* --- Grille des billets et pieces : [reference : ouverture ou veille], compte, montant, [laisse] --- */
	function denTable(ref, refTitle, keep) {
		var h = '<table class="cc-dt"><tr><th>' + esc(T.AdvTakeposCCDenom) + '</th>' + (ref ? '<th class="r">' + esc(refTitle) + '</th>' : '')
			+ '<th class="c">' + esc(T.AdvTakeposCCCountedCol) + '</th><th class="r">' + esc(T.Amount) + '</th>' + (keep ? '<th class="c">' + esc(T.AdvTakeposCCKeptCol) + '</th>' : '') + '</tr>';
		[[T.AdvTakeposCCNotes, NOTES], [T.AdvTakeposCCCoins, COINS]].forEach(function (g) {
			h += '<tr class="cc-grp"><td colspan="5">' + esc(g[0]) + '</td></tr>';
			g[1].forEach(function (v) {
				var lab = esc(T.AdvTakeposCCQtyOf.replace('__X__', denLabel(v)));
				h += '<tr><td class="cc-v">' + denLabel(v) + '</td>' + (ref ? '<td class="r cc-ref">' + (ref[v] ? ref[v] : '') + '</td>' : '')
					+ '<td class="c"><input type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" aria-label="' + lab + '" data-den="' + v + '"></td><td class="r sub" data-sub="' + v + '"></td>'
					+ (keep ? '<td class="c"><input type="text" inputmode="numeric" pattern="[0-9]*" autocomplete="off" aria-label="' + esc(T.AdvTakeposCCKeptCol) + ' ' + denLabel(v) + '" class="cc-keep" data-keep="' + v + '"></td>' : '') + '</tr>';
			});
		});
		return h + '</table>';
	}
	// Montant d'especes en un seul champ (mode montant global).
	function amtField(id, label, hint) {
		return '<label class="cc-field"><span>' + esc(label) + '</span><input type="text" inputmode="decimal" autocomplete="off" class="cc-big" id="' + id + '"></label>'
			+ (hint ? '<div class="cc-muted" style="margin:-6px 0 10px">' + esc(hint) + '</div>' : '');
	}
	function denMap(list) {
		var m = {}, any = false;
		(list || []).forEach(function (dq) { if (dq && +dq[1] > 0) { m[+dq[0]] = +dq[1]; any = true; } });
		return any ? m : null;
	}
	function denList(map) { return NOTES.concat(COINS).map(function (v) { return [v, map[v] || 0]; }); }
	// Detail d'un mouvement en clair : « 10 x 2 €, 1 x 20 € ».
	function denText(list) {
		return (list || []).filter(function (dq) { return dq && +dq[1] > 0; }).map(function (dq) { return dq[1] + '\u00a0\u00d7\u00a0' + denLabel(+dq[0]); }).join(', ');
	}
	// Entree : champ suivant de la meme colonne (le formulaire du coeur ne doit pas partir).
	function enterNext(panel) {
		return function (e) {
			if ((e.key !== 'Enter' && e.keyCode !== 13) || e.target.tagName !== 'INPUT') { return; }
			e.preventDefault();
			var t = e.target, sel = t.hasAttribute('data-keep') ? 'input[data-keep]' : (t.hasAttribute('data-den') ? 'input[data-den]' : 'input[type=text]');
			var l = [].slice.call(panel.querySelectorAll(sel)), i = l.indexOf(t);
			if (i >= 0 && l[i + 1]) { l[i + 1].focus(); l[i + 1].select(); } else { panel.querySelector('.cc-go').focus(); }
		};
	}

	/* --- Ouverture : decompte du fond, prerempli avec le fond laisse a la derniere cloture du tiroir --- */
	function renderOpen(f, d, form, term, P) {
		var PREV = denMap(P.denoms), S = {den: {}}, prevTot = 0;
		NOTES.concat(COINS).forEach(function (v) { if (PREV && PREV[v]) { S.den[v] = PREV[v]; prevTot = r2(prevTot + v * PREV[v]); } });
		var ps = form.querySelector('[name=posnumber]'), tname = ps && ps.options ? ps.options[ps.selectedIndex].text.replace(/^#\d+\s*-?\s*/, '') : term;
		var sh = shell(d, {icon: 'fa-cash-register', title: T.AdvTakeposCCOpenTitle, date: P.today || '', go: T.AdvTakeposCCOpenGo,
			chips: (P.terminals && P.terminals.length > 1 ? termPicker(P.terminals, term) : chip(tname, '', '', true))
				+ (P.drawer ? chip(P.drawer, '', T.AdvTakeposCCDrawerOpenHint, false) : ''),
			hint: T.AdvTakeposCCOpenHint + (PREV ? ' ' + T.AdvTakeposCCPrefilled.replace('__X__', P.day || '') : '')});
		var LC = P.last, last = '<div class="cc-card"><h3>' + esc(T.AdvTakeposCCLastClose) + '</h3>';
		if (LC) {
			last += '<table class="cc-sum"><tr><td>' + esc(T.AdvTakeposCCClosedBy) + '</td><td class="r">' + esc(LC.user) + '<div class="cc-muted">' + esc(LC.saved_at) + '</div></td></tr>'
				+ (LC.drawer ? '<tr><td>' + esc(T.Terminal) + '</td><td class="r">' + esc(LC.drawer) + '</td></tr>' : '')
				+ '<tr><td>' + esc(T.AdvTakeposCCCounted) + '</td><td class="r">' + fmt(LC.counted) + '</td></tr>'
				+ '<tr><td>' + esc(T.AdvTakeposCCCashGap) + '</td><td class="r">' + gapHtml(LC.gap) + '</td></tr>'
				+ '<tr><td>' + esc(T.AdvTakeposCCToSafe) + '</td><td class="r">' + fmt(LC.tosafe) + '</td></tr>'
				+ '<tr class="cc-tot"><td>' + esc(T.AdvTakeposCCPrevKept) + '</td><td class="r">' + fmt(prevTot) + '</td></tr></table>';
		} else {
			last += '<div class="cc-muted">' + esc(T.AdvTakeposCCNoLastClose) + '</div>';
		}
		last += '</div>';
		// Montant global : prerempli avec le fond laisse a la derniere cloture (compte moins remise en coffre).
		var prevKeptAmt = LC ? r2(LC.counted - LC.tosafe) : prevTot;
		var prevDen = prevTot;
		if (GLOBAL) { prevTot = prevKeptAmt; }
		sh.body.innerHTML = '<div class="cc-grid"><div class="cc-col"><div class="cc-card"><h3>' + esc(T.AdvTakeposCCFund) + '<span>' + resetBtn() + modeBtn() + '</span></h3>'
			+ '<div class="cc-mode-g">' + amtField('ccFundAmt', T.AdvTakeposCCFundAmount, '') + '</div><div class="cc-mode-d">' + denTable(PREV, T.AdvTakeposCCPrevKept, false) + '</div>'
			+ '<table class="cc-sum" style="margin-top:8px"><tr class="cc-tot"><td>' + esc(T.AdvTakeposCCCounted) + '</td><td class="r" id="ccCounted"></td></tr>'
			+ ((PREV || (GLOBAL && LC)) ? '<tr><td>' + esc(T.AdvTakeposCCPrevKept) + '</td><td class="r">' + fmt(prevTot) + '</td></tr>' : '') + '</table></div></div>'
			+ '<div class="cc-col">' + last + '</div></div>';
		mount(d, form, sh);
		bindTermPicker(sh.panel);
		var panel = sh.panel, inp = form.querySelector('input[name=opening]');
		var fundAmt = panel.querySelector('#ccFundAmt');
		if (fundAmt && prevKeptAmt > 0) { fundAmt.value = dec(prevKeptAmt); }
		paintMode(panel);
		panel.querySelector('#ccModeSw').addEventListener('click', function () {
			// Du decompte au montant global : le total compte devient le montant (s'il y en a un).
			var gridTot = 0; NOTES.concat(COINS).forEach(function (v) { gridTot = r2(gridTot + v * (S.den[v] || 0)); });
			if (!GLOBAL && gridTot > 0 && fundAmt) { fundAmt.value = dec(gridTot); }
			setMode(panel, !GLOBAL);
			prevTot = GLOBAL ? prevKeptAmt : prevDen;
			refresh();
			var f1 = GLOBAL ? fundAmt : panel.querySelector('input[data-den]');
			if (f1) { f1.focus(); f1.select(); }
			resize(f);
		});
		function total() {
			if (GLOBAL) { return r2(Math.max(0, num(fundAmt ? fundAmt.value : 0))); }
			var t = 0; NOTES.concat(COINS).forEach(function (v) { t = r2(t + v * (S.den[v] || 0)); }); return t;
		}
		function refresh() {
			var t = total();
			NOTES.concat(COINS).forEach(function (v) {
				var i = panel.querySelector('input[data-den="' + v + '"]');
				if (!i) { return; }
				if (i !== d.activeElement) { i.value = S.den[v] ? S.den[v] : ''; }
				panel.querySelector('[data-sub="' + v + '"]').textContent = S.den[v] ? fmt(v * S.den[v]) : '';
			});
			panel.querySelector('#ccCounted').textContent = fmt(t);
			sh.verdict(T.AdvTakeposCCFund, fmt(t), '');
			sh.figs((PREV || (GLOBAL && LC)) ? [[T.AdvTakeposCCPrevGap, sfmt(t - prevTot)]] : []);
			// Le fond d'ouverture est le total compte (le coeur proposait le solde du compte bancaire de la caisse).
			if (inp) { inp.value = dec(t); }
		}
		panel.addEventListener('input', function (e) {
			var el = e.target;
			if (el.id === 'ccFundAmt') { refresh(); return; }
			if (!el.hasAttribute('data-den')) { return; }
			el.value = el.value.replace(/[^0-9]/g, '');
			S.den[el.getAttribute('data-den')] = parseInt(el.value, 10) || 0;
			refresh();
		});
		panel.addEventListener('click', function (e) {
			if (!e.target.closest || !e.target.closest('#ccResetDen')) { return; }
			S.den = {};
			[].forEach.call(panel.querySelectorAll('input[data-den]'), function (i) { i.value = ''; });
			refresh();
			var i0 = panel.querySelector('input[data-den]');
			if (i0) { i0.focus(); }
		});
		panel.addEventListener('keydown', enterNext(panel));
		refresh();
		var first = GLOBAL ? panel.querySelector('#ccFundAmt') : panel.querySelector('input[data-den]');
		if (first) { first.focus(); first.select(); }
		resize(f);
		function go() {
			var t = total(), tok = form.querySelector('input[name=token]');
			if (inp) { inp.value = dec(t); }
			if (isDry()) {
				window.advtpCCLastDry = [['saveopen', term, denList(S.den), t], ['add', jQuery(form).serializeArray()]];
				if (window.console) { console.log('advtpCC dry run', window.advtpCCLastDry); }
				ask(d, T.AdvTakeposCCDry, null, T.AdvTakeposCCNo, null);
				return;
			}
			busy(d, T.AdvTakeposCCOpenGo + '…');
			var submit = function () { form.advtpGo = 1; form.submit(); };
			if (t <= 0 || GLOBAL) { submit(); return; }	// montant global : pas de composition du fond a garder
			jQuery.ajax({url: URL + '?cc=saveopen', type: 'POST', dataType: 'json', data: {token: tok ? tok.value : '', term: term, denoms: JSON.stringify(denList(S.den))}}).always(submit);
		}
		panel.querySelector('.cc-go').addEventListener('click', function () {
			if (total() <= 0) { ask(d, T.AdvTakeposCCZeroFund, T.AdvTakeposCCOpenGo, T.AdvTakeposCCNo, go); } else { go(); }
		});
		form.addEventListener('submit', function (e) { if (!form.advtpGo) { e.preventDefault(); } }, true);
	}

	/* --- Cloture --- */
	function render(f, d, form, D) {
		var cur = String(D.term), mainT = String(D.main), terms = {}, fenced = [];
		D.terms.forEach(function (t) { terms[t.term] = t; if (t.fence) { fenced.push(t); } });
		var drawer = D.terms.length > 1;
		var pay = {LIQ: [], CB: [], CHQ: []}, others = {}, otherOrder = [];
		D.payments.forEach(function (p) {
			if (pay[p.code]) { pay[p.code].push(p); return; }
			if (!others[p.code]) { others[p.code] = {code: p.code, label: p.label, theo: 0}; otherOrder.push(p.code); }
			others[p.code].theo = r2(others[p.code].theo + p.amount);
		});
		var opening = 0, cashIn = 0, MV = D.moves || [], net = 0;
		fenced.forEach(function (t) { opening = r2(opening + t.fence.opening); });
		pay.LIQ.forEach(function (p) { cashIn = r2(cashIn + p.amount); });
		MV.forEach(function (m) { net = r2(net + (m.type === 'in' ? m.amount : -m.amount)); });
		// Theorique des especes du tiroir : fond + encaissements + mouvements de la journee (apports, prelevements, depenses).
		var theoCash = r2(opening + cashIn + net);
		var S = {den: {}, keep: {}, checked: {}, other: {}};
		// Apres une correction de mode de paiement, la fenetre est rechargee : le decompte et le pointage deja saisis reviennent.
		var KEEP = f.advtpCCKeep || null;
		f.advtpCCKeep = null;
		if (KEEP) {
			S.den = KEEP.den || {}; S.keep = KEEP.keep || {}; S.checked = KEEP.checked || {}; S.other = KEEP.other || {};
			if (KEEP.cashAmt !== undefined) { S.cashAmt = KEEP.cashAmt; }
			if (KEEP.keptAmt !== undefined) { S.keptAmt = KEEP.keptAmt; }
		}
		var OP = denMap(D.opening_denoms);
		var L = jQuery.extend({LIQ: T.Cash, CB: T.AdvTakeposCCCards, CHQ: T.AdvTakeposCCCheques}, D.labels || {});
		// Laisse dans le tiroir pour demain, par valeur : saisi, sinon la composition de l'ouverture (dans la limite du
		// compte), sinon les pieces comptees.
		function keptQty(v) {
			var c = S.den[v] || 0;
			if (S.keep[v] !== undefined) { return Math.min(S.keep[v], c); }
			return OP ? Math.min(c, OP[v] || 0) : (v <= 2 ? c : 0);
		}

		var chips = '';
		D.terms.forEach(function (t) {
			var st = !t.fence ? T.AdvTakeposCCStatusNone : (t.fence.status == 1 ? T.AdvTakeposCCStatusClosed : T.AdvTakeposCCStatusOpen);
			chips += chip(t.name, st + (t.fence ? ', ' + T.AdvTakeposCCOpening.toLowerCase() + ' ' + fmt(t.fence.opening) : ''), (drawer && t.term === mainT) ? T.AdvTakeposCCMainGap : '', drawer && t.term === mainT);
		});
		var sh = shell(d, {icon: 'fa-cash-register', title: drawer ? T.AdvTakeposCCTitle : T.AdvTakeposCCTitleOne, date: D.day, chips: chips, hint: T.AdvTakeposCCHint,
			go: drawer ? T.AdvTakeposCCCloseGoDrawer : T.AdvTakeposCCCloseGo});

		var cash = '<div class="cc-card"><h3>' + esc(T.AdvTakeposCCCash) + '<span>' + (OP ? '<button type="button" class="cc-b sm cc-mode-d" id="ccCoinsOp">' + esc(T.AdvTakeposCCCoinsFromOpening) + '</button> ' : '') + resetBtn() + modeBtn() + '</span></h3>'
			+ '<div class="cc-mode-g">' + amtField('ccCashAmt', T.AdvTakeposCCCashAmount, '') + amtField('ccKeptAmt', T.AdvTakeposCCKeptAmount, T.AdvTakeposCCKeptAmountHint.replace('__X__', fmt(opening))) + '</div>'
			+ '<div class="cc-mode-d">' + denTable(OP, T.AdvTakeposCCAtOpening, true) + '</div>'
			+ '<table class="cc-sum" style="margin-top:8px"><tr class="cc-tot"><td>' + esc(T.AdvTakeposCCCounted) + '</td><td class="r" id="ccCounted"></td></tr>'
			+ '<tr><td>' + esc(T.AdvTakeposCCTheo) + ' <span class="cc-muted">(' + esc(T.AdvTakeposCCOpening) + ' ' + fmt(opening) + ' + ' + esc(T.AdvTakeposCCCashIn) + ' ' + fmt(cashIn)
			+ (MV.length ? ' ' + (net < 0 ? '\u2212' : '+') + ' ' + esc(T.AdvTakeposCMTheoMoves) + ' ' + fmt(Math.abs(net)) : '') + ')</span></td><td class="r">' + fmt(theoCash) + '</td></tr>'
			+ '<tr><td>' + esc(T.AdvTakeposCCGap) + '</td><td class="r" id="ccCashGap"></td></tr>'
			+ '<tr><td>' + esc(T.AdvTakeposCCKept) + '</td><td class="r" id="ccKeptTot"></td></tr>'
			+ '<tr><td>' + esc(T.AdvTakeposCCToSafe) + (D.tosafe_auto ? ' <span class="cc-muted">(' + esc(T.AdvTakeposCMToSafeAuto) + ')</span>' : '') + '</td><td class="r" id="ccToSafe"></td></tr></table></div>';
		var mvCard = '';
		if (MV.length) {
			var tl = {'in': T.AdvTakeposCMIn, out: T.AdvTakeposCMOut, exp: T.AdvTakeposCMExp};
			mvCard = '<div class="cc-card"><h3>' + esc(T.AdvTakeposCMTitle) + '</h3><table class="cc-mv"><tr><th>' + esc(T.Hour) + '</th><th></th><th>' + esc(T.AdvTakeposCMReason) + '</th><th class="r">' + esc(T.Amount) + '</th></tr>';
			MV.forEach(function (m) {
				mvCard += '<tr><td>' + esc(m.time) + '</td><td><span class="cc-tag">' + esc(tl[m.type] || m.type) + '</span></td><td>' + esc(m.label) + (m.category_label ? ' <span class="cc-term">' + esc(m.category_label) + '</span>' : '')
					+ (m.denoms ? '<div class="cc-term">' + esc(denText(m.denoms)) + '</div>' : '')
					+ (drawer && terms[m.term] ? ' <span class="cc-term">' + esc(terms[m.term].name) + '</span>' : '') + '</td><td class="r">' + sfmt(m.type === 'in' ? m.amount : -m.amount) + '</td></tr>';
			});
			mvCard += '<tr class="cc-tot"><td colspan="3">' + esc(T.AdvTakeposCMNet) + '</td><td class="r">' + sfmt(net) + '</td></tr></table></div>';
		}
		function listCard(code, title) {
			var h = '<div class="cc-card"><h3>' + esc(title) + (pay[code].length ? '<button type="button" class="cc-b sm" data-all="' + code + '">' + esc(T.AdvTakeposCCCheckAll) + '</button>' : '') + '</h3>';
			if (!pay[code].length) { return h + '<div class="cc-muted">' + esc(T.AdvTakeposCCNone) + '</div></div>'; }
			h += '<div class="cc-list"><table><tr><th></th><th>' + esc(T.Hour) + '</th><th>' + esc(T.Ref) + '</th><th class="cc-cust">' + esc(T.Customer) + '</th><th class="r">' + esc(T.Amount) + '</th>' + (PAYFIX ? '<th></th>' : '') + '</tr>';
			pay[code].forEach(function (p) {
				h += '<tr data-pid="' + p.id + '"><td><input type="checkbox" aria-label="' + esc(p.ref) + '" data-chk="' + p.id + '"></td><td>' + esc(p.time) + '</td><td>' + esc(p.ref)
					+ (p.num ? ' <span class="cc-term">n° ' + esc(p.num) + '</span>' : '')
					+ (drawer ? ' <span class="cc-term">' + esc(terms[p.term] ? terms[p.term].name : p.term) + '</span>' : '') + '</td><td class="cc-cust">' + esc(p.customer) + '</td><td class="r">' + fmt(p.amount) + '</td>'
					+ (PAYFIX ? '<td class="r">' + chgBtn(p) + '</td>' : '') + '</tr>';
			});
			h += '</table></div><table class="cc-sum" style="margin-top:6px"><tr class="cc-tot"><td>' + esc(T.AdvTakeposCCChecked) + '</td><td class="r" data-real="' + code + '"></td></tr>'
				+ '<tr><td>' + esc(T.AdvTakeposCCTheo) + '</td><td class="r" data-theo="' + code + '"></td></tr><tr><td>' + esc(T.AdvTakeposCCGap) + '</td><td class="r" data-gap="' + code + '"></td></tr></table>';
			return h + '</div>';
		}
		// Tickets payes en especes (repliee) : pour retrouver un ticket a passer en carte ou en cheque.
		var cashTk = '';
		if (PAYFIX && pay.LIQ.length) {
			cashTk = '<div class="cc-card"><details class="cc-cashtk"><summary>' + esc(T.AdvTakeposPmCashList) + ' (' + pay.LIQ.length + ')</summary><div class="cc-list"><table>'
				+ '<tr><th>' + esc(T.Hour) + '</th><th>' + esc(T.Ref) + '</th><th class="cc-cust">' + esc(T.Customer) + '</th><th class="r">' + esc(T.Amount) + '</th><th></th></tr>';
			pay.LIQ.forEach(function (p) {
				cashTk += '<tr><td>' + esc(p.time) + '</td><td>' + esc(p.ref) + (drawer ? ' <span class="cc-term">' + esc(terms[p.term] ? terms[p.term].name : p.term) + '</span>' : '')
					+ '</td><td class="cc-cust">' + esc(p.customer) + '</td><td class="r">' + fmt(p.amount) + '</td><td class="r">' + chgBtn(p) + '</td></tr>';
			});
			cashTk += '</table></div></details></div>';
		}
		var oth = '<div class="cc-card"><h3>' + esc(T.AdvTakeposCCOthers) + '</h3>';
		if (!otherOrder.length) {
			oth += '<div class="cc-muted">' + esc(T.AdvTakeposCCNone) + '</div>';
		} else {
			oth += '<table><tr><th>' + esc(T.PaymentMode) + '</th><th class="r">' + esc(T.AdvTakeposCCTheo) + '</th><th class="r">' + esc(T.AdvTakeposCCReal) + '</th><th class="r">' + esc(T.AdvTakeposCCGap) + '</th></tr>';
			otherOrder.forEach(function (c) {
				oth += '<tr><td>' + esc(others[c].label) + '</td><td class="r">' + fmt(others[c].theo) + '</td><td class="r"><input type="text" inputmode="decimal" class="cc-amt" autocomplete="off" aria-label="' + esc(others[c].label) + '" data-other="' + esc(c) + '" value="' + dec(others[c].theo) + '"></td><td class="r" data-ogap="' + esc(c) + '"></td></tr>';
			});
			oth += '</table>';
			// Tickets payes par ces modes (repliee) : pour en corriger le mode, comme les cartes et les cheques.
			var othPays = PAYFIX ? D.payments.filter(function (p) { return !pay[p.code]; }) : [];
			if (othPays.length) {
				oth += '<details class="cc-cashtk" style="margin-top:8px"><summary>' + esc(T.AdvTakeposPmOtherList) + ' (' + othPays.length + ')</summary><div class="cc-list"><table>'
					+ '<tr><th>' + esc(T.Hour) + '</th><th>' + esc(T.Ref) + '</th><th>' + esc(T.PaymentMode) + '</th><th class="r">' + esc(T.Amount) + '</th><th></th></tr>';
				othPays.forEach(function (p) {
					oth += '<tr><td>' + esc(p.time) + '</td><td>' + esc(p.ref) + (drawer ? ' <span class="cc-term">' + esc(terms[p.term] ? terms[p.term].name : p.term) + '</span>' : '')
						+ '<div class="cc-term">' + esc(p.customer) + '</div></td><td>' + esc(p.label) + '</td><td class="r">' + fmt(p.amount) + '</td><td class="r">' + chgBtn(p) + '</td></tr>';
				});
				oth += '</table></div></details>';
			}
		}
		oth += '</div>';
		sh.body.innerHTML = '<div class="cc-grid"><div class="cc-col">' + cash + '</div><div class="cc-col">' + mvCard + listCard('CB', T.AdvTakeposCCCards) + listCard('CHQ', T.AdvTakeposCCCheques) + cashTk + oth
			+ '<div class="cc-card"><h3>' + esc(T.AdvTakeposCCSummary) + '</h3><div id="ccSum"></div></div>'
			+ '<div class="cc-card"><h3>' + esc(T.AdvTakeposCCPlan) + '</h3><div class="cc-muted" style="margin:-4px 0 6px">' + esc(T.AdvTakeposCCPlanHint) + '</div><div id="ccPlan"></div></div>'
			+ '</div></div>';
		mount(d, form, sh);
		var panel = sh.panel;

		// Montants reels du coeur (en coulisse) : remplis par le decompte.
		var core = {};
		['cash', 'card', 'cheque'].forEach(function (k) {
			var i = form.querySelector('input[name=' + k + '_amount]');
			var c = form.querySelector('input[name=' + k + '_calculated]');
			core[k] = {input: i, calc: c ? num(c.value) : 0};
			if (i) { i.readOnly = true; i.removeAttribute('autofocus'); i.classList.add('advtp-cc-auto'); i.title = T.AdvTakeposCCAuto; }
		});

		function compute() {
			var R = {counted: 0, real: {}, theo: {}, kept: 0};
			if (GLOBAL) {
				// Montant global : especes comptees ; fond laisse saisi, sinon le fond d'ouverture (dans la limite du compte).
				R.counted = r2(Math.max(0, S.cashAmt || 0));
				R.kept = r2(Math.min(R.counted, S.keptAmt !== undefined ? Math.max(0, S.keptAmt) : opening));
			} else {
				NOTES.concat(COINS).forEach(function (v) { R.counted = r2(R.counted + v * (S.den[v] || 0)); R.kept = r2(R.kept + v * keptQty(v)); });
			}
			['CB', 'CHQ'].forEach(function (code) {
				var real = 0, theo = 0;
				pay[code].forEach(function (p) { theo = r2(theo + p.amount); if (S.checked[p.id]) { real = r2(real + p.amount); } });
				R.real[code] = real;
				R.theo[code] = theo;
			});
			R.otherReal = 0;
			R.otherTheo = 0;
			otherOrder.forEach(function (c) { R.otherTheo = r2(R.otherTheo + others[c].theo); R.otherReal = r2(R.otherReal + (S.other[c] === undefined ? others[c].theo : S.other[c])); });
			R.cashGap = r2(R.counted - theoCash);
			R.allGap = r2(R.cashGap + R.real.CB - R.theo.CB + R.real.CHQ - R.theo.CHQ + R.otherReal - R.otherTheo);
			return R;
		}
		// Part d'une caisse du tiroir dans les montants reels : ce qu'elle a declare si elle est deja cloturee, sinon son
		// theorique (fond compris pour les especes) ; calc[term] = valeurs du coeur lues dans son formulaire de cloture.
		function contrib(t, k, calc) {
			var fz = t.fence;
			if (fz.status == 1 && fz.declared) { return fz.declared[k]; }
			if (t.term === cur) { return r2((k === 'cash' ? fz.opening : 0) + core[k].calc); }
			var c = 0;
			if (calc && calc[t.term]) { c = calc[t.term][k]; } else { pay[KEYS[k]].forEach(function (p) { if (p.term === t.term) { c = r2(c + p.amount); } }); }
			return r2((k === 'cash' ? fz.opening : 0) + c);
		}
		// Montants enregistres par caisse encore ouverte : la principale porte l'ecart du tiroir, les autres leur theorique.
		function plan(R, calc) {
			var real = {cash: R.counted, card: R.real.CB, cheque: R.real.CHQ}, out = {};
			fenced.forEach(function (t) {
				if (t.fence.status == 1) { return; }
				out[t.term] = {};
				['cash', 'card', 'cheque'].forEach(function (k) {
					if (t.term === mainT) {
						// Les mouvements de la journee ne sont pas des ventes : retires des especes declarees, pour ne pas
						// les compter comme un ecart dans la cloture du coeur.
						var v = k === 'cash' ? r2(real[k] - net) : real[k];
						fenced.forEach(function (u) { if (u.term !== t.term) { v = r2(v - contrib(u, k, calc)); } });
						out[t.term][k] = v;
					} else {
						out[t.term][k] = contrib(t, k, calc);
					}
				});
			});
			return out;
		}
		function refresh() {
			var R = compute();
			NOTES.concat(COINS).forEach(function (v) {
				var td = panel.querySelector('[data-sub="' + v + '"]');
				if (td) { td.textContent = S.den[v] ? fmt(v * S.den[v]) : ''; }
				var di = panel.querySelector('input[data-den="' + v + '"]');
				if (di && di !== d.activeElement) { di.value = S.den[v] ? S.den[v] : ''; }
				var ki = panel.querySelector('input[data-keep="' + v + '"]');
				if (ki && ki !== d.activeElement) { ki.value = (S.den[v] || S.keep[v] !== undefined) ? keptQty(v) : ''; }
				if (ki) { ki.classList.toggle('cc-man', S.keep[v] !== undefined); }
			});
			panel.querySelector('#ccCounted').textContent = fmt(R.counted);
			panel.querySelector('#ccCashGap').innerHTML = gapHtml(R.cashGap);
			panel.querySelector('#ccKeptTot').textContent = fmt(R.kept);
			panel.querySelector('#ccToSafe').textContent = fmt(R.counted - R.kept);
			['CB', 'CHQ'].forEach(function (code) {
				var a = panel.querySelector('[data-real="' + code + '"]');
				if (!a) { return; }
				a.textContent = fmt(R.real[code]);
				panel.querySelector('[data-theo="' + code + '"]').textContent = fmt(R.theo[code]);
				panel.querySelector('[data-gap="' + code + '"]').innerHTML = gapHtml(R.real[code] - R.theo[code]);
			});
			var rows = [[L.LIQ, theoCash, R.counted], [L.CB, R.theo.CB, R.real.CB], [L.CHQ, R.theo.CHQ, R.real.CHQ]];
			otherOrder.forEach(function (c) {
				var real = S.other[c] === undefined ? others[c].theo : S.other[c];
				rows.push([others[c].label, others[c].theo, real]);
				panel.querySelector('[data-ogap="' + c + '"]').innerHTML = gapHtml(real - others[c].theo);
			});
			var h = '<table><tr><th>' + esc(T.PaymentMode) + '</th><th class="r">' + esc(T.AdvTakeposCCTheo) + '</th><th class="r">' + esc(T.AdvTakeposCCReal) + '</th><th class="r">' + esc(T.AdvTakeposCCGap) + '</th></tr>';
			var tt = 0, tr = 0;
			rows.forEach(function (r) {
				tt = r2(tt + r[1]);
				tr = r2(tr + r[2]);
				h += '<tr><td>' + esc(r[0]) + '</td><td class="r">' + fmt(r[1]) + '</td><td class="r">' + fmt(r[2]) + '</td><td class="r">' + gapHtml(r[2] - r[1]) + '</td></tr>';
			});
			h += '<tr class="cc-tot"><td>' + esc(T.Total) + '</td><td class="r">' + fmt(tt) + '</td><td class="r">' + fmt(tr) + '</td><td class="r">' + gapHtml(tr - tt) + '</td></tr></table>';
			panel.querySelector('#ccSum').innerHTML = h;
			var P = plan(R, null);
			var ph = '<table><tr><th>' + esc(T.Terminal) + '</th><th class="r">' + esc(L.LIQ) + '</th><th class="r">' + esc(L.CB) + '</th><th class="r">' + esc(L.CHQ) + '</th></tr>';
			fenced.forEach(function (t) {
				if (!P[t.term]) { return; }
				ph += '<tr><td>' + esc(t.name) + (drawer && t.term === mainT ? ' <span class="cc-term">' + esc(T.AdvTakeposCCMainGap) + '</span>' : '') + '</td><td class="r">' + fmt(P[t.term].cash) + '</td><td class="r">' + fmt(P[t.term].card) + '</td><td class="r">' + fmt(P[t.term].cheque) + '</td></tr>';
			});
			panel.querySelector('#ccPlan').innerHTML = ph + '</table>';
			['cash', 'card', 'cheque'].forEach(function (k) { if (core[k].input && P[cur]) { core[k].input.value = dec(P[cur][k]); } });
			sh.verdict(T.AdvTakeposCCCashGap, sfmt(R.cashGap), gapCls(R.cashGap));
			sh.figs([[T.AdvTakeposCCCounted, fmt(R.counted)], [T.AdvTakeposCCToSafe, fmt(R.counted - R.kept)], [T.AdvTakeposCCAllGap, sfmt(R.allGap)]]);
		}

		panel.addEventListener('input', function (e) {
			var el = e.target;
			if (el.hasAttribute('data-den')) {
				el.value = el.value.replace(/[^0-9]/g, '');
				S.den[el.getAttribute('data-den')] = parseInt(el.value, 10) || 0;
			} else if (el.hasAttribute('data-keep')) {
				el.value = el.value.replace(/[^0-9]/g, '');
				if (el.value === '') { delete S.keep[el.getAttribute('data-keep')]; } else { S.keep[el.getAttribute('data-keep')] = parseInt(el.value, 10) || 0; }
			} else if (el.hasAttribute('data-other')) {
				S.other[el.getAttribute('data-other')] = num(el.value);
			} else if (el.id === 'ccCashAmt') {
				S.cashAmt = num(el.value);
			} else if (el.id === 'ccKeptAmt') {
				if (jQuery.trim(el.value) === '') { delete S.keptAmt; } else { S.keptAmt = num(el.value); }
			}
			refresh();
		});
		panel.addEventListener('click', function (e) {
			// Changer le mode d'un paiement : correction faite, la fenetre est rechargee (nouveaux theoriques) en gardant
			// le decompte et le pointage deja saisis.
			var chg = e.target.closest ? e.target.closest('[data-chg]') : null;
			if (chg) {
				e.preventDefault();
				e.stopPropagation();
				if (typeof window.advtpPayChange !== 'function') { return; }
				var pidc = chg.getAttribute('data-chg');
				window.advtpPayChange(chg.getAttribute('data-fac'), function () {
					var ck = jQuery.extend({}, S.checked);
					delete ck[pidc];
					f.advtpCCKeep = {den: S.den, keep: S.keep, checked: ck, other: S.other, cashAmt: S.cashAmt, keptAmt: S.keptAmt};
					try { f.contentWindow.location.reload(); } catch (x) {}
				}, pidc);
				return;
			}
			var el = e.target, all = el.getAttribute && el.getAttribute('data-all');
			if (el.id === 'ccCoinsOp') {
				COINS.forEach(function (v) { S.den[v] = OP[v] || 0; });
				refresh();
				return;
			}
			if (el.id === 'ccResetDen') {
				S.den = {};
				S.keep = {};
				[].forEach.call(panel.querySelectorAll('input[data-den], input[data-keep]'), function (i) { i.value = ''; });
				refresh();
				var i0 = panel.querySelector('input[data-den]');
				if (i0) { i0.focus(); }
				return;
			}
			if (all) {
				var on = pay[all].some(function (p) { return !S.checked[p.id]; });
				pay[all].forEach(function (p) {
					S.checked[p.id] = on;
					var tr = panel.querySelector('tr[data-pid="' + p.id + '"]');
					tr.classList.toggle('on', on);
					tr.querySelector('input').checked = on;
				});
				refresh();
				return;
			}
			var tr = el.closest ? el.closest('tr[data-pid]') : null;
			if (!tr) { return; }
			var id = tr.getAttribute('data-pid'), box = tr.querySelector('input');
			if (el !== box) { box.checked = !box.checked; }
			S.checked[id] = box.checked;
			tr.classList.toggle('on', box.checked);
			refresh();
		});
		panel.addEventListener('keydown', enterNext(panel));
		if (KEEP) {
			Object.keys(S.checked).forEach(function (id) {
				var trk = panel.querySelector('tr[data-pid="' + id + '"]');
				if (trk && S.checked[id]) { trk.classList.add('on'); trk.querySelector('input').checked = true; } else { delete S.checked[id]; }
			});
			Object.keys(S.other).forEach(function (c) { var io = panel.querySelector('input[data-other="' + c + '"]'); if (io) { io.value = dec(S.other[c]); } });
			var ca0 = panel.querySelector('#ccCashAmt'), ka0 = panel.querySelector('#ccKeptAmt');
			if (ca0 && S.cashAmt !== undefined) { ca0.value = dec(S.cashAmt); }
			if (ka0 && S.keptAmt !== undefined) { ka0.value = dec(S.keptAmt); }
		}

		paintMode(panel);
		panel.querySelector('#ccModeSw').addEventListener('click', function () {
			// Du decompte au montant global : le total compte devient le montant (s'il y en a un).
			var Rd = compute();
			if (!GLOBAL && Rd.counted > 0) {
				S.cashAmt = Rd.counted;
				var ca = panel.querySelector('#ccCashAmt');
				if (ca) { ca.value = dec(Rd.counted); }
			}
			setMode(panel, !GLOBAL);
			refresh();
			var f1 = GLOBAL ? panel.querySelector('#ccCashAmt') : panel.querySelector('input[data-den]');
			if (f1) { f1.focus(); }
			resize(f);
		});
		refresh();
		var first = GLOBAL ? panel.querySelector('#ccCashAmt') : panel.querySelector('input[data-den]');
		if (first) { first.focus(); }
		resize(f);

		panel.querySelector('.cc-go').addEventListener('click', function () {
			var R = compute(), unchecked = 0;
			pay.CB.concat(pay.CHQ).forEach(function (p) { if (!S.checked[p.id]) { unchecked++; } });
			var names = fenced.filter(function (t) { return t.fence.status == 0; }).map(function (t) { return t.name; }).join(' + ');
			var msg = T.AdvTakeposCCConfirm.replace('__X__', names) + '\n' + T.AdvTakeposCCCashGap + ' : ' + sfmt(R.cashGap);
			if (unchecked) { msg = T.AdvTakeposCCUnchecked.replace('__X__', unchecked) + '\n\n' + msg; }
			if (R.counted === 0) { msg = T.AdvTakeposCCNoCount + '\n\n' + msg; }
			ask(d, msg, T.AdvTakeposCCYes, T.AdvTakeposCCNo, function () { closeAll(R); });
		});
		form.addEventListener('submit', function (e) { if (!form.advtpGo) { e.preventDefault(); } }, true);

		function detailOf(R) {
			function lines(code) {
				return pay[code].map(function (p) {
					return {id: p.id, time: p.time, ref: p.ref + (p.num ? ' n° ' + p.num : '') + (drawer && terms[p.term] ? ' (' + terms[p.term].name + ')' : ''), customer: p.customer, amount: p.amount, checked: !!S.checked[p.id]};
				});
			}
			var modes = [{code: 'LIQ', label: L.LIQ, theo: theoCash, real: R.counted}, {code: 'CB', label: L.CB, theo: R.theo.CB, real: R.real.CB}, {code: 'CHQ', label: L.CHQ, theo: R.theo.CHQ, real: R.real.CHQ}];
			otherOrder.forEach(function (c) { modes.push({code: c, label: others[c].label, theo: others[c].theo, real: S.other[c] === undefined ? others[c].theo : S.other[c]}); });
			return {
				day: D.day,
				drawer: fenced.map(function (t) { return t.name; }).join(' + '),
				main: D.main,
				fences: fenced.map(function (t) { return t.fence.id; }),
				cash: {denoms: denList(S.den), counted: R.counted, opening: opening, cashin: cashIn, theo: theoCash, gap: R.cashGap, kept: R.kept, tosafe: r2(R.counted - R.kept),
					moves: MV, net_moves: net,
					kept_denoms: NOTES.concat(COINS).map(function (v) { return [v, keptQty(v)]; }), opening_denoms: D.opening_denoms || null},
				card: {lines: lines('CB'), real: R.real.CB, theo: R.theo.CB},
				cheque: {lines: lines('CHQ'), real: R.real.CHQ, theo: R.theo.CHQ},
				modes: modes,
				gap_all: R.allGap
			};
		}

		// Formulaire de cloture du coeur pour une ouverture : jeton frais et theoriques calcules par le coeur.
		function closePage(fid, token) {
			return jQuery.ajax({url: CARD, data: {id: fid, action: 'close', token: token, contextpage: 'takepos'}, dataType: 'text', cache: false}).then(function (html) {
				var doc = new DOMParser().parseFromString(html, 'text/html');
				var fm = doc.querySelector('form[name=formclose]'), a = fm && fm.querySelector('input[name=action]');
				if (!fm || !a || a.value !== 'valid') { return jQuery.Deferred().reject('form').promise(); }
				var o = {token: fm.querySelector('input[name=token]').value};
				['cash', 'card', 'cheque'].forEach(function (k) { var c = fm.querySelector('input[name=' + k + '_calculated]'); o[k] = c ? num(c.value) : 0; o[k + 'raw'] = c ? c.value : ''; });
				return o;
			});
		}
		function fenceStatus(fid) {
			return jQuery.getJSON(URL, {cc: 'data', id: D.id}).then(function (X) {
				var st = -1;
				((X && X.terms) || []).forEach(function (t) { if (t.fence && t.fence.id === fid) { st = t.fence.status; } });
				return st;
			});
		}

		function closeAll(R) {
			var dry = isDry(), token = form.querySelector('input[name=token]').value, calc = {}, log = [];
			var sibs = fenced.filter(function (t) { return t.term !== cur && t.fence.status == 0; });
			sibs.sort(function (a, b) { return (a.term === mainT) - (b.term === mainT); }); // principale en dernier
			var fail = function (name) { unbusy(d); ask(d, T.AdvTakeposCCFailed.replace('__X__', name), null, T.AdvTakeposCCNo, null); };
			busy(d, T.AdvTakeposCCClosing.replace('__X__', terms[cur].name));
			// 1. Theoriques du coeur des autres caisses ouvertes (lecture seule).
			var chain = jQuery.when();
			sibs.forEach(function (t) {
				chain = chain.then(function () {
					return closePage(t.fence.id, token).then(function (o) { token = o.token; calc[t.term] = o; }, function () { return jQuery.Deferred().reject(t.name).promise(); });
				});
			});
			// 2. Detail du decompte.
			chain = chain.then(function () {
				var det = detailOf(R);
				det.declared = plan(R, calc)[cur];
				if (dry) { log.push(['save', det]); return; }
				return jQuery.ajax({url: URL + '?cc=save&id=' + D.id, type: 'POST', dataType: 'json', data: {token: token, detail: JSON.stringify(det)}}).then(function (r) {
					if (!r || !r.ok) { return jQuery.Deferred().reject(T.AdvTakeposCCTitle).promise(); }
				}, function () { return jQuery.Deferred().reject(T.AdvTakeposCCTitle).promise(); });
			});
			// 3. Cloture des autres caisses : theorique declare, sauf la principale qui porte l'ecart du tiroir.
			sibs.forEach(function (t) {
				chain = chain.then(function () {
					busy(d, T.AdvTakeposCCClosing.replace('__X__', t.name));
					return closePage(t.fence.id, token).then(function (o) {
						token = o.token;
						calc[t.term] = o;
						var amounts = plan(R, calc)[t.term];
						var post = {token: o.token, action: 'valid', id: t.fence.id, contextpage: 'takepos', valid: '1'};
						['cash', 'card', 'cheque'].forEach(function (k) {
							post[k + '_calculated'] = o[k + 'raw'];
							post[k + '_amount'] = r2(amounts[k]).toFixed(2);
						});
						if (dry) { log.push(['close', t.name, post]); return; }
						return jQuery.ajax({url: CARD, type: 'POST', data: post, dataType: 'text'}).then(function () {
							return fenceStatus(t.fence.id);
						}).then(function (st) { if (st != 1) { return jQuery.Deferred().reject(t.name).promise(); } });
					}, function () { return jQuery.Deferred().reject(t.name).promise(); });
				});
			});
			// 4. Cette caisse, par son propre formulaire (jeton frais) : la fenetre affiche ensuite la cloture.
			chain.then(function () {
				busy(d, T.AdvTakeposCCClosing.replace('__X__', terms[cur].name));
				return closePage(D.id, token).then(function (o) {
					var dv = plan(R, calc)[cur];
					form.querySelector('input[name=token]').value = o.token;
					['cash', 'card', 'cheque'].forEach(function (k) {
						if (core[k].input) { core[k].input.value = r2(dv[k]).toFixed(2); }
						var c = form.querySelector('input[name=' + k + '_calculated]');
						if (c) { c.value = o[k + 'raw']; }
					});
					if (dry) {
						log.push(['close', terms[cur].name, jQuery(form).serializeArray()]);
						if (window.console) { console.log('advtpCC dry run', log); }
						unbusy(d);
						ask(d, T.AdvTakeposCCDry, null, T.AdvTakeposCCNo, null);
						window.advtpCCLastDry = log;
						return;
					}
					f.advtpCCJustClosed = D.id;
					form.advtpGo = 1;
					form.submit();
				}, function () { return jQuery.Deferred().reject(terms[cur].name).promise(); });
			}).fail(function (name) { fail(typeof name === 'string' ? name : T.Error); });
		}
	}

	/* La grille d'actions (fonctions de caisse en deuxieme page, Encaisser) est rangee par js/posui.js.php. */

	/* --- Mouvements de caisse en journee : apport, prelevement, depense (bouton de TakePOS) --- */
	window.advtpCashMoves = function () {
		if (!MOVES_ON) { return; }
		style(document);
		var W = Math.min(Math.round(window.innerWidth * 0.96), 1240), H = Math.round(window.innerHeight * 0.92);
		jQuery.colorbox({html: '<div id="advtpCMHost"></div>', innerWidth: W, innerHeight: H, transition: 'none', title: T.AdvTakeposCMTitle,
			onComplete: function () {
				var host = document.getElementById('advtpCMHost');
				jQuery.getJSON(MOVEURL, {cc: 'list', term: TERM}).done(function (M) {
					if (M && M.ok) { renderMoves(host, M, {type: 'in'}); } else { host.textContent = (M && M.error) || T.Error; }
				}).fail(function () { host.textContent = T.Error; });
			}});
	};
	function renderMoves(host, M, st) {
		var d = document, canMove = M.open, hasSafe = !!(M.safe && M.safe.id);
		if (!hasSafe && st.type !== 'exp') { st.type = 'exp'; }
		var sh = shell(d, {icon: 'fa-exchange-alt', title: T.AdvTakeposCMTitle, date: M.today, go: '',
			chips: chip(M.drawer || M.name, M.cash ? M.cash.label : '', '', true) + (hasSafe ? chip(M.safe.label, '', '', false) : ''), hint: T.AdvTakeposCMHint});
		var help = {'in': T.AdvTakeposCMInHelp, out: T.AdvTakeposCMOutHelp, exp: T.AdvTakeposCMExpHelp};
		var tl = {'in': T.AdvTakeposCMIn, out: T.AdvTakeposCMOut, exp: T.AdvTakeposCMExp};
		var icon = {'in': 'fa-arrow-circle-down', out: 'fa-arrow-circle-up', exp: 'fa-receipt'};
		var seg = '<div class="cc-seg" role="group">';
		['in', 'out', 'exp'].forEach(function (k) {
			seg += '<button type="button" data-type="' + k + '" aria-pressed="' + (st.type === k) + '"' + ((k !== 'exp' && !hasSafe) || !canMove ? ' disabled' : '') + '><span class="fa ' + icon[k] + '" aria-hidden="true"></span>' + esc(tl[k]) + '</button>';
		});
		seg += '</div>';
		var cats = '';
		(M.categories || []).forEach(function (c) { cats += '<option value="' + esc(c.code) + '">' + esc(c.label) + '</option>'; });
		var form = '<div class="cc-card"><h3>' + esc(T.AdvTakeposCMNew) + '</h3>' + (st.msg ? '<div class="cc-msg ' + st.msgCls + '">' + esc(st.msg) + '</div>' : '')
			+ (!canMove ? '<div class="cc-msg ko">' + esc(T.AdvTakeposCMClosedMsg) + '</div>' : '') + (!hasSafe ? '<div class="cc-note">' + esc(T.AdvTakeposCMNoSafe) + '</div>' : '')
			+ seg + '<div class="cc-note" id="cmHelp"></div>'
			+ '<label class="cc-field"><span>' + esc(T.AdvTakeposCMAmount) + '</span><input type="text" inputmode="decimal" autocomplete="off" class="cc-big" id="cmAmount"' + (canMove ? '' : ' disabled') + '></label>'
			+ '<div id="cmDetailBox" style="margin:-4px 0 12px"><button type="button" class="cc-b sm" id="cmDetailBtn"' + (canMove ? '' : ' disabled') + '><span class="fa fa-coins" aria-hidden="true"></span> ' + esc(T.AdvTakeposCMDetail) + '</button>'
			+ '<div id="cmDen" style="display:none;margin-top:8px"><div class="cc-muted" style="margin-bottom:4px">' + esc(T.AdvTakeposCMDetailHint) + '</div>' + denTable(null, '', false) + '</div></div>'
			+ '<label class="cc-field"><span>' + esc(T.AdvTakeposCMReason) + '</span><input type="text" maxlength="80" autocomplete="off" id="cmLabel" placeholder="' + esc(T.AdvTakeposCMReasonPh) + '"' + (canMove ? '' : ' disabled') + '></label>'
			+ '<label class="cc-field" id="cmCatBox"><span>' + esc(T.AdvTakeposCMCategory) + '</span><select id="cmCat"' + (canMove ? '' : ' disabled') + '>' + cats + '</select></label></div>';
		var list = '<div class="cc-card"><h3>' + esc(T.AdvTakeposCMToday) + '</h3>';
		var shown = (M.moves || []).filter(function (m) { return m.type !== 'tosafe' || !m.deleted; });
		if (!shown.length) {
			list += '<div class="cc-muted">' + esc(T.AdvTakeposCMNone) + '</div>';
		} else {
			list += '<table class="cc-mv"><tr><th>' + esc(T.Hour) + '</th><th></th><th>' + esc(T.AdvTakeposCMReason) + '</th><th class="r">' + esc(T.Amount) + '</th><th></th></tr>';
			shown.forEach(function (m) {
				var sg = m.type === 'in' ? m.amount : -m.amount, lab = m.type === 'tosafe' ? T.AdvTakeposCMToSafe : (tl[m.type] || m.type);
				list += '<tr' + (m.deleted ? ' class="del"' : '') + '><td>' + esc(m.time) + '</td><td><span class="cc-tag">' + esc(lab) + '</span></td><td>' + esc(m.label)
					+ (m.category_label ? ' <span class="cc-term">' + esc(m.category_label) + '</span>' : '') + ' <span class="cc-term">' + esc(m.user) + (m.deleted ? ', ' + esc(T.AdvTakeposCMCancelled) : '') + '</span>'
					+ (m.denoms ? '<div class="cc-term">' + esc(denText(m.denoms)) + '</div>' : '') + '</td>'
					+ '<td class="r">' + sfmt(sg) + '</td><td class="r">' + (!m.deleted && m.type !== 'tosafe' && canMove ? '<button type="button" class="cc-x" data-undo="' + esc(m.id) + '" title="' + esc(T.AdvTakeposCMUndo) + '" aria-label="' + esc(T.AdvTakeposCMUndo) + '"><span class="fa fa-undo" aria-hidden="true"></span></button>' : '') + '</td></tr>';
			});
			list += '</table>';
		}
		list += '<table class="cc-sum" style="margin-top:8px"><tr><td>' + esc(T.AdvTakeposCMIn) + '</td><td class="r">' + sfmt(+M.totals['in']) + '</td></tr><tr><td>' + esc(T.AdvTakeposCMOut) + '</td><td class="r">' + sfmt(-M.totals.out) + '</td></tr>'
			+ '<tr><td>' + esc(T.AdvTakeposCMExp) + '</td><td class="r">' + sfmt(-M.totals.exp) + '</td></tr><tr class="cc-tot"><td>' + esc(T.AdvTakeposCMNet) + '</td><td class="r">' + sfmt(+M.totals.net) + '</td></tr></table></div>';
		sh.body.innerHTML = '<div class="cc-grid"><div class="cc-col">' + form + '</div><div class="cc-col">' + list + '</div></div>';
		host.innerHTML = '';
		host.appendChild(sh.panel);
		var panel = sh.panel, go = panel.querySelector('.cc-go'), amt = panel.querySelector('#cmAmount'), lab = panel.querySelector('#cmLabel'), cat = panel.querySelector('#cmCat');
		panel.querySelector('.cc-cancel').textContent = T.AdvTakeposCCCloseWin;
		panel.querySelector('.cc-cancel').addEventListener('click', closeWin);
		st.den = {};
		st.detail = false;
		var denBox = panel.querySelector('#cmDen'), denBtn = panel.querySelector('#cmDetailBtn');
		function denTotal() { var t = 0; NOTES.concat(COINS).forEach(function (v) { t = r2(t + v * (st.den[v] || 0)); }); return t; }
		function sync() {
			var useDen = st.detail && st.type !== 'exp';
			panel.querySelector('#cmDetailBox').style.display = st.type === 'exp' ? 'none' : '';
			denBox.style.display = useDen ? '' : 'none';
			denBtn.lastChild.textContent = ' ' + (st.detail ? T.AdvTakeposCMDetailHide : T.AdvTakeposCMDetail);
			if (useDen) {
				NOTES.concat(COINS).forEach(function (v) { var td = denBox.querySelector('[data-sub="' + v + '"]'); td.textContent = st.den[v] ? fmt(v * st.den[v]) : ''; });
				amt.value = denTotal() > 0 ? dec(denTotal()) : '';
				amt.readOnly = true;
			} else {
				amt.readOnly = false;
			}
			var a = r2(num(amt.value)), ok = canMove && a > 0 && lab.value.trim() !== '' && (st.type !== 'exp' || cat.value);
			panel.querySelector('#cmHelp').textContent = help[st.type];
			panel.querySelector('#cmCatBox').style.display = st.type === 'exp' ? '' : 'none';
			go.textContent = st.type === 'in' ? T.AdvTakeposCMSaveIn : (st.type === 'out' ? T.AdvTakeposCMSaveOut : T.AdvTakeposCMSaveExp);
			go.disabled = !ok;
			go.style.opacity = ok ? '' : '.5';
			sh.verdict(tl[st.type], sfmt(st.type === 'in' ? a : -a), '');
			sh.figs([[T.AdvTakeposCMNet, sfmt(+M.totals.net)]]);
		}
		panel.querySelector('.cc-seg').addEventListener('click', function (e) {
			var b = e.target.closest ? e.target.closest('button[data-type]') : null;
			if (!b || b.disabled) { return; }
			st.type = b.getAttribute('data-type');
			[].slice.call(panel.querySelectorAll('.cc-seg button')).forEach(function (x) { x.setAttribute('aria-pressed', String(x === b)); });
			sync();
			amt.focus();
		});
		panel.addEventListener('input', function (e) {
			var el = e.target;
			if (el.hasAttribute && el.hasAttribute('data-den')) {
				el.value = el.value.replace(/[^0-9]/g, '');
				st.den[el.getAttribute('data-den')] = parseInt(el.value, 10) || 0;
			}
			sync();
		});
		panel.addEventListener('change', sync);
		denBtn.addEventListener('click', function () {
			st.detail = !st.detail;
			if (!st.detail) { amt.value = ''; }
			sync();
			var f1 = denBox.querySelector('input[data-den]');
			if (st.detail && f1) { f1.focus(); } else { amt.focus(); }
		});
		panel.addEventListener('keydown', function (e) {
			if ((e.key === 'Enter' || e.keyCode === 13) && e.target.tagName === 'INPUT') {
				e.preventDefault();
				if (e.target.hasAttribute('data-den')) {
					var l = [].slice.call(denBox.querySelectorAll('input[data-den]')), i = l.indexOf(e.target);
					if (l[i + 1]) { l[i + 1].focus(); l[i + 1].select(); } else { lab.focus(); }
				} else if (e.target === amt) { lab.focus(); } else if (!go.disabled) { go.click(); }
			}
		});
		go.addEventListener('click', function () {
			if (go.disabled) { return; }
			go.disabled = true;
			var data = {token: TOKEN, term: TERM, type: st.type, amount: r2(num(amt.value)).toFixed(2), label: lab.value.trim(), cat: st.type === 'exp' ? cat.value : '',
				denoms: (st.detail && st.type !== 'exp' && denTotal() > 0) ? JSON.stringify(denList(st.den)) : ''};
			jQuery.ajax({url: MOVEURL + '?cc=add', type: 'POST', dataType: 'json', data: data}).done(function (R) {
				if (R && R.ok) { renderMoves(host, R, {type: st.type, msg: T.AdvTakeposCMSaved, msgCls: 'ok'}); } else { st.msg = (R && R.error) || T.Error; st.msgCls = 'ko'; renderMoves(host, M, st); }
			}).fail(function () { st.msg = T.Error; st.msgCls = 'ko'; renderMoves(host, M, st); });
		});
		panel.addEventListener('click', function (e) {
			var b = e.target.closest ? e.target.closest('button[data-undo]') : null;
			if (!b) { return; }
			ask(d, T.AdvTakeposCMUndoAsk, T.AdvTakeposCMUndo, T.AdvTakeposCCNo, function () {
				jQuery.ajax({url: MOVEURL + '?cc=del', type: 'POST', dataType: 'json', data: {token: TOKEN, term: TERM, mid: b.getAttribute('data-undo')}}).done(function (R) {
					if (R && R.ok) { renderMoves(host, R, {type: st.type, msg: T.AdvTakeposCMUndone, msgCls: 'ok'}); } else { st.msg = (R && R.error) || T.Error; st.msgCls = 'ko'; renderMoves(host, M, st); }
				});
			});
		});
		sync();
		if (canMove) { amt.focus(); }
	}

	/* --- Fiche cloturee : rappel du resultat et impression --- */
	// Ticket X / Z : sur l'imprimante de la caisse par takeposdirectprint (TPDP.printUrl), sinon par le navigateur.
	function printTicket(url) {
		var fb = function () { var w2 = window.open(url + '&autoprint=1', '_blank'); if (!w2) { window.location.href = url + '&autoprint=1'; } };
		if (window.TPDP && typeof window.TPDP.printUrl === 'function') { window.TPDP.printUrl(url, fb); } else { fb(); }
	}

	/* --- Rapport de caisse : chiffres de la journee de l'ouverture, encaissements par mode, paiements, ticket X / Z --- */
	function renderReport(f, d, D) {
		var closed = D.fence && +D.fence.status === 1, S = D.sales || {};
		var theo = {}, nb = {}, labels = jQuery.extend({}, D.labels || {}), order = ['LIQ', 'CB', 'CHQ'];
		(D.payments || []).forEach(function (p) {
			theo[p.code] = r2((theo[p.code] || 0) + p.amount);
			nb[p.code] = (nb[p.code] || 0) + 1;
			labels[p.code] = p.label;
			if (order.indexOf(p.code) < 0) { order.push(p.code); }
		});
		var opening = 0, names = [], net = 0, drawer = D.terms.length > 1, terms = {};
		D.terms.forEach(function (t) { terms[t.term] = t; if (t.fence) { opening = r2(opening + t.fence.opening); names.push(t.name); } });
		(D.moves || []).forEach(function (m) { net = r2(net + (m.type === 'in' ? m.amount : -m.amount)); });
		var cashTheo = r2(opening + (theo.LIQ || 0) + net), total = 0;
		order.forEach(function (c) { total = r2(total + (theo[c] || 0)); });
		var sh = shell(d, {icon: 'fa-chart-bar', title: T.AdvTakeposRpTitle, date: D.day, go: closed ? T.AdvTakeposZPrintZ : T.AdvTakeposZPrintX,
			chips: chip(names.join(' + '), closed ? T.AdvTakeposCCStatusClosed : T.AdvTakeposCCStatusOpen, '', true),
			hint: T.AdvTakeposRpHint.replace('__X__', D.fence ? D.fence.opened_at : '')});
		sh.panel.querySelector('.cc-cancel').textContent = T.AdvTakeposCCCloseWin;
		var kpi = function (l, v, cls) { return '<div class="cc-kpi' + (cls ? ' ' + cls : '') + '"><span>' + esc(l) + '</span><b>' + v + '</b></div>'; };
		var h = '<div class="cc-kpis">' + kpi(T.AdvTakeposZTotalTTC, fmt(S.ttc || 0), 'main') + kpi(T.AdvTakeposZTickets, esc(String(S.count || 0)))
			+ kpi(T.AdvTakeposZTotalVAT, fmt(S.tva || 0)) + kpi(T.AdvTakeposRpCashTheo, fmt(cashTheo)) + '</div>';
		// Encaissements par mode, avec une barre de repartition.
		var COL = {LIQ: 'var(--cc-ok)', CB: 'var(--cc-sea)', CHQ: 'var(--cc-accent)'}, extra = ['#8a6fb0', '#3f8f9c', '#b07a3f', '#6b7a8f'];
		var bar = '', pays = '<table><tr><th>' + esc(T.PaymentMode) + '</th><th class="r">' + esc(T.AdvTakeposRpCount) + '</th><th class="r">' + esc(T.Amount) + '</th></tr>';
		order.forEach(function (c, i) {
			var col = COL[c] || extra[i % extra.length], v = theo[c] || 0;
			if (total > 0 && v > 0) { bar += '<i style="width:' + (100 * v / total).toFixed(2) + '%;background:' + col + '"></i>'; }
			pays += '<tr><td><span class="cc-dot" style="background:' + col + '"></span>' + esc(labels[c] || c) + '</td><td class="r">' + (nb[c] || 0) + '</td><td class="r">' + fmt(v) + '</td></tr>';
		});
		pays += '<tr class="cc-tot"><td>' + esc(T.Total) + '</td><td class="r">' + (D.payments || []).length + '</td><td class="r">' + fmt(total) + '</td></tr></table>';
		var vat = '<table class="cc-sum"><tr><td>' + esc(T.AdvTakeposZTickets) + '</td><td class="r">' + (S.count || 0) + '</td></tr>'
			+ ((S.credit_count || 0) > 0 ? '<tr><td>' + esc(T.AdvTakeposZCredits.replace('__X__', S.credit_count)) + '</td><td class="r">' + fmt(S.credit_ttc) + '</td></tr>' : '')
			+ '<tr><td>' + esc(T.AdvTakeposZTotalHT) + '</td><td class="r">' + fmt(S.ht || 0) + '</td></tr>';
		(S.vat || []).forEach(function (v) { vat += '<tr><td class="cc-muted">' + esc(T.AdvTakeposZVatRate.replace('__X__', String(v.rate).replace('.', ',') + ' %')) + '</td><td class="r cc-muted">' + fmt(v.tva) + '</td></tr>'; });
		vat += '<tr class="cc-tot"><td>' + esc(T.AdvTakeposZTotalTTC) + '</td><td class="r">' + fmt(S.ttc || 0) + '</td></tr>';
		// Commande + acompte : acomptes encaisses (factures AC...) et deduits (tickets de retrait), total facture.
		var DP = S.deposits || {}, DD = S.deducted || {};
		if ((DP.count || 0) > 0 || (DD.count || 0) > 0) {
			vat += '<tr><td>' + esc(T.AdvTakeposZDepositsIn.replace('__X__', DP.count || 0)) + '</td><td class="r">' + sfmt(DP.ttc || 0) + '</td></tr>'
				+ '<tr><td>' + esc(T.AdvTakeposZDepositsOut.replace('__X__', DD.count || 0)) + '</td><td class="r">' + sfmt(-(DD.ttc || 0)) + '</td></tr>'
				+ '<tr class="cc-tot"><td>' + esc(T.AdvTakeposZInvoiced) + '</td><td class="r">' + fmt(S.invoiced || 0) + '</td></tr>';
		}
		vat += (D.paymode_fixes ? '<tr><td class="cc-muted">' + esc(T.AdvTakeposZFixes) + '</td><td class="r cc-muted">' + D.paymode_fixes + '</td></tr>' : '') + '</table>';
		var cash = '<table class="cc-sum"><tr><td>' + esc(T.AdvTakeposCCOpening) + '</td><td class="r">' + fmt(opening) + '</td></tr><tr><td>' + esc(T.AdvTakeposCCCashIn) + '</td><td class="r">' + fmt(theo.LIQ || 0) + '</td></tr>'
			+ (net ? '<tr><td>' + esc(T.AdvTakeposCMTitle) + '</td><td class="r">' + sfmt(net) + '</td></tr>' : '')
			+ '<tr class="cc-tot"><td>' + esc(T.AdvTakeposCCTheo) + '</td><td class="r">' + fmt(cashTheo) + '</td></tr>';
		if (closed && D.summary) {
			cash += '<tr><td>' + esc(T.AdvTakeposCCCounted) + '</td><td class="r">' + fmt(D.summary.counted || 0) + '</td></tr><tr><td>' + esc(T.AdvTakeposCCCashGap) + '</td><td class="r">' + gapHtml(D.summary.gap || 0) + '</td></tr>';
		}
		cash += '</table>';
		var list = '<div class="cc-muted">' + esc(T.AdvTakeposCCNone) + '</div>';
		if ((D.payments || []).length) {
			list = '<div class="cc-list"><table><tr><th>' + esc(T.Hour) + '</th><th>' + esc(T.Ref) + '</th><th class="cc-cust">' + esc(T.Customer) + '</th><th>' + esc(T.PaymentMode) + '</th><th class="r">' + esc(T.Amount) + '</th>' + (PAYFIX && !closed ? '<th></th>' : '') + '</tr>';
			D.payments.forEach(function (p) {
				// Lien standard du ticket (getNomUrl, fourni par le serveur) : infobulle au survol, fiche de la facture au clic.
				list += '<tr><td>' + esc(p.time) + '</td><td>' + (p.link || esc(p.ref)) + (p.deposit ? ' <span class="cc-term">' + esc(T.AdvTakeposRpDepositChip) + '</span>' : '') + (drawer && terms[p.term] ? ' <span class="cc-term">' + esc(terms[p.term].name) + '</span>' : '') + '</td><td class="cc-cust">' + esc(p.customer) + '</td><td>' + esc(p.label) + '</td><td class="r">' + fmt(p.amount) + '</td>'
					+ (PAYFIX && !closed ? '<td class="r">' + chgBtn(p) + '</td>' : '') + '</tr>';
			});
			list += '</table></div>';
		}
		// Ventes par vendeur (module takeposvendeur) : un ticket X par vendeur.
		var sellers = '';
		if ((D.sellers || []).length) {
			sellers = '<div class="cc-card"><h3>' + esc(T.AdvTakeposRpSellers) + '</h3><table><tr><th></th><th class="r">' + esc(T.AdvTakeposZTickets) + '</th><th class="r">' + esc(T.AdvTakeposZTotalTTC) + '</th><th class="r cc-cust">' + esc(T.AdvTakeposZBasket) + '</th><th></th></tr>';
			D.sellers.forEach(function (v) {
				sellers += '<tr><td>' + esc(v.name) + '</td><td class="r">' + v.count + '</td><td class="r">' + fmt(v.ttc) + '</td><td class="r cc-cust">' + fmt(v.basket) + '</td>'
					+ '<td class="r"><button type="button" class="cc-b xs" data-xseller="' + (parseInt(v.id, 10) || 0) + '" title="' + esc(T.AdvTakeposRpSellerPrint) + '" aria-label="' + esc(T.AdvTakeposRpSellerPrint + ' ' + v.name) + '"><span class="fa fa-receipt" aria-hidden="true"></span></button></td></tr>';
			});
			sellers += '</table></div>';
		}
		sh.body.innerHTML = h + '<div class="cc-grid"><div class="cc-col"><div class="cc-card"><h3>' + esc(T.AdvTakeposZPayments) + '</h3><div class="cc-modebar">' + bar + '</div>' + pays + '</div>'
			+ '<div class="cc-card"><h3>' + esc(T.AdvTakeposZCash) + '</h3>' + cash + '</div></div>'
			+ '<div class="cc-col"><div class="cc-card"><h3>' + esc(T.AdvTakeposZSales) + '</h3>' + vat + '</div>' + sellers
			+ '<div class="cc-card"><h3>' + esc(T.AdvTakeposRpPayList) + '</h3>' + list + '</div></div></div>';
		[].forEach.call(d.body.children, function (el) { if (el.tagName !== 'SCRIPT' && el.tagName !== 'STYLE') { el.style.display = 'none'; } });
		d.body.appendChild(sh.panel);
		d.body.style.padding = '12px';
		// Infobulles des liens ajoutes (le coeur ne les initialise qu'au chargement de la page).
		try {
			var fw = f.contentWindow, root = CARD.replace(/\/compta\/cashcontrol\/cashcontrol_card\.php$/, '');
			if (typeof fw.initTooltips === 'function') { fw.initTooltips(sh.panel); }
			if (typeof fw.initAjaxTooltips === 'function') { fw.initAjaxTooltips(sh.panel, root); }
		} catch (x) {}
		sh.panel.querySelector('.cc-cancel').addEventListener('click', closeWin);
		sh.panel.querySelector('.cc-go').addEventListener('click', function () { printTicket(D.zurl); });
		// Z de periode (toutes les caisses) : mois en cours, mois precedent, annee en cours, annee precedente.
		var zpb = d.createElement('button');
		zpb.type = 'button';
		zpb.className = 'cc-b';
		zpb.innerHTML = '<span class="fa fa-calendar-alt" aria-hidden="true"></span> ' + esc(T.AdvTakeposZPeriodBtn);
		sh.panel.querySelector('.cc-actions').insertBefore(zpb, sh.panel.querySelector('.cc-go'));
		zpb.addEventListener('click', function () {
			var p2 = function (n) { return (n < 10 ? '0' : '') + n; }, ymd = function (x) { return x.getFullYear() + '-' + p2(x.getMonth() + 1) + '-' + p2(x.getDate()); };
			var now = new Date(), y = now.getFullYear(), mo = now.getMonth();
			var P = {m: [new Date(y, mo, 1), now], pm: [new Date(y, mo - 1, 1), new Date(y, mo, 0)], y: [new Date(y, 0, 1), now], py: [new Date(y - 1, 0, 1), new Date(y - 1, 11, 31)]};
			var go = function (k) {
				if (!k || !P[k]) { return; }
				printTicket(URL + '?cc=zp&id=' + D.id + '&from=' + ymd(P[k][0]) + '&to=' + ymd(P[k][1]));
			};
			var items = [{key: 'm', label: T.AdvTakeposZThisMonth, icon: 'fa-calendar-day'}, {key: 'pm', label: T.AdvTakeposZLastMonth, icon: 'fa-calendar-minus'},
				{key: 'y', label: T.AdvTakeposZThisYear, icon: 'fa-calendar'}, {key: 'py', label: T.AdvTakeposZLastYear, icon: 'fa-calendar-times'}];
			if (typeof window.advtpChoose === 'function') { window.advtpChoose(T.AdvTakeposZPeriodPick, items, go); } else { go('m'); }
		});
		sh.panel.addEventListener('click', function (e) {
			var xs = e.target.closest ? e.target.closest('[data-xseller]') : null;
			if (xs) { e.preventDefault(); printTicket(D.zurl + '&vendeur=' + xs.getAttribute('data-xseller')); }
		});
		sh.verdict(T.AdvTakeposZTotalTTC, fmt(S.ttc || 0), '');
		sh.figs([[T.AdvTakeposZTickets, String(S.count || 0)], [T.AdvTakeposRpCashTheo, fmt(cashTheo)]]);
		sh.panel.addEventListener('click', function (e) {
			var chg = e.target.closest ? e.target.closest('[data-chg]') : null;
			if (!chg || typeof window.advtpPayChange !== 'function') { return; }
			e.preventDefault();
			window.advtpPayChange(chg.getAttribute('data-fac'), function () { try { f.contentWindow.location.reload(); } catch (x) {} }, chg.getAttribute('data-chg'));
		});
		resize(f);
	}

	function renderView(f, d, D) {
		var me = null;
		D.terms.forEach(function (t) { if (t.fence && t.fence.id === D.id) { me = t; } });
		if (!me || me.fence.status != 1) { return; }
		var S = D.summary || {};
		var sh = shell(d, {icon: 'fa-check-circle', title: T.AdvTakeposCCClosedTitle, date: D.day, go: T.AdvTakeposCCPrint,
			chips: chip(S.drawer || me.name, S.user ? S.user + ', ' + (S.saved_at || '') : '', '', true)});
		sh.panel.querySelector('.cc-cancel').textContent = T.AdvTakeposCCCloseWin;
		var host = d.querySelector('.fiche') || d.body;
		host.insertBefore(sh.panel, host.firstChild);
		sh.panel.querySelector('.cc-cancel').addEventListener('click', closeWin);
		sh.panel.querySelector('.cc-go').addEventListener('click', function () { d.defaultView.location.href = D.printurl; });
		// Ticket Z sur l'imprimante de la caisse ; imprime tout seul juste apres la cloture si l'option est active.
		var zb = d.createElement('button');
		zb.type = 'button';
		zb.className = 'cc-b';
		zb.innerHTML = '<span class="fa fa-receipt" aria-hidden="true"></span> ' + esc(T.AdvTakeposZPrintZ);
		zb.addEventListener('click', function () { printTicket(D.zurl); });
		sh.panel.querySelector('.cc-actions').insertBefore(zb, sh.panel.querySelector('.cc-go'));
		if (D.zauto && f.advtpCCJustClosed === D.id) { f.advtpCCJustClosed = 0; printTicket(D.zurl); }
		// Actions de la fiche du coeur (Imprimer rapport, Rouvrir...) : dans la meme barre et au meme format que les notres.
		var acts = sh.panel.querySelector('.cc-actions'), coreBar = d.querySelector('.fiche > .tabsAction');
		if (coreBar) {
			[].slice.call(coreBar.querySelectorAll('a.butAction, a.butActionDelete')).forEach(function (a) {
				var b = d.createElement('a');
				b.className = 'cc-b';
				b.href = a.getAttribute('href');
				if (a.getAttribute('target')) { b.setAttribute('target', a.getAttribute('target')); }
				b.textContent = a.textContent.trim();
				acts.insertBefore(b, acts.querySelector('.cc-go'));
			});
			coreBar.style.display = 'none';
			if (acts.children.length > 2) { acts.classList.add('many'); }
		}
		sh.body.style.display = 'none';
		sh.panel.querySelector('.cc-foot').style.cssText = 'position:static;border-top:0;margin-top:0;padding-top:0';
		sh.panel.style.marginBottom = '14px';
		sh.verdict(T.AdvTakeposCCCashGap, sfmt(S.gap || 0), gapCls(S.gap || 0));
		var figs = function (done) {
			sh.figs([[T.AdvTakeposCCCounted, fmt(S.counted || 0)], [T.AdvTakeposCCToSafe + (done ? ' (' + T.AdvTakeposCMToSafeDone + ')' : ''), fmt(S.tosafe || 0)],
				[T.AdvTakeposCCAllGap, sfmt(S.gap_all === undefined ? (S.gap || 0) : S.gap_all)]]);
		};
		figs(!!S.tosafe_done);
		resize(f);
		// Remise en coffre : virement Caisse -> Coffre enregistre une seule fois apres la cloture (le serveur verifie).
		if (D.tosafe_auto && !S.tosafe_done && (S.tosafe || 0) > 0 && !isDry()) {
			jQuery.ajax({url: URL + '?cc=tosafe&id=' + D.id, type: 'POST', dataType: 'json', data: {token: TOKEN}}).done(function (r) { if (r && r.ok && r.done) { figs(true); } });
		}
	}
})();
