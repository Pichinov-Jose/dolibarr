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
 * \file    ajax/paymode.php
 * \ingroup advancedtakepos
 * \brief   Correction du mode de paiement d'un ticket (lib/advancedtakepos_paymode.lib.php).
 *          pm=list   : paiements du ticket (facid) et modes de la caisse, avec ce qui est corrigeable.
 *          pm=change : POST avec jeton (facid, pid, code) : annule le paiement et le refait dans le mode choisi.
 *          Parametre pm et non action : la protection CSRF du coeur exige un jeton sur tout GET qui porte une action.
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

dol_include_once('/advancedtakepos/lib/advancedtakepos_paymode.lib.php');

global $db, $user, $langs;

top_httphead('application/json');
if (empty($user->id) || !$user->hasRight('takepos', 'run') || !$user->hasRight('facture', 'creer') || !getDolGlobalInt('ADVANCEDTAKEPOS_PAYMODE_FIX', 1)) {
	http_response_code(403);
	echo json_encode(array('ok' => false, 'error' => 'Forbidden'));
	exit;
}
$pm = GETPOST('pm', 'aZ09');
$facid = GETPOSTINT('facid');

if ($pm === 'list') {
	echo json_encode(advtpPayList($db, $facid));
	exit;
}
if ($pm === 'change') {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		http_response_code(405);
		echo json_encode(array('ok' => false, 'error' => 'POST'));
		exit;
	}
	echo json_encode(advtpPayChange($db, $user, $facid, GETPOSTINT('pid'), GETPOST('code', 'aZ09')));
	exit;
}
echo json_encode(array('ok' => false, 'error' => 'Action'));
