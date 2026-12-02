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
 * \file    ajax/cashclose.php
 * \ingroup advancedtakepos
 * \brief   Aide a la cloture de caisse (ADVANCEDTAKEPOS_CLOSING_AID) et tiroir commun (ADVANCEDTAKEPOS_DRAWER_GROUP).
 *          cc=data  : ouvertures du jour des caisses du tiroir et paiements de leurs ventes, pour le decompte.
 *          cc=save  : enregistre le detail du decompte et du pointage (JSON, documents/advancedtakepos/cashclose), en POST
 *                     avec le jeton de securite.
 *          cc=print : imprime ce detail.
 *          cc=z     : ticket X (caisse ouverte) ou Z (caisse cloturee) au format ticket, pour l'imprimante de la caisse.
 *          cc=openprefill : fond laisse (billets et pieces) a la derniere cloture du tiroir, pour preremplir l'ouverture.
 *          cc=tosafe      : apres la cloture, virement de la remise en coffre (Caisse -> Coffre), une seule fois
 *                           (ADVANCEDTAKEPOS_CLOSING_TOSAFE et ADVANCEDTAKEPOS_SAFE_ACCOUNT).
 *          cc=saveopen    : enregistre le decompte du fond a l'ouverture (POST avec jeton), avant la creation de
 *                           l'ouverture par le coeur ; la cloture du jour l'affiche en reference.
 *          Parametre cc et non action : la protection CSRF du coeur exige un jeton sur tout GET qui porte une action ;
 *          data et print ne font que lire. Le jeton n'est pas renouvele : le formulaire de cloture reste valable.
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

require_once DOL_DOCUMENT_ROOT.'/compta/cashcontrol/class/cashcontrol.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/files.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
dol_include_once('/advancedtakepos/lib/advancedtakepos_cash.lib.php');

global $conf, $db, $user, $langs, $mysoc;

$action = GETPOST('cc', 'aZ09');
$id = GETPOSTINT('id');

if (empty($user->id) || (!$user->hasRight('takepos', 'run') && !$user->hasRight('cashdesk', 'run'))) {
	http_response_code(403);
	exit;
}

if ($action == 'openprefill') {
	// Fond laisse a la derniere cloture du tiroir de cette caisse (ou de la caisse seule).
	top_httphead('application/json');
	$term = GETPOSTINT('term');
	$group = advtpDrawerTerminals($term);
	$in = "'".implode("','", array_map(array($db, 'escape'), $group))."'";
	$sql = "SELECT rowid FROM ".MAIN_DB_PREFIX."pos_cash_fence WHERE entity = ".((int) $conf->entity)." AND posmodule = 'takepos'";
	$sql .= " AND posnumber IN (".$in.") AND status = 1 ORDER BY date_valid DESC, rowid DESC";
	$sql .= $db->plimit(10);
	$resql = $db->query($sql);
	$langs->loadLangs(array('main', 'cashdesk'));
	$others = array();
	foreach ($group as $t) {
		if ((string) $t !== (string) $term) {
			$others[] = getDolGlobalString('TAKEPOS_TERMINAL_NAME_'.$t, $langs->transnoentitiesnoconv('TerminalName', $t));
		}
	}
	$base = array('ok' => true, 'denoms' => null, 'today' => dol_print_date(dol_now(), 'day', 'tzuser'), 'drawer' => implode(' + ', $others));
	// Caisses de la boutique et leur etat du jour (choix de la caisse dans la fenetre d'ouverture) : ouverte (ouverture du jour
	// en cours, meme critere que le coeur), cloturee aujourd'hui, ou a ouvrir.
	$base['terminals'] = array();
	$nbterm = getDolGlobalInt('TAKEPOS_NUM_TERMINALS');
	if ($nbterm > 1) {
		$st = array();
		$sql2 = "SELECT posnumber, status, date_creation FROM ".MAIN_DB_PREFIX."pos_cash_fence WHERE entity = ".((int) $conf->entity)." AND posmodule = 'takepos'";
		$sql2 .= " AND date_creation > '".$db->idate(dol_get_first_hour(dol_now()))."' ORDER BY rowid";
		$res2 = $db->query($sql2);
		while ($res2 && ($o2 = $db->fetch_object($res2))) {
			if ((int) $o2->status === 0) {
				$st[(string) $o2->posnumber] = array('state' => 'open', 'at' => dol_print_date($db->jdate($o2->date_creation), '%H:%M', 'tzuserrel'));
			} elseif (!isset($st[(string) $o2->posnumber])) {
				$st[(string) $o2->posnumber] = array('state' => 'closed', 'at' => '');
			}
		}
		for ($i = 1; $i <= min($nbterm, 30); $i++) {
			$base['terminals'][] = array('n' => $i, 'name' => getDolGlobalString('TAKEPOS_TERMINAL_NAME_'.$i, $langs->transnoentitiesnoconv('TerminalName', $i)),
				'state' => isset($st[(string) $i]) ? $st[(string) $i]['state'] : 'todo', 'at' => isset($st[(string) $i]) ? $st[(string) $i]['at'] : '');
		}
	}
	$out = $base;
	while ($term > 0 && $resql && ($o = $db->fetch_object($resql))) {
		$detail = advtpCashCloseDetail($o->rowid);
		if ($detail && !empty($detail['cash']['kept_denoms'])) {
			$c = (array) $detail['cash'];
			$out = array_merge($base, array('denoms' => advtpCleanDenoms($c['kept_denoms']), 'day' => (string) $detail['day'], 'fence' => (int) $o->rowid,
				'last' => array('day' => (string) $detail['day'], 'user' => (string) (isset($detail['user']) ? $detail['user'] : ''), 'saved_at' => (string) (isset($detail['saved_at']) ? $detail['saved_at'] : ''),
					'drawer' => (string) (isset($detail['drawer']) ? $detail['drawer'] : ''), 'counted' => (float) (isset($c['counted']) ? $c['counted'] : 0), 'gap' => (float) (isset($c['gap']) ? $c['gap'] : 0),
					'kept' => (float) (isset($c['kept']) ? $c['kept'] : 0), 'tosafe' => (float) (isset($c['tosafe']) ? $c['tosafe'] : 0))));
			break;
		}
	}
	echo json_encode($out);
	exit;
}

