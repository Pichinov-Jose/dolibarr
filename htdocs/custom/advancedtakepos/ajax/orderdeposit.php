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
 * \file    ajax/orderdeposit.php
 * \ingroup advancedtakepos
 * \brief   Commande + acompte en caisse : etat de la vente, creation, annulation, validation avant reglement.
 *          Le reglement lui-meme passe par takepos/invoice.php (action valid), pour le ticket puis pour l'acompte.
 *          Actions : state (GET), create / cancel / confirm (POST, jeton CSRF). doc=orderticket (GET) : ticket « Bon de commande » en HTML.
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
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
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

dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');

global $conf, $db, $langs, $user;

top_httphead('application/json');
$langs->loadLangs(array('main', 'bills', 'orders'));
$langs->load('advancedtakepos@advancedtakepos');

/**
 * Reponse JSON et fin.
 *
 * @param array<string,mixed> $out Reponse
 * @return void
 */
function advtpOdOut($out)
{
	echo json_encode($out);
	exit;
}

if (!AdvtpOrderDeposit::enabled()) {
	advtpOdOut(array('ok' => false, 'error' => 'Disabled'));
}
if (empty($user->id) || !AdvtpOrderDeposit::userCan($user)) {
	advtpOdOut(array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrRights')));
}

$action = GETPOST('action', 'aZ09');
// Ticket « Bon de commande » (lecture seule) : page HTML imprimee par takeposdirectprint ou par le navigateur. Lu par
// doc=orderticket et non action= : le coeur refuse tout GET avec action= sans jeton (CSRF), comme pour cc= de la cloture.
if (GETPOST('doc', 'aZ09') === 'orderticket') {
	$cmd = new Commande($db);
	if (!$user->hasRight('commande', 'lire') || GETPOSTINT('id') <= 0 || $cmd->fetch(GETPOSTINT('id')) <= 0 || (int) $cmd->status <= 0
		|| !in_array($cmd->entity, explode(',', getEntity('commande')))) {
		http_response_code(404);
		exit;
	}
	header('Content-Type: text/html; charset=UTF-8');
	$langs->loadLangs(array('main', 'bills', 'orders', 'companies'));
	print AdvtpOrderDeposit::orderTicketHtml($db, $langs, $cmd, GETPOSTINT('autoprint') == 1);
	exit;
}
$place = GETPOST('place', 'aZ09');
$invoiceid = GETPOSTINT('invoiceid');
$term = AdvtpOrderDeposit::terminal();
if ($term === '') {
	advtpOdOut(array('ok' => false, 'error' => 'No terminal'));
}
// Les ecritures n'acceptent que POST (jeton CSRF verifie par main.inc.php).
if (in_array($action, array('create', 'cancel', 'confirm')) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
	advtpOdOut(array('ok' => false, 'error' => 'POST required'));
}

$ticket = AdvtpOrderDeposit::ticket($db, $term, $place, $invoiceid);
if (!$ticket) {
	advtpOdOut(array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrNoTicket')));
}

if ($action === 'state') {
	advtpOdOut(AdvtpOrderDeposit::state($db, $user, $langs, $ticket, $term));
}
if ($action === 'create') {
	$ids = array();
	foreach (explode(',', GETPOST('lines', 'alphanohtml')) as $x) {
		if ((int) $x > 0) {
			$ids[] = (int) $x;
		}
	}
	$ids = array_values(array_unique($ids));
	$amount = (float) price2num(str_replace(',', '.', GETPOST('amount', 'alphanohtml')), 'MT');
	advtpOdOut(AdvtpOrderDeposit::create($db, $user, $langs, $ticket, $term, $ids, $amount));
}
if ($action === 'cancel') {
	advtpOdOut(AdvtpOrderDeposit::cancel($db, $user, $langs, $ticket));
}
if ($action === 'confirm') {
	advtpOdOut(AdvtpOrderDeposit::confirm($db, $user, $langs, $ticket));
}
advtpOdOut(array('ok' => false, 'error' => 'Bad action'));
