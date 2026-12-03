<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 */

/**
 * \file    class/giftvoucher.class.php
 * \ingroup giftvoucher
 * \brief   Bon d'achat / chèque cadeau au porteur, identifié par son code-barres (ref).
 */
require_once DOL_DOCUMENT_ROOT.'/core/class/commonobject.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php'; // dol_time_plus_duree() : pas toujours chargée (validation TakePOS, CLI)

class GiftVoucher extends CommonObject
{
	public $element = 'giftvoucher';
	public $table_element = 'giftvoucher';
	public $picto = 'fa-gift';

	const STATUS_OPEN = 1;      // émis, solde encore disponible (peut être expiré par la date)
	const STATUS_USED = 2;      // consommé (solde à zéro)
	const STATUS_CANCELED = 9;  // annulé

	const TYPE_GIFT = 'gift';       // chèque cadeau vendu
	const TYPE_CREDIT = 'credit';   // avoir / bon de retour

	public $ref;
	public $entity;
	/** @var float Valeur d'origine du bon */
	public $amount;
	/** @var float|null Solde disponible (null = bon antérieur à la 1.2.0 : montant si ouvert, 0 sinon) */
	public $amount_remaining;
	public $type_voucher;
	public $date_emission;
	public $date_validite;
	public $date_exerce;
	public $status;
	public $fk_soc;
	public $fk_facture_emission;
	public $fk_facture;
	public $fk_paiement;
	public $note_public;
	public $date_creation;
	public $fk_user_creat;
	public $fk_user_exerce;
	public $import_key;
	/** @var float Montant retiré par le dernier appel à redeem() */
	public $last_used = 0;

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Génère le prochain code depuis le masque GIFTVOUCHER_CODE_MASK.
	 *
	 * @return string Code, ou '' si erreur
	 */
	public function getNextCode()
	{
		global $db;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/functions2.lib.php';
		$mask = getDolGlobalString('GIFTVOUCHER_CODE_MASK', 'BA{yy}{mm}-{0000}');
		$code = get_next_value($db, $mask, 'giftvoucher', 'ref');
		return is_string($code) ? $code : '';
	}

	/**
	 * Create voucher.
	 *
	 * @param User $user User
	 * @return int <0 KO, rowid OK
	 */
	public function create($user)
	{
		global $conf;
		$this->entity = (int) $conf->entity;
		if (empty($this->ref)) {
			$this->ref = $this->getNextCode();
		}
		if (empty($this->ref)) {
			$this->error = 'ErrorNoCode';
			return -1;
		}
		if (empty($this->type_voucher)) {
			$this->type_voucher = self::TYPE_GIFT;
		}
		if (empty($this->date_validite) && !empty($this->date_emission)) {
			$months = ($this->type_voucher == self::TYPE_CREDIT)
				? getDolGlobalInt('GIFTVOUCHER_VALIDITY_MONTHS_CREDIT', 6)
				: getDolGlobalInt('GIFTVOUCHER_VALIDITY_MONTHS_GIFT', 12);
			$this->date_validite = dol_time_plus_duree($this->date_emission, $months, 'm');
		}
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."giftvoucher";
		$sql .= " (entity, ref, amount, amount_remaining, type_voucher, date_emission, date_validite, status, fk_soc, fk_facture_emission, note_public, date_creation, fk_user_creat, import_key)";
		$sql .= " VALUES (".((int) $this->entity).", '".$this->db->escape($this->ref)."', ".((float) $this->amount).", ".((float) $this->amount).",";
		$sql .= " '".$this->db->escape($this->type_voucher)."',";
		$sql .= " ".($this->date_emission ? "'".$this->db->idate($this->date_emission)."'" : "NULL").",";
		$sql .= " ".($this->date_validite ? "'".$this->db->idate($this->date_validite)."'" : "NULL").",";
		$sql .= " ".self::STATUS_OPEN.", ".($this->fk_soc > 0 ? (int) $this->fk_soc : "NULL").",";
		$sql .= " ".($this->fk_facture_emission > 0 ? (int) $this->fk_facture_emission : "NULL").",";
		$sql .= " ".($this->note_public ? "'".$this->db->escape($this->note_public)."'" : "NULL").",";
		$sql .= " '".$this->db->idate(dol_now())."', ".((int) $user->id).",";
		$sql .= " ".($this->import_key ? "'".$this->db->escape($this->import_key)."'" : "NULL").")";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$this->id = $this->db->last_insert_id(MAIN_DB_PREFIX."giftvoucher");
		$this->status = self::STATUS_OPEN;
		$this->amount_remaining = (float) $this->amount;
		return $this->id;
	}

