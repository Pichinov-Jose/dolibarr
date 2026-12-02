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
 * \file    ajax/giftvoucher.php
 * \ingroup advancedtakepos
 * \brief   Bon d'achat scanne dans la fenetre Reglement de TakePOS.
 *          action=check (lecture) : etat du bon et montant applicable a la vente.
 *          action=arm (POST + jeton) : garde le bon en session pour la vente ; le reglement TakePOS qui suit le
 *          rattache au bon (trigger interface_50_modAdvancedTakepos).
 *          action=identify (lecture, jeton) : bon scanne dans l'ecran de vente, vente facultative (js/gvscan.js.php).
 *
 *          GiftVoucher 1.2.0 (methodes presentes) : montants lus sur le solde du bon (getRemaining) ; avec
 *          GIFTVOUCHER_PARTIAL_USE, pas de bon de reliquat, le solde reste sur le meme bon (left) ; avec
 *          GIFTVOUCHER_HOLDER_CHECK, un bon nominatif presente pour un autre client demande l'accord du vendeur
 *          (holder_block, puis arm avec holder_ok=1). Avec GiftVoucher 1.1, rien ne change.
 */

if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}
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

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';

global $conf, $db, $user, $langs;

$langs->loadLangs(array('main', 'bills'));
$langs->load('advancedtakepos@advancedtakepos');

top_httphead('application/json');

$out = array('ok' => false, 'error' => '');

if (!isModEnabled('giftvoucher') || getDolGlobalInt('ADVANCEDTAKEPOS_GIFTVOUCHER') != 1 || !dol_include_once('/giftvoucher/class/giftvoucher.class.php')) {
	$out['error'] = 'Disabled';
	echo json_encode($out);
	exit;
}
if (empty($user->id) || !$user->hasRight('takepos', 'run')) {
	$out['error'] = $langs->transnoentitiesnoconv('NotEnoughPermissions');
	echo json_encode($out);
	exit;
}
$langs->load('giftvoucher@giftvoucher');

$action = GETPOST('action', 'aZ09');
$code = trim(GETPOST('code', 'alphanohtml'));
// GiftVoucher 1.2.0 : solde sur le meme bon et controle du titulaire, chacun selon son reglage.
$gvpartial = (getDolGlobalInt('GIFTVOUCHER_PARTIAL_USE') == 1 && method_exists('GiftVoucher', 'getRemaining'));
$gvholder = (getDolGlobalInt('GIFTVOUCHER_HOLDER_CHECK') == 1 && method_exists('GiftVoucher', 'isOtherHolder'));

/**
 * Solde, valeur d'origine et titulaire d'un bon, et titulaire different du client de la vente.
 *
 * @param  GiftVoucher $voucher Bon
 * @param  int         $socid   Client de la vente (0 = pas de vente)
 * @param  bool        $check   Controle du titulaire actif
 * @return array<string,mixed>
 */
function advtpGvInfo($voucher, $socid, $check)
{
	global $langs;
	$bal = method_exists($voucher, 'getRemaining') ? (float) $voucher->getRemaining() : (float) $voucher->amount;
	$o = array('balance' => (float) price2num($bal, 'MT'), 'partial' => ($bal < (float) $voucher->amount - 0.004 && $bal > 0.004),
		'holder_name' => '', 'other_holder' => false, 'holder_block' => false, 'holder_msg' => '');
	if (!empty($voucher->fk_soc) && method_exists($voucher, 'isOtherHolder') && method_exists($voucher, 'getThirdpartyName')) {
		// Bon nominatif : un tiers qui n'est pas le client par defaut d'une caisse (isOtherHolder(-1) vrai).
		if ($voucher->isOtherHolder(-1)) {
			$o['holder_name'] = $voucher->getThirdpartyName();
			if ($socid > 0 && $voucher->isOtherHolder($socid)) {
				$o['other_holder'] = true;
				$o['holder_block'] = $check;
				$o['holder_msg'] = $langs->transnoentitiesnoconv('AdvTakeposGvOtherHolder', $o['holder_name'], $voucher->getThirdpartyName($socid));
			}
		}
	}
	return $o;
}
$facid = GETPOSTINT('facid');
$allowexpired = (getDolGlobalInt('ADVANCEDTAKEPOS_GV_ALLOW_EXPIRED') == 1);

