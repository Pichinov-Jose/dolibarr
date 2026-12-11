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
 * \file    core/triggers/interface_50_modAdvancedTakepos_AdvancedTakeposTriggers.class.php
 * \ingroup advancedtakepos
 * \brief   Reglement par bon d'achat en caisse : rattache le bon scanne au reglement TakePOS.
 *          Commande + acompte en caisse : acompte regle converti en credit du client (BILL_PAYED), brouillons
 *          supprimes avec leur ticket (BILL_DELETE) ; voir lib/advancedtakepos_orderdeposit.lib.php.
 *          Retrait commande : colis charges sur le ticket remis a sa validation (BILL_VALIDATE) ; voir
 *          lib/advancedtakepos_pickup.lib.php.
 *
 * La fenetre Reglement de TakePOS n'a pas de champ numero : le bon scanne (ajax/giftvoucher.php, action arm)
 * est garde en session pour la vente, puis ce trigger le pose dans le numero du reglement. Le trigger du module
 * GiftVoucher (priorite 99, donc apres celui-ci) consomme alors le bon et le lie au reglement, comme pour une
 * facture classique. Le reliquat d'un bon superieur au reglement devient un nouveau bon, dans la meme transaction.
 */

require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

/**
 * Class of triggers for module AdvancedTakepos
 */
