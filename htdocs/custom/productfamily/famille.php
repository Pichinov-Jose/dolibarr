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
 * \file    famille.php
 * \ingroup productfamily
 * \brief   List of the product families and detail of one family (members, stock, value, sales).
 */

$res = 0;
if (!$res && file_exists('../main.inc.php')) {
	$res = @include '../main.inc.php';
}
if (!$res && file_exists('../../main.inc.php')) {
	$res = @include '../../main.inc.php';
}
if (!$res && file_exists('../../../main.inc.php')) {
	$res = @include '../../../main.inc.php';
}
if (!$res) {
	die('Include of main fails');
}
dol_include_once('/productfamily/class/productfamilylink.class.php');
$langs->loadLangs(array('products', 'productfamily@productfamily'));
if (!$user->admin && !$user->hasRight('produit', 'lire')) {
	accessforbidden();
}

$search = GETPOST('search', 'alphanohtml');
$type = GETPOST('type', 'aZ09');
if (!in_array($type, ProductFamilyLink::types())) {
	$type = '';
}
$fk_parent = GETPOSTINT('fk_parent');
$dialog = GETPOSTINT('dialog');

$tl = MAIN_DB_PREFIX.'productfamily_link';
$entity = (int) $conf->entity;

/**
 * Sales of a product on validated invoices
 *
 * @param DoliDB $db  Database handler
 * @param int    $pid Product id
 * @return float[]    array(qty, total HT)
 */
function pfSales($db, $pid)
{
	$resql = $db->query("SELECT SUM(fd.qty) AS q, SUM(fd.total_ht) AS ht FROM ".MAIN_DB_PREFIX."facturedet fd JOIN ".MAIN_DB_PREFIX."facture f ON f.rowid = fd.fk_facture WHERE fd.fk_product = ".((int) $pid)." AND f.fk_statut > 0");
	$o = $resql ? $db->fetch_object($resql) : null;
	return array((float) ($o->q ?? 0), (float) ($o->ht ?? 0));
}

/**
 * Label of a link type
 *
 * @param Translate $langs Lang object
 * @param string    $type  Link type
 * @return string
 */
function pfTypeLabel($langs, $type)
{
	return $type == ProductFamilyLink::TYPE_KEZIA ? $langs->trans('PfTypeKezia') : $langs->trans('PfTypeParent');
}

if ($dialog) {
	top_htmlhead('', $langs->trans('PfMenu'));
	print '<body class="pfdialog">';
} else {
	llxHeader('', $langs->trans('PfMenu'));
}

// The Kezia extrafields only exist on instances migrated with them (not on Argonaute for kezia_groupe):
// select them only when the column exists, otherwise NULL, so the pages never fail on a missing column.
$pfcols = array();
$resql = $db->query("SHOW COLUMNS FROM ".MAIN_DB_PREFIX."product_extrafields");
while ($resql && ($c = $db->fetch_object($resql))) {
	$pfcols[$c->Field] = true;
}
$sqlgroupe = (!empty($pfcols['kezia_groupe']) ? 'pe.kezia_groupe' : 'NULL');
$sqlidart = (!empty($pfcols['kezia_idart']) ? 'pe2.kezia_idart' : 'NULL');
$sqlgroupe2 = (!empty($pfcols['kezia_groupe']) ? 'pe2.kezia_groupe' : 'NULL');

