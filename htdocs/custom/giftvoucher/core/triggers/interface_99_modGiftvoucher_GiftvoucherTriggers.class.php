<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 * GPL v3+ — see modGiftvoucher.class.php
 */

/**
 * \file    core/triggers/interface_99_modGiftvoucher_GiftvoucherTriggers.class.php
 * \ingroup giftvoucher
 * \brief   Consommation automatique d'un bon quand un règlement « bon d'achat » porte
 *          son code dans le champ Numéro (num_paiement) — facture classique.
 *          Bloque le règlement si le bon est inconnu, déjà consommé, annulé ou expiré.
 *          (En caisse TakePOS, pas de champ numéro : le contrôle passe par la page Scanner.)
 *          Suppression d'un règlement (1.3.0) : le montant qu'il avait retiré revient sur le bon.
 */
require_once DOL_DOCUMENT_ROOT.'/core/triggers/dolibarrtriggers.class.php';

class InterfaceGiftvoucherTriggers extends DolibarrTriggers
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		parent::__construct($db);
		$this->name = preg_replace('/^Interface/i', '', get_class($this));
		$this->family = 'giftvoucher';
		$this->description = 'Redeem gift vouchers referenced in customer payments';
		$this->version = '1.3.0';
		$this->picto = 'fa-gift';
	}

	/**
	 * @param string $action Event code
	 * @param CommonObject $object Object
	 * @param User $user User
	 * @param Translate $langs Langs
	 * @param Conf $conf Conf
	 * @return int <0 KO (bloque l'action), 0 ignoré, >0 OK
	 */
	public function runTrigger($action, $object, User $user, Translate $langs, Conf $conf)
	{
		if (!isModEnabled('giftvoucher')) {
			return 0;
		}
		if ($action === 'BILL_VALIDATE') {
			return $this->autoCreateVouchersFromInvoice($object, $user, $langs);
		}
		if ($action === 'PAYMENT_CUSTOMER_DELETE') {
			return $this->restoreVouchersOfDeletedPayment($object, $user, $langs);
		}
		if ($action !== 'PAYMENT_CUSTOMER_CREATE') {
			return 0;
		}
		$modeid = getDolGlobalInt('GIFTVOUCHER_PAYMENT_MODE_ID', 109);
		$paymode = 0;
		if (!empty($object->paiementid)) {
			$paymode = (int) $object->paiementid;
		} elseif (!empty($object->fk_paiement)) {
			$paymode = (int) $object->fk_paiement;
		}
		if ($paymode != $modeid) {
			return 0;
		}
		$num = trim((string) ($object->num_payment ?? $object->num_paiement ?? ''));
		if ($num === '') {
			return 0; // pas de code fourni (flux TakePOS) : contrôle via la page Scanner
		}
		// « CODE! » : le vendeur accepte un bon nominatif présenté pour un autre client que son titulaire
		$override = false;
		if (substr($num, -1) === '!') {
			$override = true;
			$num = rtrim(substr($num, 0, -1));
		}

		dol_include_once('/giftvoucher/class/giftvoucher.class.php');
		$langs->load('giftvoucher@giftvoucher');
		$voucher = new GiftVoucher($this->db);
		$found = $voucher->fetch(0, $num);
		if ($found <= 0) {
			$this->errors[] = $langs->trans('GiftVoucherNotFound', $num);
			return -1;
		}
		$fk_facture = 0;
		$amount = null;
		if (!empty($object->amounts) && is_array($object->amounts)) {
			$keys = array_keys($object->amounts);
			if (count($keys) == 1) {
				$fk_facture = (int) $keys[0];
			}
			$amount = abs((float) price2num(array_sum($object->amounts), 'MT'));
		}
		$options = array('holder_override' => $override);
		if ($fk_facture > 0) {
			$resf = $this->db->query("SELECT fk_soc FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".$fk_facture);
			$objf = $resf ? $this->db->fetch_object($resf) : null;
			if ($objf) {
				$options['socid'] = (int) $objf->fk_soc;
			}
		}
		// Le règlement créé est lié au bon dans la même mise à jour que l'utilisation ; avec l'utilisation partielle,
		// seul le montant réglé est retiré du solde.
		$result = $voucher->redeem($user, $fk_facture, 0, !empty($object->id) ? (int) $object->id : 0, $amount, $options);
		if ($result <= 0) {
			if ($result == -6) {
				$this->errors[] = $langs->transnoentitiesnoconv('GiftVoucherOtherHolderInvoice', $voucher->getThirdpartyName(),
					!empty($options['socid']) ? $voucher->getThirdpartyName($options['socid']) : '?', $voucher->ref);
			} else {
				$this->errors[] = $langs->trans($voucher->error).' ('.$voucher->ref.')';
			}
			return -1;
		}
		// Le numéro du règlement garde le code du bon seul, sans le « ! » de la dérogation
		if ($override && !empty($object->id)) {
			$this->db->query("UPDATE ".MAIN_DB_PREFIX."paiement SET num_paiement = '".$this->db->escape($voucher->ref)."' WHERE rowid = ".((int) $object->id));
			$object->num_payment = $voucher->ref;
		}
		return 1;
	}

	/**
	 * Suppression d'un règlement client (Paiement::delete, par exemple « Annuler le dernier règlement » en caisse) :
	 * chaque bon que ce règlement avait utilisé récupère le montant retiré. Appelé dans la transaction de la
	 * suppression : un échec l'annule, pour que le client ne perde jamais la valeur du bon.
	 *
	 * @param CommonObject $payment Règlement en cours de suppression
	 * @param User $user User
	 * @param Translate $langs Langs
	 * @return int <0 KO (suppression annulée), 0 aucun bon, >0 OK
	 */
	private function restoreVouchersOfDeletedPayment($payment, User $user, Translate $langs)
	{
		if (empty($payment->id)) {
			return 0;
		}
		$sql = "SELECT DISTINCT fk_giftvoucher FROM ".MAIN_DB_PREFIX."giftvoucher_use WHERE fk_paiement = ".((int) $payment->id)." AND amount > 0";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->errors[] = $this->db->lasterror();
			return -1;
		}
		$ids = array();
		while ($obj = $this->db->fetch_object($resql)) {
			$ids[] = (int) $obj->fk_giftvoucher;
		}
		if (!count($ids)) {
			return 0;
		}
		dol_include_once('/giftvoucher/class/giftvoucher.class.php');
		$langs->load('giftvoucher@giftvoucher');
		$done = array();
		foreach ($ids as $vid) {
			$voucher = new GiftVoucher($this->db);
			if ($voucher->fetch($vid) <= 0) {
				continue; // bon supprimé entre-temps : rien à rendre
			}
			$r = $voucher->restorePayment($user, (int) $payment->id, !empty($payment->ref) ? (string) $payment->ref : '');
			if ($r < 0) {
				$this->errors[] = $langs->trans('GiftVoucherRestoreFailed', $voucher->ref).' '.$voucher->error;
				return -1;
			}
			if ($r > 0) {
				$done[] = $langs->transnoentitiesnoconv('GiftVoucherRestored', $voucher->ref, price($r), price($voucher->getRemaining()));
			}
		}
		if (count($done) && function_exists('setEventMessages')) {
			setEventMessages(null, $done, 'mesgs');
		}
		return 1;
	}

	/**
	 * Vente du produit « chèque cadeau » (GIFTVOUCHER_PRODUCT_ID) : un bon par unité vendue,
	 * du montant TTC unitaire de la ligne. Idempotent par facture.
	 *
	 * @param CommonObject $invoice Facture validée
	 * @param User $user User
	 * @param Translate $langs Langs
	 * @return int 0 ou 1 (ne bloque jamais la validation)
	 */
	private function autoCreateVouchersFromInvoice($invoice, User $user, Translate $langs)
	{
		$pid = getDolGlobalInt('GIFTVOUCHER_PRODUCT_ID');
		if ($pid <= 0 || empty($invoice->id)) {
			return 0;
		}
		// Vente seulement (facture standard, type 0) : un avoir qui rembourse un bon vendu, ou un acompte,
		// ne cree aucun bon. Sinon l'avoir d'une vente de bon produisait un bon OUVERT de montant negatif.
		if ((int) $invoice->type !== 0) {
			return 0;
		}
		try {
			$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."giftvoucher WHERE fk_facture_emission = ".((int) $invoice->id);
			$obj = $this->db->fetch_object($this->db->query($sql));
			if ($obj && $obj->nb > 0) {
				return 0; // déjà générés pour cette facture
			}
			$sql = "SELECT qty, total_ttc FROM ".MAIN_DB_PREFIX."facturedet WHERE fk_facture = ".((int) $invoice->id)." AND fk_product = ".((int) $pid);
			$resql = $this->db->query($sql);
			if (!$resql) {
				return 0;
			}
			dol_include_once('/giftvoucher/class/giftvoucher.class.php');
			$created = array();
			while ($line = $this->db->fetch_object($resql)) {
				// Ligne de retour ou de correction (quantite ou montant nul ou negatif) : pas de bon.
				if ((float) $line->qty <= 0 || (float) $line->total_ttc <= 0) {
					continue;
				}
				$qty = max(1, (int) round((float) $line->qty));
				$unit = round((float) $line->total_ttc / $qty, 2);
				for ($i = 0; $i < $qty; $i++) {
					$voucher = new GiftVoucher($this->db);
					$voucher->amount = $unit;
					$voucher->type_voucher = GiftVoucher::TYPE_GIFT;
					$voucher->date_emission = dol_now();
					$voucher->fk_facture_emission = (int) $invoice->id;
					$voucher->fk_soc = !empty($invoice->socid) ? (int) $invoice->socid : 0;
					// Pendant BILL_VALIDATE, ref est encore provisoire « (PROV…) » : le numero definitif est dans newref.
					$voucher->note_public = 'Vendu sur '.(!empty($invoice->newref) ? $invoice->newref : $invoice->ref);
					$voucher->context['emission_ref'] = (!empty($invoice->newref) ? $invoice->newref : $invoice->ref);
					if ($voucher->create($user) > 0) {
						$created[] = $voucher->ref;
					}
				}
			}
			if (count($created)) {
				dol_syslog('Giftvoucher: created '.count($created).' voucher(s) from invoice '.$invoice->ref.': '.implode(', ', $created));
				if (function_exists('setEventMessages')) {
					$langs->load('giftvoucher@giftvoucher');
					setEventMessages($langs->trans('GiftVoucherAutoCreated', count($created), implode(', ', $created)), null, 'mesgs');
				}
			}
		} catch (Exception $e) {
			dol_syslog('Giftvoucher autoCreate error: '.$e->getMessage(), LOG_ERR);
		}
		return 1;
	}
}
