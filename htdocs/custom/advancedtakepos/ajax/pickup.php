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
 * \file    ajax/pickup.php
 * \ingroup advancedtakepos
 * \brief   Retrait commande en caisse (phase 3 de Commande + acompte) : colis prets, chargement sur le ticket, retrait
 *          du ticket, remise d'un colis de commande du site. Voir lib/advancedtakepos_pickup.lib.php.
 *          Actions : list (GET), load / unload / handover (POST, jeton CSRF).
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
dol_include_once('/advancedtakepos/lib/advancedtakepos_pickup.lib.php');

global $conf, $db, $langs, $user;

top_httphead('application/json');
$langs->loadLangs(array('main', 'bills', 'orders', 'sendings'));
$langs->load('advancedtakepos@advancedtakepos');

/**
 * Reponse JSON et fin.
 *
 * @param array<string,mixed> $out Reponse
 * @return void
 */
function advtpPuOut($out)
{
	echo json_encode($out);
	exit;
}

if (!AdvtpPickup::enabled()) {
	advtpPuOut(array('ok' => false, 'error' => 'Disabled'));
}
if (empty($user->id) || !AdvtpPickup::userCan($user)) {
	advtpPuOut(array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrRights')));
}

$action = GETPOST('action', 'aZ09');
$place = GETPOST('place', 'aZ09');
$invoiceid = GETPOSTINT('invoiceid');
$shipid = GETPOSTINT('shipid');
$term = AdvtpOrderDeposit::terminal();
if ($term === '') {
	advtpPuOut(array('ok' => false, 'error' => 'No terminal'));
}
// Les ecritures n'acceptent que POST (jeton CSRF verifie par main.inc.php).
if (in_array($action, array('load', 'unload', 'handover')) && $_SERVER['REQUEST_METHOD'] !== 'POST') {
	advtpPuOut(array('ok' => false, 'error' => 'POST required'));
}
$defsoc = getDolGlobalInt('CASHDESK_ID_THIRDPARTY'.$term);
$ticket = AdvtpOrderDeposit::ticket($db, $term, $place, $invoiceid);

if ($action === 'list') {
	$socid = ($ticket && (int) $ticket->socid != $defsoc) ? (int) $ticket->socid : 0;
	$tk = array('id' => 0, 'draft' => 1, 'socid' => 0, 'isdefault' => 1, 'customer' => '', 'nlines' => 0);
	if ($ticket) {
		$soc = new Societe($db);
		$soc->fetch($ticket->socid);
		$tk = array('id' => (int) $ticket->id, 'draft' => ((int) $ticket->status == Facture::STATUS_DRAFT) ? 1 : 0, 'socid' => (int) $ticket->socid,
			'isdefault' => $socid > 0 ? 0 : 1, 'customer' => (string) $soc->name, 'nlines' => count((array) $ticket->lines));
	}
	advtpPuOut(array('ok' => true, 'ticket' => $tk, 'parcels' => AdvtpPickup::parcels($db, $langs, $socid, $ticket ? (int) $ticket->id : 0, GETPOST('q', 'alphanohtml'))));
}

if ($action === 'handover') {
	advtpPuOut(AdvtpPickup::handOver($db, $user, $langs, $shipid));
}

if ($action === 'load') {
	$exp = new Expedition($db);
	if ($shipid <= 0 || $exp->fetch($shipid) <= 0) {
		advtpPuOut(array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrParcel')));
	}
	// Vente sans brouillon (place vide) : creation du brouillon comme TakePOS (societe/list.php, action change).
	if (!$ticket && $invoiceid <= 0 && $place !== '') {
		$t = new Facture($db);
		$t->socid = (int) $exp->socid;
		$t->date = dol_now();
		$t->module_source = 'takepos';
		$t->pos_source = $term;
		$newid = $t->create($user);
		if ($newid <= 0) {
			advtpPuOut(array('ok' => false, 'error' => $t->error ? $t->error : 'create'));
		}
		$db->query("UPDATE ".MAIN_DB_PREFIX."facture SET ref = '(PROV-POS".$db->escape($term."-".$place).")' WHERE rowid = ".((int) $newid));
		$ticket = AdvtpOrderDeposit::ticket($db, $term, $place, 0);
	}
	if (!$ticket) {
		advtpPuOut(array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrNoTicket')));
	}
	// Vente au client par defaut de la caisse : elle passe au client du colis (meme requete que TakePOS). Une vente deja
	// au nom d'un autre client est refusee.
	if ((int) $ticket->socid != (int) $exp->socid) {
		if ((int) $ticket->socid != $defsoc || (int) $ticket->status != Facture::STATUS_DRAFT) {
			advtpPuOut(array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrCustomer')));
		}
		$db->query("UPDATE ".MAIN_DB_PREFIX."facture SET fk_soc = ".((int) $exp->socid)." WHERE rowid = ".((int) $ticket->id)." AND fk_statut = 0");
		$ticket->fetch($ticket->id);
	}
	$r = AdvtpPickup::load($db, $user, $langs, $ticket, $shipid);
	$r['invoiceid'] = (int) $ticket->id;
	advtpPuOut($r);
}

if ($action === 'unload') {
	if (!$ticket) {
		advtpPuOut(array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrNoTicket')));
	}
	advtpPuOut(AdvtpPickup::unload($db, $user, $langs, $ticket, $shipid));
}
advtpPuOut(array('ok' => false, 'error' => 'Bad action'));
