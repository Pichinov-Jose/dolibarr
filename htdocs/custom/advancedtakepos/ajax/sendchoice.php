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
 * \file    ajax/sendchoice.php
 * \ingroup advancedtakepos
 * \brief   Fenetre Envoyer (popup TakePOS) : choix entre la facture en PDF, par le formulaire d'envoi
 *          de la fiche facture, et le ticket : en PDF (module takeposdirectprint, meme presentation que le ticket
 *          imprime) quand il est disponible, sinon dans le corps de l'e-mail par l'envoi natif takepos/send.php
 *          (ticket standard, sans logo ni QR code : il fait doublon avec le ticket en PDF, d'ou le choix exclusif).
 *          Une loupe a droite de chaque bouton montre le document avant l'envoi (ajax/sendpreview.php pour la
 *          facture, takeposdirectprint ticketpdf.php?action=preview pour le ticket).
 *          Seulement pour une vente validee (reglee) : un brouillon n'a ni numero ni PDF.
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

global $conf, $db, $user, $langs;

$langs->loadLangs(array('main', 'bills', 'cashdesk', 'mails'));
$langs->load('advancedtakepos@advancedtakepos');

if (empty($user->id) || (!$user->hasRight('takepos', 'run') && empty($user->admin))) {
	accessforbidden();
}

$facid = GETPOSTINT('facid');
$invoice = new Facture($db);
$found = ($facid > 0 && $invoice->fetch($facid) > 0);
if ($found) {
	$invoice->fetch_thirdparty();
}

top_htmlhead('', '', 0, 0, array(), array('/takepos/css/pos.css.php'));

