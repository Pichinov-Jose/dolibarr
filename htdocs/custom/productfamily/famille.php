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
 * \brief   List of the product families (standard Dolibarr list with filters, columns and barcodes)
 *          and detail of one family (members, codes, stock, value, sales).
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

$action = GETPOST('action', 'aZ09');
$type = GETPOST('type', 'aZ09');
if (!in_array($type, ProductFamilyLink::types())) {
	$type = '';
}
$fk_parent = GETPOSTINT('fk_parent');
$dialog = GETPOSTINT('dialog');
$optioncss = GETPOST('optioncss', 'alpha');
$contextpage = GETPOST('contextpage', 'aZ') ? GETPOST('contextpage', 'aZ') : 'productfamilylist';

$tl = MAIN_DB_PREFIX.'productfamily_link';
$entity = (int) $conf->entity;
$form = new Form($db);
$permissiontoconvert = (isModEnabled('variants') && ($user->admin || $user->hasRight('produit', 'creer')));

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

/**
 * SQL condition (on an alias of llx_product_barcode_alias) of the codes that come from the Kezia history:
 * Kezia internal codes (role kezia, 000000…), label codes (role label, 520…), main codes archived by the trigger
 * (role old), and every code imported from Kezia (source kezia_multicode or ean_kezia).
 *
 * @param string $alias Table alias
 * @return string
 */
function pfAliasKeziaSql($alias)
{
	return "(".$alias.".role IN ('kezia', 'label', 'old') OR ".$alias.".source LIKE '%kezia%')";
}

/**
 * Add a code to a list of codes (one entry per code: active wins, notes are merged)
 *
 * @param array<string,array<string,mixed>> $list   List, modified
 * @param string                            $code   Code
 * @param string                            $note   Note shown next to the code (supplier name…)
 * @param int                               $active 0 if the code is inactive (duplicate held by another product)
 * @return void
 */
function pfAddCode(&$list, $code, $note = '', $active = 1)
{
	$code = trim((string) $code);
	if ($code === '') {
		return;
	}
	if (!isset($list[$code])) {
		$list[$code] = array('code' => $code, 'notes' => array(), 'active' => (int) $active);
	} elseif ($active) {
		$list[$code]['active'] = 1;
	}
	$note = trim((string) $note);
	if ($note !== '') {
		$list[$code]['notes'][$note] = $note;
	}
}

/**
 * Secondary codes of products, by origin (the main barcode llx_product.barcode is not included):
 * - fourn: barcodes of the supplier prices, with the supplier name;
 * - kezia: extrafield ean_kezia (when it exists) and multibarcode codes of the Kezia history;
 * - other: the other multibarcode codes (added at the scan…).
 * The multibarcode table may be missing (module not installed): its codes are then ignored.
 * Inactive multibarcode codes (duplicates held by another product) are kept with active = 0.
 *
 * @param DoliDB $db  Database handler
 * @param int[]  $ids Product ids
 * @return array<int,array<string,array<string,array<string,mixed>>>> Product id => origin => code => code data
 */
function pfOtherCodes($db, $ids)
{
	$out = array();
	$ids = array_filter(array_map('intval', $ids));
	if (empty($ids)) {
		return $out;
	}
	$in = implode(',', array_unique($ids));
	$resql = $db->query("SELECT x.fk_product AS id, x.barcode AS code, s.nom AS note FROM ".MAIN_DB_PREFIX."product_fournisseur_price x LEFT JOIN ".MAIN_DB_PREFIX."societe s ON s.rowid = x.fk_soc WHERE x.fk_product IN (".$in.") AND x.barcode IS NOT NULL AND x.barcode <> ''");
	while ($resql && ($o = $db->fetch_object($resql))) {
		pfAddCode($out[(int) $o->id]['fourn'], $o->code, (string) $o->note);
	}
	if (pfHasEanKezia($db)) {
		$resql = $db->query("SELECT fk_object AS id, ean_kezia AS code FROM ".MAIN_DB_PREFIX."product_extrafields WHERE fk_object IN (".$in.") AND ean_kezia IS NOT NULL AND ean_kezia <> ''");
		while ($resql && ($o = $db->fetch_object($resql))) {
			pfAddCode($out[(int) $o->id]['kezia'], $o->code);
		}
	}
	if (pfHasAliasTable($db)) {
		$resql = $db->query("SELECT x.fk_product AS id, x.barcode AS code, x.active, ".pfAliasKeziaSql('x')." AS iskezia FROM ".MAIN_DB_PREFIX."product_barcode_alias x WHERE x.fk_product IN (".$in.") AND x.entity IN (".getEntity('product').")");
		while ($resql && ($o = $db->fetch_object($resql))) {
			pfAddCode($out[(int) $o->id][$o->iskezia ? 'kezia' : 'other'], $o->code, '', (int) $o->active);
		}
	}
	return $out;
}

/**
 * Whether the table of the multibarcode module exists (the module may not be installed)
 *
 * @param DoliDB $db Database handler
 * @return bool
 */
