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
 * \file    lib/advancedtakepos_pickup.lib.php
 * \ingroup advancedtakepos
 * \brief   Retrait commande en caisse (option ADVANCEDTAKEPOS_ORDER_DEPOSIT, phase 3).
 *
 * Process valide par Jose le 02/12/2026 (la caisse et la logistique sont deux personnes differentes) :
 * - la LOGISTIQUE prepare le colis : expedition « Retrait en magasin » (mode CATCH) en BROUILLON, creee depuis la commande
 *   avec les quantites pretes (retrait partiel = un bon par colis). Le stock ne bouge pas : l'article reste reserve ;
 * - la CAISSE remet le colis. « Retrait commande » ne propose que les colis prets (brouillons CATCH) du client de la vente :
 *   - commande prise en magasin (caisse, Kezia, bureau) : load() charge les lignes du bon sur le ticket, au prix de la
 *     commande, et deduit les credits (DEPOSIT) des acomptes de CETTE commande (decoupage si le credit depasse le ticket) ;
 *     a la validation du ticket (trigger BILL_VALIDATE, onTicketValidated()), le bon est valide SANS mouvement de stock
 *     (le ticket a deja sorti le stock) puis cloture « Livre » ; au dernier colis la commande se cloture d'elle-meme
 *     (Expedition::setClosed + workflow) et elle est classee « Facturee » ;
 *   - commande du site (ref_ext numerique, PichiSync), payee en ligne : pas de ticket ; handOver() valide le bon AVEC
 *     sortie de stock, puis le cloture.
 * Liens : commande -> ticket et expedition -> ticket (element_element), poses au chargement.
 */

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/expedition/class/expedition.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';

/**
 * Retrait commande en caisse
 */
class AdvtpPickup
{
	/**
	 * Retrait en caisse : option Commande + acompte active (ADVANCEDTAKEPOS_ORDER_DEPOSIT), module Expeditions actif.
	 *
	 * @return bool
	 */
	public static function enabled()
	{
		return getDolGlobalInt('ADVANCEDTAKEPOS_ORDER_DEPOSIT') == 1 && isModEnabled('takepos') && isModEnabled('commande')
			&& isModEnabled('facture') && isModEnabled('expedition');
	}

	/**
	 * Droits du vendeur : caisse, factures, et validation des expeditions (le bon est valide a la remise du colis).
	 *
	 * @param  User $user Utilisateur
	 * @return bool
	 */
	public static function userCan($user)
	{
		if (!is_object($user) || !$user->hasRight('takepos', 'run') || !$user->hasRight('facture', 'creer')) {
			return false;
		}
		return getDolGlobalString('MAIN_USE_ADVANCED_PERMS') ? (bool) $user->hasRight('expedition', 'shipping_advance', 'validate') : (bool) $user->hasRight('expedition', 'creer');
	}

