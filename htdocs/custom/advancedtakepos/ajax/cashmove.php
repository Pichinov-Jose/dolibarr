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
 * \file    ajax/cashmove.php
 * \ingroup advancedtakepos
 * \brief   Mouvements d'especes en journee (ADVANCEDTAKEPOS_CASH_MOVES), pour le tiroir de la caisse TakePOS :
 *          apport (virement Coffre -> Caisse), prelevement (virement Caisse -> Coffre), depense (paiement divers sur
 *          le compte de la caisse, compte de charge choisi parmi ADVANCEDTAKEPOS_EXPENSE_CATEGORIES).
 *          cc=list : mouvements du jour du tiroir ; cc=add et cc=del : POST avec le jeton de securite.
 *          Un mouvement n'est possible que caisse ouverte ; son annulation supprime ses ecritures (non rapprochees).
 *          Le lien caisse / jour / ecritures est garde dans documents/advancedtakepos/cashmove (la cloture le lit).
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

require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/paymentvarious.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
dol_include_once('/advancedtakepos/lib/advancedtakepos_cash.lib.php');

global $conf, $db, $user, $langs;

$langs->loadLangs(array('main', 'banks', 'cashdesk', 'advancedtakepos@advancedtakepos'));
top_httphead('application/json');

$action = GETPOST('cc', 'aZ09');
$term = GETPOSTINT('term');

if (empty($user->id) || (!$user->hasRight('takepos', 'run') && !$user->hasRight('cashdesk', 'run'))) {
	http_response_code(403);
	echo json_encode(array('ok' => false, 'error' => 'Forbidden'));
	exit;
}
if (getDolGlobalInt('ADVANCEDTAKEPOS_CASH_MOVES') != 1 || $term <= 0) {
	echo json_encode(array('ok' => false, 'error' => 'Disabled'));
	exit;
}

$group = advtpDrawerTerminals($term);
$now = dol_now();
$ymd = dol_print_date($now, '%Y%m%d', 'tzserver');
$cashid = getDolGlobalInt('CASHDESK_ID_BANKACCOUNT_CASH'.$term);
$safeid = getDolGlobalInt('ADVANCEDTAKEPOS_SAFE_ACCOUNT');
$termname = function ($t) use ($langs) {
	return getDolGlobalString('TAKEPOS_TERMINAL_NAME_'.$t, $langs->transnoentitiesnoconv('TerminalName', $t));
};

// Ouverture du jour encore ouverte pour une caisse du tiroir : les mouvements appartiennent a la journee de caisse.
$in = "'".implode("','", array_map(array($db, 'escape'), $group))."'";
$sql = "SELECT rowid, posnumber FROM ".MAIN_DB_PREFIX."pos_cash_fence WHERE entity = ".((int) $conf->entity)." AND posmodule = 'takepos'";
$sql .= " AND posnumber IN (".$in.") AND status = 0 AND date_creation > '".$db->idate(dol_get_first_hour($now))."' ORDER BY rowid DESC";
$resql = $db->query($sql);
$openfence = 0;
if ($resql && ($o = $db->fetch_object($resql))) {
	$openfence = (int) $o->rowid;
}

/**
 * Reponse de la liste (aussi renvoyee apres un ajout ou une annulation).
 *
 * @return array<string,mixed>
 */