function pfHasAliasTable($db)
{
	static $has = null;
	if ($has === null) {
		$resql = $db->query("SHOW TABLES LIKE '".$db->escape(MAIN_DB_PREFIX."product_barcode_alias")."'");
		$has = ($resql && $db->num_rows($resql) > 0);
	}
	return $has;
}

/**
 * Whether the extrafield ean_kezia exists (instances migrated from Kezia only)
 *
 * @param DoliDB $db Database handler
 * @return bool
 */
function pfHasEanKezia($db)
{
	global $pfcols;
	return !empty($pfcols['ean_kezia']);
}

/**
 * HTML of a list of codes: the first ones, the others behind a "+N" that opens on click (works on touch screens).
 * Inactive codes are greyed and struck through, after the active ones.
 *
 * @param array<int|string,string|array<string,mixed>> $codes   Codes: plain strings or code data from pfAddCode()
 * @param string[]                                     $exclude Codes not to show (already in another column)
 * @param int                                          $show    Number of codes shown before folding
 * @return string
 */
function pfCodesHtml($codes, $exclude = array(), $show = 2)
{
	global $langs;
	$list = array();
	foreach ((array) $codes as $c) {
		if (!is_array($c)) {
			$c = array('code' => (string) $c, 'notes' => array(), 'active' => 1);
		}
		$c['code'] = trim($c['code']);
		if ($c['code'] === '' || in_array($c['code'], $exclude, true)) {
			continue;
		}
		pfAddCode($list, $c['code'], '', $c['active']);
		foreach ($c['notes'] as $n) {
			pfAddCode($list, $c['code'], $n, $c['active']);
		}
	}
	if (empty($list)) {
		return '';
	}
	uasort($list, function ($a, $b) {
		return $b['active'] - $a['active'];
	});
	$html = array();
	foreach ($list as $c) {
		$h = dol_escape_htmltag($c['code']);
		if ($c['notes']) {
			$h .= ' <span class="opacitymedium small">'.dol_escape_htmltag(implode(', ', $c['notes'])).'</span>';
		}
		if (!$c['active']) {
			$h = '<span class="pfinactive" title="'.dol_escape_htmltag($langs->trans('PfInactiveCode')).'">'.$h.'</span>';
		}
		$html[] = $h;
	}
	if (count($html) <= $show + 1) {
		return '<span class="pfcodes">'.implode('<br>', $html).'</span>';
	}
	return '<span class="pfcodes">'.implode('<br>', array_slice($html, 0, $show)).'</span><details class="pfcodes"><summary>+'.(count($html) - $show).'</summary><span class="pfcodes">'.implode('<br>', array_slice($html, $show)).'</span></details>';
}

/**
 * SQL condition: one of the secondary codes (of the given origins) of the family product or of one of its members
 * matches the search. Inactive codes count too (they are shown). Written as IN (subqueries) so that MySQL resolves
 * the matching products once.
 *
 * @param DoliDB   $db      Database handler
 * @param string   $search  Searched text
 * @param string   $linksql SQL condition on the link table alias lm (entity, link type)
 * @param string[] $origins Origins: fourn, kezia, other
 * @return string
 */
