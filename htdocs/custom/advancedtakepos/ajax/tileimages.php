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
 * \file    ajax/tileimages.php
 * \ingroup advancedtakepos
 * \brief   Vignettes TakePOS : parmi les categories et produits affiches, lesquels ont une photo.
 *          Meme regle que takepos/genimg/index.php (photos de la categorie ; photo du produit), pour que
 *          la vignette montre la photo seulement quand genimg en renvoie une, et non l'appareil photo barre.
 *          Entree : cat=1,2,3 et pro=4,5,6 (200 identifiants au plus chacun). Sortie : {"cat":[...],"pro":[...]}.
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
if (!defined('NOREQUIRESOC')) {
	define('NOREQUIRESOC', '1');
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

global $conf, $db, $user;

top_httphead('application/json');

if (!isModEnabled('takepos') || !$user->hasRight('takepos', 'run')) {
	http_response_code(403);
	print json_encode(array('error' => 'forbidden'));
	exit;
}

/**
 * Identifiants entiers positifs d'une liste "1,2,3" (200 au plus, sans doublon).
 *
 * @param  string $s Liste recue
 * @return int[]
 */
function advtpTileIds($s)
{
	$ids = array();
	foreach (explode(',', (string) $s) as $v) {
		$v = (int) $v;
		if ($v > 0) {
			$ids[$v] = $v;
		}
	}
	return array_slice(array_values($ids), 0, 200);
}

$out = array('cat' => array(), 'pro' => array());

$cats = advtpTileIds(GETPOST('cat', 'alphanohtml'));
if (count($cats)) {
	$sql = "SELECT rowid, entity FROM ".MAIN_DB_PREFIX."categorie WHERE rowid IN (".$db->sanitize(implode(',', $cats)).")";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$cat = new Categorie($db);
		$cat->id = (int) $obj->rowid;
		$cat->entity = (int) $obj->entity;
		$upload = isset($conf->categorie->multidir_output[$cat->entity]) ? $conf->categorie->multidir_output[$cat->entity] : $conf->categorie->dir_output;
		$dir = $upload.'/'.get_exdir($cat->id, 2, 0, 0, $cat, 'category').$cat->id.'/photos/';
		if (count($cat->liste_photos($dir, 1)) > 0) {
			$out['cat'][] = $cat->id;
		}
	}
}

$pros = advtpTileIds(GETPOST('pro', 'alphanohtml'));
if (count($pros)) {
	$sql = "SELECT rowid, ref, entity FROM ".MAIN_DB_PREFIX."product WHERE rowid IN (".$db->sanitize(implode(',', $pros)).")";
	$resql = $db->query($sql);
	while ($resql && ($obj = $db->fetch_object($resql))) {
		$prod = new Product($db);
		$prod->id = (int) $obj->rowid;
		$prod->ref = (string) $obj->ref;
		$prod->entity = (int) $obj->entity;
		$upload = isset($conf->product->multidir_output[$prod->entity]) ? $conf->product->multidir_output[$prod->entity] : $conf->product->dir_output;
		if ($prod->is_photo_available($upload)) {
			$out['pro'][] = $prod->id;
		}
	}
}

print json_encode($out);