$listing = function () use ($db, $group, $ymd, $term, $termname, $cashid, $safeid, $openfence, $langs, $now) {
	$moves = array();
	$tot = array('in' => 0, 'out' => 0, 'exp' => 0);
	foreach ($group as $t) {
		foreach (advtpCashMovesLoad($t, $ymd) as $m) {
			if (!isset($m['type']) || !in_array($m['type'], array('in', 'out', 'exp', 'tosafe'), true)) {
				continue;
			}
			$m['term_name'] = $termname($t);
			$m['time'] = dol_print_date((int) $m['ts'], '%H:%M', 'tzuser');
			$moves[] = $m;
			if (empty($m['deleted']) && isset($tot[$m['type']])) {
				$tot[$m['type']] += (float) $m['amount'];
			}
		}
	}
	usort($moves, function ($a, $b) {
		return strcmp((string) $b['datec'], (string) $a['datec']);
	});
	$acc = function ($id) use ($db) {
		$a = new Account($db);
		return ($id > 0 && $a->fetch($id) > 0) ? array('id' => (int) $a->id, 'label' => (string) $a->label, 'closed' => (int) $a->status) : null;
	};
	$cats = array();
	foreach (advtpCashExpenseCategories() as $code => $label) {
		$cats[] = array('code' => (string) $code, 'label' => (string) $label);
	}
	$names = array();
	foreach ($group as $t) {
		$names[] = $termname($t);
	}
	return array('ok' => true, 'term' => (string) $term, 'name' => $termname($term), 'drawer' => implode(' + ', $names), 'today' => dol_print_date($now, 'day', 'tzuser'),
		'open' => $openfence > 0, 'cash' => $acc($cashid), 'safe' => $acc($safeid), 'categories' => $cats, 'moves' => $moves,
		'totals' => array('in' => price2num($tot['in'], 'MT'), 'out' => price2num($tot['out'], 'MT'), 'exp' => price2num($tot['exp'], 'MT'),
			'net' => price2num($tot['in'] - $tot['out'] - $tot['exp'], 'MT')));
};

$fail = function ($msg) {
	echo json_encode(array('ok' => false, 'error' => $msg));
	exit;
};

if ($action == 'add') {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		$fail('POST');
	}
	$type = GETPOST('type', 'aZ09');
	$amount = (float) price2num(GETPOST('amount', 'alpha'), 'MT');
	$label = dol_trunc(trim(GETPOST('label', 'alphanohtml')), 80, 'right', 'UTF-8', 1);
	$cat = GETPOST('cat', 'alphanohtml');
	$cats = advtpCashExpenseCategories();
	if (!in_array($type, array('in', 'out', 'exp'), true) || $amount <= 0 || $label === '') {
		$fail($langs->transnoentitiesnoconv('AdvTakeposCMErrFields'));
	}
	if (!$openfence) {
		$fail($langs->transnoentitiesnoconv('AdvTakeposCMErrClosed'));
	}
	if ($cashid <= 0) {
		$fail($langs->transnoentitiesnoconv('AdvTakeposCMErrCash'));
	}
	if ($type !== 'exp' && ($safeid <= 0 || $safeid == $cashid)) {
		$fail($langs->transnoentitiesnoconv('AdvTakeposCMErrSafe'));
	}
	if ($type === 'exp' && !isset($cats[$cat])) {
		$fail($langs->transnoentitiesnoconv('AdvTakeposCMErrCat'));
	}
	// Detail optionnel en billets et pieces (apport, prelevement) : son total doit etre le montant.
	$denoms = null;
	$rawden = GETPOST('denoms', 'none');
	if ($type !== 'exp' && $rawden !== '') {
		$denoms = advtpCleanDenoms(json_decode($rawden, true));
		$sum = 0;
		foreach ($denoms as $dq) {
			$sum += $dq[0] * $dq[1];
		}
		if ($sum <= 0) {
			$denoms = null;
		} elseif (abs($sum - $amount) > 0.004) {
			$fail($langs->transnoentitiesnoconv('AdvTakeposCMErrDetail'));
		}
	}
	$prefix = array('in' => 'AdvTakeposCMLabelIn', 'out' => 'AdvTakeposCMLabelOut', 'exp' => 'AdvTakeposCMLabelExp');
	$banklabel = dol_trunc($langs->transnoentitiesnoconv($prefix[$type], $termname($term)).' : '.$label, 250, 'right', 'UTF-8', 1);
	$move = array('id' => dol_print_date($now, '%Y%m%d%H%M%S', 'gmt').'-'.substr(md5(uniqid('', true)), 0, 6), 'type' => $type, 'amount' => price2num($amount, 'MT'),
		'label' => $label, 'term' => (string) $term, 'fence' => $openfence, 'ts' => $now, 'datec' => dol_print_date($now, '%Y-%m-%d %H:%M:%S', 'gmt'),
		'user' => $user->getFullName($langs), 'fk_user' => (int) $user->id);
	if ($denoms) {
		$move['denoms'] = array_values(array_filter($denoms, function ($dq) {
			return $dq[1] > 0;
		}));
	}
	$db->begin();
	if ($type === 'exp') {
		$pv = new PaymentVarious($db);
		$pv->datep = $now;
		$pv->datev = $now;
		$pv->sens = 0;
		$pv->amount = $amount;
		$pv->type_payment = dol_getIdFromCode($db, 'LIQ', 'c_paiement', 'code', 'id', 1);
		$pv->num_payment = '';
		$pv->label = $banklabel;
		$pv->fk_account = $cashid;
		$pv->accountancy_code = $cat;
		$pv->subledger_account = '';
		$pv->category_transaction = 0;
		$pv->note_private = $langs->transnoentitiesnoconv('AdvTakeposCMNote', $termname($term));
		$res = $pv->create($user);
		if ($res <= 0) {
			$db->rollback();
			$fail($pv->error ? $pv->error : 'PaymentVarious');
		}
		$pv->fetch($pv->id);
		$move['category'] = $cat;
		$move['category_label'] = $cats[$cat];
		$move['various'] = (int) $pv->id;
		$move['bank'] = array((int) $pv->fk_bank);
	} else {
		$r = ($type === 'in') ? advtpCashTransfer($db, $user, $safeid, $cashid, $amount, $banklabel, $now) : advtpCashTransfer($db, $user, $cashid, $safeid, $amount, $banklabel, $now);
		if (!is_array($r)) {
			$db->rollback();
			$fail($r);
		}
		$move['bank'] = $r;
	}
	if (!advtpCashMoveStore($term, $ymd, $move)) {
		$db->rollback();
		$fail('Store');
	}
	$db->commit();
	$out = $listing();
	$out['added'] = $move['id'];
	echo json_encode($out);
	exit;
}

