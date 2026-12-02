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
 * \file    lib/advancedtakepos_paymode.lib.php
 * \ingroup advancedtakepos
 * \brief   Correction du mode de paiement d'un ticket TakePOS (ADVANCEDTAKEPOS_PAYMODE_FIX, actif par defaut).
 *
 * Un paiement saisi dans le mauvais mode (carte au lieu d'especes...) est annule et refait dans le bon mode en un seul
 * geste, dans une transaction : la facture repasse impayee (BILL_UNPAYED), le paiement et sa ligne de banque sont
 * supprimes (PAYMENT_CUSTOMER_DELETE), un paiement du meme montant et de la meme date est cree dans le bon mode sur le
 * compte de la caisse pour ce mode (PAYMENT_CUSTOMER_CREATE), puis la facture repasse payee (BILL_PAYED). Le journal
 * inalterable (module blockedlog) enregistre ces quatre evenements ; un evenement d'agenda sur le ticket dit qui a
 * corrige quoi.
 *
 * Conditions (decision du 28/11) : tous les caissiers (droits de caisse et de facturation), ticket de la caisse du jour,
 * avant la cloture de cette caisse ; paiement d'un seul ticket, non rapproche en banque, dans un mode de caisse.
 */

/**
 * Compte bancaire de la caisse pour un mode de paiement (meme regle que takepos/invoice.php).
 *
 * @param  string $code Code du mode (LIQ, CB, CHQ...)
 * @param  int    $term Caisse
 * @return int          Compte, 0 si aucun
 */
function advtpPayModeAccount($code, $term)
{
	if ($code === 'LIQ') {
		return getDolGlobalInt('CASHDESK_ID_BANKACCOUNT_CASH'.((int) $term));
	}
	if ($code === 'CHQ') {
		return getDolGlobalInt('CASHDESK_ID_BANKACCOUNT_CHEQUE'.((int) $term));
	}
	return getDolGlobalInt('CASHDESK_ID_BANKACCOUNT_'.$code.((int) $term));
}

/**
 * Modes de paiement de la caisse : modes actifs qui ont un compte bancaire regle pour cette caisse.
 *
 * @param  DoliDB $db   Base
 * @param  int    $term Caisse
 * @return array<string,array{id:int,code:string,label:string,account:int}>
 */
function advtpPayModes($db, $term)
{
	global $langs;
	$langs->load('bills');
	$out = array();
	// Le mode « bon d'achat » du module GiftVoucher est exclu dans les deux sens : l'utilisation du bon est suivie par ce
	// module a partir de son paiement.
	$gvmode = isModEnabled('giftvoucher') ? getDolGlobalInt('GIFTVOUCHER_PAYMENT_MODE_ID') : 0;
	$sql = "SELECT id, code, libelle FROM ".MAIN_DB_PREFIX."c_paiement WHERE entity IN (".getEntity('c_paiement').") AND active = 1 ORDER BY id";
	$resql = $db->query($sql);
	while ($resql && ($o = $db->fetch_object($resql))) {
		$code = (string) $o->code;
		$acc = advtpPayModeAccount($code, $term);
		if ($acc <= 0 || isset($out[$code]) || ($gvmode > 0 && (int) $o->id === $gvmode)) {
			continue;
		}
		$label = $langs->transnoentitiesnoconv('PaymentType'.$code);
		$out[$code] = array('id' => (int) $o->id, 'code' => $code, 'label' => ($label !== 'PaymentType'.$code) ? $label : (string) $o->libelle, 'account' => $acc);
	}
	// Especes, carte et cheque en tete (les modes du quotidien), puis les autres par libelle.
	$rank = array('LIQ' => 0, 'CB' => 1, 'CHQ' => 2);
	uasort($out, function ($a, $b) use ($rank) {
		$ra = isset($rank[$a['code']]) ? $rank[$a['code']] : 9;
		$rb = isset($rank[$b['code']]) ? $rank[$b['code']] : 9;
		return $ra !== $rb ? $ra - $rb : strcmp($a['label'], $b['label']);
	});
	return $out;
}

/**
 * Ouverture cloturee pour cette caisse ce jour-la ? (meme critere que takepos/invoice.php)
 *
 * @param  DoliDB $db   Base
 * @param  int    $term Caisse
 * @param  int    $date Date (timestamp)
 * @return bool
 */
function advtpPayDayClosed($db, $term, $date)
{
	$d = dol_getdate($date);
	$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."pos_cash_fence WHERE posnumber = '".$db->escape((string) ((int) $term))."'";
	$sql .= " AND year_close = ".((int) $d['year'])." AND ((month_close IS NULL AND day_close IS NULL) OR (month_close = ".((int) $d['mon'])." AND day_close IS NULL)";
	$sql .= " OR (month_close = ".((int) $d['mon'])." AND day_close = ".((int) $d['mday'])."))";
	$sql .= " AND status = 1";
	$resql = $db->query($sql);
	$o = $resql ? $db->fetch_object($resql) : null;
	return !$o || (int) $o->nb > 0;
}

/**
 * Paiements d'un ticket et possibilite de les corriger.
 *
 * @param  DoliDB $db    Base
 * @param  int    $facid Ticket (facture)
 * @return array<string,mixed>  ok, ref, term, payments[], modes[], error
 */
function advtpPayList($db, $facid)
{
	global $langs, $conf;
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	$langs->loadLangs(array('main', 'bills', 'advancedtakepos@advancedtakepos'));
	$inv = new Facture($db);
	if ($facid <= 0 || $inv->fetch($facid) <= 0) {
		return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPmNotFound'));
	}
	if ($inv->module_source !== 'takepos' || (int) $inv->pos_source <= 0) {
		return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPmNotPos'));
	}
	$term = (int) $inv->pos_source;
	$modes = advtpPayModes($db, $term);
	$out = array('ok' => true, 'id' => (int) $inv->id, 'ref' => (string) $inv->ref, 'term' => $term, 'total' => (float) $inv->total_ttc, 'payments' => array(), 'modes' => array_values($modes));
	if ((int) $inv->type !== Facture::TYPE_STANDARD) {
		$out['why'] = $langs->transnoentitiesnoconv('AdvTakeposPmOnlyStandard');
	}
	$sql = "SELECT p.rowid, p.ref, p.datep, p.fk_bank, pf.amount, cp.code, cp.libelle, b.rappro,";
	$sql .= " (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."paiement_facture as pf2 WHERE pf2.fk_paiement = p.rowid) as nbinv";
	$sql .= " FROM ".MAIN_DB_PREFIX."paiement_facture as pf";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement";
	$sql .= " INNER JOIN ".MAIN_DB_PREFIX."c_paiement as cp ON cp.id = p.fk_paiement";
	$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."bank as b ON b.rowid = p.fk_bank";
	$sql .= " WHERE pf.fk_facture = ".((int) $inv->id)." AND p.entity = ".((int) $conf->entity)." ORDER BY p.datep, p.rowid";
	$resql = $db->query($sql);
	while ($resql && ($o = $db->fetch_object($resql))) {
		$date = $db->jdate($o->datep);
		$why = '';
		if (!empty($out['why'])) {
			$why = $out['why'];
		} elseif ((int) $o->nbinv > 1) {
			$why = $langs->transnoentitiesnoconv('AdvTakeposPmShared');
		} elseif (!empty($o->rappro)) {
			$why = $langs->transnoentitiesnoconv('AdvTakeposPmReconciled');
		} elseif (!isset($modes[(string) $o->code])) {
			$why = $langs->transnoentitiesnoconv('AdvTakeposPmModeNotPos');
		} elseif (dol_print_date($date, '%Y%m%d', 'tzuserrel') !== dol_print_date(dol_now(), '%Y%m%d', 'tzuserrel')) {
			$why = $langs->transnoentitiesnoconv('AdvTakeposPmOtherDay');
		} elseif (advtpPayDayClosed($db, $term, $date)) {
			$why = $langs->transnoentitiesnoconv('AdvTakeposPmDayClosed');
		}
		$label = $langs->transnoentitiesnoconv('PaymentType'.$o->code);
		$out['payments'][] = array('id' => (int) $o->rowid, 'ref' => (string) $o->ref, 'code' => (string) $o->code,
			'label' => ($label !== 'PaymentType'.$o->code) ? $label : (string) $o->libelle, 'amount' => (float) $o->amount,
			'time' => dol_print_date($date, '%H:%M', 'tzuserrel'), 'can' => $why === '' ? 1 : 0, 'why' => $why);
	}
	return $out;
}

