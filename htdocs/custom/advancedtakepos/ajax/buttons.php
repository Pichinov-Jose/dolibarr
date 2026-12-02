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
 * \file    ajax/buttons.php
 * \ingroup advancedtakepos
 * \brief   Releve des boutons de droite de la caisse (POST action=seen, envoye par js/posui.js.php a l'ouverture quand
 *          la liste a change) : la page de reglage des boutons (admin/buttons.php) propose ceux que la caisse affiche
 *          vraiment, modules compris. Caisse prise dans la session, jamais dans la requete.
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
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

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

global $conf, $db, $user;

top_httphead('application/json');
$out = array('ok' => false, 'error' => '');

if (empty($user->id) || (!$user->hasRight('takepos', 'run') && empty($user->admin))) {
	$out['error'] = 'Forbidden';
	echo json_encode($out);
	exit;
}
$term = isset($_SESSION['takeposterminal']) ? (int) $_SESSION['takeposterminal'] : 0;
if (GETPOST('action', 'aZ09') !== 'seen' || $_SERVER['REQUEST_METHOD'] !== 'POST' || $term <= 0) {
	$out['error'] = 'Bad request';
	echo json_encode($out);
	exit;
}
$list = json_decode(GETPOST('items', 'none'), true);
$items = array();
if (is_array($list)) {
	foreach ($list as $it) {
		if (!is_array($it) || count($items) >= 80) {
			continue;
		}
		$k = (string) (isset($it['k']) ? $it['k'] : '');
		if (!preg_match('/^[A-Za-z_$][\w$]{0,60}(:[\w .$-]{1,60})?$/', $k)) {
			continue;
		}
		$l = trim(strip_tags((string) (isset($it['l']) ? $it['l'] : '')));
		$i = strtolower(trim((string) (isset($it['i']) ? $it['i'] : '')));
		$items[] = array('k' => $k, 'l' => dol_substr($l, 0, 60), 'i' => preg_match('/^(fa[srb]?\s+)?fa-[a-z0-9-]{1,40}$/', $i) ? $i : '');
	}
}
if (!$items) {
	$out['error'] = 'Empty list';
	echo json_encode($out);
	exit;
}
$res = dolibarr_set_const($db, 'ADVANCEDTAKEPOS_BTN_SEEN_T'.$term, json_encode(array('at' => dol_now(), 'items' => $items)), 'chaine', 0, '', $conf->entity);
$out['ok'] = ($res > 0);
echo json_encode($out);
