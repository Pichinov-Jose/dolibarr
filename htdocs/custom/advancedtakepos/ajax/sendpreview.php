<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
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
 * \file    ajax/sendpreview.php
 * \ingroup advancedtakepos
 * \brief   Loupe « Facture (PDF) » de la fenetre Envoyer : la facture PDF que le formulaire d'envoi joindrait
 *          (document le plus recent de la facture, genere s'il n'existe pas encore, comme ce formulaire),
 *          affichee en images (Ghostscript) pour etre lisible sur tout appareil : le navigateur d'Android
 *          n'affiche pas un PDF dans une page. Sans Ghostscript, le PDF lui-meme. Bouton Retour.
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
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
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';

global $conf, $db, $user, $langs;

$langs->loadLangs(array('main', 'bills'));
$langs->load('advancedtakepos@advancedtakepos');

if (empty($user->id) || (!$user->hasRight('takepos', 'run') && empty($user->admin)) || !$user->hasRight('facture', 'lire')) {
	accessforbidden();
}

$facid = GETPOSTINT('facid');
$back = (string) GETPOST('backtopage', 'alpha');
if (!preg_match('#^/[^/\\\\]#', $back) || preg_match('/[\r\n<>"\']/', $back)) {
	$back = '';
}

$invoice = new Facture($db);
if ($facid <= 0 || $invoice->fetch($facid) <= 0 || !in_array($invoice->entity, explode(',', getEntity('invoice')))) {
	accessforbidden();
}

/**
 * Document le plus recent de la facture, comme le formulaire d'envoi de la fiche (card_presend.tpl.php).
 *
 * @param  Facture $invoice Facture
 * @return string           Fichier, ou vide
 */
function advtpInvoicePdfFile($invoice)
{
	global $conf;
	$ref = dol_sanitizeFileName($invoice->ref);
	$dir = (empty($conf->facture->multidir_output[$invoice->entity]) ? $conf->facture->dir_output : $conf->facture->multidir_output[$invoice->entity]).'/'.$ref;
	$fileparams = dol_most_recent_file($dir, preg_quote($ref, '/').'[^\-]+');
	return (is_array($fileparams) && !empty($fileparams['fullname']) && is_readable($fileparams['fullname'])) ? $fileparams['fullname'] : '';
}

$file = advtpInvoicePdfFile($invoice);
if ($file === '' && $invoice->status != Facture::STATUS_DRAFT) {
	// Pas encore de PDF : genere comme le ferait le formulaire d'envoi, dans la langue du client si besoin.
	$outputlangs = $langs;
	if (getDolGlobalInt('MAIN_MULTILANGS')) {
		$invoice->fetch_thirdparty();
		$newlang = is_object($invoice->thirdparty) ? (string) $invoice->thirdparty->default_lang : '';
		if ($newlang !== '' && $newlang != $langs->defaultlang) {
			$outputlangs = new Translate('', $conf);
			$outputlangs->setDefaultLang($newlang);
			$outputlangs->loadLangs(array('main', 'bills'));
		}
	}
	$model = $invoice->model_pdf ? $invoice->model_pdf : getDolGlobalString('FACTURE_ADDON_PDF');
	if ($invoice->generateDocument($model, $outputlangs) > 0) {
		$file = advtpInvoicePdfFile($invoice);
	}
}

$title = $langs->transnoentitiesnoconv('AdvTakeposPreviewInvoice', $invoice->ref);
if ($file === '') {
	top_htmlhead('', $title);
	print '<body class="center" style="padding:12px;"><p style="font-size:1.2em;">'.$langs->trans('AdvTakeposPreviewFailed').'</p>';
	if ($back !== '') {
		print '<p><a href="'.dol_escape_htmltag($back).'">'.$langs->trans('AdvTakeposPreviewBack').'</a></p>';
	}
	print '</body></html>';
	exit;
}

// Pages en images (Ghostscript, chemin fixe : aucune commande lancee depuis un reglage).
$pngs = array();
$gs = '';
foreach (array('/usr/bin/gs', '/usr/local/bin/gs', '/opt/homebrew/bin/gs') as $candidate) {
	if (@is_executable($candidate)) {
		$gs = $candidate;
		break;
	}
}
if ($gs !== '' && function_exists('exec')) {
	$tmpdir = DOL_DATA_ROOT.'/advancedtakepos/temp/preview_'.dol_print_date(dol_now(), 'dayhourlog').'_'.mt_rand(1000, 9999);
	if (dol_mkdir($tmpdir) >= 0) {
		$cmd = $gs.' -q -dSAFER -dBATCH -dNOPAUSE -sDEVICE=png16m -dTextAlphaBits=4 -dGraphicsAlphaBits=4 -r110 -dFirstPage=1 -dLastPage=5 '
			.escapeshellarg('-sOutputFile='.$tmpdir.'/p%02d.png').' '.escapeshellarg($file).' 2>&1';
		$out = array();
		$ret = 1;
		@exec($cmd, $out, $ret);
		if ($ret == 0) {
			$files = glob($tmpdir.'/p*.png');
			sort($files);
			foreach ($files as $f) {
				$pngs[] = (string) file_get_contents($f);
			}
		} else {
			dol_syslog('advancedtakepos sendpreview Ghostscript '.$ret.' '.implode(' ', $out), LOG_WARNING);
		}
		dol_delete_dir_recursive($tmpdir);
	}
}

if (empty($pngs)) {
	// Sans Ghostscript : le PDF lui-meme (affiche par les navigateurs d'ordinateur).
	top_httphead('application/pdf');
	header('Content-Disposition: inline; filename="'.basename($file).'"');
	readfile($file);
	exit;
}

top_htmlhead('', $title, 0, 0, array(), array('/takepos/css/pos.css.php'));
print '<body style="padding:10px;background:#e9ecef;">';
print '<div style="display:flex;align-items:center;gap:12px;margin-bottom:10px;">';
if ($back !== '') {
	print '<a href="'.dol_escape_htmltag($back).'" style="display:inline-block;padding:12px 20px;font-size:1.1em;text-decoration:none;background:#0066AA;color:#fff;border-radius:6px;">';
	print '<span class="fa fa-arrow-left paddingrightonly"></span>'.$langs->trans('AdvTakeposPreviewBack').'</a>';
}
print '<b style="font-size:1.1em;">'.dol_escape_htmltag($title).'</b></div>';
foreach ($pngs as $png) {
	print '<img alt="" src="data:image/png;base64,'.base64_encode($png).'" style="display:block;margin:0 auto 12px;width:900px;max-width:100%;height:auto;background:#fff;box-shadow:0 1px 6px rgba(0,0,0,.25);">';
}
print '</body></html>';
