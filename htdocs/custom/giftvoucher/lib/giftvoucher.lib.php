<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 * GPL v3+ — see modGiftvoucher.class.php
 */

/**
 * \file    lib/giftvoucher.lib.php
 * \ingroup giftvoucher
 * \brief   Fonctions support du module GiftVoucher.
 */

/**
 * Onglets de la page d'administration.
 *
 * @return array<array{0:string,1:string,2:string}>
 */
function giftvoucherAdminPrepareHead()
{
	global $langs;
	$langs->load('giftvoucher@giftvoucher');
	$h = 0;
	$head = array();
	$head[$h][0] = dol_buildpath('/giftvoucher/admin/setup.php', 1);
	$head[$h][1] = $langs->trans('Settings');
	$head[$h][2] = 'settings';
	return $head;
}

/**
 * Le tiers d'un bon désigne-t-il vraiment son titulaire ?
 *
 * Non s'il n'y en a pas, ni s'il s'agit du client par défaut d'une caisse TakePOS
 * (CASHDESK_ID_THIRDPARTY<terminal>) : un bon vendu ou rendu en caisse sans client choisi y est
 * rattaché, il reste un bon au porteur.
 *
 * @param int $socid Tiers du bon (fk_soc)
 * @return bool
 */
function giftvoucherIsNominative($socid)
{
	global $conf;

	$socid = (int) $socid;
	if ($socid <= 0) {
		return false;
	}
	foreach ((array) $conf->global as $name => $value) {
		if (strpos((string) $name, 'CASHDESK_ID_THIRDPARTY') === 0 && (int) $value === $socid) {
			return false;
		}
	}
	return true;
}

/**
 * Tableau de l'historique d'un bon : utilisations (montant, vente, règlement, client, vendeur, dérogation)
 * et changements d'état.
 *
 * @param GiftVoucher $voucher Bon
 * @param string      $style   Style CSS du conteneur
 * @return string HTML
 */
function giftvoucherHistoryTable($voucher, $style = '')
{
	global $db, $langs, $conf;

	$langs->load('giftvoucher@giftvoucher');
	$rows = $voucher->getHistory();
	$out = '<div class="div-table-responsive-no-min"'.($style ? ' style="'.dol_escape_htmltag($style).'"' : '').'>';
	$out .= '<table class="noborder centpercent">';
	$out .= '<tr class="liste_titre"><td colspan="7">'.$langs->trans('GiftVoucherHistory').'</td></tr>';
	if (!count($rows)) {
		$out .= '<tr class="oddeven"><td colspan="7"><span class="opacitymedium">'.$langs->trans('GiftVoucherNoHistory').'</span></td></tr>';
	} else {
		$out .= '<tr class="liste_titre">';
		$out .= '<td>'.$langs->trans('Date').'</td>';
		$out .= '<td class="right">'.$langs->trans('GiftVoucherHistAmount').'</td>';
		$out .= '<td class="right">'.$langs->trans('GiftVoucherRemaining').'</td>';
		$out .= '<td>'.$langs->trans('Invoice').'</td>';
		$out .= '<td>'.$langs->trans('GiftVoucherSaleCustomer').'</td>';
		$out .= '<td>'.$langs->trans('User').'</td>';
		$out .= '<td>'.$langs->trans('Note').'</td>';
		$out .= '</tr>';
		foreach ($rows as $r) {
			$out .= '<tr class="oddeven">';
			$out .= '<td class="nowraponall">'.dol_print_date($r->date_use, 'dayhour').'</td>';
			$out .= '<td class="right nowraponall">'.((float) $r->amount != 0 ? price($r->amount, 0, $langs, 1, -1, -1, $conf->currency) : '').'</td>';
			$out .= '<td class="right nowraponall">'.($r->remaining_after !== null ? price($r->remaining_after, 0, $langs, 1, -1, -1, $conf->currency) : '').'</td>';
			$fac = '';
			if ($r->fk_facture > 0 && $r->facture_ref) {
				$fac = '<a href="'.DOL_URL_ROOT.'/compta/facture/card.php?facid='.((int) $r->fk_facture).'">'.dol_escape_htmltag($r->facture_ref).'</a>';
			}
			$out .= '<td class="nowraponall">'.$fac.'</td>';
			$soc = '';
			if ($r->fk_soc > 0 && $r->soc_name) {
				$soc = '<a href="'.DOL_URL_ROOT.'/societe/card.php?socid='.((int) $r->fk_soc).'">'.dol_escape_htmltag($r->soc_name).'</a>';
			}
			$out .= '<td>'.$soc.'</td>';
			$out .= '<td>'.dol_escape_htmltag((string) $r->login).'</td>';
			$note = dol_escape_htmltag((string) $r->note);
			if (!empty($r->holder_override)) {
				$note = '<span class="badge badge-warning">'.$langs->trans('GiftVoucherHolderOverride').'</span>'.($note !== '' ? ' '.$note : '');
			}
			$out .= '<td>'.$note.'</td>';
			$out .= '</tr>';
		}
	}
	$out .= '</table></div>';
	return $out;
}