	/**
	 * Fetch by id or code.
	 *
	 * @param int $id Rowid
	 * @param string $ref Voucher code
	 * @return int <0 KO, 0 not found, >0 OK
	 */
	public function fetch($id = 0, $ref = '')
	{
		$sql = "SELECT rowid, entity, ref, amount, amount_remaining, type_voucher, date_emission, date_validite, date_exerce, status,";
		$sql .= " fk_soc, fk_facture_emission, fk_facture, fk_paiement, note_public, date_creation, fk_user_creat, fk_user_exerce, import_key";
		$sql .= " FROM ".MAIN_DB_PREFIX."giftvoucher";
		if ($id > 0) {
			$sql .= " WHERE rowid = ".((int) $id);
		} else {
			$sql .= " WHERE ref = '".$this->db->escape(trim($ref))."' AND entity IN (".getEntity('giftvoucher').")";
		}
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj) {
			return 0;
		}
		$this->id = (int) $obj->rowid;
		$this->entity = (int) $obj->entity;
		$this->ref = $obj->ref;
		$this->amount = (float) $obj->amount;
		$this->amount_remaining = ($obj->amount_remaining === null) ? null : (float) $obj->amount_remaining;
		$this->type_voucher = $obj->type_voucher;
		$this->date_emission = $this->db->jdate($obj->date_emission);
		$this->date_validite = $this->db->jdate($obj->date_validite);
		$this->date_exerce = $this->db->jdate($obj->date_exerce);
		$this->status = (int) $obj->status;
		$this->fk_soc = (int) $obj->fk_soc;
		$this->fk_facture_emission = (int) $obj->fk_facture_emission;
		$this->fk_facture = (int) $obj->fk_facture;
		$this->fk_paiement = (int) $obj->fk_paiement;
		$this->note_public = $obj->note_public;
		$this->date_creation = $this->db->jdate($obj->date_creation);
		$this->fk_user_creat = (int) $obj->fk_user_creat;
		$this->fk_user_exerce = (int) $obj->fk_user_exerce;
		$this->import_key = $obj->import_key;
		return 1;
	}

	/**
	 * Solde disponible du bon.
	 *
	 * Un bon enregistré avant la 1.2.0 n'a pas de solde en base tant que le module n'a pas été réactivé :
	 * il vaut alors son montant s'il est ouvert, zéro sinon.
	 *
	 * @return float
	 */
	public function getRemaining()
	{
		if ($this->amount_remaining === null || $this->amount_remaining === '') {
			return ($this->status == self::STATUS_USED) ? 0.0 : (float) $this->amount;
		}
		return (float) $this->amount_remaining;
	}

	/**
	 * Le bon a-t-il déjà servi en partie (solde inférieur à sa valeur, sans être épuisé) ?
	 *
	 * @return bool
	 */
	public function isPartiallyUsed()
	{
		return $this->status == self::STATUS_OPEN && $this->getRemaining() < (float) $this->amount - 0.004;
	}

	/**
	 * Le bon est-il présenté pour un autre client que son titulaire ?
	 *
	 * Seulement pour un bon nominatif (tiers renseigné, et qui n'est pas le client par défaut d'une caisse) ;
	 * la vente au client par défaut d'une caisse compte comme un autre client.
	 *
	 * @param int $socid Client de la vente
	 * @return bool
	 */
	public function isOtherHolder($socid)
	{
		dol_include_once('/giftvoucher/lib/giftvoucher.lib.php');
		if (!giftvoucherIsNominative($this->fk_soc)) {
			return false;
		}
		return (int) $socid !== (int) $this->fk_soc;
	}

	/**
	 * Nom d'un tiers (titulaire du bon ou client d'une vente).
	 *
	 * @param int $socid Tiers ; 0 = titulaire du bon
	 * @return string
	 */
	public function getThirdpartyName($socid = 0)
	{
		$socid = $socid > 0 ? (int) $socid : (int) $this->fk_soc;
		if ($socid <= 0) {
			return '';
		}
		$res = $this->db->query("SELECT nom FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".$socid);
		$obj = $res ? $this->db->fetch_object($res) : null;
		return $obj ? (string) $obj->nom : '';
	}

	/**
	 * Le bon est-il encaissable maintenant ? (ouvert, solde disponible et non expiré)
	 *
	 * @return bool
	 */
	public function isRedeemable()
	{
		if ($this->status != self::STATUS_OPEN || $this->getRemaining() <= 0.004) {
			return false;
		}
		if ($this->date_validite && $this->date_validite < dol_now('tzserver') - 86400 + 1) {
			// comparaison au jour : expiré si date_validite < aujourd'hui
			if (dol_print_date($this->date_validite, '%Y%m%d') < dol_print_date(dol_now(), '%Y%m%d')) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Utiliser le bon (anti double-emploi : refuse un bon consommé, annulé ou expiré).
	 *
	 * Sans utilisation partielle (réglage GIFTVOUCHER_PARTIAL_USE à 0), tout le solde est consommé, comme avant la 1.2.0.
	 * Avec, seul $amount est retiré du solde : le bon reste ouvert tant qu'il lui reste quelque chose, avec le même code.
	 * Chaque utilisation est inscrite dans l'historique du bon (llx_giftvoucher_use).
	 *
	 * Contrôle du titulaire (réglage GIFTVOUCHER_HOLDER_CHECK) : si $options['socid'] est donné et qu'un bon nominatif
	 * est présenté pour un autre client, l'utilisation est refusée (-6) sauf dérogation du vendeur
	 * ($options['holder_override']), qui est inscrite dans l'historique.
	 *
	 * @param User                 $user        User
	 * @param int                  $fk_facture  Facture d'encaissement (optionnel)
	 * @param int                  $force       1 = autoriser un bon expiré (geste commercial)
	 * @param int                  $fk_paiement Règlement qui utilise le bon (optionnel)
	 * @param float|null           $amount      Montant utilisé ; null = tout le solde
	 * @param array<string,mixed>  $options     socid (client de la vente), holder_override (bool), note (string)
	 * @return int <0 KO, 1 OK
	 */
	public function redeem($user, $fk_facture = 0, $force = 0, $fk_paiement = 0, $amount = null, $options = array())
	{
		global $langs;

		if ($this->status == self::STATUS_USED) {
			$this->error = 'GiftVoucherAlreadyUsed';
			return -2;
		}
		if ($this->status == self::STATUS_CANCELED) {
			$this->error = 'GiftVoucherCanceled';
			return -3;
		}
		if (!$force && !$this->isRedeemable()) {
			$this->error = 'GiftVoucherExpired';
			return -4;
		}
		$remaining = (float) price2num($this->getRemaining(), 'MT');
		if ($remaining <= 0.004) {
			$this->error = 'GiftVoucherAlreadyUsed';
			return -2;
		}

		// Contrôle du titulaire d'un bon nominatif
		$socid = isset($options['socid']) ? (int) $options['socid'] : -1;
		$override = 0;
		if ($socid >= 0 && $this->isOtherHolder($socid)) {
			if (getDolGlobalInt('GIFTVOUCHER_HOLDER_CHECK') && empty($options['holder_override'])) {
				$langs->load('giftvoucher@giftvoucher');
				$this->error = $langs->transnoentitiesnoconv('GiftVoucherOtherHolder', $this->getThirdpartyName(), $socid > 0 ? $this->getThirdpartyName($socid) : '?');
				return -6;
			}
			$override = empty($options['holder_override']) ? 0 : 1;
		}

		// Montant utilisé
		if ($amount === null || !getDolGlobalInt('GIFTVOUCHER_PARTIAL_USE')) {
			$used = $remaining;
		} else {
			$used = (float) price2num(abs((float) $amount), 'MT');
		}
		if ($used <= 0) {
			$this->error = 'ErrorBadValueForParameter';
			return -1;
		}
		if ($used > $remaining + 0.005) {
			$langs->load('giftvoucher@giftvoucher');
			$this->error = $langs->transnoentitiesnoconv('GiftVoucherAmountTooHigh', price($remaining));
			return -5;
		}
		$after = (float) price2num($remaining - $used, 'MT');
		if ($after < 0.005) {
			$after = 0.0;
		}
		$exhausted = ($after <= 0);
		$now = dol_now();

		$this->db->begin();
		// Mise à jour conditionnelle : le bon doit être encore ouvert et son solde inchangé depuis la lecture
		// (deux caisses qui utilisent le même bon au même moment : une seule passe).
		$sql = "UPDATE ".MAIN_DB_PREFIX."giftvoucher SET amount_remaining = ".((float) $after).",";
		$sql .= " status = ".($exhausted ? self::STATUS_USED : self::STATUS_OPEN).",";
		$sql .= " fk_user_exerce = ".((int) $user->id);
		if ($exhausted) {
			$sql .= ", date_exerce = '".$this->db->idate($now)."'";
		}
		if ($fk_facture > 0) {
			$sql .= ", fk_facture = ".((int) $fk_facture);
		}
		if ($fk_paiement > 0) {
			$sql .= ", fk_paiement = ".((int) $fk_paiement);
		}
		$sql .= " WHERE rowid = ".((int) $this->id)." AND status = ".self::STATUS_OPEN;
		$sql .= " AND ABS(COALESCE(amount_remaining, amount) - ".((float) $remaining).") < 0.0001";
		$resql = $this->db->query($sql);
		if (!$resql) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		if ($this->db->affected_rows($resql) == 0) {
			$this->db->rollback();
			$this->error = 'GiftVoucherAlreadyUsed'; // course entre deux caisses
			return -2;
		}
		$note = isset($options['note']) ? (string) $options['note'] : '';
		if ($this->addHistory($user, $used, $after, $fk_facture, $fk_paiement, $socid > 0 ? $socid : 0, $override, $note, $now) < 0) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();

		$this->amount_remaining = $after;
		$this->status = $exhausted ? self::STATUS_USED : self::STATUS_OPEN;
		if ($exhausted) {
			$this->date_exerce = $now;
		}
		$this->fk_user_exerce = (int) $user->id;
		if ($fk_facture > 0) {
			$this->fk_facture = (int) $fk_facture;
		}
		if ($fk_paiement > 0) {
			$this->fk_paiement = (int) $fk_paiement;
		}
		$this->last_used = $used;
		return 1;
	}

	/**
	 * Inscrit une ligne dans l'historique du bon.
	 *
	 * @param User     $user        Utilisateur
	 * @param float    $amount      Montant utilisé (négatif : solde rendu par une réactivation ; 0 : changement d'état)
	 * @param float    $after       Solde après l'opération
	 * @param int      $fk_facture  Facture
	 * @param int      $fk_paiement Règlement
	 * @param int      $socid       Client de la vente
	 * @param int      $override    1 = dérogation du vendeur (porteur différent du titulaire)
	 * @param string   $note        Note
	 * @param int|null $date        Date (défaut : maintenant)
	 * @return int <0 KO, >0 OK
	 */
	public function addHistory($user, $amount, $after, $fk_facture = 0, $fk_paiement = 0, $socid = 0, $override = 0, $note = '', $date = null)
	{
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."giftvoucher_use";
		$sql .= " (entity, fk_giftvoucher, date_use, amount, remaining_after, fk_facture, fk_paiement, fk_soc, fk_user, holder_override, note)";
		$sql .= " VALUES (".((int) ($this->entity ? $this->entity : 1)).", ".((int) $this->id).",";
		$sql .= " '".$this->db->idate($date ? $date : dol_now())."', ".((float) $amount).", ".((float) $after).",";
		$sql .= " ".($fk_facture > 0 ? (int) $fk_facture : "NULL").", ".($fk_paiement > 0 ? (int) $fk_paiement : "NULL").",";
		$sql .= " ".($socid > 0 ? (int) $socid : "NULL").", ".((int) $user->id).", ".((int) $override).",";
		$sql .= " ".($note !== '' ? "'".$this->db->escape(dol_trunc($note, 250, 'right', 'UTF-8', 1))."'" : "NULL").")";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return 1;
	}

	/**
	 * Historique du bon, du plus ancien au plus récent.
	 *
	 * @return array<int,object> Lignes : date_use, amount, remaining_after, fk_facture, facture_ref, fk_paiement,
	 *                           paiement_ref, fk_soc, soc_name, fk_user, login, holder_override, note
	 */
	public function getHistory()
	{
		$rows = array();
		$sql = "SELECT u.rowid, u.date_use, u.amount, u.remaining_after, u.fk_facture, f.ref as facture_ref,";
		$sql .= " u.fk_paiement, p.ref as paiement_ref, u.fk_soc, s.nom as soc_name, u.fk_user, us.login,";
		$sql .= " u.holder_override, u.note";
		$sql .= " FROM ".MAIN_DB_PREFIX."giftvoucher_use as u";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = u.fk_facture";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = u.fk_paiement";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = u.fk_soc";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."user as us ON us.rowid = u.fk_user";
		$sql .= " WHERE u.fk_giftvoucher = ".((int) $this->id);
		$sql .= " ORDER BY u.date_use ASC, u.rowid ASC";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return $rows;
		}
		while ($obj = $this->db->fetch_object($resql)) {
			$obj->date_use = $this->db->jdate($obj->date_use);
			$rows[] = $obj;
		}
		return $rows;
	}

	/**
	 * Annuler / réactiver, avec une ligne d'historique.
	 *
	 * La réactivation rend au bon toute sa valeur (elle annule les utilisations) ; l'annulation garde le solde,
	 * pour qu'une réactivation ultérieure le retrouve.
	 *
	 * @param User $user User
	 * @param int $newstatus STATUS_CANCELED ou STATUS_OPEN
	 * @return int <0 KO, 1 OK
	 */
	public function setStatusSimple($user, $newstatus)
	{
		global $langs;
		$langs->load('giftvoucher@giftvoucher');

		$before = $this->getRemaining();
		$this->db->begin();
		$sql = "UPDATE ".MAIN_DB_PREFIX."giftvoucher SET status = ".((int) $newstatus);
		if ($newstatus == self::STATUS_OPEN) {
			$sql .= ", amount_remaining = amount, date_exerce = NULL, fk_user_exerce = NULL, fk_facture = NULL, fk_paiement = NULL";
		} else {
			$sql .= ", amount_remaining = ".((float) $before);
		}
		$sql .= " WHERE rowid = ".((int) $this->id);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		if ($newstatus == self::STATUS_OPEN) {
			$restored = (float) price2num((float) $this->amount - $before, 'MT');
			$note = $langs->transnoentitiesnoconv('GiftVoucherHistReopen', price($this->amount));
			$res = $this->addHistory($user, -$restored, (float) $this->amount, 0, 0, 0, 0, $note);
		} else {
			$res = $this->addHistory($user, 0, $before, 0, 0, 0, 0, $langs->transnoentitiesnoconv('GiftVoucherHistCancel'));
		}
		if ($res < 0) {
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		$this->status = (int) $newstatus;
		if ($newstatus == self::STATUS_OPEN) {
			$this->amount_remaining = (float) $this->amount;
			$this->date_exerce = null;
			$this->fk_facture = 0;
			$this->fk_paiement = 0;
		}
		return 1;
	}

	/**
	 * Delete.
	 *
	 * @param User $user User
	 * @return int <0 KO, 1 OK
	 */
	public function delete($user)
	{
		$this->db->begin();
		$sql = "DELETE FROM ".MAIN_DB_PREFIX."giftvoucher_use WHERE fk_giftvoucher = ".((int) $this->id);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$sql = "DELETE FROM ".MAIN_DB_PREFIX."giftvoucher WHERE rowid = ".((int) $this->id);
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			$this->db->rollback();
			return -1;
		}
		$this->db->commit();
		return 1;
	}

	/**
	 * Statut affiché (l'expiration est dérivée de la date de validité).
	 *
	 * @param int $mode Mode from getLibStatut
	 * @return string
	 */
	public function getLibStatut($mode = 0)
	{
		global $langs;
		$langs->load('giftvoucher@giftvoucher');
		if ($this->status == self::STATUS_USED) {
			return dolGetStatus($langs->trans('GiftVoucherStatusUsed'), '', '', 'status6', $mode);
		}
		if ($this->status == self::STATUS_CANCELED) {
			return dolGetStatus($langs->trans('GiftVoucherStatusCanceled'), '', '', 'status9', $mode);
		}
		if (!$this->isRedeemable()) {
			return dolGetStatus($langs->trans('GiftVoucherStatusExpired'), '', '', 'status8', $mode);
		}
		return dolGetStatus($langs->trans('GiftVoucherStatusOpen'), '', '', 'status4', $mode);
	}

	/**
	 * @param int $withpicto With picto
	 * @return string
	 */
	public function getNomUrl($withpicto = 0)
	{
		global $langs;
		$url = dol_buildpath('/giftvoucher/giftvoucher_card.php', 1).'?id='.((int) $this->id);
		$result = '<a href="'.$url.'">';
		if ($withpicto) {
			$result .= img_picto($langs->trans('GiftVoucher'), $this->picto, 'class="paddingright"');
		}
		$result .= dol_escape_htmltag($this->ref).'</a>';
		return $result;
	}
}
