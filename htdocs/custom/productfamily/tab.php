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
 * \file    tab.php
 * \ingroup productfamily
 * \brief   "Family" tab of a product: its Kezia family and commercial parent, and the family members.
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
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/product.lib.php';
dol_include_once('/productfamily/class/productfamilylink.class.php');
$langs->loadLangs(array('products', 'productfamily@productfamily'));

$id = GETPOSTINT('id');
$action = GETPOST('action', 'aZ09');
$object = new Product($db);
if ($id <= 0 || $object->fetch($id) <= 0) {
	accessforbidden();
}
if (!$user->admin && !$user->hasRight('produit', 'lire')) {
	accessforbidden();
}
$permissiontoadd = ($user->admin || $user->hasRight('produit', 'creer'));
$link = new ProductFamilyLink($db);

// Actions
if ($action == 'setlink' && $permissiontoadd) {
	$type = GETPOST('type', 'aZ09');
	$parentref = trim(GETPOST('parentref', 'alphanohtml'));
	$parent = new Product($db);
	if ($parentref === '' || $parent->fetch(0, $parentref) <= 0) {
		setEventMessages($langs->trans('PfParentNotFound', $parentref), null, 'errors');
	} elseif ($link->add($user, $parent->id, $object->id, $type, 'manual') > 0) {
		setEventMessages($langs->trans('PfLinkSaved'), null, 'mesgs');
	} else {
		setEventMessages($langs->trans($link->error), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
	exit;
}
if ($action == 'unlink' && $permissiontoadd) {
	if ($link->remove($object->id, GETPOST('type', 'aZ09')) > 0) {
		setEventMessages($langs->trans('PfLinkRemoved'), null, 'mesgs');
	} else {
		setEventMessages($langs->trans($link->error), null, 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?id='.$object->id);
	exit;
}

// View
llxHeader('', $langs->trans('PfFamilyTab'));
$head = product_prepare_head($object);
print dol_get_fiche_head($head, 'pffamily', $langs->trans('Product'), -1, 'product');
print '<b>'.dol_escape_htmltag($object->ref).'</b> — '.dol_escape_htmltag($object->label).'<br><br>';

print '<table class="border centpercent tableforfield">';
$showparent = 0;
foreach (ProductFamilyLink::types() as $t) {
	$sql = "SELECT l.fk_parent, l.source, l.date_creation, p.ref, p.label FROM ".MAIN_DB_PREFIX."productfamily_link l JOIN ".MAIN_DB_PREFIX."product p ON p.rowid = l.fk_parent";
	$sql .= " WHERE l.entity = ".((int) $conf->entity)." AND l.fk_child = ".((int) $object->id)." AND l.link_type = '".$db->escape($t)."'";
	$resql = $db->query($sql);
	$o = $resql ? $db->fetch_object($resql) : null;
	print '<tr><td class="titlefield">'.($t == ProductFamilyLink::TYPE_KEZIA ? $langs->trans('PfTypeKezia') : $langs->trans('PfTypeParent')).'</td><td>';
	if ($o) {
		if (!$showparent) {
			$showparent = (int) $o->fk_parent;
		}
		print '<a href="'.DOL_URL_ROOT.'/product/card.php?id='.((int) $o->fk_parent).'">'.dol_escape_htmltag($o->ref).'</a> — '.dol_escape_htmltag($o->label);
		print ' <span class="opacitymedium">('.$langs->trans('PfSource').' : '.dol_escape_htmltag($o->source).', '.dol_print_date($db->jdate($o->date_creation), 'day').')</span>';
		if ($permissiontoadd) {
			print ' <a class="paddingleft" href="'.$_SERVER['PHP_SELF'].'?id='.$object->id.'&action=unlink&type='.$t.'&token='.newToken().'">'.img_delete($langs->trans('PfUnlink')).'</a>';
		}
	} elseif ($permissiontoadd) {
		print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?id='.$object->id.'" class="inline-block">';
		print '<input type="hidden" name="token" value="'.newToken().'"><input type="hidden" name="action" value="setlink"><input type="hidden" name="type" value="'.$t.'">';
		print '<input type="text" name="parentref" class="minwidth150" placeholder="'.$langs->trans('PfParentRef').'"> <input type="submit" class="button smallpaddingimp" value="'.$langs->trans('PfLink').'"></form>';
	} else {
		print '<span class="opacitymedium">'.$langs->trans('None').'</span>';
	}
	print '</td></tr>';
}
print '</table>';
print dol_get_fiche_end();

// Members: the family of this product if it has members, else the family it belongs to
$resql = $db->query("SELECT COUNT(*) AS nb FROM ".MAIN_DB_PREFIX."productfamily_link WHERE entity = ".((int) $conf->entity)." AND fk_parent = ".((int) $object->id));
$o = $resql ? $db->fetch_object($resql) : null;
$familyid = ($o && $o->nb > 0) ? $object->id : $showparent;
if ($familyid > 0) {
	print '<iframe src="'.dol_buildpath('/productfamily/famille.php', 1).'?fk_parent='.((int) $familyid).'&dialog=1" style="width:100%;height:70vh;border:none"></iframe>';
} else {
	print '<span class="opacitymedium">'.$langs->trans('PfNoLink').'</span>';
}

llxFooter();
$db->close();