	/**
	 * Mode d'expedition « Retrait en magasin » (code CATCH du dictionnaire).
	 *
	 * @param  DoliDB $db Base
	 * @return int
	 */
	public static function catchModeId($db)
	{
		$resql = $db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."c_shipment_mode WHERE code = 'CATCH' AND active = 1 ORDER BY rowid LIMIT 1");
		$o = $resql ? $db->fetch_object($resql) : null;
		return $o ? (int) $o->rowid : 0;
	}

	/**
	 * Commande du site : ref_ext numerique (portee PichiSync « OrderStatus »), payee en ligne.
	 *
	 * @param  string $refext Ref externe
	 * @return bool
	 */
	public static function isWebOrder($refext)
	{
		return (bool) preg_match('/^\d+$/', trim((string) $refext));
	}

	/**
	 * Acomptes (factures type 3 validees) lies a une commande, dans un sens ou dans l'autre.
	 *
	 * @param  DoliDB $db    Base
	 * @param  int    $cmdid Commande
	 * @return array<int,string> id => ref
	 */
	public static function depositsOf($db, $cmdid)
	{
		$out = array();
		$sql = "SELECT f.rowid, f.ref FROM ".MAIN_DB_PREFIX."facture as f WHERE f.type = ".Facture::TYPE_DEPOSIT." AND f.fk_statut > 0 AND f.rowid IN (";
		$sql .= "SELECT fk_target FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $cmdid)." AND sourcetype = 'commande' AND targettype = 'facture'";
		$sql .= " UNION SELECT fk_source FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $cmdid)." AND targettype = 'commande' AND sourcetype = 'facture')";
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$out[(int) $o->rowid] = (string) $o->ref;
		}
		return $out;
	}

	/**
	 * Credits (DEPOSIT) encore libres issus des acomptes d'une commande.
	 *
	 * @param  DoliDB            $db   Base
	 * @param  int               $soc  Tiers
	 * @param  array<int,string> $deps Acomptes (id => ref)
	 * @return array<int,array<string,mixed>>
	 */
	public static function freeCredits($db, $soc, $deps)
	{
		$out = array();
		if (!$deps) {
			return $out;
		}
		$sql = "SELECT rowid, amount_ttc, fk_facture_source FROM ".MAIN_DB_PREFIX."societe_remise_except WHERE fk_soc = ".((int) $soc);
		$sql .= " AND fk_facture IS NULL AND fk_facture_line IS NULL AND fk_facture_source IN (".implode(',', array_map('intval', array_keys($deps))).") ORDER BY rowid";
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$out[] = array('id' => (int) $o->rowid, 'amount' => (float) price2num($o->amount_ttc, 'MT'), 'dep' => (int) $o->fk_facture_source,
				'depref' => isset($deps[(int) $o->fk_facture_source]) ? $deps[(int) $o->fk_facture_source] : '');
		}
		return $out;
	}

	/**
	 * Ticket brouillon de caisse sur lequel un bon est deja charge (lien expedition -> facture), 0 sinon.
	 *
	 * @param  DoliDB $db     Base
	 * @param  int    $shipid Expedition
	 * @return int
	 */
	public static function loadedOn($db, $shipid)
	{
		$sql = "SELECT f.rowid FROM ".MAIN_DB_PREFIX."element_element as ee INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = ee.fk_target";
		$sql .= " WHERE ee.fk_source = ".((int) $shipid)." AND ee.sourcetype = 'shipping' AND ee.targettype = 'facture' AND f.fk_statut = 0 ORDER BY f.rowid DESC";
		$resql = $db->query($sql);
		$o = $resql ? $db->fetch_object($resql) : null;
		return $o ? (int) $o->rowid : 0;
	}

	/**
	 * Commande d'une expedition (lignes du bon -> lignes de commande).
	 *
	 * @param  DoliDB $db     Base
	 * @param  int    $shipid Expedition
	 * @return int
	 */
	public static function orderOf($db, $shipid)
	{
		$resql = $db->query("SELECT MIN(cd.fk_commande) as id FROM ".MAIN_DB_PREFIX."expeditiondet as ed INNER JOIN ".MAIN_DB_PREFIX."commandedet as cd ON cd.rowid = ed.fk_elementdet WHERE ed.fk_expedition = ".((int) $shipid));
		$o = $resql ? $db->fetch_object($resql) : null;
		return $o ? (int) $o->id : 0;
	}

	/**
	 * Prix unitaire HT d'une ligne de commande, deduit de son total HT quand il ne colle pas (commandes reprises de
	 * Kezia : subprice = prix TTC avant leur correction).
	 *
	 * @param  object $l Ligne de commande
	 * @return float
	 */
	public static function unitPrice($l)
	{
		$pu = (float) $l->subprice;
		$k = (1 - (float) $l->remise_percent / 100) * (float) $l->qty;
		if ($k != 0 && abs($pu * $k - (float) $l->total_ht) > 0.02) {
			$pu = (float) price2num((float) $l->total_ht / $k, 'MU');
		}
		return $pu;
	}

	/**
	 * Colis prets (expeditions « Retrait en magasin » en brouillon) du client de la vente, ou de tous les clients quand
	 * la vente est au client par defaut de la caisse ($socid = 0 ; recherche sur le nom, le telephone ou la reference).
	 * Les bons CATCH deja VALIDES (stock deja sorti par l'expedition) sont listes aussi : une commande du site s'y remet
	 * (cloture seule) ; une commande du magasin ne passe pas par la caisse (le ticket sortirait le stock une 2e fois).
	 *
	 * @param  DoliDB    $db       Base
	 * @param  Translate $langs    Langues
	 * @param  int       $socid    Client (0 = tous)
	 * @param  int       $ticketid Ticket affiche
	 * @param  string    $search   Filtre (tous les clients seulement)
	 * @return array<int,array<string,mixed>>
	 */
	public static function parcels($db, $langs, $socid, $ticketid, $search = '')
	{
		$out = array();
		$mode = self::catchModeId($db);
		if ($mode <= 0) {
			return $out;
		}
		$sql = "SELECT e.rowid FROM ".MAIN_DB_PREFIX."expedition as e INNER JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = e.fk_soc";
		$sql .= " WHERE e.fk_statut IN (".Expedition::STATUS_DRAFT.",".Expedition::STATUS_VALIDATED.") AND e.fk_shipping_method = ".((int) $mode);
		$sql .= " AND e.entity IN (".getEntity('expedition').")";
		if ($socid > 0) {
			$sql .= " AND e.fk_soc = ".((int) $socid);
		} elseif (trim($search) !== '') {
			$s = $db->escape($db->escapeforlike(trim($search)));
			$sql .= " AND (s.nom LIKE '%".$s."%' OR s.phone LIKE '%".$s."%' OR s.phone_mobile LIKE '%".$s."%' OR e.ref LIKE '%".$s."%'";
			$sql .= " OR EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."expeditiondet as ed INNER JOIN ".MAIN_DB_PREFIX."commandedet as cd ON cd.rowid = ed.fk_elementdet";
			$sql .= " INNER JOIN ".MAIN_DB_PREFIX."commande as c ON c.rowid = cd.fk_commande WHERE ed.fk_expedition = e.rowid AND (c.ref LIKE '%".$s."%' OR c.ref_ext LIKE '%".$s."%')))";
		}
		$sql .= " ORDER BY e.rowid DESC LIMIT 60";
		$resql = $db->query($sql);
		$ids = array();
		while ($resql && ($o = $db->fetch_object($resql))) {
			$ids[] = (int) $o->rowid;
		}
		foreach ($ids as $shipid) {
			$exp = new Expedition($db);
			if ($exp->fetch($shipid) <= 0) {
				continue;
			}
			$cmdid = self::orderOf($db, $shipid);
			$cmd = new Commande($db);
			if ($cmdid <= 0 || $cmd->fetch($cmdid) <= 0) {
				continue;
			}
			$byline = array();
			foreach ($cmd->lines as $l) {
				$byline[(int) $l->id] = $l;
			}
			$lines = array();
			$ttc = 0.0;
			foreach ($exp->lines as $sl) {
				$ol = isset($byline[(int) $sl->fk_elementdet]) ? $byline[(int) $sl->fk_elementdet] : null;
				if (!$ol || (float) $sl->qty <= 0) {
					continue;
				}
				$lt = (float) $ol->qty != 0 ? (float) $ol->total_ttc * (float) $sl->qty / (float) $ol->qty : 0;
				$ttc += $lt;
				$lines[] = array('label' => dol_trunc(!empty($ol->product_label) ? $ol->product_label : dol_string_nohtmltag((string) $ol->desc), 80),
					'qty' => (float) $sl->qty, 'ordered' => (float) $ol->qty, 'total' => (float) price2num($lt, 'MT'));
			}
			$deps = self::depositsOf($db, $cmd->id);
			$credit = 0.0;
			foreach (self::freeCredits($db, $cmd->socid, $deps) as $c) {
				$credit += $c['amount'];
			}
			$soc = new Societe($db);
			$soc->fetch($cmd->socid);
			$web = self::isWebOrder($cmd->ref_ext);
			$on = self::loadedOn($db, $shipid);
			$validated = ((int) $exp->status == Expedition::STATUS_VALIDATED) ? 1 : 0;
			$out[] = array(
				'id' => (int) $exp->id,
				'ref' => $validated ? (string) $exp->ref : '',
				'validated' => $validated,
				'customer' => array('id' => (int) $soc->id, 'name' => (string) $soc->name, 'phone' => (string) ($soc->phone_mobile ? $soc->phone_mobile : $soc->phone)),
				'order' => array('id' => (int) $cmd->id, 'ref' => (string) $cmd->ref, 'ref_ext' => (string) $cmd->ref_ext, 'status' => (int) $cmd->status,
					'date' => dol_print_date($cmd->date, 'day'), 'total' => (float) price2num($cmd->total_ttc, 'MT')),
				'web' => $web ? 1 : 0,
				'kezia' => (strpos((string) $cmd->ref_ext, 'KZCDE-') === 0) ? 1 : 0,
				'lines' => $lines,
				'total' => (float) price2num($ttc, 'MT'),
				'credit' => (float) price2num($credit, 'MT'),
				'deposits' => array_values($deps),
				'topay' => (float) price2num(max(0, $ttc - $credit), 'MT'),
				'loaded' => ($on > 0 && $on == (int) $ticketid) ? 1 : 0,
				'elsewhere' => ($on > 0 && $on != (int) $ticketid) ? 1 : 0,
				// Remise possible : commande du site (sans ticket) ; commande du magasin seulement depuis un bon brouillon.
				'can' => ($web || !$validated) ? 1 : 0,
			);
		}
		return $out;
	}

	/**
	 * Charge un colis pret (commande prise en magasin) sur le ticket brouillon : lignes du bon au prix de la commande,
	 * liens commande -> ticket et expedition -> ticket, credits des acomptes de la commande deduits.
	 *
	 * @param  DoliDB    $db     Base
	 * @param  User      $user   Utilisateur
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket brouillon
	 * @param  int       $shipid Expedition
	 * @return array<string,mixed>
	 */
	public static function load($db, $user, $langs, Facture $ticket, $shipid)
	{
		$exp = new Expedition($db);
		if ($exp->fetch($shipid) <= 0 || (int) $exp->status != Expedition::STATUS_DRAFT || (int) $exp->shipping_method_id != self::catchModeId($db)) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrParcel'));
		}
		if ((int) $ticket->status != Facture::STATUS_DRAFT) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrNotDraft'));
		}
		if ((int) $exp->socid != (int) $ticket->socid) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrCustomer'));
		}
		if (self::loadedOn($db, $shipid) > 0) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrLoaded'));
		}
		$cmd = new Commande($db);
		$cmdid = self::orderOf($db, $shipid);
		if ($cmdid <= 0 || $cmd->fetch($cmdid) <= 0) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrParcel'));
		}
		if (self::isWebOrder($cmd->ref_ext)) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrWeb'));
		}
		$byline = array();
		foreach ($cmd->lines as $l) {
			$byline[(int) $l->id] = $l;
		}
		$db->begin();
		$error = '';
		$n = 0;
		foreach ($exp->lines as $sl) {
			$ol = isset($byline[(int) $sl->fk_elementdet]) ? $byline[(int) $sl->fk_elementdet] : null;
			if (!$ol || (float) $sl->qty <= 0) {
				continue;
			}
			$tva = $ol->tva_tx.($ol->vat_src_code ? ' ('.$ol->vat_src_code.')' : '');
			$r = $ticket->addline($ol->desc, self::unitPrice($ol), (float) $sl->qty, $tva, $ol->localtax1_tx, $ol->localtax2_tx, $ol->fk_product, $ol->remise_percent,
				'', '', 0, 0, 0, 'HT', 0, $ol->product_type, -1, 0, 'commande', $ol->id, 0, $ol->fk_fournprice, $ol->pa_ht, '', array(), 100, 0, $ol->fk_unit);
			if ($r <= 0) {
				$error = $ticket->error ? $ticket->error : 'addline';
				break;
			}
			$n++;
		}
		if (!$error && $n == 0) {
			$error = $langs->transnoentitiesnoconv('AdvTakeposPuErrParcel');
		}
		// Liens : add_object_linked() pose l'objet passe en SOURCE et le ticket en CIBLE.
		if (!$error && $ticket->add_object_linked('commande', $cmd->id) <= 0) {
			$error = $ticket->error ? $ticket->error : 'link';
		}
		if (!$error && $ticket->add_object_linked('shipping', $exp->id) <= 0) {
			$error = $ticket->error ? $ticket->error : 'link';
		}
		// Credits des acomptes de CETTE commande, jusqu'au reste du ticket (decoupage comme takepos/creditnote_apply.php).
		$applied = 0.0;
		if (!$error) {
			$ticket->fetch($ticket->id);
			foreach (self::freeCredits($db, $cmd->socid, self::depositsOf($db, $cmd->id)) as $c) {
				$remain = (float) price2num($ticket->getRemainToPay(0), 'MT');
				if ($remain <= 0) {
					break;
				}
				$d = new DiscountAbsolute($db);
				if ($d->fetch($c['id']) <= 0) {
					continue;
				}
				$useid = $d->id;
				if ($c['amount'] > $remain) {
					$parts = $d->splitAmount($remain, (float) price2num($c['amount'] - $remain, 'MT'));
					$d->fk_facture_source = 0;
					$d->fk_invoice_supplier_source = 0;
					if ($d->delete($user) <= 0) {
						$error = $d->error ? $d->error : 'split';
						break;
					}
					$useid = $parts[0]->create($user);
					if ($useid <= 0 || $parts[1]->create($user) <= 0) {
						$error = 'split';
						break;
					}
				}
				if ($ticket->insert_discount($useid) < 0) {
					$error = $ticket->error ? $ticket->error : 'discount';
					break;
				}
				$ticket->fetch($ticket->id);
				$applied += min($c['amount'], $remain);
			}
		}
		if ($error) {
			$db->rollback();
			return array('ok' => false, 'error' => $error);
		}
		$db->commit();
		return array('ok' => true, 'order' => (string) $cmd->ref, 'lines' => $n, 'credit' => (float) price2num($applied, 'MT'));
	}

	/**
	 * Retire un colis charge par erreur : lignes du bon, credits de ses acomptes (rendus libres) et liens.
	 *
	 * @param  DoliDB    $db     Base
	 * @param  User      $user   Utilisateur
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket brouillon
	 * @param  int       $shipid Expedition
	 * @return array<string,mixed>
	 */
	public static function unload($db, $user, $langs, Facture $ticket, $shipid)
	{
		if ((int) $ticket->status != Facture::STATUS_DRAFT || self::loadedOn($db, $shipid) != (int) $ticket->id) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrNotLoaded'));
		}
		$exp = new Expedition($db);
		$exp->fetch($shipid);
		$cmdid = self::orderOf($db, $shipid);
		$deps = self::depositsOf($db, $cmdid);
		$db->begin();
		$error = '';
		// Lignes d'acompte de cette commande : credit delie, puis ligne supprimee.
		foreach ($ticket->lines as $l) {
			if (empty($l->fk_remise_except)) {
				continue;
			}
			$d = new DiscountAbsolute($db);
			if ($d->fetch((int) $l->fk_remise_except) > 0 && isset($deps[(int) $d->fk_facture_source])) {
				$d->unlink_invoice();
				if ($ticket->deleteLine($l->id) <= 0) {
					$error = $ticket->error ? $ticket->error : 'deleteline';
					break;
				}
			}
		}
		// Lignes du bon : une ligne du ticket par ligne du bon (meme produit, meme quantite).
		$ticket->fetch($ticket->id);
		$used = array();
		foreach ($exp->lines as $sl) {
			if ($error) {
				break;
			}
			foreach ($ticket->lines as $l) {
				if (!isset($used[$l->id]) && empty($l->fk_remise_except) && (int) $l->fk_product == (int) $sl->fk_product && abs((float) $l->qty - (float) $sl->qty) < 0.0001) {
					$used[$l->id] = 1;
					if ($ticket->deleteLine($l->id) <= 0) {
						$error = $ticket->error ? $ticket->error : 'deleteline';
					}
					break;
				}
			}
		}
		if (!$error) {
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $shipid)." AND sourcetype = 'shipping' AND fk_target = ".((int) $ticket->id)." AND targettype = 'facture'");
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $cmdid)." AND sourcetype = 'commande' AND fk_target = ".((int) $ticket->id)." AND targettype = 'facture'");
		}
		if ($error) {
			$db->rollback();
			return array('ok' => false, 'error' => $error);
		}
		$db->commit();
		return array('ok' => true);
	}

	/**
	 * Commande du site payee en ligne : colis remis sans ticket. Un bon brouillon est valide AVEC sortie de stock (circuit
	 * normal d'une expedition) ; un bon deja valide par la logistique (stock deja sorti) est seulement cloture. Le bon
	 * passe « Livre » ; la commande se cloture quand tout est remis (Expedition::setClosed), et PichiSync remonte le statut.
	 *
	 * @param  DoliDB    $db     Base
	 * @param  User      $user   Utilisateur
	 * @param  Translate $langs  Langues
	 * @param  int       $shipid Expedition
	 * @return array<string,mixed>
	 */
	public static function handOver($db, $user, $langs, $shipid)
	{
		$exp = new Expedition($db);
		if ($exp->fetch($shipid) <= 0 || !in_array((int) $exp->status, array(Expedition::STATUS_DRAFT, Expedition::STATUS_VALIDATED))
			|| (int) $exp->shipping_method_id != self::catchModeId($db) || self::loadedOn($db, $shipid) > 0) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrParcel'));
		}
		$cmd = new Commande($db);
		$cmdid = self::orderOf($db, $shipid);
		if ($cmdid <= 0 || $cmd->fetch($cmdid) <= 0 || !self::isWebOrder($cmd->ref_ext)) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposPuErrNotWeb'));
		}
		$db->begin();
		$error = '';
		if ((int) $exp->status == Expedition::STATUS_DRAFT && $exp->valid($user) <= 0) {
			$error = $exp->error ? $exp->error : implode(', ', $exp->errors);
		}
		if (!$error) {
			$exp->fetch($exp->id);
			if ($exp->setClosed() < 0) {
				$error = $exp->error ? $exp->error : implode(', ', $exp->errors);
			}
		}
		if ($error) {
			$db->rollback();
			return array('ok' => false, 'error' => $error);
		}
		$db->commit();
		return array('ok' => true, 'shipment' => (string) $exp->ref, 'order' => (string) $cmd->ref);
	}

	/**
	 * Ticket de caisse valide (trigger BILL_VALIDATE) : les colis charges dessus sont valides SANS mouvement de stock
	 * (le ticket a sorti le stock) puis clotures ; une commande entierement remise est cloturee (Expedition::setClosed et
	 * workflow) et classee « Facturee ». Meme transaction que la validation du ticket.
	 *
	 * @param  DoliDB  $db     Base
	 * @param  User    $user   Utilisateur
	 * @param  Facture $ticket Ticket
	 * @return int             <0 erreur, >=0 nombre de colis remis
	 */
	public static function onTicketValidated($db, $user, Facture $ticket)
	{
		global $conf;
		if ((string) $ticket->module_source !== 'takepos' || (int) $ticket->type == Facture::TYPE_DEPOSIT || (int) $ticket->type == Facture::TYPE_CREDIT_NOTE) {
			return 0;
		}
		$ids = array();
		$resql = $db->query("SELECT fk_source FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $ticket->id)." AND targettype = 'facture' AND sourcetype = 'shipping'");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$ids[] = (int) $o->fk_source;
		}
		$n = 0;
		foreach ($ids as $shipid) {
			$exp = new Expedition($db);
			if ($exp->fetch($shipid) <= 0 || (int) $exp->status != Expedition::STATUS_DRAFT) {
				continue;
			}
			$sav = getDolGlobalString('STOCK_CALCULATE_ON_SHIPMENT');
			$conf->global->STOCK_CALCULATE_ON_SHIPMENT = 0;	// le ticket de caisse a deja sorti le stock
			$r = $exp->valid($user);
			$conf->global->STOCK_CALCULATE_ON_SHIPMENT = $sav;
			if ($r <= 0) {
				dol_syslog('advancedtakepos pickup: validation of shipment '.$shipid.' failed: '.$exp->error, LOG_ERR);
				return -1;
			}
			$exp->fetch($exp->id);
			if ($exp->setClosed() < 0) {
				dol_syslog('advancedtakepos pickup: closing of shipment '.$shipid.' failed: '.$exp->error, LOG_ERR);
				return -1;
			}
			$n++;
			$cmdid = self::orderOf($db, $shipid);
			$cmd = new Commande($db);
			if ($cmdid > 0 && $cmd->fetch($cmdid) > 0 && (int) $cmd->status == Commande::STATUS_CLOSED && empty($cmd->billed)) {
				if ($cmd->classifyBilled($user) < 0) {
					dol_syslog('advancedtakepos pickup: classifyBilled of order '.$cmdid.' failed: '.$cmd->error, LOG_ERR);
					return -1;
				}
			}
		}
		return $n;
	}

	/**
	 * Contexte du panier : colis charges sur le ticket (ligne d'information, annulation) et lignes d'acompte deduites.
	 *
	 * @param  DoliDB    $db     Base
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket affiche
	 * @return array<string,mixed>
	 */
	public static function panelCtx($db, $langs, Facture $ticket)
	{
		$ctx = array('facid' => (int) $ticket->id, 'draft' => ((int) $ticket->status == Facture::STATUS_DRAFT) ? 1 : 0, 'parcels' => array(), 'deducted' => array(), 'picked' => array());
		$resql = $db->query("SELECT fk_source FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $ticket->id)." AND targettype = 'facture' AND sourcetype = 'shipping'");
		$ids = array();
		while ($resql && ($o = $db->fetch_object($resql))) {
			$ids[] = (int) $o->fk_source;
		}
		$products = array();
		foreach ($ids as $shipid) {
			$exp = new Expedition($db);
			if ($exp->fetch($shipid) <= 0) {
				continue;
			}
			$cmdid = self::orderOf($db, $shipid);
			$cmdref = '';
			$resql = $db->query("SELECT ref FROM ".MAIN_DB_PREFIX."commande WHERE rowid = ".((int) $cmdid));
			if ($resql && ($o = $db->fetch_object($resql))) {
				$cmdref = (string) $o->ref;
			}
			foreach ($exp->lines as $sl) {
				$products[(int) $sl->fk_product] = $cmdref;
			}
			$ctx['parcels'][] = array('id' => (int) $exp->id, 'ref' => ((int) $exp->status == Expedition::STATUS_DRAFT) ? '' : (string) $exp->ref,
				'status' => (int) $exp->status, 'order' => $cmdref);
		}
		foreach ((array) $ticket->lines as $l) {
			if (!empty($l->fk_remise_except)) {
				$resql = $db->query("SELECT f.ref FROM ".MAIN_DB_PREFIX."societe_remise_except as re INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = re.fk_facture_source"
					." WHERE re.rowid = ".((int) $l->fk_remise_except)." AND f.type = ".Facture::TYPE_DEPOSIT);
				if ($resql && ($o = $db->fetch_object($resql))) {
					$ctx['deducted'][(string) $l->id] = (string) $o->ref;
				}
			} elseif ($ids && (int) $l->fk_product > 0 && isset($products[(int) $l->fk_product])) {
				$ctx['picked'][(string) $l->id] = $products[(int) $l->fk_product];
			}
		}
		return $ctx;
	}

	/**
	 * Ticket imprime (hook TakeposReceipt) : les lignes de credit d'acompte, que takepos/receipt.php imprime « (DEPOSIT) »,
	 * prennent en memoire un libelle lisible « Acompte AC... deduit (commande CO...) ». Rien n'est ecrit en base : la
	 * description (DEPOSIT) reste celle que le coeur reconnait (PDF, comptabilite).
	 *
	 * @param  DoliDB    $db     Base
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket
	 * @return void
	 */
	public static function receiptLabels($db, $langs, Facture $ticket)
	{
		foreach ((array) $ticket->lines as $l) {
			if (empty($l->fk_remise_except) || !empty($l->product_label) || trim((string) $l->desc) !== '(DEPOSIT)') {
				continue;
			}
			$sql = "SELECT f.rowid, f.ref FROM ".MAIN_DB_PREFIX."societe_remise_except as re INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = re.fk_facture_source";
			$sql .= " WHERE re.rowid = ".((int) $l->fk_remise_except)." AND f.type = ".Facture::TYPE_DEPOSIT;
			$resql = $db->query($sql);
			$o = $resql ? $db->fetch_object($resql) : null;
			if (!$o) {
				continue;
			}
			$cmdref = '';
			$deps = array();
			$resql = $db->query("SELECT c.ref FROM ".MAIN_DB_PREFIX."commande as c WHERE c.rowid IN (SELECT fk_source FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $o->rowid)
				." AND targettype = 'facture' AND sourcetype = 'commande' UNION SELECT fk_target FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $o->rowid)
				." AND sourcetype = 'facture' AND targettype = 'commande')");
			if ($resql && ($c = $db->fetch_object($resql))) {
				$cmdref = (string) $c->ref;
			}
			$l->desc = dol_escape_htmltag($cmdref !== '' ? $langs->transnoentitiesnoconv('AdvTakeposPuReceiptDeposit', $o->ref, $cmdref)
				: $langs->transnoentitiesnoconv('AdvTakeposPuReceiptDepositNoOrder', $o->ref));
		}
	}
}