if ($fk_parent > 0) {
	// ---- family detail ----
	$pp = null;
	$resql = $db->query("SELECT p.rowid, p.ref, p.label, p.stock, p.pmp, ".$sqlgroupe." AS kezia_groupe FROM ".MAIN_DB_PREFIX."product p LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields pe ON pe.fk_object = p.rowid WHERE p.rowid = ".((int) $fk_parent));
	if ($resql) {
		$pp = $db->fetch_object($resql);
	} else {
		dol_print_error($db);
	}
	if ($pp) {
		if (!$dialog) {
			print '<a href="'.$_SERVER['PHP_SELF'].'">&larr; '.$langs->trans('PfBackToList').'</a><br><br>';
		}
		print load_fiche_titre($langs->trans('PfFamilyOf').' <a href="'.DOL_URL_ROOT.'/product/card.php?id='.$pp->rowid.'" target="_top">'.dol_escape_htmltag($pp->ref).'</a> — '.dol_escape_htmltag($pp->label).(!empty($pp->kezia_groupe) ? ' <span class="badge badge-status4 badge-status">'.$langs->trans('PfKeziaArchive').'</span>' : ''), (isModEnabled('variants') && ($user->admin || $user->hasRight('produit', 'creer'))) ? '<a class="butAction" target="_top" href="'.dol_buildpath('/productfamily/convert.php', 1).'?mode=manual&fk_family='.((int) $pp->rowid).'">'.$langs->trans('PfConvert').'</a>' : '', '');
		print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
		print '<tr class="liste_titre"><td>'.$langs->trans('Ref').'</td><td>'.$langs->trans('Label').'</td><td>'.$langs->trans('PfLinkType').'</td><td>'.$langs->trans('PfSource').'</td><td class="right">'.$langs->trans('Stock').'</td><td class="right">PMP</td><td class="right">'.$langs->trans('PfValue').'</td><td class="right">'.$langs->trans('PfQtySold').'</td><td class="right">'.$langs->trans('PfRevenue').'</td></tr>';

		list($pq, $pht) = pfSales($db, (int) $pp->rowid);
		$tstock = (float) $pp->stock;
		$tval = ((float) $pp->stock) * ((float) $pp->pmp);
		$tq = $pq;
		$tht = $pht;
		print '<tr class="oddeven"><td><a href="'.DOL_URL_ROOT.'/product/card.php?id='.$pp->rowid.'" target="_top"><b>'.dol_escape_htmltag($pp->ref).'</b></a></td><td>'.dol_escape_htmltag($pp->label).'</td><td>'.$langs->trans('PfFamilyItself').'</td><td></td><td class="right">'.price2num($pp->stock).'</td><td class="right">'.price($pp->pmp).'</td><td class="right">'.price(((float) $pp->stock) * ((float) $pp->pmp)).'</td><td class="right">'.price2num($pq).'</td><td class="right">'.price($pht).'</td></tr>';

		$sql = "SELECT p.rowid, p.ref, p.label, p.stock, p.pmp, l.link_type, l.source FROM ".$tl." l JOIN ".MAIN_DB_PREFIX."product p ON p.rowid = l.fk_child";
		$sql .= " WHERE l.entity = ".$entity." AND l.fk_parent = ".((int) $pp->rowid);
		if ($type) {
			$sql .= " AND l.link_type = '".$db->escape($type)."'";
		}
		$sql .= " ORDER BY l.link_type, p.ref";
		$resql = $db->query($sql);
		$n = 0;
		while ($resql && ($o = $db->fetch_object($resql))) {
			$n++;
			$tstock += (float) $o->stock;
			$tval += ((float) $o->stock) * ((float) $o->pmp);
			list($mq, $mht) = pfSales($db, (int) $o->rowid);
			$tq += $mq;
			$tht += $mht;
			print '<tr class="oddeven"><td><a href="'.DOL_URL_ROOT.'/product/card.php?id='.$o->rowid.'" target="_top">'.dol_escape_htmltag($o->ref).'</a></td><td>'.dol_escape_htmltag($o->label).'</td><td>'.pfTypeLabel($langs, $o->link_type).'</td><td>'.dol_escape_htmltag($o->source).'</td><td class="right">'.price2num($o->stock).'</td><td class="right">'.price($o->pmp).'</td><td class="right">'.price(((float) $o->stock) * ((float) $o->pmp)).'</td><td class="right">'.price2num($mq).'</td><td class="right">'.price($mht).'</td></tr>';
		}
		print '<tr class="liste_total"><td colspan="4">'.$langs->trans('Total').' ('.$n.' '.$langs->trans('PfMembers').')</td><td class="right"><b>'.price2num($tstock).'</b></td><td></td><td class="right"><b>'.price($tval).'</b></td><td class="right"><b>'.price2num($tq).'</b></td><td class="right"><b>'.price($tht).'</b></td></tr>';
		print '</table></div>';
	}
} else {
	// ---- families list ----
	print load_fiche_titre($langs->trans('PfListTitle'), '', 'product');
	print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'">';
	print '<input type="text" name="search" value="'.dol_escape_htmltag($search).'" placeholder="'.$langs->trans('PfSearch').'" class="minwidth200"> ';
	print '<select name="type" class="flat"><option value="">'.$langs->trans('PfAllTypes').'</option>';
	foreach (ProductFamilyLink::types() as $t) {
		print '<option value="'.$t.'"'.($type == $t ? ' selected' : '').'>'.pfTypeLabel($langs, $t).'</option>';
	}
	print '</select> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('Search').'"></form><br>';

	$sql = "SELECT pp.rowid, pp.ref, pp.label, pp.stock AS pstock, pp.pmp AS ppmp, ".$sqlidart." AS kezia_idart, ".$sqlgroupe2." AS kezia_groupe,";
	$sql .= " GROUP_CONCAT(DISTINCT l.link_type) AS types, COUNT(DISTINCT l.fk_child) AS nb, SUM(pc.stock) AS tstock, SUM(pc.stock * pc.pmp) AS tval";
	$sql .= " FROM ".$tl." l";
	$sql .= " JOIN ".MAIN_DB_PREFIX."product pp ON pp.rowid = l.fk_parent";
	$sql .= " JOIN ".MAIN_DB_PREFIX."product pc ON pc.rowid = l.fk_child";
	$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields pe2 ON pe2.fk_object = pp.rowid";
	$sql .= " WHERE l.entity = ".$entity;
	if ($type) {
		$sql .= " AND l.link_type = '".$db->escape($type)."'";
	}
	if ($search !== '') {
		$sql .= " AND (pp.ref LIKE '%".$db->escape($search)."%' OR pp.label LIKE '%".$db->escape($search)."%')";
	}
	$sql .= " GROUP BY pp.rowid, pp.ref, pp.label, pp.stock, pp.pmp".(!empty($pfcols['kezia_idart']) ? ", pe2.kezia_idart" : "").(!empty($pfcols['kezia_groupe']) ? ", pe2.kezia_groupe" : "")." ORDER BY pp.ref LIMIT 500";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_print_error($db);
	}
	print '<div class="div-table-responsive-no-min"><table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans('PfFamilyRef').'</td><td>'.$langs->trans('Label').'</td><td>'.$langs->trans('PfLinkType').'</td><td class="right">IDArt</td><td class="right">'.$langs->trans('PfMembers').'</td><td class="right">'.$langs->trans('PfStockParent').'</td><td class="right">'.$langs->trans('PfStockFamily').'</td><td class="right">'.$langs->trans('PfValue').'</td></tr>';
	$n = 0;
	while ($resql && ($o = $db->fetch_object($resql))) {
		$n++;
		$labels = array();
		foreach (explode(',', (string) $o->types) as $t) {
			$labels[] = pfTypeLabel($langs, $t);
		}
		print '<tr class="oddeven">';
		print '<td><a href="'.$_SERVER['PHP_SELF'].'?fk_parent='.$o->rowid.($type ? '&type='.$type : '').'"><b>'.dol_escape_htmltag($o->ref).'</b></a>'.(!empty($o->kezia_groupe) ? ' <span class="badge badge-status4 badge-status">'.$langs->trans('PfKeziaArchive').'</span>' : '').'</td>';
		print '<td>'.dol_escape_htmltag($o->label).'</td>';
		print '<td>'.implode(', ', $labels).'</td>';
		print '<td class="right">'.dol_escape_htmltag((string) $o->kezia_idart).'</td>';
		print '<td class="right">'.((int) $o->nb).'</td>';
		print '<td class="right">'.price2num($o->pstock).'</td>';
		print '<td class="right"><b>'.price2num((float) $o->pstock + (float) $o->tstock).'</b></td>';
		print '<td class="right">'.price((float) $o->tval + ((float) $o->pstock) * ((float) $o->ppmp)).'</td>';
		print '</tr>';
	}
	if (!$n) {
		print '<tr><td colspan="8"><span class="opacitymedium">'.$langs->trans('PfNoFamily').'</span></td></tr>';
	}
	print '</table></div>';
}

if ($dialog) {
	print '</body></html>';
} else {
	llxFooter();
}
$db->close();
