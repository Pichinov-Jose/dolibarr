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
 * \file    ajax/sendall.php
 * \ingroup advancedtakepos
 * \brief   Fenetre Envoyer, « Tout en un e-mail » (Commande + acompte en caisse) : le formulaire d'envoi standard de la
 *          facture affichee s'ouvre avec, en pieces jointes, les PDF de la vente : ticket, acompte AC... et commande CO...
 *          (le plus recent de chacun, genere s'il manque). Les pieces sont rangees dans la session du formulaire (FormMail,
 *          suivi inv<id>) puis le formulaire est ouvert SANS mode=init, qui les effacerait. Rien n'est envoye ici : la
 *          personne relit, ajoute ou retire des pieces, puis envoie depuis le formulaire.
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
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
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/html.formmail.class.php';
dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');

global $conf, $db, $user, $langs;

$langs->loadLangs(array('main', 'bills', 'orders', 'mails'));
$langs->load('advancedtakepos@advancedtakepos');

if (empty($user->id) || (!$user->hasRight('takepos', 'run') && empty($user->admin)) || !$user->hasRight('facture', 'lire')) {
	accessforbidden();
}

$facid = GETPOSTINT('facid');
$invoice = new Facture($db);
if ($facid <= 0 || $invoice->fetch($facid) <= 0 || (int) $invoice->status == Facture::STATUS_DRAFT || !in_array($invoice->entity, explode(',', getEntity('invoice')))) {
	accessforbidden();
}

/**
 * PDF le plus recent d'un objet (facture ou commande), genere s'il n'existe pas encore, comme le formulaire d'envoi.
 *
 * @param  CommonObject $obj    Facture ou commande
 * @param  string       $outdir Dossier des documents du module
 * @param  string       $model  Modele PDF par defaut
 * @return string               Fichier, ou vide
 */
function advtpSendAllPdf($obj, $outdir, $model)
{
	global $langs;
	$ref = dol_sanitizeFileName($obj->ref);
	$find = function () use ($outdir, $ref) {
		$fp = dol_most_recent_file($outdir.'/'.$ref, preg_quote($ref, '/').'[^\-]+');
		return (is_array($fp) && !empty($fp['fullname']) && is_readable($fp['fullname'])) ? $fp['fullname'] : '';
	};
	$file = $find();
	if ($file === '') {
		$m = !empty($obj->model_pdf) ? $obj->model_pdf : $model;
		if ($m !== '' && $obj->generateDocument($m, $langs) > 0) {
			$file = $find();
		}
	}
	return $file;
}

$dirInv = empty($conf->facture->multidir_output[$invoice->entity]) ? $conf->facture->dir_output : $conf->facture->multidir_output[$invoice->entity];
$files = array();
$f = advtpSendAllPdf($invoice, $dirInv, getDolGlobalString('FACTURE_ADDON_PDF'));
if ($f !== '') {
	$files[] = $f;
}
$docs = AdvtpOrderDeposit::docsFor($db, $invoice);
if ($docs) {
	foreach (array('ticket', 'dep') as $k) {
		if (!empty($docs[$k]) && (int) $docs[$k]['id'] != (int) $invoice->id) {
			$o = new Facture($db);
			if ($o->fetch((int) $docs[$k]['id']) > 0) {
				$f = advtpSendAllPdf($o, $dirInv, getDolGlobalString('FACTURE_ADDON_PDF'));
				if ($f !== '') {
					$files[] = $f;
				}
			}
		}
	}
	if (!empty($docs['order']) && $user->hasRight('commande', 'lire')) {
		$o = new Commande($db);
		if ($o->fetch((int) $docs['order']['id']) > 0) {
			$dirCmd = empty($conf->commande->multidir_output[$o->entity]) ? $conf->commande->dir_output : $conf->commande->multidir_output[$o->entity];
			$f = advtpSendAllPdf($o, $dirCmd, getDolGlobalString('COMMANDE_ADDON_PDF'));
			if ($f !== '') {
				$files[] = $f;
			}
		}
	}
}

// Pieces jointes du formulaire d'envoi de cette facture (meme suivi que compta/facture/card.php).
$formmail = new FormMail($db);
$formmail->trackid = 'inv'.$invoice->id;
$formmail->clear_attached_files();
foreach (array_unique($files) as $f) {
	$formmail->add_attached_files($f, basename($f), dol_mimetype($f));
}

// Modele d'e-mail de l'envoi groupe, selon les pieces :
// - avec acompte (ticket + acompte + bon de commande) : ADVANCEDTAKEPOS_SENDALL_TEMPLATE ;
// - commande SANS acompte pas encore remise (ticket + bon de commande, reglee au retrait) : ADVANCEDTAKEPOS_SENDALL_TEMPLATE_NODEP ;
// - sinon (vente du retrait d'une commande deja remise...) : modele des factures de la caisse.
$tplcaisse = getDolGlobalInt('TAKEPOS_EMAIL_TEMPLATE_INVOICE');
if ($docs && !empty($docs['dep'])) {
	$tplid = getDolGlobalInt('ADVANCEDTAKEPOS_SENDALL_TEMPLATE', $tplcaisse);
} elseif ($docs && !empty($docs['order']) && in_array((int) $docs['order']['status'], array(Commande::STATUS_VALIDATED, Commande::STATUS_SHIPMENTONPROCESS))) {
	$tplid = getDolGlobalInt('ADVANCEDTAKEPOS_SENDALL_TEMPLATE_NODEP', $tplcaisse);
} else {
	$tplid = $tplcaisse;
}
header('Location: '.DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $invoice->id).'&action=presend'.($tplid > 0 ? '&modelmailselected='.$tplid : '')
	.'&dol_hide_topmenu=1&dol_hide_leftmenu=1&dol_openinpopup=advtpsend#formmailbeforetitle');
exit;