class InterfaceAdvancedTakeposTriggers extends DolibarrTriggers
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		parent::__construct($db);
		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = 'other';
		$this->description = 'AdvancedTakepos : reglement par bon d achat en caisse';
		$this->version = '1.0.0';
		$this->picto = 'technic';
	}

	/**
	 * @param string       $action Event code
	 * @param CommonObject $object Object
	 * @param User         $user   User
	 * @param Translate    $langs  Langs
	 * @param Conf         $conf   Conf
	 * @return int                 <0 KO (bloque le reglement), 0 ignore, >0 OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		// Commande + acompte en caisse : l'acompte regle en caisse devient un credit du client (le reglement de caisse
		// n'appelle pas Paiement::create avec closepaidinvoices) ; un ticket brouillon supprime emporte la commande et
		// l'acompte encore brouillons qu'il portait.
		// Retrait commande en caisse : a la validation du ticket, les colis charges dessus sont valides sans mouvement de
		// stock (le ticket a sorti le stock) et clos ; la commande entierement remise est close et classee facturee.
		// Retour en caisse (ADVANCEDTAKEPOS_RETURNS) : une fois l'avoir entre en stock (mouvement d'origine facture), les
		// quantites rendues defectueuses passent a l'entrepot des defectueux (lib/advancedtakepos_returns.lib.php, onStockIn).
		if ($action === 'STOCK_MOVEMENT' && isModEnabled('advancedtakepos') && getDolGlobalInt('ADVANCEDTAKEPOS_RETURNS') == 1
			&& is_object($object) && (string) $object->origin_type === 'facture' && (float) $object->qty > 0) {
			dol_include_once('/advancedtakepos/lib/advancedtakepos_returns.lib.php');
			if (AdvtpReturns::onStockIn($this->db, $user, $object) < 0) {
				$this->errors[] = $langs->transnoentitiesnoconv('AdvTakeposRtErrStock');
				return -1;
			}
			return 0;
		}
		if ($action === 'BILL_VALIDATE' && isModEnabled('advancedtakepos') && $object instanceof Facture && (string) $object->module_source === 'takepos'
			&& getDolGlobalInt('ADVANCEDTAKEPOS_ORDER_DEPOSIT') == 1 && isModEnabled('expedition')) {
			dol_include_once('/advancedtakepos/lib/advancedtakepos_pickup.lib.php');
			if (AdvtpPickup::onTicketValidated($this->db, $user, $object) < 0) {
				$this->errors[] = $langs->transnoentitiesnoconv('AdvTakeposPuErrHandOver');
				return -1;
			}
			return 0;
		}
		// Vente d'echange supprimee avant l'encaissement : l'avoir brouillon qu'elle attendait est supprime aussi.
		if ($action === 'BILL_DELETE' && isModEnabled('advancedtakepos') && $object instanceof Facture && (string) $object->module_source === 'takepos'
			&& (int) $object->type == Facture::TYPE_STANDARD && getDolGlobalInt('ADVANCEDTAKEPOS_RETURNS') == 1) {
			dol_include_once('/advancedtakepos/lib/advancedtakepos_returns.lib.php');
			if (AdvtpReturns::onSaleDelete($this->db, $user, $object) < 0) {
				$this->errors[] = $langs->transnoentitiesnoconv('AdvTakeposRtErrExchange');
				return -1;
			}
		}
		if (($action === 'BILL_PAYED' || $action === 'BILL_DELETE') && isModEnabled('advancedtakepos') && $object instanceof Facture
			&& (string) $object->module_source === 'takepos') {
			dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');
			if ($action === 'BILL_PAYED') {
				return AdvtpOrderDeposit::convertToCredit($this->db, $user, $object) < 0 ? -1 : 0;
			}
			return AdvtpOrderDeposit::cleanupDrafts($this->db, $user, $object) >= 0 ? 0 : -1;
		}
		if ($action !== 'PAYMENT_CUSTOMER_CREATE' || !isModEnabled('advancedtakepos') || !isModEnabled('giftvoucher')
			|| getDolGlobalInt('ADVANCEDTAKEPOS_GIFTVOUCHER') != 1) {
			return 0;
		}
		// Bon de retour : remboursement d'un avoir de caisse par le mode Bon d'achat (ajax/giftvoucher.php, action retarm).
		if (!empty($_SESSION['advtp_gvret']) && is_array($_SESSION['advtp_gvret'])) {
			$r = $this->returnVoucher($object, $user, $langs);
			if ($r !== 0) {
				return $r;
			}
		}
		if (empty($_SESSION['advtp_gv']) || !is_array($_SESSION['advtp_gv'])) {
			return 0;
		}
		$modeid = getDolGlobalInt('GIFTVOUCHER_PAYMENT_MODE_ID');
		$paymode = !empty($object->paiementid) ? (int) $object->paiementid : (int) $object->fk_paiement;
		if ($modeid <= 0 || $paymode != $modeid) {
			return 0;
		}
		// Code deja saisi (reglement depuis la fiche facture) : le trigger GiftVoucher s'en charge seul.
		if (trim((string) $object->num_payment) !== '' || empty($object->amounts) || !is_array($object->amounts) || count($object->amounts) != 1) {
			return 0;
		}
		$facid = (int) key($object->amounts);
		$armed = isset($_SESSION['advtp_gv'][$facid]) ? $_SESSION['advtp_gv'][$facid] : null;
		if (empty($armed['code']) || (dol_now() - (int) $armed['time']) > 600) {
			return 0;
		}
		// Un scan ne sert qu'a un reglement.
		unset($_SESSION['advtp_gv'][$facid]);

		dol_include_once('/giftvoucher/class/giftvoucher.class.php');
		$langs->load('giftvoucher@giftvoucher');
		$langs->load('advancedtakepos@advancedtakepos');
		$voucher = new GiftVoucher($this->db);
		if ($voucher->fetch(0, $armed['code']) <= 0) {
			$this->errors[] = $langs->trans('GiftVoucherNotFound', $armed['code']);
			return -1;
		}
		// Etat revu au moment du reglement (le bon a pu servir sur une autre caisse depuis le scan).
		if ($voucher->status == GiftVoucher::STATUS_USED || $voucher->status == GiftVoucher::STATUS_CANCELED) {
			$this->errors[] = $langs->trans($voucher->status == GiftVoucher::STATUS_USED ? 'GiftVoucherAlreadyUsed' : 'GiftVoucherCanceled').' ('.$voucher->ref.')';
			return -1;
		}
		if (empty($armed['force']) && !$voucher->isRedeemable()) {
			$this->errors[] = $langs->trans('GiftVoucherExpired').' ('.$voucher->ref.')';
			return -1;
		}
		// GiftVoucher 1.2.0 : solde du bon (getRemaining) ; avec GIFTVOUCHER_PARTIAL_USE, le solde reste sur le meme bon
		// (pas de bon de reliquat) ; holder_ok = accord du vendeur pour un bon nominatif d'un autre client (fenetre du bon).
		$v12 = method_exists($voucher, 'getRemaining') && method_exists($voucher, 'isOtherHolder');
		$partial = ($v12 && getDolGlobalInt('GIFTVOUCHER_PARTIAL_USE') == 1);
		$balance = $v12 ? (float) $voucher->getRemaining() : (float) $voucher->amount;
		$holderok = !empty($armed['holder_ok']);
		$applied = (float) price2num(array_sum($object->amounts), 'MT');
		if ($applied > $balance + 0.005) {
			$this->errors[] = $langs->trans('AdvTakeposGvAmountTooHigh', $voucher->ref);
			return -1;
		}

		if (!empty($armed['force']) && !$voucher->isRedeemable()) {
			// Bon expire accepte en geste commercial (option et confirmation en caisse) : le trigger GiftVoucher le
			// refuserait, on le consomme ici et on laisse le numero vide sur l'objet pour qu'il ne repasse pas dessus.
			if ($v12) {
				$resf = $this->db->query("SELECT fk_soc FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".((int) $facid));
				$objf = $resf ? $this->db->fetch_object($resf) : null;
				$res = $voucher->redeem($user, $facid, 1, (int) $object->id, $applied, array('socid' => $objf ? (int) $objf->fk_soc : 0, 'holder_override' => $holderok));
			} else {
				$res = $voucher->redeem($user, $facid, 1);
			}
			if ($res <= 0) {
				$this->errors[] = ($res == -6 ? $voucher->error : $langs->trans($voucher->error)).' ('.$voucher->ref.')';
				return -1;
			}
			if (!$v12) {
				$this->db->query("UPDATE ".MAIN_DB_PREFIX."giftvoucher SET fk_paiement = ".((int) $object->id)." WHERE rowid = ".((int) $voucher->id));
			}
		} else {
			// « CODE! » : le trigger GiftVoucher (99, apres celui-ci) le lit comme l'accord du vendeur et retire le « ! ».
			$object->num_payment = $voucher->ref.(($v12 && $holderok) ? '!' : '');
		}
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."paiement SET num_paiement = '".$this->db->escape($voucher->ref)."' WHERE rowid = ".((int) $object->id));

		if ($partial) {
			// Le solde reste sur le meme bon : annonce au reaffichage de la caisse (completeTakePosInvoiceHeader).
			$left = (float) price2num($balance - $applied, 'MT');
			if ($left > 0.004) {
				if (!isset($_SESSION['advtp_gv_left']) || !is_array($_SESSION['advtp_gv_left'])) {
					$_SESSION['advtp_gv_left'] = array();
				}
				// Id du reglement : l'annonce n'est faite que s'il existe encore (le trigger GiftVoucher peut refuser apres nous).
				$_SESSION['advtp_gv_left'][] = array('id' => (int) $voucher->id, 'ref' => $voucher->ref, 'left' => $left, 'pid' => (int) $object->id);
			}
			dol_syslog('advancedtakepos: voucher '.$voucher->ref.' used for '.$applied.' on invoice '.$facid.', balance left '.$left, LOG_NOTICE);
			return 1;
		}

		// Reliquat : nouveau bon du meme type et de la meme fin de validite, imprime apres le reglement.
		$rest = (float) price2num($balance - $applied, 'MT');
		if ($rest > 0.004) {
			$new = new GiftVoucher($this->db);
			$new->amount = $rest;
			$new->type_voucher = $voucher->type_voucher;
			$new->date_emission = dol_now();
			$new->date_validite = $voucher->date_validite;
			$new->fk_soc = $voucher->fk_soc;
			$new->note_public = $langs->transnoentitiesnoconv('AdvTakeposGvRestNote', $voucher->ref, price($applied), price($balance));
			if ($new->create($user) <= 0) {
				$this->errors[] = $new->error;
				return -1;
			}
			if (!isset($_SESSION['advtp_gv_print']) || !is_array($_SESSION['advtp_gv_print'])) {
				$_SESSION['advtp_gv_print'] = array();
			}
			$_SESSION['advtp_gv_print'][] = (int) $new->id;
			dol_syslog('advancedtakepos: voucher '.$voucher->ref.' used for '.$applied.' on invoice '.$facid.', rest '.$rest.' as voucher '.$new->ref, LOG_NOTICE);
		} else {
			dol_syslog('advancedtakepos: voucher '.$voucher->ref.' used for '.$applied.' on invoice '.$facid, LOG_NOTICE);
		}
		return 1;
	}
	/**
	 * Bon de retour : l'avoir de caisse arme (session advtp_gvret) rembourse par le mode Bon d'achat donne un bon
	 * de type « avoir » du montant rembourse, rattache a l'avoir (fk_facture_emission) et imprime au reaffichage de la
	 * caisse. Son numero est note sur le reglement directement en base : le reglement ne porte pas de numero, et le
	 * trigger du module GiftVoucher (qui consomme le bon dont le numero est sur le reglement) n'y touche donc pas.
	 *
	 * @param  CommonObject $object Reglement
	 * @param  User         $user   Utilisateur
	 * @param  Translate    $langs  Langues
	 * @return int                  0 pas concerne, 1 bon cree, -1 erreur (bloque le reglement)
	 */
	private function returnVoucher($object, User $user, Translate $langs)
	{
		$modeid = getDolGlobalInt('GIFTVOUCHER_PAYMENT_MODE_ID');
		$paymode = !empty($object->paiementid) ? (int) $object->paiementid : (int) $object->fk_paiement;
		if ($modeid <= 0 || $paymode != $modeid || empty($object->amounts) || !is_array($object->amounts) || count($object->amounts) != 1) {
			return 0;
		}
		$facid = (int) key($object->amounts);
		$armed = isset($_SESSION['advtp_gvret'][$facid]) ? $_SESSION['advtp_gvret'][$facid] : null;
		if (empty($armed) || (dol_now() - (int) $armed['time']) > 600) {
			return 0;
		}
		unset($_SESSION['advtp_gvret'][$facid]);
		require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
		dol_include_once('/giftvoucher/class/giftvoucher.class.php');
		$langs->load('advancedtakepos@advancedtakepos');
		$cn = new Facture($this->db);
		if ($cn->fetch($facid) <= 0 || (int) $cn->type !== Facture::TYPE_CREDIT_NOTE) {
			return 0;
		}
		$amount = (float) price2num(abs(array_sum($object->amounts)), 'MT');
		if ($amount <= 0) {
			return 0;
		}
		$gv = new GiftVoucher($this->db);
		$gv->amount = $amount;
		$gv->type_voucher = GiftVoucher::TYPE_CREDIT;
		$gv->date_emission = dol_now();
		$gv->fk_soc = $cn->socid;
		$gv->fk_facture_emission = $cn->id;
		$gv->note_public = $langs->transnoentitiesnoconv('AdvTakeposGvRetNote', $cn->ref);
		if ($gv->create($user) <= 0) {
			$this->errors[] = $gv->error;
			return -1;
		}
		$this->db->query("UPDATE ".MAIN_DB_PREFIX."paiement SET num_paiement = '".$this->db->escape($gv->ref)."' WHERE rowid = ".((int) $object->id));
		if (!isset($_SESSION['advtp_gv_print']) || !is_array($_SESSION['advtp_gv_print'])) {
			$_SESSION['advtp_gv_print'] = array();
		}
		$_SESSION['advtp_gv_print'][] = (int) $gv->id;
		dol_syslog('advancedtakepos: return voucher '.$gv->ref.' of '.$amount.' for credit note '.$cn->ref, LOG_NOTICE);
		return 1;
	}
}