function pfOtherCodesSearchSql($db, $search, $linksql, $origins = array('fourn', 'kezia', 'other'))
{
	$match = array();
	if (in_array('fourn', $origins)) {
		$match[] = "SELECT x.fk_product FROM ".MAIN_DB_PREFIX."product_fournisseur_price x WHERE ".natural_search('x.barcode', $search, 0, 1);
	}
	if (in_array('kezia', $origins) && pfHasEanKezia($db)) {
		$match[] = "SELECT x.fk_object FROM ".MAIN_DB_PREFIX."product_extrafields x WHERE ".natural_search('x.ean_kezia', $search, 0, 1);
	}
	if (pfHasAliasTable($db) && (in_array('kezia', $origins) || in_array('other', $origins))) {
		$cond = '';
		if (!in_array('kezia', $origins)) {
			$cond = " AND NOT ".pfAliasKeziaSql('x');
		} elseif (!in_array('other', $origins)) {
			$cond = " AND ".pfAliasKeziaSql('x');
		}
		$match[] = "SELECT x.fk_product FROM ".MAIN_DB_PREFIX."product_barcode_alias x WHERE ".natural_search('x.barcode', $search, 0, 1).$cond;
	}
	if (empty($match)) {
		return '1 = 2';
	}
	$m = implode(' UNION ', $match);
	return "(pp.rowid IN (".$m.") OR pp.rowid IN (SELECT lm.fk_parent FROM ".MAIN_DB_PREFIX."productfamily_link lm WHERE ".$linksql." AND lm.fk_child IN (".$m.")))";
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

// Lists of codes: "+N" folding, inactive codes greyed and struck through
$pfstyle = '<style>details.pfcodes summary{cursor:pointer;color:var(--colortextlink,#263c5c)} details.pfcodes{display:block} .pfcodes{white-space:nowrap} .pfinactive{text-decoration:line-through;opacity:.5}</style>';

if ($fk_parent > 0) {
	// ---- family detail ----
	if ($dialog) {
		top_htmlhead('', $langs->trans('PfMenu'));
		print '<body class="pfdialog">';
	} else {
		llxHeader('', $langs->trans('PfMenu'));
	}
	print $pfstyle;
	$pp = null;
	$resql = $db->query("SELECT p.rowid, p.ref, p.label, p.barcode, p.stock, p.pmp, ".$sqlgroupe." AS kezia_groupe FROM ".MAIN_DB_PREFIX."product p LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields pe ON pe.fk_object = p.rowid WHERE p.rowid = ".((int) $fk_parent));
	if ($resql) {
		$pp = $db->fetch_object($resql);
	} else {
		dol_print_error($db);
	}
	if ($pp) {
		if (!$dialog) {
			print '<a href="'.$_SERVER['PHP_SELF'].'">&larr; '.$langs->trans('PfBackToList').'</a><br><br>';
		}
		print load_fiche_titre($langs->trans('PfFamilyOf').' <a href="'.DOL_URL_ROOT.'/product/card.php?id='.$pp->rowid.'" target="_top">'.dol_escape_htmltag($pp->ref).'</a> — '.dol_escape_htmltag($pp->label).(!empty($pp->kezia_groupe) ? ' <span class="badge badge-status4 badge-status">'.$langs->trans('PfKeziaArchive').'</span>' : ''), $permissiontoconvert ? '<a class="butAction" target="_top" href="'.dol_buildpath('/productfamily/convert.php', 1).'?mode=manual&fk_family='.((int) $pp->rowid).'">'.$langs->trans('PfConvert').'</a>' : '', '');

		$sql = "SELECT p.rowid, p.ref, p.label, p.barcode, p.stock, p.pmp, l.link_type, l.source FROM ".$tl." l JOIN ".MAIN_DB_PREFIX."product p ON p.rowid = l.fk_child";
		$sql .= " WHERE l.entity = ".$entity." AND l.fk_parent = ".((int) $pp->rowid);
		if ($type) {
			$sql .= " AND l.link_type = '".$db->escape($type)."'";
		}
		$sql .= " ORDER BY l.link_type, p.ref";
		$resql = $db->query($sql);
		$members = array();
		while ($resql && ($o = $db->fetch_object($resql))) {
			$members[] = $o;
		}
		$ids = array((int) $pp->rowid);
		foreach ($members as $o) {
			$ids[] = (int) $o->rowid;
		}
		$others = pfOtherCodes($db, $ids);
		// Cells of the secondary codes of one product: supplier, Kezia history, other
		$pfcells = function ($id, $barcode) use ($others) {
			$out = '';
			foreach (array('fourn', 'kezia', 'other') as $origin) {
				$out .= '<td>'.pfCodesHtml($others[$id][$origin] ?? array(), array($barcode)).'</td>';
			}
			return $out;
		};
		$selectable = ($permissiontoconvert && count($members) > 0);

		if ($selectable) {
			// Selection of the members to convert into variants: sent to the manual conversion
			print '<form method="GET" action="'.dol_buildpath('/productfamily/convert.php', 1).'" target="_top" id="pfselform">';
			print '<input type="hidden" name="mode" value="manual"><input type="hidden" name="fk_family" value="'.((int) $pp->rowid).'">';
		}
		print '<div class="div-table-responsive"><table class="noborder centpercent">';
		print '<tr class="liste_titre">';
		if ($selectable) {
			print '<td class="center width25">'.$form->showCheckAddButtons('checkforselect', 1).'</td>';
		}
		print '<td>'.$langs->trans('Ref').'</td><td>'.$langs->trans('Label').'</td><td>'.$langs->trans('BarCode').'</td><td>'.$langs->trans('PfEanFourn').'</td><td>'.$langs->trans('PfEanKezia').'</td><td>'.$langs->trans('PfOtherCodes').'</td><td>'.$langs->trans('PfLinkType').'</td><td>'.$langs->trans('PfSource').'</td><td class="right">'.$langs->trans('Stock').'</td><td class="right">PMP</td><td class="right">'.$langs->trans('PfValue').'</td><td class="right">'.$langs->trans('PfQtySold').'</td><td class="right">'.$langs->trans('PfRevenue').'</td></tr>';

		list($pq, $pht) = pfSales($db, (int) $pp->rowid);
		$tstock = (float) $pp->stock;
		$tval = ((float) $pp->stock) * ((float) $pp->pmp);
		$tq = $pq;
		$tht = $pht;
		print '<tr class="oddeven">';
		if ($selectable) {
			print '<td></td>';
		}
		print '<td class="nowraponall"><a href="'.DOL_URL_ROOT.'/product/card.php?id='.$pp->rowid.'" target="_top"><b>'.dol_escape_htmltag($pp->ref).'</b></a></td><td class="tdoverflowmax300">'.dol_escape_htmltag($pp->label).'</td><td>'.dol_escape_htmltag((string) $pp->barcode).'</td>'.$pfcells((int) $pp->rowid, (string) $pp->barcode).'<td>'.$langs->trans('PfFamilyItself').'</td><td></td><td class="right">'.price2num($pp->stock).'</td><td class="right">'.price((float) $pp->pmp).'</td><td class="right">'.price(((float) $pp->stock) * ((float) $pp->pmp)).'</td><td class="right">'.price2num($pq).'</td><td class="right">'.price($pht).'</td></tr>';

		foreach ($members as $o) {
			$tstock += (float) $o->stock;
			$tval += ((float) $o->stock) * ((float) $o->pmp);
			list($mq, $mht) = pfSales($db, (int) $o->rowid);
			$tq += $mq;
			$tht += $mht;
			print '<tr class="oddeven">';
			if ($selectable) {
				print '<td class="center"><input type="checkbox" class="flat checkforselect" name="toselect[]" value="'.((int) $o->rowid).'"></td>';
			}
			print '<td class="nowraponall"><a href="'.DOL_URL_ROOT.'/product/card.php?id='.$o->rowid.'" target="_top">'.dol_escape_htmltag($o->ref).'</a></td><td class="tdoverflowmax300">'.dol_escape_htmltag($o->label).'</td><td>'.dol_escape_htmltag((string) $o->barcode).'</td>'.$pfcells((int) $o->rowid, (string) $o->barcode).'<td>'.pfTypeLabel($langs, $o->link_type).'</td><td>'.dol_escape_htmltag($o->source).'</td><td class="right">'.price2num($o->stock).'</td><td class="right">'.price((float) $o->pmp).'</td><td class="right">'.price(((float) $o->stock) * ((float) $o->pmp)).'</td><td class="right">'.price2num($mq).'</td><td class="right">'.price($mht).'</td></tr>';
		}
		print '<tr class="liste_total">'.($selectable ? '<td></td>' : '').'<td colspan="8">'.$langs->trans('Total').' ('.count($members).' '.$langs->trans('PfMembers').')</td><td class="right"><b>'.price2num($tstock).'</b></td><td></td><td class="right"><b>'.price($tval).'</b></td><td class="right"><b>'.price2num($tq).'</b></td><td class="right"><b>'.price($tht).'</b></td></tr>';
		print '</table></div>';
		if ($selectable) {
			print '<div class="center"><input type="submit" class="button" id="pfselsubmit" value="'.dol_escape_htmltag($langs->trans('PfConvertSelection')).'" disabled></div>';
			print '</form>';
			print '<script>$(function () { function pfc() { var n = $("#pfselform .checkforselect:checked").length; $("#pfselsubmit").prop("disabled", n == 0).val('.json_encode($langs->transnoentitiesnoconv('PfConvertSelection')).' + (n ? " (" + n + ")" : "")); } $("#pfselform").on("change", ".checkforselect, #checkforselects", function () { setTimeout(pfc, 0); }); pfc(); });</script>';
		}
	}
	if ($dialog) {
		print '</body></html>';
	} else {
		llxFooter();
	}
	$db->close();
	exit;
}

// ---- families list (standard Dolibarr list) ----

$search_all = trim(GETPOST('search_all', 'alphanohtml'));
if ($search_all === '' && GETPOSTISSET('search')) {
	// Links of version 1.2 and before
	$search_all = trim(GETPOST('search', 'alphanohtml'));
}
$search_ref = GETPOST('search_ref', 'alphanohtml');
$search_label = GETPOST('search_label', 'alphanohtml');
$search_idart = GETPOST('search_idart', 'alphanohtml');
$search_nb = GETPOST('search_nb', 'alphanohtml');
$search_pstock = GETPOST('search_pstock', 'alphanohtml');
$search_fstock = GETPOST('search_fstock', 'alphanohtml');
$search_fval = GETPOST('search_fval', 'alphanohtml');
$search_ean = GETPOST('search_ean', 'alphanohtml');
$search_ean_members = GETPOST('search_ean_members', 'alphanohtml');
$search_ean_fourn = GETPOST('search_ean_fourn', 'alphanohtml');
$search_ean_kezia = GETPOST('search_ean_kezia', 'alphanohtml');
$search_ean_other = GETPOST('search_ean_other', 'alphanohtml');
$search_archive = GETPOST('search_archive', 'intcomma');
if ($search_archive !== '0' && $search_archive !== '1') {
	$search_archive = '';
}

$limit = GETPOSTINT('limit') ? GETPOSTINT('limit') : $conf->liste_limit;
$sortfield = GETPOST('sortfield', 'aZ09comma');
$sortorder = GETPOST('sortorder', 'aZ09comma');
$page = GETPOSTISSET('pageplusone') ? (GETPOSTINT('pageplusone') - 1) : GETPOSTINT('page');
if (empty($page) || $page < 0 || GETPOST('button_search', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
	$page = 0;
}
$offset = $limit * $page;

$arrayfields = array(
	'pp.ref' => array('label' => 'PfFamilyRef', 'checked' => '1', 'position' => 10),
	'pp.label' => array('label' => 'Label', 'checked' => '1', 'position' => 20),
	'types' => array('label' => 'PfLinkType', 'checked' => '1', 'position' => 30),
	'kezia_idart' => array('label' => 'IDArt', 'checked' => '1', 'position' => 40, 'enabled' => (string) (int) !empty($pfcols['kezia_idart'])),
	'pp.barcode' => array('label' => 'PfEanFamily', 'checked' => '1', 'position' => 50),
	'ean_members' => array('label' => 'PfEanMembers', 'checked' => '1', 'position' => 51),
	'ean_fourn' => array('label' => 'PfEanFourn', 'checked' => '1', 'position' => 52),
	'ean_kezia' => array('label' => 'PfEanKezia', 'checked' => '1', 'position' => 53),
	'ean_other' => array('label' => 'PfOtherCodes', 'checked' => '0', 'position' => 54),
	'nb' => array('label' => 'PfNbMembers', 'checked' => '1', 'position' => 60),
	'pstock' => array('label' => 'PfStockParent', 'checked' => '1', 'position' => 70),
	'fstock' => array('label' => 'PfStockFamily', 'checked' => '1', 'position' => 80),
	'fval' => array('label' => 'PfValue', 'checked' => '1', 'position' => 90),
);
foreach ($arrayfields as $k => $v) {
	$arrayfields[$k]['label'] = $langs->trans($v['label']);
	if (!isset($v['enabled'])) {
		$arrayfields[$k]['enabled'] = '1';
	}
}
$sortable = array('pp.ref', 'pp.label', 'kezia_idart', 'pp.barcode', 'nb', 'pstock', 'fstock', 'fval');
if (!in_array($sortfield, $sortable)) {
	$sortfield = 'pp.ref';
}
$sortorder = (strtoupper($sortorder) == 'DESC') ? 'DESC' : 'ASC';

// Actions
include DOL_DOCUMENT_ROOT.'/core/actions_changeselectedfields.inc.php';
if (GETPOST('button_removefilter_x', 'alpha') || GETPOST('button_removefilter.x', 'alpha') || GETPOST('button_removefilter', 'alpha')) {
	$search_all = $search_ref = $search_label = $search_idart = $search_nb = $search_pstock = $search_fstock = $search_fval = '';
	$search_ean = $search_ean_members = $search_ean_fourn = $search_ean_kezia = $search_ean_other = $type = '';
	$search_archive = '';
}

// Columns chosen by the user (this also updates $arrayfields, needed before loading the codes)
$leftcol = !empty($conf->main_checkbox_left_column) ? 1 : getDolGlobalInt('MAIN_CHECKBOX_LEFT_COLUMN');
$varpage = empty($contextpage) ? $_SERVER['PHP_SELF'] : $contextpage;
$selectedfields = $form->multiSelectArrayWithCheckbox('selectedfields', $arrayfields, $varpage, $leftcol ? 'left' : '');

// SQL
$typesql = ($type ? " AND l.link_type = '".$db->escape($type)."'" : '');
$membersql = "lm.entity = ".$entity.($type ? " AND lm.link_type = '".$db->escape($type)."'" : '');
$memberbarcodesql = function ($search) use ($tl, $entity, $type, $db) {
	return "pp.rowid IN (SELECT lb.fk_parent FROM ".$tl." lb JOIN ".MAIN_DB_PREFIX."product cb ON cb.rowid = lb.fk_child WHERE lb.entity = ".$entity.($type ? " AND lb.link_type = '".$db->escape($type)."'" : '')." AND ".natural_search('cb.barcode', $search, 0, 1).")";
};

$sql = "SELECT pp.rowid, pp.ref, pp.label, pp.barcode, COALESCE(pp.stock, 0) AS pstock, pp.pmp AS ppmp, ".$sqlidart." AS kezia_idart, ".$sqlgroupe2." AS kezia_groupe,";
$sql .= " GROUP_CONCAT(DISTINCT l.link_type) AS types, COUNT(DISTINCT l.fk_child) AS nb,";
$sql .= " COALESCE(pp.stock, 0) + COALESCE(SUM(pc.stock), 0) AS fstock,";
$sql .= " COALESCE(SUM(pc.stock * pc.pmp), 0) + COALESCE(pp.stock, 0) * COALESCE(pp.pmp, 0) AS fval";
$sql .= " FROM ".$tl." l";
$sql .= " JOIN ".MAIN_DB_PREFIX."product pp ON pp.rowid = l.fk_parent";
$sql .= " JOIN ".MAIN_DB_PREFIX."product pc ON pc.rowid = l.fk_child";
$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."product_extrafields pe2 ON pe2.fk_object = pp.rowid";
$sql .= " WHERE l.entity = ".$entity.$typesql;
if ($search_all !== '') {
	$sql .= " AND (".natural_search(array('pp.ref', 'pp.label', 'pp.barcode'), $search_all, 0, 1);
	$sql .= " OR ".$memberbarcodesql($search_all);
	$sql .= " OR ".pfOtherCodesSearchSql($db, $search_all, $membersql).")";
}
if ($search_ref !== '') {
	$sql .= natural_search('pp.ref', $search_ref);
}
if ($search_label !== '') {
	$sql .= natural_search('pp.label', $search_label);
}
if ($search_idart !== '' && !empty($pfcols['kezia_idart'])) {
	$sql .= natural_search('pe2.kezia_idart', $search_idart);
}
if ($search_archive !== '' && !empty($pfcols['kezia_groupe'])) {
	$sql .= ($search_archive ? " AND pe2.kezia_groupe IS NOT NULL AND pe2.kezia_groupe <> ''" : " AND (pe2.kezia_groupe IS NULL OR pe2.kezia_groupe = '')");
}
if ($search_ean !== '') {
	$sql .= natural_search('pp.barcode', $search_ean);
}
if ($search_ean_members !== '') {
	$sql .= " AND ".$memberbarcodesql($search_ean_members);
}
if ($search_ean_fourn !== '') {
	$sql .= " AND ".pfOtherCodesSearchSql($db, $search_ean_fourn, $membersql, array('fourn'));
}
if ($search_ean_kezia !== '') {
	$sql .= " AND ".pfOtherCodesSearchSql($db, $search_ean_kezia, $membersql, array('kezia'));
}
if ($search_ean_other !== '') {
	$sql .= " AND ".pfOtherCodesSearchSql($db, $search_ean_other, $membersql, array('other'));
}
$sql .= " GROUP BY pp.rowid, pp.ref, pp.label, pp.barcode, pp.stock, pp.pmp".(!empty($pfcols['kezia_idart']) ? ", pe2.kezia_idart" : "").(!empty($pfcols['kezia_groupe']) ? ", pe2.kezia_groupe" : "");
$having = '';
if ($search_nb !== '') {
	$having .= natural_search('nb', $search_nb, 1);
}
if ($search_pstock !== '') {
	$having .= natural_search('pstock', $search_pstock, 1);
}
if ($search_fstock !== '') {
	$having .= natural_search('fstock', $search_fstock, 1);
}
if ($search_fval !== '') {
	$having .= natural_search('fval', $search_fval, 1);
}
if ($having !== '') {
	$sql .= " HAVING 1 = 1".$having;
}

$nbtotalofrecords = '';
$resql = $db->query("SELECT COUNT(*) AS nb FROM (".$sql.") AS t");
if ($resql && ($o = $db->fetch_object($resql))) {
	$nbtotalofrecords = (int) $o->nb;
} else {
	dol_print_error($db);
}
if (($page * $limit) > (int) $nbtotalofrecords) {
	$page = 0;
	$offset = 0;
}
$sql .= $db->order($sortfield.($sortfield != 'pp.ref' ? ',pp.ref' : ''), $sortorder.($sortfield != 'pp.ref' ? ',ASC' : ''));
$sql .= $db->plimit($limit + 1, $offset);
$resql = $db->query($sql);
$rows = array();
if (!$resql) {
	dol_print_error($db);
}
while ($resql && ($o = $db->fetch_object($resql))) {
	$rows[] = $o;
}
$num = count($rows);
$rows = array_slice($rows, 0, $limit);

// Codes of the families of the page
$membercodes = array();
$othercodes = array();
$showorigins = array();
foreach (array('fourn', 'kezia', 'other') as $origin) {
	if (!empty($arrayfields['ean_'.$origin]['checked'])) {
		$showorigins[] = $origin;
	}
}
if ($rows && (!empty($arrayfields['ean_members']['checked']) || $showorigins)) {
	$pids = array();
	foreach ($rows as $o) {
		$pids[] = (int) $o->rowid;
	}
	$sqlm = "SELECT l.fk_parent, pc.rowid, pc.barcode FROM ".$tl." l JOIN ".MAIN_DB_PREFIX."product pc ON pc.rowid = l.fk_child WHERE l.entity = ".$entity." AND l.fk_parent IN (".implode(',', $pids).")".$typesql." ORDER BY pc.ref";
	$resm = $db->query($sqlm);
	$famof = array();
	while ($resm && ($m = $db->fetch_object($resm))) {
		$famof[(int) $m->rowid][] = (int) $m->fk_parent;
		if (trim((string) $m->barcode) !== '') {
			$membercodes[(int) $m->fk_parent][] = trim($m->barcode);
		}
	}
	if ($showorigins) {
		// Codes of the family product and of its members, gathered per family and per origin
		$codes = pfOtherCodes($db, array_merge($pids, array_keys($famof)));
		foreach ($codes as $pid => $byorigin) {
			$fams = $famof[$pid] ?? array();
			if (in_array($pid, $pids)) {
				$fams[] = $pid;
			}
			foreach ($fams as $f) {
				foreach ($byorigin as $origin => $list) {
					foreach ($list as $c) {
						pfAddCode($othercodes[$f][$origin], $c['code'], '', $c['active']);
						foreach ($c['notes'] as $n) {
							pfAddCode($othercodes[$f][$origin], $c['code'], $n, $c['active']);
						}
					}
				}
			}
		}
	}
}

// Params
$param = '';
if (!empty($contextpage) && $contextpage != $_SERVER['PHP_SELF']) {
	$param .= '&contextpage='.urlencode($contextpage);
}
if ($limit > 0 && $limit != $conf->liste_limit) {
	$param .= '&limit='.((int) $limit);
}
if ($optioncss != '') {
	$param .= '&optioncss='.urlencode($optioncss);
}
foreach (array('search_all', 'search_ref', 'search_label', 'search_idart', 'search_nb', 'search_pstock', 'search_fstock', 'search_fval', 'search_ean', 'search_ean_members', 'search_ean_fourn', 'search_ean_kezia', 'search_ean_other', 'search_archive', 'type') as $k) {
	if (${$k} !== '') {
		$param .= '&'.$k.'='.urlencode(${$k});
	}
}

// View
llxHeader('', $langs->trans('PfMenu'), '', '', 0, 0, '', '', '', 'mod-productfamily page-list');
print $pfstyle;

print '<form method="POST" id="searchFormList" action="'.$_SERVER['PHP_SELF'].'" name="formulaire">';
if ($optioncss != '') {
	print '<input type="hidden" name="optioncss" value="'.dol_escape_htmltag($optioncss).'">';
}
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="formfilteraction" id="formfilteraction" value="list">';
print '<input type="hidden" name="action" value="list">';
print '<input type="hidden" name="sortfield" value="'.dol_escape_htmltag($sortfield).'">';
print '<input type="hidden" name="sortorder" value="'.dol_escape_htmltag($sortorder).'">';
print '<input type="hidden" name="contextpage" value="'.dol_escape_htmltag($contextpage).'">';
print '<input type="hidden" name="page_y" value="">';

print_barre_liste($langs->trans('PfListTitle'), $page, $_SERVER['PHP_SELF'], $param, $sortfield, $sortorder, '', $num, $nbtotalofrecords, 'product', 0, '', '', $limit, 0, 0, 1);

// Search on all fields
$moreforfilter = '<div class="divsearchfield">';
$moreforfilter .= img_picto('', 'search', 'class="pictofixedwidth"').'<input type="text" name="search_all" value="'.dol_escape_htmltag($search_all).'" placeholder="'.dol_escape_htmltag($langs->trans('PfSearch')).'" class="minwidth200 maxwidth300">';
$moreforfilter .= '</div>';
print '<div class="liste_titre liste_titre_bydiv centpercent">'.$moreforfilter.'</div>';
if ($search_all !== '') {
	print '<div class="divsearchfieldfilter">'.$langs->trans('FilterOnInto', dol_escape_htmltag($search_all)).$langs->trans('PfSearchAllFields').'</div>';
}


print '<div class="div-table-responsive">';
print '<table class="tagtable nobottomiftotal liste listwithfilterbefore">';

// Filters
print '<tr class="liste_titre_filter">';
if ($leftcol) {
	print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons('left').'</td>';
}
if (!empty($arrayfields['pp.ref']['checked'])) {
	print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="search_ref" value="'.dol_escape_htmltag($search_ref).'"></td>';
}
if (!empty($arrayfields['pp.label']['checked'])) {
	print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="search_label" value="'.dol_escape_htmltag($search_label).'"></td>';
}
if (!empty($arrayfields['types']['checked'])) {
	$opts = array();
	foreach (ProductFamilyLink::types() as $t) {
		$opts[$t] = pfTypeLabel($langs, $t);
	}
	print '<td class="liste_titre">'.$form->selectarray('type', $opts, $type, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125');
	if (!empty($pfcols['kezia_groupe'])) {
		print '<br>'.$form->selectarray('search_archive', array('1' => $langs->trans('PfKeziaArchive'), '0' => $langs->trans('PfNotArchive')), $search_archive, 1, 0, 0, '', 0, 0, 0, '', 'maxwidth125');
	}
	print '</td>';
} else {
	print '<input type="hidden" name="type" value="'.dol_escape_htmltag($type).'">';
}
if (!empty($arrayfields['kezia_idart']['checked']) && !empty($arrayfields['kezia_idart']['enabled'])) {
	print '<td class="liste_titre right"><input class="flat width50" type="text" name="search_idart" value="'.dol_escape_htmltag($search_idart).'"></td>';
}
if (!empty($arrayfields['pp.barcode']['checked'])) {
	print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="search_ean" value="'.dol_escape_htmltag($search_ean).'"></td>';
}
if (!empty($arrayfields['ean_members']['checked'])) {
	print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="search_ean_members" value="'.dol_escape_htmltag($search_ean_members).'"></td>';
}
foreach (array('ean_fourn' => 'search_ean_fourn', 'ean_kezia' => 'search_ean_kezia', 'ean_other' => 'search_ean_other') as $k => $n) {
	if (!empty($arrayfields[$k]['checked'])) {
		print '<td class="liste_titre"><input class="flat maxwidth100" type="text" name="'.$n.'" value="'.dol_escape_htmltag(${$n}).'"></td>';
	}
}
foreach (array('nb' => 'search_nb', 'pstock' => 'search_pstock', 'fstock' => 'search_fstock', 'fval' => 'search_fval') as $k => $n) {
	if (!empty($arrayfields[$k]['checked'])) {
		print '<td class="liste_titre right"><input class="flat width50 right" type="text" name="'.$n.'" value="'.dol_escape_htmltag(${$n}).'"></td>';
	}
}
if (!$leftcol) {
	print '<td class="liste_titre center maxwidthsearch">'.$form->showFilterButtons().'</td>';
}
print '</tr>';

// Titles
print '<tr class="liste_titre">';
if ($leftcol) {
	print_liste_field_titre($selectedfields, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
}
$titles = array(
	'pp.ref' => array('pp.ref', ''), 'pp.label' => array('pp.label', ''), 'types' => array('', ''), 'kezia_idart' => array('kezia_idart', 'right '),
	'pp.barcode' => array('pp.barcode', ''), 'ean_members' => array('', ''), 'ean_fourn' => array('', ''), 'ean_kezia' => array('', ''), 'ean_other' => array('', ''),
	'nb' => array('nb', 'right '), 'pstock' => array('pstock', 'right '), 'fstock' => array('fstock', 'right '), 'fval' => array('fval', 'right '),
);
$nbfield = ($leftcol ? 1 : 0);
foreach ($titles as $k => $t) {
	if (!empty($arrayfields[$k]['checked']) && !empty($arrayfields[$k]['enabled'])) {
		print_liste_field_titre($arrayfields[$k]['label'], $_SERVER['PHP_SELF'], $t[0], '', $param, '', $sortfield, $sortorder, $t[1]);
		$nbfield++;
	}
}
if (!$leftcol) {
	print_liste_field_titre($selectedfields, $_SERVER['PHP_SELF'], '', '', '', '', $sortfield, $sortorder, 'center maxwidthsearch ');
}
$nbfield++;
print '</tr>';

// Lines
foreach ($rows as $o) {
	$url = $_SERVER['PHP_SELF'].'?fk_parent='.((int) $o->rowid).($type ? '&type='.urlencode($type) : '');
	print '<tr class="oddeven">';
	if ($leftcol) {
		print '<td></td>';
	}
	if (!empty($arrayfields['pp.ref']['checked'])) {
		print '<td class="nowraponall"><a href="'.$url.'"><b>'.dol_escape_htmltag($o->ref).'</b></a></td>';
	}
	if (!empty($arrayfields['pp.label']['checked'])) {
		print '<td class="tdoverflowmax250" title="'.dol_escape_htmltag($o->label).'">'.dol_escape_htmltag($o->label).'</td>';
	}
	if (!empty($arrayfields['types']['checked'])) {
		$labels = array();
		foreach (explode(',', (string) $o->types) as $t) {
			$labels[] = pfTypeLabel($langs, $t);
		}
		print '<td>'.implode(', ', $labels).(!empty($o->kezia_groupe) ? ' <span class="badge badge-status4 badge-status">'.$langs->trans('PfKeziaArchive').'</span>' : '').'</td>';
	}
	if (!empty($arrayfields['kezia_idart']['checked']) && !empty($arrayfields['kezia_idart']['enabled'])) {
		print '<td class="right">'.dol_escape_htmltag((string) $o->kezia_idart).'</td>';
	}
	if (!empty($arrayfields['pp.barcode']['checked'])) {
		print '<td class="nowraponall">'.dol_escape_htmltag((string) $o->barcode).'</td>';
	}
	if (!empty($arrayfields['ean_members']['checked'])) {
		print '<td>'.pfCodesHtml($membercodes[(int) $o->rowid] ?? array()).'</td>';
	}
	// Secondary codes, without those already shown as EAN of the family product or of the members
	$exclude = array_merge(array((string) $o->barcode), $membercodes[(int) $o->rowid] ?? array());
	foreach (array('fourn', 'kezia', 'other') as $origin) {
		if (!empty($arrayfields['ean_'.$origin]['checked'])) {
			print '<td>'.pfCodesHtml($othercodes[(int) $o->rowid][$origin] ?? array(), $exclude).'</td>';
		}
	}
	if (!empty($arrayfields['nb']['checked'])) {
		print '<td class="right">'.((int) $o->nb).'</td>';
	}
	if (!empty($arrayfields['pstock']['checked'])) {
		print '<td class="right">'.price2num($o->pstock).'</td>';
	}
	if (!empty($arrayfields['fstock']['checked'])) {
		print '<td class="right"><b>'.price2num($o->fstock).'</b></td>';
	}
	if (!empty($arrayfields['fval']['checked'])) {
		print '<td class="right nowraponall">'.price(price2num($o->fval, 'MT')).'</td>';
	}
	if (!$leftcol) {
		print '<td></td>';
	}
	print '</tr>';
}
if (!$rows) {
	print '<tr><td colspan="'.$nbfield.'"><span class="opacitymedium">'.$langs->trans('PfNoFamily').'</span></td></tr>';
}
print '</table></div>';
print '</form>';

llxFooter();
$db->close();