if ($action == 'del') {
	if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
		$fail('POST');
	}
	$mid = GETPOST('mid', 'alphanohtml');
	$found = null;
	$fterm = null;
	foreach ($group as $t) {
		foreach (advtpCashMovesLoad($t, $ymd) as $m) {
			if (isset($m['id']) && $m['id'] === $mid) {
				$found = $m;
				$fterm = $t;
			}
		}
	}
	if (!$found || !empty($found['deleted']) || !in_array($found['type'], array('in', 'out', 'exp'), true)) {
		$fail('Not found');
	}
	if (!$openfence || (int) $found['fence'] != $openfence) {
		$fail($langs->transnoentitiesnoconv('AdvTakeposCMErrClosed'));
	}
	$db->begin();
	$err = '';
	if ($found['type'] === 'exp') {
		$pv = new PaymentVarious($db);
		if ($pv->fetch((int) $found['various']) > 0) {
			$err = advtpCashDeleteBankLine($db, $user, (int) $pv->fk_bank);
			if ($err === '' && $pv->delete($user) <= 0) {
				$err = $pv->error ? $pv->error : 'PaymentVarious';
			}
		} else {
			$err = 'PaymentVarious not found';
		}
	} else {
		foreach ((array) $found['bank'] as $bl) {
			if ($err === '') {
				$err = advtpCashDeleteBankLine($db, $user, (int) $bl);
			}
		}
	}
	if ($err !== '') {
		$db->rollback();
		$fail($err);
	}
	$found['deleted'] = array('user' => $user->getFullName($langs), 'fk_user' => (int) $user->id, 'datec' => dol_print_date($now, '%Y-%m-%d %H:%M:%S', 'gmt'));
	if (!advtpCashMoveStore($fterm, $ymd, $found)) {
		$db->rollback();
		$fail('Store');
	}
	$db->commit();
	echo json_encode($listing());
	exit;
}

echo json_encode($listing());