if ($action == 'saveopen') {
	top_httphead('application/json');
	$term = GETPOSTINT('term');
	$denoms = json_decode(GETPOST('denoms', 'none'), true);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || $term <= 0 || !is_array($denoms)) {
		echo json_encode(array('ok' => false, 'error' => 'Bad parameters'));
		exit;
	}
	$denoms = advtpCleanDenoms($denoms);
	$total = 0;
	foreach ($denoms as $dq) {
		$total += $dq[0] * $dq[1];
	}
	$file = advtpCashOpenFile($term, dol_print_date(dol_now(), '%Y%m%d', 'tzserver'));
	dol_mkdir(dirname($file));
	$ok = (file_put_contents($file, json_encode(array('term' => $term, 'denoms' => $denoms, 'total' => price2num($total, 'MT'),
		'user' => $user->getFullName($langs), 'saved_at' => dol_print_date(dol_now(), 'standard', 'tzuser')), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false);
	echo json_encode(array('ok' => $ok));
	exit;
}

$cc = new CashControl($db);
if ($id <= 0 || $cc->fetch($id) <= 0 || empty($cc->day_close) || empty($cc->month_close) || empty($cc->year_close)) {
	http_response_code(404);
	exit;
}
$group = advtpDrawerTerminals($cc->posnumber);

if ($action == 'save') {
	top_httphead('application/json');
	$detail = json_decode(GETPOST('detail', 'none'), true);
	if (!is_array($detail) || $_SERVER['REQUEST_METHOD'] !== 'POST') {
		echo json_encode(array('ok' => false, 'error' => 'Bad parameters'));
		exit;
	}
	$detail['fence'] = (int) $cc->id;
	$detail['user'] = $user->getFullName($langs);
	$detail['saved_at'] = dol_print_date(dol_now(), 'standard', 'tzuser');
	$file = advtpCashCloseFile($cc->id);
	dol_mkdir(dirname($file));
	$ok = (file_put_contents($file, json_encode($detail, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false);
	// Les autres ouvertures du tiroir renvoient au meme detail.
	foreach ((array) (isset($detail['fences']) ? $detail['fences'] : array()) as $otherid) {
		if ((int) $otherid > 0 && (int) $otherid != (int) $cc->id) {
			@file_put_contents(advtpCashCloseFile($otherid), json_encode(array('see' => (int) $cc->id)));
		}
	}
	echo json_encode(array('ok' => $ok));
	exit;
}

if ($action == 'tosafe') {
	top_httphead('application/json');
	$safeid = getDolGlobalInt('ADVANCEDTAKEPOS_SAFE_ACCOUNT');
	$cashid = getDolGlobalInt('CASHDESK_ID_BANKACCOUNT_CASH'.$cc->posnumber);
	if ($_SERVER['REQUEST_METHOD'] !== 'POST' || getDolGlobalInt('ADVANCEDTAKEPOS_CLOSING_TOSAFE') != 1 || $safeid <= 0 || $cashid <= 0 || $safeid == $cashid || (int) $cc->status != 1) {
		echo json_encode(array('ok' => false, 'error' => 'Not allowed'));
		exit;
	}
	// Detail de la cloture du tiroir (une caisse secondaire renvoie a la principale), verrouille pendant l'operation.
	$file = advtpCashCloseFile($cc->id);
	$raw = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
	if (is_array($raw) && !empty($raw['see'])) {
		$file = advtpCashCloseFile($raw['see']);
	}
	$fh = is_readable($file) ? fopen($file, 'c+') : false;
	if (!$fh || !flock($fh, LOCK_EX)) {
		echo json_encode(array('ok' => false, 'error' => 'No detail'));
		exit;
	}
	$detail = json_decode((string) stream_get_contents($fh), true);
	$amount = is_array($detail) && isset($detail['cash']['tosafe']) ? (float) price2num($detail['cash']['tosafe'], 'MT') : 0;
	if (!is_array($detail) || !empty($detail['tosafe_done']) || $amount <= 0) {
		flock($fh, LOCK_UN);
		fclose($fh);
		echo json_encode(array('ok' => true, 'done' => is_array($detail) && !empty($detail['tosafe_done']) ? $detail['tosafe_done'] : null));
		exit;
	}
	$langs->loadLangs(array('main', 'cashdesk', 'advancedtakepos@advancedtakepos'));
	$label = $langs->transnoentitiesnoconv('AdvTakeposCMLabelToSafe', (string) (isset($detail['drawer']) ? $detail['drawer'] : $cc->posnumber), (string) $detail['day']);
	$db->begin();
	$r = advtpCashTransfer($db, $user, $cashid, $safeid, $amount, $label, dol_now());
	if (!is_array($r)) {
		$db->rollback();
		flock($fh, LOCK_UN);
		fclose($fh);
		echo json_encode(array('ok' => false, 'error' => $r));
		exit;
	}
	$detail['tosafe_done'] = array('amount' => price2num($amount, 'MT'), 'bank' => $r, 'user' => $user->getFullName($langs), 'datec' => dol_print_date(dol_now(), 'standard', 'tzuser'));
	ftruncate($fh, 0);
	rewind($fh);
	$ok = fwrite($fh, json_encode($detail, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false;
	fflush($fh);
	flock($fh, LOCK_UN);
	fclose($fh);
	if (!$ok) {
		$db->rollback();
		echo json_encode(array('ok' => false, 'error' => 'Store'));
		exit;
	}
	$db->commit();
	// Trace dans les mouvements du jour de la caisse (type tosafe : hors theorique du tiroir).
	advtpCashMoveStore($cc->posnumber, sprintf('%04d%02d%02d', (int) $cc->year_close, (int) $cc->month_close, (int) $cc->day_close), array(
		'id' => 'tosafe-'.((int) $cc->id), 'type' => 'tosafe', 'amount' => price2num($amount, 'MT'), 'label' => $label, 'term' => (string) $cc->posnumber,
		'fence' => (int) $cc->id, 'ts' => dol_now(), 'datec' => dol_print_date(dol_now(), '%Y-%m-%d %H:%M:%S', 'gmt'), 'user' => $user->getFullName($langs),
		'fk_user' => (int) $user->id, 'bank' => $r));
	echo json_encode(array('ok' => true, 'done' => $detail['tosafe_done']));
	exit;
}

if ($action == 'print') {
	$detail = advtpCashCloseDetail($cc->id);
	$langs->loadLangs(array('main', 'bills', 'companies', 'cashdesk', 'advancedtakepos@advancedtakepos'));
	top_httphead('text/html');
	$e = function ($s) {
		return dol_escape_htmltag((string) $s);
	};
	$tr = function ($k) use ($langs, $e) {
		return $e($langs->transnoentitiesnoconv($k));
	};
	$m = function ($v) use ($langs, $conf) {
		return price(price2num((float) $v, 'MT'), 0, $langs, 1, -1, 2, $conf->currency);
	};
	$gap = function ($v) use ($m) {
		$v = (float) price2num((float) $v, 'MT');
		return '<span class="gap '.($v == 0 ? 'ok' : 'ko').'">'.($v > 0 ? '+' : '').$m($v).'</span>';
	};
	print '<!doctype html><html lang="'.$e(substr($langs->defaultlang, 0, 2)).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
	dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
	$br = advtpBrand();
	print '<title>'.$tr('AdvTakeposCCTitle').'</title><style>
:root{--ink:#1d2433;--muted:#5a6478;--line:#dde2ea;--soft:'.($br['set'] ? $br['soft'] : '#f3f5f8').';--accent:'.$br['primary'].';--accent2:'.$br['accentdark'].';--ok:#1f7a4a;--ko:#b3261e}
*{box-sizing:border-box}body{font-family:-apple-system,"Segoe UI",Roboto,Arial,sans-serif;font-size:13px;color:var(--ink);margin:0;background:#eef1f5}
.page{max-width:900px;margin:0 auto;padding:16px}
.bar{display:flex;gap:8px;justify-content:flex-end;margin-bottom:10px}
.bar button{font:inherit;padding:7px 14px;border-radius:6px;border:1px solid #c3cad5;background:#fff;cursor:pointer}.bar button.go{background:var(--accent);border-color:var(--accent);color:#fff}
.sheet{background:#fff;border-radius:10px;box-shadow:0 1px 4px rgba(0,0,0,.08);padding:20px 22px}
header{border-left:5px solid var(--accent2);padding:2px 0 2px 12px;margin-bottom:16px}
header h1{font-size:21px;margin:0}header .sub{color:var(--muted);margin-top:4px;display:flex;flex-wrap:wrap;gap:4px 16px}
.kpis{display:grid;grid-template-columns:repeat(4,1fr);gap:10px;margin-bottom:16px}
.kpi{background:var(--soft);border:1px solid var(--line);border-radius:8px;padding:9px 11px}.kpi .l{color:var(--muted);font-size:12px}.kpi .v{font-size:17px;font-weight:700;margin-top:3px;white-space:nowrap}
.grid{display:grid;grid-template-columns:1fr 1fr;gap:14px;align-items:start}
.card{border:1px solid var(--line);border-radius:8px;padding:10px 12px;margin-bottom:14px;break-inside:avoid}
.card h2{font-size:15px;margin:0 0 8px;color:var(--ink)}
table{border-collapse:collapse;width:100%}th,td{padding:4px 6px;text-align:left;border-bottom:1px solid var(--line)}th{font-size:11px;color:var(--muted);font-weight:600}
td.r,th.r{text-align:right;white-space:nowrap}tr.grp td{background:var(--soft);font-size:11px;color:var(--muted);font-weight:600}
tr.tot td{font-weight:700;border-top:2px solid var(--line);border-bottom:0}.dim{color:var(--muted)}
.gap.ok{color:var(--ok);font-weight:700}.gap.ko{color:var(--ko);font-weight:700}
.chk{display:inline-block;width:18px;height:18px;line-height:18px;text-align:center;border-radius:4px;font-size:12px;font-weight:700}.chk.y{background:#e3f4e8;color:var(--ok)}.chk.n{background:#fbe5e2;color:var(--ko)}
.sign{display:grid;grid-template-columns:1fr 1fr;gap:14px;margin-top:6px}.sign div{border:1px dashed #c3cad5;border-radius:8px;height:70px;padding:6px 10px;color:var(--muted);font-size:11px}
.empty{color:var(--muted);font-style:italic}
@media (max-width:640px){.page{padding:8px}.sheet{padding:14px}.kpis{grid-template-columns:1fr 1fr}.grid,.sign{grid-template-columns:1fr}}
@media print{body{background:#fff}.page{padding:0;max-width:none}.bar{display:none}.sheet{box-shadow:none;padding:0}*{-webkit-print-color-adjust:exact;print-color-adjust:exact}@page{margin:12mm}}
</style></head><body><div class="page">';
	print '<div class="bar"><button onclick="history.back()">'.$tr('AdvTakeposCCBack').'</button><button class="go" onclick="window.print()">'.$tr('AdvTakeposCCPrintBtn').'</button></div><div class="sheet">';
	if (!is_array($detail)) {
		print '<p class="empty">'.$tr('AdvTakeposCCNoDetail').'</p></div></div></body></html>';
		exit;
	}
	$c = isset($detail['cash']) ? (array) $detail['cash'] : array();
	print '<header><h1>'.$tr(count((array) (isset($detail['fences']) ? $detail['fences'] : array())) > 1 ? 'AdvTakeposCCTitle' : 'AdvTakeposCCTitleOne').'</h1>';
	print '<div class="sub"><span><b>'.$e(isset($detail['day']) ? $detail['day'] : '').'</b></span><span>'.$e(isset($detail['drawer']) ? $detail['drawer'] : '').'</span><span>'.$tr('AdvTakeposCCClosedBy').' '.$e(isset($detail['user']) ? $detail['user'] : '').'</span><span>'.$e(isset($detail['saved_at']) ? $detail['saved_at'] : '').'</span></div></header>';
	// Chiffres cles
	$totgap = 0;
	foreach ((array) (isset($detail['modes']) ? $detail['modes'] : array()) as $md) {
		$totgap += (float) $md['real'] - (float) $md['theo'];
	}
	print '<div class="kpis">';
	print '<div class="kpi"><div class="l">'.$tr('AdvTakeposCCCounted').'</div><div class="v">'.$m(isset($c['counted']) ? $c['counted'] : 0).'</div></div>';
	print '<div class="kpi"><div class="l">'.$tr('AdvTakeposCCCashGap').'</div><div class="v">'.$gap(isset($c['gap']) ? $c['gap'] : 0).'</div></div>';
	print '<div class="kpi"><div class="l">'.$tr('AdvTakeposCCKept').'</div><div class="v">'.$m(isset($c['kept']) ? $c['kept'] : 0).'</div></div>';
	print '<div class="kpi"><div class="l">'.$tr('AdvTakeposCCToSafe').'</div><div class="v">'.$m(isset($c['tosafe']) ? $c['tosafe'] : 0).'</div>'.(!empty($detail['tosafe_done']) ? '<div class="l">'.$tr('AdvTakeposCMToSafeDone').'</div>' : '').'</div>';
	print '</div><div class="grid"><div>';
	// Especes
	if ($c) {
		$op = array();
		$kp = array();
		foreach ((array) (isset($c['opening_denoms']) ? $c['opening_denoms'] : array()) as $dq) {
			$dq = array_values((array) $dq);
			$op[(string) (float) $dq[0]] = (int) $dq[1];
		}
		foreach ((array) (isset($c['kept_denoms']) ? $c['kept_denoms'] : array()) as $dq) {
			$dq = array_values((array) $dq);
			$kp[(string) (float) $dq[0]] = (int) $dq[1];
		}
		$hasop = array_sum($op) > 0;
		$haskp = !empty($kp);
		$cols = 3 + ($hasop ? 1 : 0) + ($haskp ? 1 : 0);
		print '<div class="card"><h2>'.$tr('AdvTakeposCCCash').'</h2><table><tr><th>'.$tr('AdvTakeposCCDenom').'</th>'.($hasop ? '<th class="r">'.$tr('AdvTakeposCCAtOpening').'</th>' : '');
		print '<th class="r">'.$tr('AdvTakeposCCCountedCol').'</th><th class="r">'.$tr('Amount').'</th>'.($haskp ? '<th class="r">'.$tr('AdvTakeposCCKeptCol').'</th>' : '').'</tr>';
		$grp = '';
		foreach ((array) $c['denoms'] as $dq) {
			list($den, $qty) = array_values((array) $dq) + array(0, 0);
			$k = (string) (float) $den;
			if (!((int) $qty > 0 || !empty($op[$k]) || !empty($kp[$k]))) {
				continue;
			}
			$g = ((float) $den >= 5) ? 'AdvTakeposCCNotes' : 'AdvTakeposCCCoins';
			if ($g !== $grp) {
				print '<tr class="grp"><td colspan="'.$cols.'">'.$tr($g).'</td></tr>';
				$grp = $g;
			}
			print '<tr><td>'.$m($den).'</td>'.($hasop ? '<td class="r dim">'.(!empty($op[$k]) ? (int) $op[$k] : '').'</td>' : '');
			print '<td class="r">'.((int) $qty ? (int) $qty : '').'</td><td class="r">'.((int) $qty ? $m((float) $den * (int) $qty) : '').'</td>'.($haskp ? '<td class="r">'.(!empty($kp[$k]) ? (int) $kp[$k] : '').'</td>' : '').'</tr>';
		}
		print '</table><table style="margin-top:8px">';
		print '<tr><td>'.$tr('AdvTakeposCCOpening').'</td><td class="r">'.$m(isset($c['opening']) ? $c['opening'] : 0).'</td></tr>';
		print '<tr><td>'.$tr('AdvTakeposCCCashIn').'</td><td class="r">'.$m(isset($c['cashin']) ? $c['cashin'] : 0).'</td></tr>';
		if (!empty($c['moves'])) {
			print '<tr><td>'.$tr('AdvTakeposCMTitle').'</td><td class="r">'.$m(isset($c['net_moves']) ? $c['net_moves'] : 0).'</td></tr>';
		}
		print '<tr><td>'.$tr('AdvTakeposCCTheo').'</td><td class="r">'.$m(isset($c['theo']) ? $c['theo'] : 0).'</td></tr>';
		print '<tr class="tot"><td>'.$tr('AdvTakeposCCCounted').'</td><td class="r">'.$m(isset($c['counted']) ? $c['counted'] : 0).'</td></tr>';
		print '<tr><td>'.$tr('AdvTakeposCCGap').'</td><td class="r">'.$gap(isset($c['gap']) ? $c['gap'] : 0).'</td></tr>';
		print '</table></div>';
	}
	print '</div><div>';
	// Recapitulatif par mode
	if (!empty($detail['modes'])) {
		print '<div class="card"><h2>'.$tr('AdvTakeposCCSummary').'</h2><table><tr><th>'.$tr('PaymentMode').'</th><th class="r">'.$tr('AdvTakeposCCTheo').'</th><th class="r">'.$tr('AdvTakeposCCReal').'</th><th class="r">'.$tr('AdvTakeposCCGap').'</th></tr>';
		$tt = 0;
		$trl = 0;
		foreach ((array) $detail['modes'] as $md) {
			$tt += (float) $md['theo'];
			$trl += (float) $md['real'];
			print '<tr><td>'.$e($md['label']).'</td><td class="r">'.$m($md['theo']).'</td><td class="r">'.$m($md['real']).'</td><td class="r">'.$gap((float) $md['real'] - (float) $md['theo']).'</td></tr>';
		}
		print '<tr class="tot"><td>'.$tr('Total').'</td><td class="r">'.$m($tt).'</td><td class="r">'.$m($trl).'</td><td class="r">'.$gap($totgap).'</td></tr></table></div>';
	}
	// Mouvements de caisse
	if (!empty($c['moves'])) {
		$tl = array('in' => 'AdvTakeposCMIn', 'out' => 'AdvTakeposCMOut', 'exp' => 'AdvTakeposCMExp');
		print '<div class="card"><h2>'.$tr('AdvTakeposCMTitle').'</h2><table><tr><th>'.$tr('Hour').'</th><th>'.$tr('Type').'</th><th>'.$tr('Label').'</th><th class="r">'.$tr('Amount').'</th></tr>';
		foreach ((array) $c['moves'] as $mv) {
			$sg = ($mv['type'] === 'in') ? (float) $mv['amount'] : -(float) $mv['amount'];
			$dt = array();
			foreach ((array) (isset($mv['denoms']) ? $mv['denoms'] : array()) as $dq) {
				$dq = array_values((array) $dq);
				if ((int) $dq[1] > 0) {
					$dt[] = ((int) $dq[1]).' &times; '.$m($dq[0]);
				}
			}
			print '<tr><td>'.$e($mv['time']).'</td><td>'.$tr(isset($tl[$mv['type']]) ? $tl[$mv['type']] : 'Type').'</td><td>'.$e($mv['label']).(!empty($mv['category_label']) ? '<div class="dim">'.$e($mv['category_label']).'</div>' : '').($dt ? '<div class="dim">'.implode(', ', $dt).'</div>' : '').'<div class="dim">'.$e($mv['user']).'</div></td><td class="r">'.($sg > 0 ? '+' : '').$m($sg).'</td></tr>';
		}
		print '<tr class="tot"><td colspan="3">'.$tr('Total').'</td><td class="r">'.$m(isset($c['net_moves']) ? $c['net_moves'] : 0).'</td></tr></table></div>';
	}
	// Pointages
	foreach (array('card' => 'AdvTakeposCCCards', 'cheque' => 'AdvTakeposCCCheques') as $k => $lab) {
		$sct = isset($detail[$k]) ? (array) $detail[$k] : array();
		print '<div class="card"><h2>'.$tr($lab).'</h2>';
		if (empty($sct['lines'])) {
			print '<div class="empty">'.$tr('AdvTakeposCCNone').'</div></div>';
			continue;
		}
		print '<table><tr><th></th><th>'.$tr('Hour').'</th><th>'.$tr('Ref').'</th><th class="r">'.$tr('Amount').'</th></tr>';
		foreach ((array) $sct['lines'] as $l) {
			print '<tr><td><span class="chk '.(!empty($l['checked']) ? 'y">&#10003;' : 'n">&#10007;').'</span></td><td>'.$e($l['time']).'</td><td>'.$e($l['ref']).'<div class="dim">'.$e($l['customer']).'</div></td><td class="r">'.$m($l['amount']).'</td></tr>';
		}
		print '<tr class="tot"><td colspan="3">'.$tr('AdvTakeposCCChecked').'</td><td class="r">'.$m($sct['real']).'</td></tr>';
		print '<tr><td colspan="3">'.$tr('AdvTakeposCCTheo').'</td><td class="r">'.$m($sct['theo']).'</td></tr>';
		print '<tr><td colspan="3">'.$tr('AdvTakeposCCGap').'</td><td class="r">'.$gap((float) $sct['real'] - (float) $sct['theo']).'</td></tr></table></div>';
	}
	print '</div></div>';
	print '<div class="sign"><div>'.$tr('AdvTakeposCCSignCashier').'</div><div>'.$tr('AdvTakeposCCSignManager').'</div></div>';
	print '</div></div></body></html>';
	exit;
}

// cc=z : ticket X (caisse encore ouverte : chiffres theoriques) ou Z (caisse cloturee : chiffres theoriques et comptes),
// au format ticket (80 mm), noir sur blanc pour l'imprimante thermique ; vendeur=<id> : ticket X des ventes d'un vendeur
// sur la journee de la caisse. cc=zp&from=AAAA-MM-JJ&to=AAAA-MM-JJ : Z de periode (toutes les caisses), cumul des ventes.
// Imprime par TPDP.printUrl (takeposdirectprint) sur l'imprimante de la caisse, sinon par le navigateur (autoprint=1).
if ($action == 'z' || $action == 'zp') {
	$langs->loadLangs(array('main', 'bills', 'companies', 'cashdesk', 'advancedtakepos@advancedtakepos'));
	top_httphead('text/html');
	$e = function ($s) {
		return dol_escape_htmltag((string) $s);
	};
	$tr = function ($k, $p = '', $p2 = '') use ($langs, $e) {
		return $e($langs->transnoentitiesnoconv($k, $p, $p2));
	};
	$m = function ($v) use ($langs, $conf) {
		return price(price2num((float) $v, 'MT'), 0, $langs, 1, -1, 2, $conf->currency);
	};
	$sm = function ($v) use ($m) {
		$v = (float) price2num((float) $v, 'MT');
		return ($v > 0 ? '+' : '').$m($v);
	};
	$kv = function ($l, $v, $cls = '') {
		return '<div class="kv'.($cls ? ' '.$cls : '').'"><span>'.$l.'</span><span>'.$v.'</span></div>';
	};
	// Quantite (articles au poids compris) au format de la langue : 565,57 et non 565.57.
	$q = function ($v) use ($langs) {
		return price((float) price2num($v, 'MS'), 0, $langs, 0, -1, -1);
	};
	$termName = function ($t) use ($langs) {
		return getDolGlobalString('TAKEPOS_TERMINAL_NAME_'.$t, $langs->transnoentitiesnoconv('TerminalName', $t));
	};
	$base = " FROM ".MAIN_DB_PREFIX."facture as f WHERE f.entity IN (".getEntity('invoice').") AND f.module_source = '".$db->escape($cc->posmodule)."' AND f.fk_statut > 0";
	// Ticket a imprimer : genre, sous-titre, en-tete, encaissements, especes, reel / ecart, ventes, section en plus.
	$T = array('kind' => '', 'under' => '', 'meta' => array(), 'pays' => array(), 'cash' => null, 'modes' => array(), 'S' => null, 'extra' => '', 'sign' => false, 'title' => '', 'dep_paid' => 0.0);
	$seller = GETPOSTINT('vendeur');
	if ($action == 'zp') {
		$from = GETPOST('from', 'alpha');
		$to = GETPOST('to', 'alpha');
		if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $to) || $from > $to) {
			$from = dol_print_date(dol_now(), '%Y-%m-01', 'tzuserrel');
			$to = dol_print_date(dol_now(), '%Y-%m-%d', 'tzuserrel');
		}
		$fwhere = $base." AND f.datef BETWEEN '".$db->escape($from)."' AND '".$db->escape($to)."'";
		$S = advtpSalesFor($db, $fwhere);
		$T['S'] = $S;
		$T['pays'] = $S['pays'];
		$T['dep_paid'] = $S['deposits']['paid'];
		$T['kind'] = $langs->transnoentitiesnoconv('AdvTakeposZKindP');
		$T['title'] = $T['kind'];
		$fmt = function ($d) {
			return substr($d, 8, 2).'/'.substr($d, 5, 2).'/'.substr($d, 0, 4);
		};
		$T['under'] = $langs->transnoentitiesnoconv('AdvTakeposZPeriodSub', $fmt($from), $fmt($to));
		$nbc = 0;
		$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."pos_cash_fence WHERE entity = ".((int) $conf->entity)." AND posmodule = '".$db->escape($cc->posmodule)."' AND status = 1"
			." AND CONCAT(year_close, '-', LPAD(month_close, 2, '0'), '-', LPAD(day_close, 2, '0')) BETWEEN '".$db->escape($from)."' AND '".$db->escape($to)."'");
		if ($resql && ($o = $db->fetch_object($resql))) {
			$nbc = (int) $o->nb;
		}
		$T['meta'][] = array($tr('AdvTakeposZPeriodL'), $e($fmt($from).' - '.$fmt($to)));
		$T['meta'][] = array($tr('AdvTakeposZClosings'), $nbc);
		// CA par caisse
		$x = '';
		$resql = $db->query("SELECT f.pos_source, SUM(CASE WHEN f.type IN (2, 3) THEN 0 ELSE 1 END) as nb, SUM(".advtpArticlesTtcSql('f').") as ttc".$fwhere." GROUP BY f.pos_source ORDER BY f.pos_source");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$x .= $kv($e($termName($o->pos_source)), $m($o->ttc), 'b').$kv($tr('AdvTakeposZTicketsN', (int) $o->nb), '', 'sub');
		}
		if ($x) {
			$T['extra'] .= '<div class="dash"></div><h2>'.$tr('AdvTakeposZByTill').'</h2>'.$x;
		}
		$sl = advtpSellersFor($db, $fwhere);
		if ($sl) {
			$x = '';
			foreach ($sl as $v) {
				$x .= $kv($e($v['name']), $m($v['ttc']), 'b').$kv($tr('AdvTakeposZSellerSub', $v['count'], price(price2num($v['basket'], 'MT'), 0, $langs, 1, -1, 2, $conf->currency)), '', 'sub');
			}
			$T['extra'] .= '<div class="dash"></div><h2>'.$tr('AdvTakeposZBySeller').'</h2>'.$x;
		}
		$T['sign'] = true;
	} else {
		$D = advtpCCData($db, $cc, $group);
		$closed = ((int) $cc->status === 1);
		$names = array();
		$opening = 0;
		foreach ($D['terms'] as $t) {
			if (!empty($t['fence'])) {
				$opening += (float) $t['fence']['opening'];
				$names[] = $t['name'];
			}
		}
		$day = sprintf('%04d-%02d-%02d', (int) $cc->year_close, (int) $cc->month_close, (int) $cc->day_close);
		$in = "'".implode("','", array_map(array($db, 'escape'), $group))."'";
		if ($seller > 0) {
			// Ticket X d'un vendeur : ses tickets de la journee sur les caisses du tiroir.
			$sname = '';
			foreach ((array) $D['sellers'] as $v) {
				if ((int) $v['id'] === $seller) {
					$sname = $v['name'];
				}
			}
			$fwhere = $base." AND f.pos_source IN (".$in.") AND f.datef = '".$db->escape($day)."'"
				." AND f.rowid IN (SELECT ef.fk_object FROM ".MAIN_DB_PREFIX."facture_extrafields as ef WHERE ef.fk_vendeur = ".((int) $seller).")";
			$S = advtpSalesFor($db, $fwhere);
			$T['S'] = $S;
			$T['pays'] = $S['pays'];
			$T['dep_paid'] = $S['deposits']['paid'];
			$T['kind'] = $langs->transnoentitiesnoconv('AdvTakeposZKindX');
			$T['title'] = $langs->transnoentitiesnoconv('AdvTakeposZTitleX');
			$T['under'] = $langs->transnoentitiesnoconv('AdvTakeposZSellerUnder', $sname);
			$T['meta'][] = array($tr('AdvTakeposZTill'), '<b>'.$e(implode(' + ', $names)).'</b>');
			$T['meta'][] = array($tr('AdvTakeposZDayL'), $e($D['day']));
		} else {
			$dd = advtpCashCloseDetail($cc->id);
			$S = $D['sales'];
			$T['S'] = $S;
			$T['kind'] = $langs->transnoentitiesnoconv($closed ? 'AdvTakeposZKindZ' : 'AdvTakeposZKindX');
			$T['title'] = $langs->transnoentitiesnoconv($closed ? 'AdvTakeposZTitleZ' : 'AdvTakeposZTitleX');
			$T['under'] = $langs->transnoentitiesnoconv($closed ? 'AdvTakeposZClosedSub' : 'AdvTakeposZOpenSub');
			$T['meta'][] = array($tr('AdvTakeposZTill'), '<b>'.$e(implode(' + ', $names)).'</b>');
			$T['meta'][] = array($tr('AdvTakeposZDayL'), $e($D['day']));
			if (!empty($D['last_close'])) {
				$T['meta'][] = array($tr('AdvTakeposZLastClose'), $e($D['last_close']));
			}
			$T['meta'][] = array($tr('AdvTakeposZOpenedL'), $e($D['fence']['opened_at']));
			if ($closed && is_array($dd)) {
				$T['meta'][] = array($tr('AdvTakeposZClosedL'), $e(isset($dd['saved_at']) ? $dd['saved_at'] : ''));
				$T['meta'][] = array($tr('AdvTakeposZBy'), $e(isset($dd['user']) ? $dd['user'] : ''));
			}
			$T['meta'][] = array($tr('AdvTakeposZFenceL'), $e($D['fence']['ref']));
			// Encaissements de la journee de la caisse (paiements dates du jour), par mode.
			foreach ($D['payments'] as $p) {
				if (!isset($T['pays'][$p['code']])) {
					$T['pays'][$p['code']] = array('label' => $p['label'], 'amount' => 0.0, 'nb' => 0);
				}
				$T['pays'][$p['code']]['amount'] += (float) $p['amount'];
				$T['pays'][$p['code']]['nb']++;
				if (!empty($p['deposit'])) {
					$T['dep_paid'] += (float) $p['amount'];
				}
			}
			$net = 0;
			foreach ($D['moves'] as $mv) {
				$net += ($mv['type'] === 'in') ? (float) $mv['amount'] : -(float) $mv['amount'];
			}
			$cashin = isset($T['pays']['LIQ']) ? $T['pays']['LIQ']['amount'] : 0;
			$c = ($closed && is_array($dd) && isset($dd['cash'])) ? (array) $dd['cash'] : null;
			$T['cash'] = array('opening' => $opening, 'cashin' => $cashin, 'net' => $net, 'theo' => $opening + $cashin + $net, 'c' => $c);
			$T['modes'] = ($closed && is_array($dd) && !empty($dd['modes'])) ? (array) $dd['modes'] : array();
			$T['sign'] = $closed;
		}
		foreach (array('LIQ', 'CB', 'CHQ') as $code) {
			if (!isset($T['pays'][$code])) {
				$T['pays'][$code] = array('label' => $D['labels'][$code], 'amount' => 0.0, 'nb' => 0);
			}
		}
	}
	$S = $T['S'];
	// Ordre des modes : especes, carte, cheque, puis les autres.
	$order = array_unique(array_merge(array_intersect(array('LIQ', 'CB', 'CHQ'), array_keys($T['pays'])), array_keys($T['pays'])));

	// En-tete de la boutique, comme le ticket « soigne » de takeposdirectprint : logo, nom, adresse, telephone.
	$logo = '';
	if (!empty($mysoc->logo) && is_readable($conf->mycompany->dir_output.'/logos/'.$mysoc->logo)) {
		$logo = DOL_URL_ROOT.'/viewimage.php?modulepart=mycompany&file='.urlencode('logos/'.$mysoc->logo);
	}
	$shop = array_filter(array(trim(str_replace(array("\r\n", "\n", "\r"), ', ', (string) $mysoc->address)), trim($mysoc->zip.' '.$mysoc->town),
		$mysoc->phone ? $langs->transnoentitiesnoconv('PhoneShort').' '.$mysoc->phone : ''));

	print '<!doctype html><html lang="'.$e(substr($langs->defaultlang, 0, 2)).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
	print '<title>'.$e($T['title']).'</title><style>
*{box-sizing:border-box}html,body{margin:0;background:#fff;color:#000}
body{font:500 15px/1.35 Roboto,"Helvetica Neue",Arial,sans-serif}
.tk{width:100%;max-width:400px;margin:0 auto;padding:4px 2px 10px}
.logo{text-align:center;margin:0 0 6px}.logo img{width:82%;height:auto}
.shop{text-align:center;font-size:13px;line-height:1.3}.shop .nm{font-size:15px;font-weight:800;text-transform:uppercase;letter-spacing:1px}
.rule{border-top:3px solid #000;margin:8px 0}.dash{border-top:2px dashed #000;margin:8px 0}
.banner{background:#000;color:#fff;text-align:center;font-weight:900;font-size:22px;letter-spacing:6px;padding:4px 0;margin:6px 0 2px}
.under{text-align:center;font-size:13px;font-weight:700;margin-bottom:6px}
.meta{font-size:13px}
.kv{display:flex;justify-content:space-between;align-items:baseline;gap:10px}.kv span:last-child{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.kv.sub{font-size:13px;padding-left:12px}.kv.b{font-weight:800}.kv.tot{font-weight:900;font-size:18px;border-top:1px solid #000;margin-top:3px;padding-top:3px}
.kv.big{font-weight:900;font-size:22px;text-transform:uppercase}
h2{font-size:14px;font-weight:900;text-transform:uppercase;letter-spacing:1px;margin:0 0 4px}
.foot{text-align:center;font-size:12px;margin-top:10px}
.sign{border:1px solid #000;height:56px;margin-top:8px;padding:3px 6px;font-size:11px;text-align:left}
</style></head><body><div class="tk">';
	if ($logo) {
		print '<div class="logo"><img src="'.$e($logo).'" alt=""></div>';
	}
	print '<div class="shop"><div class="nm">'.$e($mysoc->name).'</div>';
	foreach ($shop as $sl) {
		print '<div>'.$e($sl).'</div>';
	}
	print '</div><div class="rule"></div>';
	print '<div class="banner">'.$e($T['kind']).'</div><div class="under">'.$e($T['under']).'</div><div class="meta">';
	foreach ($T['meta'] as $mr) {
		print $kv($mr[0], $mr[1]);
	}
	print '</div><div class="dash"></div>';

	// Encaissements par mode (montant et nombre de paiements)
	print '<h2>'.$tr('AdvTakeposZPayments').'</h2>';
	$tp = 0;
	foreach ($order as $code) {
		$pm = $T['pays'][$code];
		$tp += (float) $pm['amount'];
		print $kv($e($pm['label']), $m($pm['amount']), 'b');
		if (!empty($pm['nb'])) {
			print $kv($tr('AdvTakeposZNbPay', $pm['nb']), '', 'sub');
		}
	}
	print $kv($tr('AdvTakeposZRecette'), $m($tp), 'tot');
	if ((float) price2num($T['dep_paid'], 'MT') != 0) {
		print $kv($tr('AdvTakeposZPayDeposits'), $m($T['dep_paid']), 'sub');
	}
	print '<div class="dash"></div>';

	// Especes du tiroir (ticket de caisse seulement)
	if ($T['cash']) {
		$cs = $T['cash'];
		print '<h2>'.$tr('AdvTakeposZCash').'</h2>';
		print $kv($tr('AdvTakeposZFundStart'), $m($cs['opening']));
		print $kv($tr('AdvTakeposZCashRecette'), $sm($cs['cashin']));
		if ($cs['net'] != 0) {
			print $kv($tr('AdvTakeposCMTitle'), $sm($cs['net']));
		}
		print $kv($tr('AdvTakeposZCashTheo'), $m($cs['theo']), 'b');
		if ($cs['c']) {
			$c = $cs['c'];
			print $kv($tr('AdvTakeposZCashCounted'), $m(isset($c['counted']) ? $c['counted'] : 0), 'b');
			print $kv($tr('AdvTakeposZToBank'), $m(isset($c['tosafe']) ? $c['tosafe'] : 0));
			print $kv($tr('AdvTakeposZNewFund'), $m(isset($c['kept']) ? $c['kept'] : 0));
		}
		print '<div class="dash"></div>';
	}

	// Reel et ecart par mode (cloture)
	if ($T['modes']) {
		print '<h2>'.$tr('AdvTakeposZRealGap').'</h2>';
		$gt = 0;
		foreach ($T['modes'] as $md) {
			$g = (float) $md['real'] - (float) $md['theo'];
			$gt += $g;
			print $kv($e($md['label']), $m($md['real']), 'b');
			print $kv($tr('AdvTakeposZGapOn'), $sm($g), 'sub');
		}
		print $kv($tr('AdvTakeposCCAllGap'), $sm($gt), 'tot');
		print '<div class="dash"></div>';
	}

	// Resultats
	print '<h2>'.$tr('AdvTakeposZResults').'</h2>';
	foreach ($S['vat'] as $v) {
		print $kv($tr('AdvTakeposZCaVat', vatrate($v['rate'], true)), $m($v['ttc']));
	}
	print $kv($tr('AdvTakeposZCaNet'), $m($S['ttc']), 'b');
	if ((float) $S['discount'] > 0) {
		print $kv($tr('AdvTakeposZCaBrut'), $m($S['brut']));
		print $kv($tr('AdvTakeposZDiscounts'), $m($S['discount']));
	}
	foreach ($S['vat'] as $v) {
		print $kv($tr('AdvTakeposZVatRate', vatrate($v['rate'], true)), $m($v['tva']), 'sub');
	}
	print $kv($tr('AdvTakeposZTotalVAT'), $m($S['tva']));
	print $kv($tr('AdvTakeposZTotalHT'), $m($S['ht']));
	if ((int) $S['credit_count'] > 0) {
		print $kv($tr('AdvTakeposZCredits', (int) $S['credit_count']), $m($S['credit_ttc']));
	}
	print $kv($tr('AdvTakeposZTickets'), (int) $S['count'], 'b');
	print $kv($tr('AdvTakeposZBasket'), $m($S['basket']));
	print $kv($tr('AdvTakeposZItems'), $q($S['items']));
	print $kv($tr('AdvTakeposZTotalTTC'), $m($S['ttc']), 'big');

	// Acomptes (Commande + acompte en caisse) : encaisses ce jour (factures AC...), deduits sur les tickets de retrait, et
	// total facture qui rapproche le CA des articles de ce que Dolibarr a facture.
	if ((int) $S['deposits']['count'] > 0 || (int) $S['deducted']['count'] > 0) {
		print '<div class="dash"></div><h2>'.$tr('AdvTakeposZDeposits').'</h2>';
		print $kv($tr('AdvTakeposZDepositsIn', (int) $S['deposits']['count']), $sm($S['deposits']['ttc']), 'b');
		if ((float) $S['deposits']['tva'] != 0) {
			print $kv($tr('AdvTakeposZDepositsVat'), $m($S['deposits']['tva']), 'sub');
		}
		print $kv($tr('AdvTakeposZDepositsOut', (int) $S['deducted']['count']), $sm(-$S['deducted']['ttc']), 'b');
		if ((float) $S['deducted']['tva'] != 0) {
			print $kv($tr('AdvTakeposZDepositsVat'), $m(-$S['deducted']['tva']), 'sub');
		}
		print $kv($tr('AdvTakeposZInvoiced'), $m($S['invoiced']), 'tot');
	}

	// Rayons
	if (!empty($S['rayons'])) {
		print '<div class="dash"></div><h2>'.$tr('AdvTakeposZRayons').'</h2>';
		$tr2 = 0;
		foreach ($S['rayons'] as $r) {
			$tr2 += (float) $r['ttc'];
			print $kv($e($r['label']), $m($r['ttc']), 'b');
			print $kv($tr('AdvTakeposZQty', $q($r['qty'])), '', 'sub');
		}
		print $kv($tr('AdvTakeposZRayonsTotal'), $m($tr2), 'tot');
	}
	print $T['extra'];
	if ((int) $S['fixes'] > 0) {
		print '<div class="dash"></div>'.$kv($tr('AdvTakeposZFixes'), (int) $S['fixes']);
	}
	print '<div class="rule"></div><div class="foot">'.$tr('AdvTakeposZPrinted', dol_print_date(dol_now(), 'dayhour', 'tzuserrel').' '.$user->getFullName($langs));
	if ($T['sign']) {
		print '<div class="sign">'.$tr('AdvTakeposCCSignManager').'</div>';
	}
	print '</div></div>';
	if (GETPOSTINT('autoprint')) {
		print '<script>window.addEventListener("load",function(){window.print();});</script>';
	}
	print '</body></html>';
	exit;
}

// cc=data
top_httphead('application/json');
echo json_encode(advtpCCData($db, $cc, $group));
exit;

/**
 * Donnees d'une cloture (cc=data) : ouvertures du jour des caisses du tiroir, paiements, mouvements d'especes, resume de
 * la cloture enregistree, ventes de la periode. Sert aussi au rapport de caisse et aux tickets X / Z (cc=z).
 *
 * @param  DoliDB      $db    Base
 * @param  CashControl $cc    Ouverture
 * @param  string[]    $group Caisses du tiroir
 * @return array<string,mixed>
 */
function advtpCCData($db, $cc, $group)
{
	global $conf, $mysoc, $langs;
	$langs->loadLangs(array('main', 'bills', 'cashdesk'));
	// Periode de la cloture journaliere : le jour de la cloture de 00:00:00 a 23:59:59 a l'heure du serveur (celle des dates
	// de paiement en base), comme le rapport de caisse du coeur (compta/cashcontrol/report.php). La fiche du coeur lit
	// 23:59:59 en GMT : sa journee va de 01:00 a 00:59 le lendemain (heure de Paris en hiver) et perd les ventes faites
	// entre minuit et 1 h. Autres periodes (mois, annee) : calcul du coeur.
	if (!empty($cc->day_close) && !empty($cc->month_close)) {
		$datestart = dol_mktime(0, 0, 0, (int) $cc->month_close, (int) $cc->day_close, (int) $cc->year_close, 'tzserver');
		$dateend = dol_mktime(23, 59, 59, (int) $cc->month_close, (int) $cc->day_close, (int) $cc->year_close, 'tzserver');
	} else {
		$dateend = dol_mktime((int) $cc->hour_close, (int) $cc->min_close, (int) $cc->sec_close, (int) $cc->month_close, (int) $cc->day_close, (int) $cc->year_close, 'gmt');
		$datestart = dol_time_plus_duree($dateend, -1, 'd', 0);
	}
	$datefilter = 'p.datep';
	$amountfield = 'pf.amount';
	$joinleft = 'LEFT ';
	if (function_exists('isALNERunningVersion') && isALNERunningVersion() && $mysoc->country_code == 'FR') {
		$datefilter = 'bl.date_creation';
		$amountfield = 'bl.amounts';
		$joinleft = '';
	}
	$in = "'".implode("','", array_map(array($db, 'escape'), $group))."'";

	$fences = array();
	$sql = "SELECT rowid, posnumber, status, opening, cash_declared, card_declared, cheque_declared FROM ".MAIN_DB_PREFIX."pos_cash_fence";
	$sql .= " WHERE entity = ".((int) $conf->entity)." AND posmodule = '".$db->escape($cc->posmodule)."' AND posnumber IN (".$in.")";
	$sql .= " AND year_close = ".((int) $cc->year_close)." AND month_close = ".((int) $cc->month_close)." AND day_close = ".((int) $cc->day_close);
	$sql .= " ORDER BY rowid";
	$resql = $db->query($sql);
	while ($resql && ($o = $db->fetch_object($resql))) {
		// Une ouverture par caisse : la derniere du jour (la caisse en cours garde la sienne).
		if ((string) $o->posnumber === (string) $cc->posnumber && (int) $o->rowid != (int) $cc->id) {
			continue;
		}
		$fences[(string) $o->posnumber] = array('id' => (int) $o->rowid, 'status' => (int) $o->status, 'opening' => (float) $o->opening,
			'declared' => ((int) $o->status == 1) ? array('cash' => (float) $o->cash_declared, 'card' => (float) $o->card_declared, 'cheque' => (float) $o->cheque_declared) : null);
	}
	// Caisse principale du tiroir (porte l'ecart) : la premiere du reglage qui a une ouverture encore ouverte ce jour-la.
	$main = (string) $cc->posnumber;
	foreach ($group as $t) {
		if (isset($fences[$t]) && ($fences[$t]['status'] == 0 || $t === (string) $cc->posnumber)) {
			$main = $t;
			break;
		}
	}
	$terms = array();
	foreach ($group as $t) {
		$terms[] = array('term' => $t, 'name' => getDolGlobalString('TAKEPOS_TERMINAL_NAME_'.$t, $langs->transnoentitiesnoconv('TerminalName', $t)), 'fence' => isset($fences[$t]) ? $fences[$t] : null);
	}

	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	$links = array();
	$linkOf = function ($fid) use ($db, &$links) {
		if (!isset($links[$fid])) {
			$fa = new Facture($db);
			$links[$fid] = ($fid > 0 && count($links) < 400 && $fa->fetch($fid) > 0) ? $fa->getNomUrl(1) : '';
		}
		return $links[$fid];
	};
	$payments = array();
	$sql = "SELECT p.rowid, p.datep, p.num_paiement, cp.code, cp.libelle, ".$db->sanitize($amountfield)." as amount, f.rowid as fid, f.ref, f.type as ftype, f.pos_source, s.nom";
	$sql .= " FROM ".MAIN_DB_PREFIX."paiement_facture as pf";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = pf.fk_facture";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement";
	$sql .= " ".$db->sanitize($joinleft)." JOIN ".MAIN_DB_PREFIX."blockedlog as bl ON bl.action = 'PAYMENT_CUSTOMER_CREATE' AND bl.element = 'payment' AND bl.fk_object = p.rowid AND bl.entity = ".((int) $conf->entity);
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."c_paiement as cp ON cp.id = p.fk_paiement";
	$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
	$sql .= " WHERE f.module_source = '".$db->escape($cc->posmodule)."' AND f.pos_source IN (".$in.") AND p.entity = ".((int) $conf->entity);
	$sql .= " AND ".$db->sanitize($datefilter)." BETWEEN '".$db->idate((int) $datestart)."' AND '".$db->idate((int) $dateend)."'";
	$sql .= " ORDER BY p.datep, p.rowid";
	$resql = $db->query($sql);
	if (!$resql) {
		dol_syslog('advancedtakepos cashclose: '.$db->lasterror(), LOG_ERR);
		echo json_encode(array('ok' => false, 'error' => 'SQL'));
		exit;
	}
	while ($resql && ($o = $db->fetch_object($resql))) {
		$label = $langs->transnoentitiesnoconv('PaymentType'.$o->code);
		$payments[] = array(
			'id' => (int) $o->rowid,
			'time' => dol_print_date($db->jdate($o->datep), '%H:%M', 'tzuser'),
			'code' => (string) $o->code,
			'label' => ($label !== 'PaymentType'.$o->code) ? $label : (string) $o->libelle,
			'amount' => (float) $o->amount,
			'ref' => (string) $o->ref,
			'fid' => (int) $o->fid,
			// Lien standard du ticket (getNomUrl : infobulle au survol, fiche au clic) pour le rapport de caisse.
			'link' => $linkOf((int) $o->fid),
			'term' => (string) $o->pos_source,
			'customer' => dol_html_entity_decode((string) $o->nom, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
			'num' => (string) $o->num_paiement,
			// Reglement d'une facture d'acompte (Commande + acompte en caisse).
			'deposit' => ((int) $o->ftype === 3) ? 1 : 0,
		);
	}
	$detail = is_readable(advtpCashCloseFile($cc->id)) ? 1 : 0;
	// Mouvements d'especes du tiroir ce jour-la (apports, prelevements, depenses) : ils entrent dans le theorique.
	$ymd = sprintf('%04d%02d%02d', (int) $cc->year_close, (int) $cc->month_close, (int) $cc->day_close);
	$moves = array();
	foreach (advtpCashMovesForDrawer($group, $ymd) as $m) {
		$moves[] = array('id' => (string) $m['id'], 'type' => (string) $m['type'], 'amount' => (float) $m['amount'], 'label' => (string) $m['label'],
			'time' => dol_print_date((int) $m['ts'], '%H:%M', 'tzuser'), 'user' => (string) $m['user'], 'term' => (string) $m['term'],
			'category_label' => isset($m['category_label']) ? (string) $m['category_label'] : '', 'denoms' => isset($m['denoms']) ? $m['denoms'] : null);
	}
	// Resume de la cloture enregistree (fiche cloturee).
	$summary = null;
	$dd = $detail ? advtpCashCloseDetail($cc->id) : null;
	if ($dd) {
		$summary = array('drawer' => (string) (isset($dd['drawer']) ? $dd['drawer'] : ''), 'user' => (string) (isset($dd['user']) ? $dd['user'] : ''),
			'saved_at' => (string) (isset($dd['saved_at']) ? $dd['saved_at'] : ''), 'counted' => (float) (isset($dd['cash']['counted']) ? $dd['cash']['counted'] : 0),
			'gap' => (float) (isset($dd['cash']['gap']) ? $dd['cash']['gap'] : 0), 'tosafe' => (float) (isset($dd['cash']['tosafe']) ? $dd['cash']['tosafe'] : 0));
		if (isset($dd['gap_all'])) {
			$summary['gap_all'] = (float) $dd['gap_all'];
		}
		$summary['tosafe_done'] = !empty($dd['tosafe_done']) ? $dd['tosafe_done'] : null;
	}
	// Decompte du fond a l'ouverture (caisses du tiroir ouvertes ce jour-la) : reference de la cloture.
	$opening = null;
	$ymd = sprintf('%04d%02d%02d', (int) $cc->year_close, (int) $cc->month_close, (int) $cc->day_close);
	foreach ($group as $t) {
		$f = advtpCashOpenFile($t, $ymd);
		$o = is_readable($f) ? json_decode(file_get_contents($f), true) : null;
		if (is_array($o) && !empty($o['denoms'])) {
			$opening = advtpCleanDenoms(array_merge((array) $opening, (array) $o['denoms']));
		}
	}
	// Ventes de la periode des caisses du tiroir (tickets valides) : rapport de caisse et tickets X / Z.
	$d1 = dol_print_date($datestart, '%Y-%m-%d', 'tzserver');
	$d2 = dol_print_date($dateend, '%Y-%m-%d', 'tzserver');
	$fwhere = " FROM ".MAIN_DB_PREFIX."facture as f WHERE f.entity IN (".getEntity('invoice').") AND f.module_source = '".$db->escape($cc->posmodule)."'";
	$fwhere .= " AND f.pos_source IN (".$in.") AND f.fk_statut > 0 AND f.datef BETWEEN '".$db->escape($d1)."' AND '".$db->escape($d2)."'";
	$sales = advtpSalesFor($db, $fwhere);
	$sellers = advtpSellersFor($db, $fwhere);
	// Derniere cloture de cette caisse avant celle-ci (en-tete du ticket Z, comme Kezia).
	$lastclose = '';
	$resql = $db->query("SELECT MAX(date_valid) as dv FROM ".MAIN_DB_PREFIX."pos_cash_fence WHERE entity = ".((int) $conf->entity)." AND posmodule = '".$db->escape($cc->posmodule)."'"
		." AND posnumber = '".$db->escape((string) $cc->posnumber)."' AND status = 1 AND rowid <> ".((int) $cc->id)." AND rowid < ".((int) $cc->id));
	if ($resql && ($o = $db->fetch_object($resql)) && !empty($o->dv)) {
		$lastclose = dol_print_date($db->jdate($o->dv), 'dayhour', 'tzuserrel');
	}
	$fixes = $sales['fixes'];
	return array(
		'ok' => true,
		'id' => (int) $cc->id,
		'term' => (string) $cc->posnumber,
		'main' => $main,
		'day' => dol_print_date($dateend, 'day', 'gmt'),
		'terms' => $terms,
		'payments' => $payments,
		'detail' => $detail,
		'opening_denoms' => $opening,
		'summary' => $summary,
		'moves' => $moves,
		'tosafe_auto' => (getDolGlobalInt('ADVANCEDTAKEPOS_CLOSING_TOSAFE') == 1 && getDolGlobalInt('ADVANCEDTAKEPOS_SAFE_ACCOUNT') > 0) ? 1 : 0,
		'labels' => array('LIQ' => $langs->transnoentitiesnoconv('PaymentTypeLIQ'), 'CB' => $langs->transnoentitiesnoconv('PaymentTypeCB'), 'CHQ' => $langs->transnoentitiesnoconv('PaymentTypeCHQ')),
		'printurl' => dol_buildpath('/advancedtakepos/ajax/cashclose.php', 1).'?cc=print&id='.((int) $cc->id),
		'zurl' => dol_buildpath('/advancedtakepos/ajax/cashclose.php', 1).'?cc=z&id='.((int) $cc->id),
		'zauto' => getDolGlobalInt('ADVANCEDTAKEPOS_Z_AUTO') == 1 ? 1 : 0,
		'fence' => array('ref' => (string) $cc->ref, 'status' => (int) $cc->status, 'opening' => (float) $cc->opening,
			'opened_at' => dol_print_date($cc->date_creation, 'dayhour', 'tzuserrel')),
		'sales' => $sales,
		'paymode_fixes' => $fixes,
		'last_close' => $lastclose,
		'sellers' => $sellers,
	);
}

/**
 * CA TTC et quantites par rayon des lignes vendues.
 *
 * @param  DoliDB                          $db    Base
 * @param  array<int,array<string,mixed>>  $lines Lignes : p (produit), ttc, qty (signee : avoirs negatifs)
 * @return array<int,array{label:string,ttc:float,qty:float}>
 */
function advtpCCRayons($db, $lines)
{
	global $conf, $langs;
	$root = getDolGlobalInt('ADVANCEDTAKEPOS_Z_RAYON_ROOT');
	if ($root <= 0) {
		$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."categorie WHERE type = 0 AND entity IN (".getEntity('category').") AND label = 'Historique_Kezia' ORDER BY rowid LIMIT 1");
		if ($resql && ($o = $db->fetch_object($resql))) {
			$root = (int) $o->rowid;
		}
	}
	if ($root <= 0) {
		$root = getDolGlobalInt('TAKEPOS_ROOT_CATEGORY_ID');
	}
	if ($root <= 0 || !$lines) {
		return array();
	}
	// Arbre des categories de produits : chaque categorie rattachee a son rayon (enfant direct de la racine).
	$parent = array();
	$label = array();
	$resql = $db->query("SELECT rowid, fk_parent, label FROM ".MAIN_DB_PREFIX."categorie WHERE type = 0 AND entity IN (".getEntity('category').")");
	while ($resql && ($o = $db->fetch_object($resql))) {
		$parent[(int) $o->rowid] = (int) $o->fk_parent;
		$label[(int) $o->rowid] = (string) $o->label;
	}
	$rayonOf = function ($c) use ($parent, $root) {
		$seen = 0;
		while ($c > 0 && isset($parent[$c]) && $seen++ < 30) {
			if ($parent[$c] === $root) {
				return $c;
			}
			$c = $parent[$c];
		}
		return 0;
	};
	$pids = array();
	foreach ($lines as $l) {
		if ($l['p'] > 0) {
			$pids[$l['p']] = 1;
		}
	}
	$prodRayon = array();
	if ($pids) {
		$resql = $db->query("SELECT fk_product, fk_categorie FROM ".MAIN_DB_PREFIX."categorie_product WHERE fk_product IN (".implode(',', array_map('intval', array_keys($pids))).") ORDER BY fk_categorie");
		while ($resql && ($o = $db->fetch_object($resql))) {
			if (isset($prodRayon[(int) $o->fk_product])) {
				continue;
			}
			$r = $rayonOf((int) $o->fk_categorie);
			if ($r > 0) {
				$prodRayon[(int) $o->fk_product] = $r;
			}
		}
	}
	$out = array();
	foreach ($lines as $l) {
		$r = ($l['p'] > 0 && isset($prodRayon[$l['p']])) ? $prodRayon[$l['p']] : 0;
		if (!isset($out[$r])) {
			$lb = $r > 0 ? trim(str_replace('_', ' ', preg_replace('/^KZ_/', '', $label[$r]))) : $langs->transnoentitiesnoconv('AdvTakeposZRayonOther');
			$out[$r] = array('label' => $lb, 'ttc' => 0.0, 'qty' => 0.0);
		}
		$out[$r]['ttc'] += $l['ttc'];
		$out[$r]['qty'] += $l['qty'];
	}
	foreach ($out as $k => $v) {
		$out[$k]['ttc'] = (float) price2num($v['ttc'], 'MT');
		if ($v['ttc'] == 0 && $v['qty'] == 0) {
			unset($out[$k]);
		}
	}
	uasort($out, function ($a, $b) {
		return $b['ttc'] <=> $a['ttc'];
	});
	return array_values($out);
}


/**
 * Ventes d'un ensemble de tickets : nombre, TTC / HT / TVA (et par taux), avoirs, CA brut et remises, articles,
 * panier moyen, rayons, encaissements par mode et corrections de mode de paiement.
 *
 * @param  DoliDB $db     Base
 * @param  string $fwhere " FROM llx_facture as f WHERE ..." (tickets retenus)
 * @return array<string,mixed>
 */
function advtpSalesFor($db, $fwhere)
{
	global $langs;
	// Commande + acompte en caisse : les factures d'acompte (type 3) ne sont pas des ventes d'articles. Elles sortent du
	// nombre de tickets, du CA, de la TVA, des rayons et du panier, et sont totalisees a part (« Acomptes encaisses »). Les
	// lignes de credit d'acompte deduites sur les tickets de retrait (« Acomptes deduits ») sont remises dans le CA des articles.
	// Total facture (ce que Dolibarr a facture) = CA des articles + acomptes encaisses - acomptes deduits.
	$sales = array('count' => 0, 'ttc' => 0.0, 'ht' => 0.0, 'tva' => 0.0, 'credit_count' => 0, 'credit_ttc' => 0.0, 'vat' => array(),
		'deposits' => array('count' => 0, 'ttc' => 0.0, 'ht' => 0.0, 'tva' => 0.0, 'paid' => 0.0),
		'deducted' => array('count' => 0, 'ttc' => 0.0, 'ht' => 0.0, 'tva' => 0.0), 'invoiced' => 0.0);
	$resql = $db->query("SELECT f.type, COUNT(*) as nb, SUM(f.total_ttc) as ttc, SUM(f.total_ht) as ht, SUM(f.total_tva) as tva".$fwhere." GROUP BY f.type");
	while ($resql && ($o = $db->fetch_object($resql))) {
		if ((int) $o->type === 3) {
			$sales['deposits']['count'] += (int) $o->nb;
			$sales['deposits']['ttc'] += (float) $o->ttc;
			$sales['deposits']['ht'] += (float) $o->ht;
			$sales['deposits']['tva'] += (float) $o->tva;
			continue;
		}
		if ((int) $o->type === 2) {
			$sales['credit_count'] += (int) $o->nb;
			$sales['credit_ttc'] += (float) $o->ttc;
		} else {
			$sales['count'] += (int) $o->nb;
		}
		$sales['ttc'] += (float) $o->ttc;
		$sales['ht'] += (float) $o->ht;
		$sales['tva'] += (float) $o->tva;
	}
	// Acomptes deduits : lignes (DEPOSIT) des tickets, negatives en base, rendues positives ici.
	$resql = $db->query("SELECT COUNT(DISTINCT d.fk_facture) as nb, SUM(d.total_ttc) as ttc, SUM(d.total_ht) as ht, SUM(d.total_tva) as tva FROM ".MAIN_DB_PREFIX."facturedet as d"
		." INNER JOIN ".MAIN_DB_PREFIX."facture as f2 ON f2.rowid = d.fk_facture".advtpDepJoinSql('d')
		." WHERE d.fk_facture IN (SELECT f.rowid".$fwhere.") AND f2.type <> 3 AND dfs.type = 3");
	if ($resql && ($o = $db->fetch_object($resql)) && (int) $o->nb > 0) {
		$sales['deducted'] = array('count' => (int) $o->nb, 'ttc' => -(float) $o->ttc, 'ht' => -(float) $o->ht, 'tva' => -(float) $o->tva);
		$sales['ttc'] += $sales['deducted']['ttc'];
		$sales['ht'] += $sales['deducted']['ht'];
		$sales['tva'] += $sales['deducted']['tva'];
	}
	$resql = $db->query("SELECT d.tva_tx, SUM(d.total_ht) as ht, SUM(d.total_tva) as tva, SUM(d.total_ttc) as ttc FROM ".MAIN_DB_PREFIX."facturedet as d"
		." INNER JOIN ".MAIN_DB_PREFIX."facture as f2 ON f2.rowid = d.fk_facture".advtpDepJoinSql('d')
		." WHERE d.fk_facture IN (SELECT f.rowid".$fwhere.") AND f2.type <> 3 AND (dfs.rowid IS NULL OR dfs.type <> 3) GROUP BY d.tva_tx ORDER BY d.tva_tx");
	while ($resql && ($o = $db->fetch_object($resql))) {
		if ((float) $o->ht == 0 && (float) $o->tva == 0) {
			continue;
		}
		$sales['vat'][] = array('rate' => (float) $o->tva_tx, 'ht' => (float) $o->ht, 'tva' => (float) $o->tva, 'ttc' => (float) $o->ttc);
	}
	// CA brut hors remises, remises, articles vendus (avoirs deduits), panier moyen.
	$sales['brut'] = 0.0;
	$sales['discount'] = 0.0;
	$sales['items'] = 0.0;
	$resql = $db->query("SELECT f.type, d.qty, d.subprice, d.tva_tx, d.total_ttc, d.fk_product, d.product_type FROM ".MAIN_DB_PREFIX."facturedet as d"
		." INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = d.fk_facture".advtpDepJoinSql('d')
		." WHERE d.fk_facture IN (SELECT f.rowid".$fwhere.") AND f.type <> 3 AND (dfs.rowid IS NULL OR dfs.type <> 3)");
	$lines = array();
	while ($resql && ($o = $db->fetch_object($resql))) {
		$sg = ((int) $o->type === 2) ? -1 : 1;
		// Remise de la ligne = prix catalogue (P.U. HT x quantite, TVA comprise) moins le TTC facture, arrondie au centime.
		$disc = 0.0;
		if ((float) $o->total_ttc > 0) {
			$disc = (float) price2num((float) $o->qty * (float) $o->subprice * (1 + (float) $o->tva_tx / 100) - (float) $o->total_ttc, 'MT');
			$disc = max(0.0, $disc);
		}
		$sales['brut'] += (float) $o->total_ttc + $disc;
		$sales['discount'] += $disc;
		if ((int) $o->fk_product > 0 && (int) $o->product_type === 0) {
			$sales['items'] += $sg * abs((float) $o->qty);
		}
		$lines[] = array('p' => (int) $o->fk_product, 'ttc' => (float) $o->total_ttc, 'qty' => $sg * abs((float) $o->qty));
	}
	$sales['brut'] = (float) price2num($sales['brut'], 'MT');
	$sales['discount'] = (float) price2num($sales['discount'], 'MT');
	$sales['basket'] = $sales['count'] > 0 ? (float) price2num($sales['ttc'] / $sales['count'], 'MT') : 0.0;
	// CA et quantites par rayon : enfants de la categorie racine des rayons (ADVANCEDTAKEPOS_Z_RAYON_ROOT, sinon la
	// categorie « Historique_Kezia » des rayons Kezia, sinon la racine de TakePOS). Un article compte dans le premier
	// rayon dont il releve (categorie du rayon ou une de ses sous-categories) ; sinon dans « Autres ».
	$sales['rayons'] = advtpCCRayons($db, $lines);
	foreach (array('ttc', 'ht', 'tva', 'credit_ttc') as $k) {
		$sales[$k] = (float) price2num($sales[$k], 'MT');
	}
	foreach (array('deposits', 'deducted') as $g) {
		foreach (array('ttc', 'ht', 'tva') as $k) {
			$sales[$g][$k] = (float) price2num($sales[$g][$k], 'MT');
		}
	}
	$sales['invoiced'] = (float) price2num($sales['ttc'] + $sales['deposits']['ttc'] - $sales['deducted']['ttc'], 'MT');
	// Encaissements des tickets retenus, par mode (montant et nombre de paiements).
	$sales['pays'] = array();
	$resql = $db->query("SELECT cp.code, cp.libelle, SUM(pf.amount) as s, COUNT(*) as nb FROM ".MAIN_DB_PREFIX."paiement_facture as pf"
		." INNER JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement INNER JOIN ".MAIN_DB_PREFIX."c_paiement as cp ON cp.id = p.fk_paiement"
		." WHERE pf.fk_facture IN (SELECT f.rowid".$fwhere.") GROUP BY cp.code, cp.libelle");
	while ($resql && ($o = $db->fetch_object($resql))) {
		$lb = $langs->transnoentitiesnoconv('PaymentType'.$o->code);
		$sales['pays'][(string) $o->code] = array('label' => ($lb !== 'PaymentType'.$o->code) ? $lb : (string) $o->libelle, 'amount' => (float) price2num($o->s, 'MT'), 'nb' => (int) $o->nb);
	}
	// Part des encaissements versee sur des factures d'acompte.
	$resql = $db->query("SELECT SUM(pf.amount) as s FROM ".MAIN_DB_PREFIX."paiement_facture as pf INNER JOIN ".MAIN_DB_PREFIX."facture as f2 ON f2.rowid = pf.fk_facture"
		." WHERE pf.fk_facture IN (SELECT f.rowid".$fwhere.") AND f2.type = 3");
	if ($resql && ($o = $db->fetch_object($resql))) {
		$sales['deposits']['paid'] = (float) price2num((float) $o->s, 'MT');
	}
	// Corrections de mode de paiement faites sur ces tickets (evenements d'agenda de lib/advancedtakepos_paymode.lib.php).
	$sales['fixes'] = 0;
	$resql = $db->query("SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."actioncomm WHERE code = 'AC_ADVTP_PAYMODE' AND elementtype = 'invoice' AND fk_element IN (SELECT f.rowid".$fwhere.")");
	if ($resql && ($o = $db->fetch_object($resql))) {
		$sales['fixes'] = (int) $o->nb;
	}
	return $sales;
}

/**
 * Ventes par vendeur (module takeposvendeur : extrafield facture fk_vendeur) d'un ensemble de tickets.
 *
 * @param  DoliDB $db     Base
 * @param  string $fwhere " FROM llx_facture as f WHERE ..."
 * @return array<int,array{id:int,name:string,count:int,ttc:float,basket:float}>
 */
function advtpSellersFor($db, $fwhere)
{
	$col = $db->query("SHOW COLUMNS FROM ".MAIN_DB_PREFIX."facture_extrafields LIKE 'fk_vendeur'");
	if (!$col || !$db->num_rows($col)) {
		return array();
	}
	$out = array();
	// Factures d'acompte hors tickets et hors CA ; acomptes deduits remis dans le CA des articles (voir advtpSalesFor).
	$resql = $db->query("SELECT ef.fk_vendeur as v, u.firstname, u.lastname, u.login, SUM(CASE WHEN f2.type IN (2, 3) THEN 0 ELSE 1 END) as nb, SUM(".advtpArticlesTtcSql('f2').") as ttc"
		." FROM ".MAIN_DB_PREFIX."facture as f2 INNER JOIN ".MAIN_DB_PREFIX."facture_extrafields as ef ON ef.fk_object = f2.rowid"
		." LEFT JOIN ".MAIN_DB_PREFIX."user as u ON u.rowid = ef.fk_vendeur WHERE f2.rowid IN (SELECT f.rowid".$fwhere.") AND ef.fk_vendeur > 0"
		." GROUP BY ef.fk_vendeur, u.firstname, u.lastname, u.login ORDER BY ttc DESC");
	while ($resql && ($o = $db->fetch_object($resql))) {
		$name = trim($o->firstname.' '.$o->lastname);
		$out[] = array('id' => (int) $o->v, 'name' => $name !== '' ? $name : (string) $o->login, 'count' => (int) $o->nb, 'ttc' => (float) price2num($o->ttc, 'MT'),
			'basket' => (int) $o->nb > 0 ? (float) price2num($o->ttc / $o->nb, 'MT') : 0.0);
	}
	return $out;
}

/**
 * Jointures qui retrouvent, pour une ligne de facture, la facture source de son credit (lignes « (DEPOSIT) » /
 * « (CREDIT_NOTE) »). Alias : dre (credit), dfs (facture source) ; dfs.type = 3 : ligne qui deduit un acompte.
 *
 * @param  string $d Alias de la ligne de facture
 * @return string    SQL
 */
function advtpDepJoinSql($d)
{
	return " LEFT JOIN ".MAIN_DB_PREFIX."societe_remise_except as dre ON dre.rowid = ".$d.".fk_remise_except"
		." LEFT JOIN ".MAIN_DB_PREFIX."facture as dfs ON dfs.rowid = dre.fk_facture_source";
}

/**
 * CA TTC des articles d'une facture, en SQL : 0 pour une facture d'acompte, total sans les lignes d'acompte deduit sinon.
 *
 * @param  string $f Alias de la facture
 * @return string    SQL
 */
function advtpArticlesTtcSql($f)
{
	return "CASE WHEN ".$f.".type = 3 THEN 0 ELSE ".$f.".total_ttc - IFNULL((SELECT SUM(dd.total_ttc) FROM ".MAIN_DB_PREFIX."facturedet as dd"
		." INNER JOIN ".MAIN_DB_PREFIX."societe_remise_except as ddre ON ddre.rowid = dd.fk_remise_except"
		." INNER JOIN ".MAIN_DB_PREFIX."facture as ddfs ON ddfs.rowid = ddre.fk_facture_source"
		." WHERE dd.fk_facture = ".$f.".rowid AND ddfs.type = 3), 0) END";
}