// Bon de retour : remboursement d'un avoir de caisse en bon (POST avec jeton). Le bon est cree par le trigger du module
// au reglement TakePOS (mode Bon d'achat), du montant rembourse, de type « avoir » (validite GIFTVOUCHER_VALIDITY_MONTHS_CREDIT).
if ($action === 'retarm') {
	top_httphead('application/json');
	$out = array('ok' => false);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || GETPOST('token', 'alpha') !== currentToken()) {
		$out['error'] = 'Token';
		echo json_encode($out);
		exit;
	}
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	$langs->load('advancedtakepos@advancedtakepos');
	$cn = new Facture($db);
	$fid = GETPOSTINT('facid');
	if ($fid <= 0 || $cn->fetch($fid) <= 0 || (int) $cn->type !== Facture::TYPE_CREDIT_NOTE || $cn->module_source !== 'takepos' || (float) $cn->getRemainToPay() >= 0) {
		$out['error'] = $langs->transnoentitiesnoconv('AdvTakeposGvRetBad');
		echo json_encode($out);
		exit;
	}
	if (!isset($_SESSION['advtp_gvret']) || !is_array($_SESSION['advtp_gvret'])) {
		$_SESSION['advtp_gvret'] = array();
	}
	$_SESSION['advtp_gvret'][$fid] = array('time' => dol_now());
	$out['ok'] = true;
	echo json_encode($out);
	exit;
}

if ($action === 'arm' && ($_SERVER['REQUEST_METHOD'] !== 'POST' || GETPOST('token', 'alpha') !== currentToken())) {
	$out['error'] = $langs->transnoentitiesnoconv('ErrorBadValueForParameter', 'token');
	echo json_encode($out);
	exit;
}

// Bon scanne dans l'ecran de vente (js/gvscan.js.php) : identification seule, la vente est facultative. found=false
// quand le code n'est pas un bon (la caisse lance alors la recherche d'articles).
if ($action === 'identify') {
	$voucher = new GiftVoucher($db);
	$out['found'] = false;
	if ($code === '' || $voucher->fetch(0, $code) <= 0) {
		$out['ok'] = true;
		echo json_encode($out);
		exit;
	}
	$out['found'] = true;
	$out['id'] = (int) $voucher->id;
	$out['ref'] = $voucher->ref;
	// Presentation comme la page de scan du module (choix de Jose, 28/11) : type, etat, date d'emission.
	$out['type_label'] = $langs->transnoentitiesnoconv($voucher->type_voucher == GiftVoucher::TYPE_CREDIT ? 'GiftVoucherTypeCredit' : 'GiftVoucherTypeGift');
	$out['emission'] = $voucher->date_emission ? dol_print_date($voucher->date_emission, 'day') : '';
	$out['status_label'] = $langs->transnoentitiesnoconv($voucher->status == GiftVoucher::STATUS_USED ? 'GiftVoucherStatusUsed'
		: ($voucher->status == GiftVoucher::STATUS_CANCELED ? 'GiftVoucherStatusCanceled' : ($voucher->isRedeemable() ? 'GiftVoucherStatusOpen' : 'GiftVoucherStatusExpired')));
	$out['amount'] = (float) $voucher->amount;
	$out['validity'] = $voucher->date_validite ? dol_print_date($voucher->date_validite, 'day') : '';
	$out['message'] = '';
	if ($voucher->status == GiftVoucher::STATUS_USED) {
		$out['state'] = 'used';
		$out['message'] = $langs->transnoentitiesnoconv('AdvTakeposGvUsed', $voucher->date_exerce ? dol_print_date($voucher->date_exerce, 'day') : '?');
	} elseif ($voucher->status == GiftVoucher::STATUS_CANCELED) {
		$out['state'] = 'canceled';
		$out['message'] = $langs->transnoentitiesnoconv('AdvTakeposGvCanceled');
	} elseif (!$voucher->isRedeemable()) {
		$out['state'] = 'expired';
		$out['message'] = $langs->transnoentitiesnoconv('AdvTakeposGvExpired', $out['validity']);
	} else {
		$out['state'] = 'valid';
	}
	$out['usable'] = ($out['state'] === 'valid' || ($out['state'] === 'expired' && $allowexpired));
	// Impression du bon (bouton Bon d'achat > Consulter) : bon encore ouvert et droit de lecture du module.
	$out['printable'] = ((int) $voucher->status == GiftVoucher::STATUS_OPEN && $user->hasRight('giftvoucher', 'read'));
	// Vente en cours (facultative) : ce qui serait encaisse sur le bon.
	$out['remain'] = 0;
	$out['apply'] = 0;
	$inv = new Facture($db);
	$saleok = ($facid > 0 && $inv->fetch($facid) > 0 && $inv->module_source === 'takepos' && (int) $inv->type == Facture::TYPE_STANDARD
		&& in_array((int) $inv->status, array(Facture::STATUS_DRAFT, Facture::STATUS_VALIDATED)) && empty($inv->paye));
	$out = array_merge($out, advtpGvInfo($voucher, $saleok ? (int) $inv->socid : 0, $gvholder));
	if ($saleok) {
		$out['remain'] = (float) price2num($inv->getRemainToPay(), 'MT');
		$out['apply'] = (float) price2num(min($out['balance'], max(0, $out['remain'])), 'MT');
	}
	$out['ok'] = true;
	echo json_encode($out);
	exit;
}