/**
 * Corrige le mode d'un paiement de ticket : annulation et nouveau paiement dans le bon mode, en une transaction.
 *
 * @param  DoliDB $db    Base
 * @param  User   $user  Caissier
 * @param  int    $facid Ticket
 * @param  int    $pid   Paiement a corriger
 * @param  string $code  Nouveau mode (code)
 * @return array<string,mixed>  ok, msg | error
 */
function advtpPayChange($db, $user, $facid, $pid, $code)
{
	global $langs, $conf;
	require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
	require_once DOL_DOCUMENT_ROOT.'/compta/paiement/class/paiement.class.php';
	require_once DOL_DOCUMENT_ROOT.'/comm/action/class/actioncomm.class.php';
	$langs->loadLangs(array('main', 'bills', 'advancedtakepos@advancedtakepos'));

	$list = advtpPayList($db, $facid);
	if (empty($list['ok'])) {
		return $list;
	}
	$cur = null;
	foreach ($list['payments'] as $p) {
		if ((int) $p['id'] === (int) $pid) {
			$cur = $p;
		}
	}
	if (!$cur) {
		return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPmNotFound'));
	}
	if (empty($cur['can'])) {
		return array('ok' => false, 'error' => $cur['why']);
	}
	$modes = array();
	foreach ($list['modes'] as $m) {
		$modes[$m['code']] = $m;
	}
	if (!isset($modes[$code]) || $code === $cur['code']) {
		return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPmBadMode'));
	}
	$new = $modes[$code];

	$inv = new Facture($db);
	$inv->fetch($facid);
	$old = new Paiement($db);
	if ($old->fetch($pid) <= 0) {
		return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPmNotFound'));
	}
	$datep = $old->date;
	$oldref = (string) $old->ref;
	$oldbank = (int) $old->bank_line;
	$newbank = 0;

	$db->begin();
	$err = '';
	$wasPaid = ((int) $inv->status === Facture::STATUS_CLOSED);
	if ($wasPaid && $inv->setUnpaid($user) < 0) {
		$err = $inv->error ? $inv->error : 'setUnpaid';
	}
	if (!$err && $old->delete($user) < 0) {
		$err = $old->error ? $langs->transnoentitiesnoconv($old->error) : 'delete';
	}
	$pay = null;
	if (!$err) {
		$pay = new Paiement($db);
		$pay->datepaye = $datep;
		$pay->fk_account = $new['account'];
		$pay->amounts = array((int) $inv->id => (float) $cur['amount']);
		$pay->paiementid = $new['id'];
		$pay->paiementcode = $new['code'];
		$pay->num_payment = '';
		$pay->note_private = $langs->transnoentitiesnoconv('AdvTakeposPmNote', $cur['label'], $new['label'], $oldref);
		if ($pay->create($user) < 0) {
			$err = $pay->error ? $pay->error : 'create';
		} else {
			$newbank = $pay->addPaymentToBank($user, 'payment', '(CustomerInvoicePayment)', $new['account'], '', '');
			if ($newbank < 0) {
				$err = $pay->error ? $pay->error : 'bank';
			}
		}
	}
	if (!$err) {
		$inv->fetch($facid);
		if ($wasPaid && price2num($inv->getRemainToPay(), 'MT') == 0 && $inv->setPaid($user) < 0) {
			$err = $inv->error ? $inv->error : 'setPaid';
		}
		// Ticket regle en un seul paiement : son mode de reglement suit la correction (comme le fait la caisse).
		if (!$err && count($list['payments']) === 1) {
			$inv->setPaymentMethods($new['id']);
		}
	}
	if (!$err) {
		$ac = new ActionComm($db);
		$ac->type_code = 'AC_OTH_AUTO';
		$ac->code = 'AC_ADVTP_PAYMODE';
		$ac->label = $langs->transnoentitiesnoconv('AdvTakeposPmEvent', $inv->ref, $cur['label'], $new['label'], price($cur['amount'], 0, $langs, 1, -1, -1, $conf->currency));
		// Le numero du paiement annule est libere : le nouveau paiement peut reprendre le meme ; les ecritures bancaires
		// (supprimee, creee) distinguent les deux.
		$ac->note_private = $langs->transnoentitiesnoconv('AdvTakeposPmEventOld', $oldref, $cur['label'], $oldbank)."\n"
			.$langs->transnoentitiesnoconv('AdvTakeposPmEventNew', (string) $pay->ref, $new['label'], $newbank, $user->getFullName($langs));
		$ac->datep = dol_now();
		$ac->datef = $ac->datep;
		$ac->percentage = -1;
		$ac->userownerid = $user->id;
		$ac->socid = $inv->socid;
		$ac->fk_element = $inv->id;
		$ac->elementtype = 'invoice';
		if ($ac->create($user) < 0) {
			$err = $ac->error ? $ac->error : 'event';
		}
	}
	if ($err) {
		$db->rollback();
		dol_syslog('advancedtakepos paymode: '.$err, LOG_ERR);
		return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPmFailed', $err));
	}
	$db->commit();
	return array('ok' => true, 'msg' => $langs->transnoentitiesnoconv('AdvTakeposPmDone', $inv->ref, $cur['label'], $new['label']), 'payment' => (int) $pay->id);
}
