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
 * \file    ajax/products.php
 * \ingroup advancedtakepos
 * \brief   Produits d'une categorie de la caisse, tries (ADVANCEDTAKEPOS_PRODUCT_SORT, parametre advtpsort).
 *          Meme entree et meme sortie que takepos/ajax/ajax.php?action=getProducts (js/prodsort.js.php y redirige
 *          ses appels quand un tri est choisi) : TakePOS ne trie que par un champ du produit, en ordre croissant, et
 *          pagine cote serveur ; un tri des ventes ou des prix doit donc se faire dans la requete. La boucle sur les
 *          produits reprend celle du coeur (v24) : stock du terminal, prix formates, hook completeAjaxReturnArray.
 *          A revoir a chaque montee de version de TakePOS.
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
if (!defined('NOBROWSERNOTIF')) {
	define('NOBROWSERNOTIF', '1');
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

require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
dol_include_once('/advancedtakepos/class/actions_advancedtakepos.class.php');

if (!isModEnabled('takepos') || !$user->hasRight('takepos', 'run')) {
	accessforbidden();
}

// Comme takepos/ajax/ajax.php : le contexte des hooks de recherche (prix, stock et badges des vignettes).
$hookmanager->initHooks(array('takeposproductsearch'));

$category = GETPOST('category', 'alphanohtml');	// id de categorie ou « supplements »
$tosell = GETPOSTISSET('tosell') ? GETPOSTINT('tosell') : '';
$limit = GETPOSTISSET('limit') ? GETPOSTINT('limit') : 0;
$offset = GETPOSTISSET('offset') ? GETPOSTINT('offset') : 0;

top_httphead('application/json');

$pricelevel = 1;
if (GETPOSTINT('thirdpartyid') > 0) {
	$thirdparty = new Societe($db);
	if ($thirdparty->fetch(GETPOSTINT('thirdpartyid')) > 0) {
		$pricelevel = $thirdparty->price_level;
	}
}

if ($category == 'supplements') {
	$category = getDolGlobalInt('TAKEPOS_SUPPLEMENTS_CATEGORY');
	if (empty($category)) {
		echo 'Error, the category to use for supplements is not defined. Go into setup of module TakePOS.';
		exit;
	}
}
$object = new Categorie($db);
if ($object->fetch((int) $category) <= 0) {
	echo 'Failed to load category with id='.dol_escape_htmltag($category);
	exit;
}

// Identifiants tries de la page (une ligne de plus que la limite, comme le coeur : elle signale une page suivante).
$advtp = new ActionsAdvancedtakepos($db);
$sort = $advtp->productSortSql(ActionsAdvancedtakepos::productSortRequested(), 'o');
$sql = 'SELECT o.rowid FROM '.MAIN_DB_PREFIX.'categorie_product as c';
$sql .= ' INNER JOIN '.MAIN_DB_PREFIX.'product as o ON o.rowid = c.fk_product';
$sql .= $sort['join'];
$sql .= ' WHERE o.entity IN ('.getEntity('product').')';
$sql .= ' AND c.fk_categorie = '.((int) $object->id);
// Meme hook que Categorie::getObjectsInCateg() (modules qui restreignent les produits visibles).
$parameters = array('type' => 'product', 'alias' => 'o');
$reshook = $hookmanager->executeHooks('printFieldListWhere', $parameters, $object);
$sql .= $hookmanager->resPrint;
if ($tosell !== '') {
	$sql .= ' AND o.tosell = '.((int) $tosell);
}
$keys = $sort['keys'];
$field = preg_replace('/[^a-z_]/', '', getDolGlobalString('TAKEPOS_SORTPRODUCTFIELD', 'rowid'));
if ($field !== '' && $field != 'rowid') {
	$keys[] = 'o.'.$field;
}
$keys[] = 'o.rowid';
$sql .= ' ORDER BY '.implode(', ', $keys);
if ($limit > 0 || $offset > 0) {
	$sql .= $db->plimit($limit + 1, $offset);
}
$resql = $db->query($sql);
if (!$resql) {
	dol_syslog('advancedtakepos products '.$db->lasterror(), LOG_ERR);
	echo json_encode(array());
	exit;
}
$ids = array();
while ($obj = $db->fetch_object($resql)) {
	$ids[] = (int) $obj->rowid;
}
$db->free($resql);

// Boucle du coeur (takepos/ajax/ajax.php, action getProducts).
$res = array();
$productChildrenNb = 0;
foreach ($ids as $id) {
	$prod = new Product($db);
	if ($prod->fetch($id) <= 0) {
		continue;
	}
	if (getDolGlobalInt('TAKEPOS_PRODUCT_IN_STOCK') == 1) {
		if (getDolGlobalInt('PRODUIT_SOUSPRODUITS')) {
			$productChildrenNb = $prod->hasFatherOrChild(1);
		}
		// always show virtual products (don't manage stock)
		if ($productChildrenNb == 0) {
			// remove products without stock
			$prod->load_stock('nobatch,novirtual');
			if ($prod->stock_warehouse[getDolGlobalString('CASHDESK_ID_WAREHOUSE'.$_SESSION['takeposterminal'])]->real <= 0) {
				continue;
			}
		}
	}
	unset($prod->fields);
	unset($prod->db);

	$prod->price_formated = price(price2num(empty($prod->multiprices[$pricelevel]) ? $prod->price : $prod->multiprices[$pricelevel], 'MT'), 1, $langs, 1, -1, -1, $conf->currency);
	$prod->price_ttc_formated = price(price2num(empty($prod->multiprices_ttc[$pricelevel]) ? $prod->price_ttc : $prod->multiprices_ttc[$pricelevel], 'MT'), 1, $langs, 1, -1, -1, $conf->currency);

	$prod->rowid = $prod->id;
	$parameters = array();
	$parameters['row'] = array('rowid' => $prod->id, 'object' => 'product');
	$parameters['obj'] = $prod;
	$hookmanager->executeHooks('completeAjaxReturnArray', $parameters);
	foreach ($hookmanager->resArray as $key => $val) {
		if (!isset($prod->$key)) {
			$prod->$key = $val;
		}
	}
	$res[] = $prod;
}
echo json_encode($res);
