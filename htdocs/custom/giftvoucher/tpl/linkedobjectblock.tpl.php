<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 * GPL v3+ — see core/modules/modGiftvoucher.class.php
 */

/**
 * \file    tpl/linkedobjectblock.tpl.php
 * \ingroup giftvoucher
 * \brief   Lignes « Bon d'achat » du bloc « Objets liés » (fiche facture, etc.) : pour chaque bon, son rôle sur la
 *          pièce (vendu sur cette facture, ou montant utilisé pour la régler), sa valeur et son état.
 */

// Protection contre un appel direct
if (empty($conf) || !is_object($conf)) {
	print "Error, template page can't be called as URL";
	exit(1);
}

print "<!-- BEGIN PHP TEMPLATE giftvoucher/tpl/linkedobjectblock.tpl.php -->\n";

global $noMoreLinkedObjectBlockAfter;

$langs = $GLOBALS['langs'];
$langs->load('giftvoucher@giftvoucher');
$linkedObjectBlock = $GLOBALS['linkedObjectBlock'];
// Pièce affichée : $object est celui de Form::showLinkedObjectBlock(), qui inclut ce gabarit
$parentobject = (isset($object) && is_object($object)) ? $object : null;

$ilink = 0;
foreach ($linkedObjectBlock as $key => $objectlink) {
	$ilink++;
	$trclass = 'oddeven';
	if ($ilink == count($linkedObjectBlock) && empty($noMoreLinkedObjectBlockAfter) && count($linkedObjectBlock) <= 1) {
		$trclass .= ' liste_sub_total';
	}

	// Rôle du bon sur la pièce affichée
	$role = '';
	if (is_object($parentobject) && $parentobject->element == 'facture') {
		if ((int) $objectlink->fk_facture_emission === (int) $parentobject->id) {
			$role = $langs->trans('GiftVoucherLinkSold');
		} else {
			$sql = "SELECT SUM(amount) as total FROM ".MAIN_DB_PREFIX."giftvoucher_use";
			$sql .= " WHERE fk_giftvoucher = ".((int) $objectlink->id)." AND fk_facture = ".((int) $parentobject->id)." AND amount > 0";
			$res = $objectlink->db->query($sql);
			$obj = $res ? $objectlink->db->fetch_object($res) : null;
			if ($obj && (float) $obj->total > 0) {
				$role = $langs->trans('GiftVoucherLinkUsed', price($obj->total, 0, $langs, 1, -1, -1, $conf->currency));
			}
		}
	}
	if ($role === '' && $objectlink->fk_soc > 0) {
		$role = dol_escape_htmltag($objectlink->getThirdpartyName());
	}

	print '<tr class="'.$trclass.'" data-element="'.$objectlink->element.'" data-id="'.$objectlink->id.'">';
	print '<td class="linkedcol-element tdoverflowmax100">'.$langs->trans($objectlink->type_voucher == GiftVoucher::TYPE_CREDIT ? 'GiftVoucherTypeCredit' : 'GiftVoucherTypeGift').'</td>';
	print '<td class="linkedcol-name tdoverflowmax150">'.$objectlink->getNomUrl(1).'</td>';
	print '<td class="linkedcol-ref tdoverflowmax200">'.$role.'</td>';
	print '<td class="linkedcol-date center">'.dol_print_date($objectlink->date_emission, 'day').'</td>';
	print '<td class="linkedcol-amount right nowraponall">'.price($objectlink->amount).'</td>';
	print '<td class="linkedcol-statut right">'.$objectlink->getLibStatut(3).'</td>';
	print '<td class="linkedcol-action right"></td>';
	print "</tr>\n";
}

print "<!-- END PHP TEMPLATE -->\n";