// Vente en cours de reglement : une vente TakePOS brouillon ou validee non soldee.
$invoice = new Facture($db);
if ($facid <= 0 || $invoice->fetch($facid) <= 0 || $invoice->module_source !== 'takepos'
	|| !in_array((int) $invoice->status, array(Facture::STATUS_DRAFT, Facture::STATUS_VALIDATED)) || !empty($invoice->paye)
	|| (int) $invoice->type != Facture::TYPE_STANDARD) {
	$out['error'] = $langs->transnoentitiesnoconv('AdvTakeposGvNoSale');
	echo json_encode($out);
	exit;
}
$remain = (float) price2num($invoice->getRemainToPay(), 'MT');

$voucher = new GiftVoucher($db);
if ($code === '' || $voucher->fetch(0, $code) <= 0) {
	$out['state'] = 'unknown';
	$out['message'] = $langs->transnoentitiesnoconv('GiftVoucherNotFound', $code);
	echo json_encode($out);
	exit;
}
$out['ref'] = $voucher->ref;
$out['amount'] = (float) $voucher->amount;
$out['validity'] = $voucher->date_validite ? dol_print_date($voucher->date_validite, 'day') : '';
if ($voucher->status == GiftVoucher::STATUS_USED) {
	$out['state'] = 'used';
	$used = $voucher->date_exerce ? dol_print_date($voucher->date_exerce, 'day') : '?';
	$usedon = '';
	if ($voucher->fk_facture > 0) {
		$f = new Facture($db);
		if ($f->fetch($voucher->fk_facture) > 0) {
			$usedon = $f->ref;
		}
	}
	$out['message'] = $langs->transnoentitiesnoconv('AdvTakeposGvUsed', $used).($usedon !== '' ? ' ('.$usedon.')' : '');
} elseif ($voucher->status == GiftVoucher::STATUS_CANCELED) {
	$out['state'] = 'canceled';
	$out['message'] = $langs->transnoentitiesnoconv('AdvTakeposGvCanceled');
} elseif (!$voucher->isRedeemable()) {
	$out['state'] = 'expired';
	$out['message'] = $langs->transnoentitiesnoconv('AdvTakeposGvExpired', $out['validity']);
	$out['canforce'] = $allowexpired;
} else {
	$out['state'] = 'valid';
}
$usable = ($out['state'] === 'valid' || ($out['state'] === 'expired' && $allowexpired));
$out = array_merge($out, advtpGvInfo($voucher, (int) $invoice->socid, $gvholder));
$out['apply'] = (float) price2num(min($out['balance'], $remain), 'MT');
// Reliquat : nouveau bon (rest) sans solde sur le meme bon, solde restant sur le bon (left) avec.
$out['rest'] = $gvpartial ? 0.0 : (float) price2num(max(0, $out['balance'] - $remain), 'MT');
$out['left'] = $gvpartial ? (float) price2num(max(0, $out['balance'] - $out['apply']), 'MT') : 0.0;
$out['remain'] = $remain;

if ($action === 'check') {
	$out['ok'] = $usable;
	echo json_encode($out);
	exit;
}

if ($action === 'arm') {
	$force = GETPOSTINT('force');
	if (!$usable || ($out['state'] === 'expired' && !$force) || $out['apply'] <= 0) {
		$out['error'] = !empty($out['message']) ? $out['message'] : $langs->transnoentitiesnoconv('AdvTakeposGvNoSale');
		echo json_encode($out);
		exit;
	}
	if (!isset($_SESSION['advtp_gv']) || !is_array($_SESSION['advtp_gv'])) {
		$_SESSION['advtp_gv'] = array();
	}
	// Bon nominatif d'un autre client : seulement avec l'accord du vendeur (bouton « Accepter quand meme »).
	$holderok = (GETPOSTINT('holder_ok') == 1);
	if (!empty($out['holder_block']) && !$holderok) {
		$out['error'] = $out['holder_msg'];
		echo json_encode($out);
		exit;
	}
	$_SESSION['advtp_gv'][$facid] = array('code' => $voucher->ref, 'time' => dol_now(), 'force' => ($out['state'] === 'expired' ? 1 : 0),
		'holder_ok' => ($holderok && !empty($out['other_holder'])) ? 1 : 0);
	$out['ok'] = true;
	echo json_encode($out);
	exit;
}

$out['error'] = 'Bad action';
echo json_encode($out);