print '<body class="center" style="padding:12px;">';
if (!$found) {
	print '<p>'.$langs->trans('ErrorRecordNotFound').'</p>';
} elseif ((int) $invoice->statut == Facture::STATUS_DRAFT) {
	// Brouillon : pas encore de numero ni de PDF, et le ticket ne serait pas definitif.
	print '<p style="font-size:1.2em;">'.$langs->trans('AdvTakeposSendNeedValidated').'</p>';
} else {
	$email = is_object($invoice->thirdparty) ? $invoice->thirdparty->email : '';
	print '<p style="font-size:1.1em;"><b>'.dol_escape_htmltag($invoice->ref).'</b>';
	if (is_object($invoice->thirdparty)) {
		print ' &ndash; '.dol_escape_htmltag($invoice->thirdparty->name);
	}
	print '<br><span class="opacitymedium">'.($email ? dol_escape_htmltag($email) : $langs->trans('AdvTakeposSendNoEmail')).'</span></p>';
	if (getDolGlobalString('MAIN_DISABLE_ALL_MAILS')) {
		print '<p class="warning">'.$langs->trans('AdvTakeposSendMailsDisabled').'</p>';
	}
	// Le style calcbutton de pos.css ne vise que les <button> : liens peints au bleu des boutons TakePOS, a la taille du tactile.
	// Chaque document : bouton d'envoi + loupe d'apercu collee a sa droite.
	$btnstyle = 'display:inline-block;padding:18px 24px;min-width:220px;font-size:1.2em;text-decoration:none;background:#0066AA;color:#fff;border-radius:6px 0 0 6px;';
	$solostyle = 'display:inline-block;padding:18px 24px;min-width:220px;font-size:1.2em;text-decoration:none;background:#0066AA;color:#fff;border-radius:6px;';
	$loupestyle = 'display:inline-block;padding:18px 20px;font-size:1.2em;text-decoration:none;background:#0066AA;color:#fff;border-radius:0 6px 6px 0;border-left:1px solid rgba(255,255,255,.45);';
	$self = dol_buildpath('/advancedtakepos/ajax/sendchoice.php', 1).'?facid='.((int) $invoice->id);
	$loupe = function ($href) use ($loupestyle, $langs) {
		return '<a style="'.$loupestyle.'" href="'.$href.'" title="'.dol_escape_htmltag($langs->trans('AdvTakeposPreview')).'" aria-label="'.dol_escape_htmltag($langs->trans('AdvTakeposPreview')).'"><span class="fa fa-search"></span></a>';
	};
	$tplid = getDolGlobalInt('TAKEPOS_EMAIL_TEMPLATE_INVOICE');
	print '<div style="display:flex;gap:16px;justify-content:center;flex-wrap:wrap;margin-top:12px;">';
	if ($user->hasRight('facture', 'lire')) {
		// Formulaire d'envoi standard de la fiche facture : modele d'e-mail, destinataires, PDF genere et joint.
		// dol_openinpopup : masque les menus sans les memoriser en session pour la suite de la navigation.
		// Le modele choisi pour la caisse (TAKEPOS_EMAIL_TEMPLATE_INVOICE) est preselectionne, sinon le formulaire part du texte standard.
		$tplid = getDolGlobalInt('TAKEPOS_EMAIL_TEMPLATE_INVOICE');
		$url = DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $invoice->id).'&action=presend&mode=init'.($tplid > 0 ? '&modelmailselected='.$tplid : '').'&dol_hide_topmenu=1&dol_hide_leftmenu=1&dol_openinpopup=advtpsend#formmailbeforetitle';
		print '<span style="display:inline-flex;">';
		print '<a style="'.$btnstyle.'" href="'.$url.'">';
		print '<span class="fa fa-file-pdf paddingrightonly"></span>'.$langs->trans('AdvTakeposSendInvoicePdf').'</a>';
		print $loupe(dol_buildpath('/advancedtakepos/ajax/sendpreview.php', 1).'?facid='.((int) $invoice->id).'&backtopage='.urlencode($self));
		print '</span>';
	}
	if (isModEnabled('takeposdirectprint') && is_readable(dol_buildpath('/takeposdirectprint/ticketpdf.php', 0))) {
		// Ticket en PDF (module takeposdirectprint) : meme mise en page que le ticket imprime, joint a l'e-mail.
		// Loupe : apercu du ticket tel qu'il partirait (takeposdirectprint 0.5.1 et plus), sans compter comme une impression.
		dol_include_once('/takeposdirectprint/lib/takeposdirectprint.lib.php');
		$haspreview = function_exists('takeposdirectprintPdfToPng');
		print '<span style="display:inline-flex;">';
		print '<a style="'.($haspreview ? $btnstyle : $solostyle).'" href="'.dol_buildpath('/takeposdirectprint/ticketpdf.php', 1).'?facid='.((int) $invoice->id).'">';
		print '<span class="fa fa-file-pdf paddingrightonly"></span>'.$langs->trans('AdvTakeposSendTicketPdf').'</a>';
		if ($haspreview) {
			print $loupe(dol_buildpath('/takeposdirectprint/ticketpdf.php', 1).'?action=preview&token='.newToken().'&facid='.((int) $invoice->id).'&backtopage='.urlencode($self));
		}
		print '</span>';
	} else {
		// Sinon, envoi natif du ticket (corps de l'e-mail), le meme que le bouton Envoyer le ticket de TakePOS.
		print '<a style="'.$solostyle.'" href="'.DOL_URL_ROOT.'/takepos/send.php?facid='.((int) $invoice->id).'">';
		print '<span class="fa fa-receipt paddingrightonly"></span>'.$langs->trans('AdvTakeposSendTicket').'</a>';
	}
	print '</div>';
	// Commande + acompte en caisse : ticket, acompte et commande lies a la vente, chacun par son formulaire d'envoi, et
	// l'ensemble en un seul e-mail (ajax/sendall.php : les PDF sont joints au formulaire d'envoi de cette facture).
	if (getDolGlobalInt('ADVANCEDTAKEPOS_ORDER_DEPOSIT') == 1 && is_readable(dol_buildpath('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php', 0))) {
		dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');
		$docs = AdvtpOrderDeposit::docsFor($db, $invoice);
		if ($docs) {
			$hide = '&dol_hide_topmenu=1&dol_hide_leftmenu=1&dol_openinpopup=advtpsend#formmailbeforetitle';
			print '<p style="margin:22px 0 6px;font-size:1.1em;"><b>'.$langs->trans('AdvTakeposSendOrderDocs').'</b></p>';
			print '<div style="display:flex;gap:16px;justify-content:center;flex-wrap:wrap;">';
			foreach (array('ticket', 'dep') as $k) {
				if (!empty($docs[$k]) && (int) $docs[$k]['id'] != (int) $invoice->id && $user->hasRight('facture', 'lire')) {
					$url = DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $docs[$k]['id']).'&action=presend&mode=init'.($tplid > 0 ? '&modelmailselected='.$tplid : '').$hide;
					print '<span style="display:inline-flex;">';
					print '<a style="'.$btnstyle.'" href="'.$url.'"><span class="fa fa-file-pdf paddingrightonly"></span>'.dol_escape_htmltag($langs->trans($k === 'dep' ? 'AdvTakeposSendDepositPdf' : 'AdvTakeposSendTicketInvoicePdf', $docs[$k]['ref'])).'</a>';
					print $loupe(dol_buildpath('/advancedtakepos/ajax/sendpreview.php', 1).'?facid='.((int) $docs[$k]['id']).'&backtopage='.urlencode($self));
					print '</span>';
				}
			}
			if (!empty($docs['order']) && $user->hasRight('commande', 'lire')) {
				$url = DOL_URL_ROOT.'/commande/card.php?id='.((int) $docs['order']['id']).'&action=presend&mode=init'.$hide;
				print '<a style="'.$solostyle.'" href="'.$url.'"><span class="fa fa-file-pdf paddingrightonly"></span>'.dol_escape_htmltag($langs->trans('AdvTakeposSendOrderPdf', $docs['order']['ref'])).'</a>';
			}
			if ($user->hasRight('facture', 'lire')) {
				print '<a style="'.$solostyle.'background:#13774a;" href="'.dol_buildpath('/advancedtakepos/ajax/sendall.php', 1).'?facid='.((int) $invoice->id).'">';
				print '<span class="fa fa-paper-plane paddingrightonly"></span>'.$langs->trans('AdvTakeposSendAll').'</a>';
			}
			print '</div>';
		}
	}
}
print '</body></html>';
