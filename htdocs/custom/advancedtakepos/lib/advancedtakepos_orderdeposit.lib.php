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
 * \file    lib/advancedtakepos_orderdeposit.lib.php
 * \ingroup advancedtakepos
 * \brief   Commande + acompte en caisse (option ADVANCEDTAKEPOS_ORDER_DEPOSIT).
 *
 * Au comptoir, les lignes « a commander » du ticket partent dans une commande client et le client verse un acompte :
 * - create()  : commande BROUILLON avec les lignes choisies (retirees du ticket), facture d'acompte BROUILLON liee a la
 *               commande (lien natif commande -> facture) et au ticket (lien acompte -> ticket, pour la retrouver) ;
 * - cancel()  : tant que rien n'est valide, remet les lignes sur le ticket et supprime les deux brouillons ;
 * - confirm() : juste avant le premier reglement, valide la commande (CO...) et l'acompte avec la numerotation des
 *               acomptes (AC...), marque caisse et terminal des sa creation (sinon la cloture certifiee ne le voit pas) ;
 * - le reglement se fait dans la fenetre Reglement de TakePOS (pay.php), sur le total ticket + acompte (crochet
 *   completePayment du module, payCtx()), puis par takepos/invoice.php (action valid) pour le ticket puis l'acompte ;
 * - panelCtx() : ce que le panier affiche (pastilles hors stock, lignes commandees, ligne d'acompte) ;
 * - convertToCredit() (trigger BILL_PAYED) : l'acompte regle devient un credit du client, comme Paiement::create(..., 1),
 *   que le reglement de caisse n'appelle pas avec closepaidinvoices.
 * Prouve en transaction annulee sur l'erpdev Argonaute le 02/12/2026 (phase 1).
 */

require_once DOL_DOCUMENT_ROOT.'/compta/facture/class/facture.class.php';
require_once DOL_DOCUMENT_ROOT.'/commande/class/commande.class.php';
require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
require_once DOL_DOCUMENT_ROOT.'/core/class/discount.class.php';

/**
 * Commande + acompte en caisse
 */
class AdvtpOrderDeposit
{
	/**
	 * Option active (et modules Commandes + Factures actifs) ?
	 *
	 * @return bool
	 */
	public static function enabled()
	{
		return getDolGlobalInt('ADVANCEDTAKEPOS_ORDER_DEPOSIT') == 1 && isModEnabled('commande') && isModEnabled('facture');
	}

	/**
	 * Droits du vendeur : caisse, commandes et factures en creation.
	 *
	 * @param  User $user Utilisateur
	 * @return bool
	 */
	public static function userCan($user)
	{
		return is_object($user) && $user->hasRight('takepos', 'run') && $user->hasRight('commande', 'creer') && $user->hasRight('facture', 'creer');
	}

	/**
	 * Pourcentage d'acompte propose (1 a 100, 30 par defaut).
	 *
	 * @return int
	 */
	public static function percent()
	{
		$p = getDolGlobalInt('ADVANCEDTAKEPOS_DEPOSIT_PERCENT', 30);
		return ($p >= 1 && $p <= 100) ? $p : 30;
	}

	/**
	 * Caisse de la session.
	 *
	 * @return string
	 */
	public static function terminal()
	{
		return isset($_SESSION['takeposterminal']) ? (string) $_SESSION['takeposterminal'] : '';
	}

	/**
	 * Ticket de la place (brouillon (PROV-POS<caisse>-<place>)), ou facture demandee si elle appartient a cette caisse.
	 *
	 * @param  DoliDB  $db        Base
	 * @param  string  $term      Caisse
	 * @param  string  $place     Place
	 * @param  int     $invoiceid Facture affichee (0 = celle de la place)
	 * @return Facture|null
	 */
	public static function ticket($db, $term, $place, $invoiceid = 0)
	{
		$t = new Facture($db);
		if ($invoiceid > 0) {
			if ($t->fetch($invoiceid) > 0 && (string) $t->module_source === 'takepos' && (string) $t->pos_source === (string) $term && (int) $t->type != Facture::TYPE_DEPOSIT) {
				return $t;
			}
			return null;
		}
		if ($place === '' || $term === '') {
			return null;
		}
		return ($t->fetch(0, '(PROV-POS'.$term.'-'.$place.')') > 0) ? $t : null;
	}

	/**
	 * Acompte en attente lie au ticket (lien acompte -> ticket pose par create()).
	 *
	 * @param  DoliDB $db       Base
	 * @param  int    $ticketid Ticket
	 * @return int              Id de l'acompte, 0 s'il n'y en a pas
	 */
	public static function depositIdOf($db, $ticketid)
	{
		if ($ticketid <= 0) {
			return 0;
		}
		// add_object_linked() pose l'objet passe en SOURCE et l'appelant (le ticket) en CIBLE : acompte -> ticket.
		$sql = "SELECT f.rowid FROM ".MAIN_DB_PREFIX."element_element as ee";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = ee.fk_source";
		$sql .= " WHERE ee.fk_target = ".((int) $ticketid)." AND ee.targettype = 'facture' AND ee.sourcetype = 'facture'";
		$sql .= " AND f.type = ".Facture::TYPE_DEPOSIT." AND f.module_source = 'takepos'";
		$sql .= " ORDER BY f.rowid DESC";
		$resql = $db->query($sql);
		if ($resql && ($o = $db->fetch_object($resql))) {
			return (int) $o->rowid;
		}
		return 0;
	}

	/**
	 * Acompte en attente sur le ticket. Un ticket brouillon dont l'acompte est deja regle (toutes ses lignes etaient
	 * commandees : le brouillon vide resservira a la vente suivante de la place) est detache de l'acompte.
	 *
	 * @param  DoliDB  $db     Base
	 * @param  Facture $ticket Ticket
	 * @return int             Id de l'acompte, 0 sinon
	 */
	public static function pendingFor($db, Facture $ticket)
	{
		$depid = self::depositIdOf($db, $ticket->id);
		if ($depid > 0 && (int) $ticket->status == Facture::STATUS_DRAFT) {
			$resql = $db->query("SELECT paye FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".((int) $depid));
			$o = $resql ? $db->fetch_object($resql) : null;
			if ($o && !empty($o->paye)) {
				$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $depid)." AND sourcetype = 'facture' AND fk_target = ".((int) $ticket->id)." AND targettype = 'facture'");
				$cmdid = self::orderIdOf($db, $depid);
				if ($cmdid > 0) {
					$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $ticket->id)." AND sourcetype = 'facture' AND fk_target = ".((int) $cmdid)." AND targettype = 'commande'");
				}
				return 0;
			}
		}
		return $depid;
	}

	/**
	 * Commande liee a un acompte (lien natif, dans un sens ou dans l'autre : les acomptes repris de Kezia sont lies
	 * facture -> commande).
	 *
	 * @param  DoliDB $db    Base
	 * @param  int    $depid Acompte
	 * @return int           Id de la commande, 0 sinon
	 */
	public static function orderIdOf($db, $depid)
	{
		$sql = "SELECT fk_source as id FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $depid)." AND targettype = 'facture' AND sourcetype = 'commande'";
		$sql .= " UNION SELECT fk_target as id FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $depid)." AND sourcetype = 'facture' AND targettype = 'commande'";
		$resql = $db->query($sql);
		if ($resql && ($o = $db->fetch_object($resql))) {
			return (int) $o->id;
		}
		return 0;
	}

	/**
	 * Commande SANS acompte passee sur le ticket brouillon (lien ticket -> commande pose par create(), aucun acompte lie au
	 * ticket). Elle est validee des sa creation ; tant que la vente est en cours, le panier la montre et elle peut etre annulee.
	 * Un brouillon reutilise pour un autre client (ou dont la commande n'est plus « validee ») est detache de la commande.
	 *
	 * @param  DoliDB  $db     Base
	 * @param  Facture $ticket Ticket
	 * @return int             Id de la commande, 0 sinon
	 */
	public static function pendingOrderFor($db, Facture $ticket)
	{
		if ((int) $ticket->id <= 0 || (int) $ticket->status != Facture::STATUS_DRAFT || (int) $ticket->type == Facture::TYPE_DEPOSIT
			|| self::depositIdOf($db, $ticket->id) > 0) {
			return 0;
		}
		$sql = "SELECT c.rowid, c.fk_soc, c.fk_statut FROM ".MAIN_DB_PREFIX."element_element as ee INNER JOIN ".MAIN_DB_PREFIX."commande as c ON c.rowid = ee.fk_target";
		$sql .= " WHERE ee.fk_source = ".((int) $ticket->id)." AND ee.sourcetype = 'facture' AND ee.targettype = 'commande' AND c.module_source = 'takepos'";
		$sql .= " ORDER BY ee.rowid DESC";
		$resql = $db->query($sql);
		$o = $resql ? $db->fetch_object($resql) : null;
		if (!$o) {
			return 0;
		}
		if ((int) $o->fk_statut != Commande::STATUS_VALIDATED || (int) $o->fk_soc != (int) $ticket->socid) {
			$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $ticket->id)." AND sourcetype = 'facture' AND fk_target = ".((int) $o->rowid)." AND targettype = 'commande'");
			return 0;
		}
		return (int) $o->rowid;
	}

	/**
	 * Lignes du ticket, avec le stock de l'entrepot de la caisse et le droit d'etre commandees.
	 *
	 * @param  DoliDB  $db     Base
	 * @param  Facture $ticket Ticket brouillon
	 * @param  string  $term   Caisse
	 * @return array<int,array<string,mixed>>
	 */
	public static function lines($db, Facture $ticket, $term)
	{
		$wh = getDolGlobalInt('CASHDESK_ID_WAREHOUSE'.$term);
		$gvprod = isModEnabled('giftvoucher') ? getDolGlobalInt('GIFTVOUCHER_PRODUCT_ID') : 0;
		$parents = array();
		foreach ($ticket->lines as $l) {
			if ((int) $l->fk_parent_line > 0) {
				$parents[(int) $l->fk_parent_line] = 1;
			}
		}
		$sav = array();
		$resql = $db->query("SHOW COLUMNS FROM ".MAIN_DB_PREFIX."facturedet_extrafields LIKE 'sav_dossierdet'");
		if ($resql && $db->num_rows($resql)) {
			$resql = $db->query("SELECT e.fk_object FROM ".MAIN_DB_PREFIX."facturedet_extrafields as e INNER JOIN ".MAIN_DB_PREFIX."facturedet as d ON d.rowid = e.fk_object WHERE d.fk_facture = ".((int) $ticket->id)." AND e.sav_dossierdet > 0");
			while ($resql && ($o = $db->fetch_object($resql))) {
				$sav[(int) $o->fk_object] = 1;
			}
		}
		// Articles d'un colis de commande charge sur le ticket (Retrait commande) : deja commandes, jamais recommandes.
		$picked = array();
		$resql = $db->query("SELECT DISTINCT cd.fk_product FROM ".MAIN_DB_PREFIX."element_element as ee INNER JOIN ".MAIN_DB_PREFIX."expeditiondet as ed ON ed.fk_expedition = ee.fk_source"
			." INNER JOIN ".MAIN_DB_PREFIX."commandedet as cd ON cd.rowid = ed.fk_elementdet WHERE ee.fk_target = ".((int) $ticket->id)." AND ee.targettype = 'facture' AND ee.sourcetype = 'shipping'");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$picked[(int) $o->fk_product] = 1;
		}
		$out = array();
		foreach ($ticket->lines as $l) {
			$reason = '';
			if (!empty($l->fk_remise_except) || (float) $l->total_ttc <= 0) {
				$reason = 'credit';
			} elseif ((int) $l->special_code != 0 || (int) $l->fk_parent_line > 0 || isset($parents[(int) $l->id])) {
				$reason = 'special';
			} elseif ($gvprod > 0 && (int) $l->fk_product == $gvprod) {
				$reason = 'voucher';
			} elseif (isset($sav[(int) $l->id])) {
				$reason = 'sav';
			} elseif ((int) $l->fk_product > 0 && isset($picked[(int) $l->fk_product])) {
				$reason = 'pickup';
			}
			$stock = null;
			if ((int) $l->fk_product > 0 && (int) $l->product_type == 0) {
				if ($wh > 0) {
					$resql = $db->query("SELECT reel FROM ".MAIN_DB_PREFIX."product_stock WHERE fk_product = ".((int) $l->fk_product)." AND fk_entrepot = ".((int) $wh));
					$o = $resql ? $db->fetch_object($resql) : null;
					$stock = $o ? (float) $o->reel : 0.0;
				} else {
					$resql = $db->query("SELECT stock FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".((int) $l->fk_product));
					$o = $resql ? $db->fetch_object($resql) : null;
					$stock = $o ? (float) $o->stock : 0.0;
				}
			}
			$label = !empty($l->product_label) ? $l->product_label : dol_string_nohtmltag((string) $l->desc);
			$out[] = array(
				'id' => (int) $l->id,
				'label' => dol_trunc($label, 80),
				'ref' => (string) $l->product_ref,
				'qty' => (float) $l->qty,
				'total_ttc' => (float) price2num($l->total_ttc, 'MT'),
				'type' => (int) $l->product_type,
				'stock' => $stock,
				'eligible' => ($reason === ''),
				'reason' => $reason,
				// Proposee d'office : produit stocke dont le stock de la caisse ne couvre pas la quantite.
				'suggest' => ($reason === '' && $stock !== null && $stock < (float) $l->qty),
			);
		}
		return $out;
	}

	/**
	 * Modes de paiement de la caisse, comme takepos/pay.php (compte bancaire defini pour la caisse), sauf le bon
	 * d'achat (il passe par son scan).
	 *
	 * @param  DoliDB    $db    Base
	 * @param  Translate $langs Langues
	 * @param  string    $term  Caisse
	 * @return array<int,array<string,string>>
	 */
	public static function payModes($db, $langs, $term)
	{
		global $mysoc;
		$gvmode = isModEnabled('giftvoucher') ? getDolGlobalInt('GIFTVOUCHER_PAYMENT_MODE_ID') : 0;
		$sql = "SELECT id, code, libelle as label FROM ".MAIN_DB_PREFIX."c_paiement WHERE entity IN (".getEntity('c_paiement').") AND active = 1";
		if (function_exists('isALNERunningVersion') && isALNERunningVersion() && is_object($mysoc) && $mysoc->country_code == 'FR') {
			$sql .= " AND code IN ('LIQ', 'CB', 'CHQ')";
		}
		$sql .= " ORDER BY libelle";
		$out = array();
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			if ($gvmode > 0 && (int) $o->id == $gvmode) {
				continue;
			}
			$key = ($o->code == 'LIQ' ? 'CASH' : ($o->code == 'CHQ' ? 'CHEQUE' : $o->code));
			$ok = getDolGlobalInt('CASHDESK_ID_BANKACCOUNT_'.$key.$term) > 0 || (!isModEnabled('bank') && in_array($o->code, array('LIQ', 'CB')));
			if (!$ok) {
				continue;
			}
			$short = $langs->transnoentitiesnoconv('PaymentTypeShort'.$o->code);
			$out[] = array('code' => (string) $o->code, 'label' => ($short !== 'PaymentTypeShort'.$o->code ? $short : (string) $o->label));
		}
		// Especes, carte, cheque en tete, dans cet ordre.
		usort($out, function ($a, $b) {
			$rank = array('LIQ' => 0, 'CB' => 1, 'CHQ' => 2);
			$ra = isset($rank[$a['code']]) ? $rank[$a['code']] : 9;
			$rb = isset($rank[$b['code']]) ? $rank[$b['code']] : 9;
			return $ra == $rb ? strcmp($a['label'], $b['label']) : $ra - $rb;
		});
		return $out;
	}

	/**
	 * Reste a payer d'une facture (brouillon : son total).
	 *
	 * @param  Facture $f Facture
	 * @return float
	 */
	public static function remain(Facture $f)
	{
		if ((int) $f->status == Facture::STATUS_DRAFT) {
			return (float) price2num($f->total_ttc, 'MT');
		}
		if (!empty($f->paye)) {
			return 0.0;
		}
		return (float) price2num($f->getRemainToPay(), 'MT');
	}

	/**
	 * Etat du parcours pour la vente affichee.
	 *
	 * @param  DoliDB    $db     Base
	 * @param  User      $user   Utilisateur
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket
	 * @param  string    $term   Caisse
	 * @return array<string,mixed>
	 */
	public static function state($db, $user, $langs, Facture $ticket, $term)
	{
		$soc = new Societe($db);
		$soc->fetch($ticket->socid);
		$out = array(
			'ok' => true,
			'ticket' => array(
				'id' => (int) $ticket->id, 'ref' => (string) $ticket->ref, 'status' => (int) $ticket->status,
				'total' => (float) price2num($ticket->total_ttc, 'MT'), 'remain' => self::remain($ticket), 'nblines' => count($ticket->lines),
			),
			'customer' => array('id' => (int) $ticket->socid, 'name' => (string) $soc->name, 'phone' => (string) ($soc->phone ? $soc->phone : $soc->phone_mobile),
				'isdefault' => ((int) $ticket->socid <= 0 || (int) $ticket->socid == getDolGlobalInt('CASHDESK_ID_THIRDPARTY'.$term)) ? 1 : 0),
			'deposit' => null,
			'order' => null,
			'lines' => array(),
			'percent' => self::percent(),
			'modes' => self::payModes($db, $langs, $term),
		);
		$depid = self::pendingFor($db, $ticket);
		if ($depid > 0) {
			$dep = new Facture($db);
			$dep->fetch($depid);
			$out['deposit'] = array('id' => (int) $dep->id, 'ref' => (string) $dep->ref, 'status' => (int) $dep->status,
				'total' => (float) price2num($dep->total_ttc, 'MT'), 'remain' => self::remain($dep), 'paid' => empty($dep->paye) ? 0 : 1);
			$cmdid = self::orderIdOf($db, $depid);
			if ($cmdid > 0) {
				$cmd = new Commande($db);
				$cmd->fetch($cmdid);
				$ol = array();
				foreach ($cmd->lines as $l) {
					$ol[] = array('label' => dol_trunc(!empty($l->product_label) ? $l->product_label : dol_string_nohtmltag((string) $l->desc), 80),
						'qty' => (float) $l->qty, 'total_ttc' => (float) price2num($l->total_ttc, 'MT'));
				}
				$out['order'] = array('id' => (int) $cmd->id, 'ref' => (string) $cmd->ref, 'status' => (int) $cmd->status,
					'total' => (float) price2num($cmd->total_ttc, 'MT'), 'lines' => $ol);
			}
		} elseif ((int) $ticket->status == Facture::STATUS_DRAFT) {
			$cmdid = self::pendingOrderFor($db, $ticket);
			if ($cmdid > 0) {
				$cmd = new Commande($db);
				$cmd->fetch($cmdid);
				$out['order'] = array('id' => (int) $cmd->id, 'ref' => (string) $cmd->ref, 'status' => (int) $cmd->status,
					'total' => (float) price2num($cmd->total_ttc, 'MT'), 'nodeposit' => 1);
			}
			$out['lines'] = self::lines($db, $ticket, $term);
		}
		return $out;
	}

	/**
	 * Reste du de la vente affichee : ticket + acompte encore a regler (version A : l'acompte est une facture AC... a
	 * part, mais il s'encaisse avec le ticket et compte dans le « Total TTC restant du » du panier).
	 *
	 * @param  DoliDB  $db     Base
	 * @param  Facture $ticket Ticket
	 * @return float
	 */
	public static function combinedRemain($db, Facture $ticket)
	{
		$remain = (float) price2num($ticket->getRemainToPay(), 'MT');
		$depid = ((int) $ticket->type != Facture::TYPE_DEPOSIT) ? self::depositIdOf($db, $ticket->id) : 0;
		if ($depid > 0) {
			$dep = new Facture($db);
			if ($dep->fetch($depid) > 0 && empty($dep->paye)) {
				$remain += self::remain($dep);
			}
		}
		return (float) price2num($remain, 'MT');
	}

	/**
	 * Contexte du panier pour l'affichage (js/orderdeposit.js.php, advtpOdRender) :
	 * - oos : lignes d'articles stockes que le stock de l'entrepot de la caisse ne couvre pas (pastille rouge) ;
	 * - dep : acompte lie au ticket, avec les lignes de sa commande (lignes grisees « Passee en commande », ligne
	 *         d'acompte affichee sous le ticket ; une fois regle, ligne d'information et impression du recu).
	 *
	 * @param  DoliDB    $db     Base
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket affiche
	 * @param  string    $term   Caisse
	 * @return array<string,mixed>
	 */
	public static function panelCtx($db, $langs, Facture $ticket, $term)
	{
		$ctx = array('facid' => (int) $ticket->id, 'draft' => ((int) $ticket->status == Facture::STATUS_DRAFT) ? 1 : 0, 'oos' => array(), 'dep' => null, 'docs' => null,
			'isdep' => ((int) $ticket->type == Facture::TYPE_DEPOSIT) ? 1 : 0);
		// Vente validee : acompte et commande lies, montres en haut de la vente avec leurs impressions et l'envoi.
		if (!$ctx['draft']) {
			$ctx['docs'] = self::docsFor($db, $ticket);
		}
		if ((int) $ticket->type == Facture::TYPE_DEPOSIT) {
			return $ctx;
		}
		if ($ctx['draft']) {
			foreach (self::lines($db, $ticket, $term) as $x) {
				if ($x['stock'] !== null && (float) $x['stock'] < (float) $x['qty'] && $x['reason'] !== 'pickup') {
					$ctx['oos'][(string) $x['id']] = (float) $x['stock'];
				}
			}
		}
		$depid = self::pendingFor($db, $ticket);
		if ($depid <= 0) {
			// Commande sans acompte passee pendant cette vente : lignes grisees, ligne de la commande, impression, annulation.
			$cmdid = $ctx['draft'] ? self::pendingOrderFor($db, $ticket) : 0;
			$cmd = new Commande($db);
			if ($cmdid > 0 && $cmd->fetch($cmdid) > 0) {
				$ol = array();
				foreach ($cmd->lines as $l) {
					$ol[] = array('label' => dol_trunc(!empty($l->product_label) ? $l->product_label : dol_string_nohtmltag((string) $l->desc), 80),
						'qty' => (float) $l->qty, 'total' => (float) price2num($l->total_ttc, 'MT'));
				}
				$ctx['ord'] = array('id' => (int) $cmd->id, 'ref' => (string) $cmd->ref, 'total' => (float) price2num($cmd->total_ttc, 'MT'), 'lines' => $ol,
					'cancellable' => self::orderCancellable($db, $cmd->id) ? 1 : 0);
			}
			return $ctx;
		}
		$dep = new Facture($db);
		if ($dep->fetch($depid) <= 0) {
			return $ctx;
		}
		$cmd = new Commande($db);
		$cmdid = self::orderIdOf($db, $depid);
		$order = null;
		$cmdttc = 0.0;
		if ($cmdid > 0 && $cmd->fetch($cmdid) > 0) {
			$cmdttc = (float) price2num($cmd->total_ttc, 'MT');
			$ol = array();
			foreach ($cmd->lines as $l) {
				$ol[] = array('label' => dol_trunc(!empty($l->product_label) ? $l->product_label : dol_string_nohtmltag((string) $l->desc), 80),
					'qty' => (float) $l->qty, 'total' => (float) price2num($l->total_ttc, 'MT'));
			}
			$order = array('id' => (int) $cmd->id, 'ref' => preg_match('/^\(PROV/', (string) $cmd->ref) ? '' : (string) $cmd->ref,
				'status' => (int) $cmd->status, 'total' => $cmdttc, 'lines' => $ol);
		}
		$ctx['dep'] = array(
			'id' => (int) $dep->id,
			'ref' => ((int) $dep->status == Facture::STATUS_DRAFT) ? '' : (string) $dep->ref,
			'status' => (int) $dep->status,
			'total' => (float) price2num($dep->total_ttc, 'MT'),
			'remain' => self::remain($dep),
			'paid' => empty($dep->paye) ? 0 : 1,
			'pct' => $cmdttc > 0 ? (int) round(100 * (float) $dep->total_ttc / $cmdttc) : 0,
			'order' => $order,
			'cancellable' => ((int) $dep->status == Facture::STATUS_DRAFT && (!$order || $order['status'] == Commande::STATUS_DRAFT) && $ctx['draft']) ? 1 : 0,
		);
		return $ctx;
	}

	/**
	 * Fenetre Reglement de TakePOS (pay.php) sur un ticket qui porte un acompte non regle : ce qu'il faut pour encaisser
	 * ticket + acompte (total combine, parts, validation de la commande et de l'acompte avant le premier reglement).
	 *
	 * @param  DoliDB  $db     Base
	 * @param  Facture $ticket Ticket de pay.php
	 * @return array<string,mixed>|null  null si le ticket ne porte pas d'acompte a regler
	 */
	public static function payCtx($db, Facture $ticket)
	{
		if ((int) $ticket->type == Facture::TYPE_DEPOSIT || (string) $ticket->module_source !== 'takepos') {
			return null;
		}
		$depid = self::depositIdOf($db, $ticket->id);
		if ($depid <= 0) {
			return null;
		}
		$dep = new Facture($db);
		if ($dep->fetch($depid) <= 0 || !empty($dep->paye)) {
			return null;
		}
		$cmd = new Commande($db);
		$cmdid = self::orderIdOf($db, $depid);
		$cmdok = ($cmdid > 0 && $cmd->fetch($cmdid) > 0);
		$nblines = 0;
		foreach ((array) $ticket->lines as $l) {
			$nblines++;
		}
		return array(
			'ticketid' => (int) $ticket->id,
			'tlines' => $nblines,
			'tstatus' => (int) $ticket->status,
			'tRemain' => self::remain($ticket),
			'tTotal' => (float) price2num($ticket->total_ttc, 'MT'),
			'depid' => (int) $dep->id,
			'depref' => ((int) $dep->status == Facture::STATUS_DRAFT) ? '' : (string) $dep->ref,
			'dRemain' => self::remain($dep),
			'dTotal' => (float) price2num($dep->total_ttc, 'MT'),
			'needConfirm' => ((int) $dep->status == Facture::STATUS_DRAFT || ($cmdok && (int) $cmd->status == Commande::STATUS_DRAFT)) ? 1 : 0,
			'orderref' => ($cmdok && !preg_match('/^\(PROV/', (string) $cmd->ref)) ? (string) $cmd->ref : '',
		);
	}

	/**
	 * Cree la commande et l'acompte BROUILLONS a partir des lignes choisies du ticket.
	 *
	 * @param  DoliDB          $db      Base
	 * @param  User            $user    Utilisateur
	 * @param  Translate       $langs   Langues
	 * @param  Facture         $ticket  Ticket brouillon
	 * @param  string          $term    Caisse
	 * @param  array<int,int>  $lineids Lignes a commander
	 * @param  float           $amount  Acompte TTC voulu
	 * @return array<string,mixed>      ok / error
	 */
	public static function create($db, $user, $langs, Facture $ticket, $term, $lineids, $amount)
	{
		if ((int) $ticket->status != Facture::STATUS_DRAFT) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrNotDraft'));
		}
		if ((int) $ticket->socid <= 0 || (int) $ticket->socid == getDolGlobalInt('CASHDESK_ID_THIRDPARTY'.$term)) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrCustomer'));
		}
		if (self::pendingFor($db, $ticket) > 0) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrPending'));
		}
		if (self::pendingOrderFor($db, $ticket) > 0) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrPendingOrder'));
		}
		$info = array();
		foreach (self::lines($db, $ticket, $term) as $x) {
			$info[$x['id']] = $x;
		}
		$chosen = array();
		$orderttc = 0.0;
		foreach ($ticket->lines as $l) {
			if (in_array((int) $l->id, $lineids, true)) {
				if (empty($info[(int) $l->id]['eligible'])) {
					return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrLine'));
				}
				$chosen[] = $l;
				$orderttc += (float) $l->total_ttc;
			}
		}
		$orderttc = (float) price2num($orderttc, 'MT');
		if (!$chosen || count($chosen) != count($lineids)) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrNoLine'));
		}
		$amount = (float) price2num($amount, 'MT');
		// 0 = commande sans acompte (bons clients, certains produits : au choix du vendeur).
		if ($amount < 0 || $amount > $orderttc) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrAmountNoDep', price($orderttc)));
		}
		$nodep = ($amount == 0);

		$db->begin();
		$error = '';
		// 1) Commande brouillon, marquee caisse/terminal (champs natifs). Jamais de ref_ext : PichiSync enverrait vers le site
		//    toute commande dont le ref_ext est un numero.
		$cmd = new Commande($db);
		$cmd->socid = $ticket->socid;
		$cmd->date = dol_now();
		$cmd->date_commande = $cmd->date;
		$cmd->module_source = 'takepos';
		$cmd->pos_source = $term;
		$cmd->note_private = $langs->transnoentitiesnoconv('AdvTakeposOdOrderNote', $term);
		if ($nodep) {
			$cmd->note_private .= "\n".$langs->transnoentitiesnoconv('AdvTakeposOdOrderNoteNoDeposit', $user->getFullName($langs));
		}
		if ($cmd->create($user) <= 0) {
			$error = $cmd->error ? $cmd->error : implode(', ', $cmd->errors);
		}
		foreach ($chosen as $l) {
			if ($error) {
				break;
			}
			$tva = $l->tva_tx.($l->vat_src_code ? ' ('.$l->vat_src_code.')' : '');
			$r = $cmd->addline($l->desc, $l->subprice, $l->qty, $tva, $l->localtax1_tx, $l->localtax2_tx, $l->fk_product, $l->remise_percent, 0, 0, 'HT', 0, '', '', $l->product_type, -1, 0, 0, $l->fk_fournprice, $l->pa_ht, '', array(), $l->fk_unit);
			if ($r <= 0) {
				$error = $cmd->error ? $cmd->error : 'addline';
			}
		}
		if (!$error) {
			$cmd->fetch($cmd->id);
		}
		// Sans acompte : rien a encaisser pour la commande, elle est validee tout de suite (CO...) ; ticket -> commande, lignes
		// retirees du ticket. Elle reste annulable depuis le panier tant que la vente est en cours (cancel()).
		if ($nodep) {
			if (!$error && $cmd->valid($user, 0) <= 0) {
				$error = $cmd->error ? $cmd->error : implode(', ', $cmd->errors);
			}
			if (!$error && $cmd->add_object_linked('facture', $ticket->id) <= 0) {
				$error = $cmd->error ? $cmd->error : 'link';
			}
			foreach ($chosen as $l) {
				if ($error) {
					break;
				}
				if ($ticket->deleteLine($l->id) <= 0) {
					$error = $ticket->error ? $ticket->error : 'deleteline';
				}
			}
			if ($error) {
				$db->rollback();
				return array('ok' => false, 'error' => $error);
			}
			$db->commit();
			$cmd->fetch($cmd->id);
			return array('ok' => true, 'order' => (string) $cmd->ref, 'orderid' => (int) $cmd->id, 'nodeposit' => 1, 'deposit_total' => 0);
		}
		// 2) Acompte brouillon, marque caisse/terminal DES sa creation (la cloture certifiee lit le journal pris a la
		//    validation), lie a la commande. Une ligne par taux de TVA, en TTC, la derniere absorbe l'arrondi.
		$dep = new Facture($db);
		if (!$error) {
			$dep->socid = $ticket->socid;
			$dep->type = Facture::TYPE_DEPOSIT;
			$dep->date = dol_now();
			$dep->module_source = 'takepos';
			$dep->pos_source = $term;
			$dep->linked_objects = array('commande' => $cmd->id);
			$dep->note_private = $langs->transnoentitiesnoconv('AdvTakeposOdDepositNote', $term);
			$dep->model_pdf = getDolGlobalString('FACTURE_ADDON_PDF', 'sponge');
			// Vendeur du ticket (module takeposvendeur) : l'acompte compte dans le Z et les ventes par vendeur.
			if (!empty($ticket->array_options['options_fk_vendeur'])) {
				$dep->array_options['options_fk_vendeur'] = $ticket->array_options['options_fk_vendeur'];
			}
			if ($dep->create($user) <= 0) {
				$error = $dep->error ? $dep->error : implode(', ', $dep->errors);
			}
		}
		if (!$error) {
			$buckets = array();
			foreach ($cmd->lines as $l) {
				$k = $l->tva_tx.($l->vat_src_code ? ' ('.$l->vat_src_code.')' : '');
				$buckets[$k] = (isset($buckets[$k]) ? $buckets[$k] : 0) + (float) $l->total_ttc;
			}
			$cmdttc = (float) price2num($cmd->total_ttc, 'MT');
			$rest = $amount;
			$n = count($buckets);
			$i = 0;
			$pct = $cmdttc > 0 ? round(100 * $amount / $cmdttc) : 0;
			$label = $langs->transnoentitiesnoconv('AdvTakeposOdDepositLine', $pct, $cmd->ref);
			foreach ($buckets as $k => $ttc) {
				$i++;
				$share = ($i == $n) ? $rest : (float) price2num($cmdttc > 0 ? $amount * $ttc / $cmdttc : 0, 'MT');
				$rest = (float) price2num($rest - $share, 'MT');
				if ($share <= 0) {
					continue;
				}
				$r = $dep->addline($label, 0, 1, $k, 0, 0, getDolGlobalInt('INVOICE_PRODUCTID_DEPOSIT'), 0, '', '', 0, 0, 0, 'TTC', $share, 0, -1, 0, 'commande', 0);
				if ($r <= 0) {
					$error = $dep->error ? $dep->error : 'addline';
					break;
				}
			}
		}
		// 3) Lien acompte -> ticket (pour le retrouver au reglement), puis lignes retirees du ticket.
		if (!$error && $ticket->add_object_linked('facture', $dep->id) <= 0) {
			$error = $ticket->error ? $ticket->error : 'link';
		}
		// Lien ticket -> commande, pour que chaque fiche montre les deux autres pieces. Dans CE sens (ticket en source) : les
		// regles du workflow qui classent la commande « Facturee » (WORKFLOW_INVOICE_AMOUNT / WORKFLOW_SUM_INVOICES_...) ne
		// lisent que les liens commande -> facture ; le ticket du comptoir ne compte donc pas dans la facturation de la commande.
		if (!$error && $cmd->add_object_linked('facture', $ticket->id) <= 0) {
			$error = $cmd->error ? $cmd->error : 'link';
		}
		foreach ($chosen as $l) {
			if ($error) {
				break;
			}
			if ($ticket->deleteLine($l->id) <= 0) {
				$error = $ticket->error ? $ticket->error : 'deleteline';
			}
		}
		if ($error) {
			$db->rollback();
			return array('ok' => false, 'error' => $error);
		}
		$db->commit();
		$dep->fetch($dep->id);
		return array('ok' => true, 'order' => (string) $cmd->ref, 'deposit_total' => (float) price2num($dep->total_ttc, 'MT'));
	}

	/**
	 * Annule une commande + acompte pas encore valides : lignes remises sur le ticket, brouillons supprimes.
	 *
	 * @param  DoliDB    $db     Base
	 * @param  User      $user   Utilisateur
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket
	 * @return array<string,mixed>
	 */
	public static function cancel($db, $user, $langs, Facture $ticket)
	{
		$depid = self::depositIdOf($db, $ticket->id);
		if ($depid <= 0) {
			return self::cancelNoDeposit($db, $user, $langs, $ticket);
		}
		$dep = new Facture($db);
		$dep->fetch($depid);
		$cmd = new Commande($db);
		$cmdid = self::orderIdOf($db, $depid);
		if ($cmdid > 0) {
			$cmd->fetch($cmdid);
		}
		if ((int) $dep->status != Facture::STATUS_DRAFT || ($cmdid > 0 && (int) $cmd->status != Commande::STATUS_DRAFT) || (int) $ticket->status != Facture::STATUS_DRAFT) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrCancelValidated'));
		}
		$db->begin();
		$error = '';
		if ($cmdid > 0) {
			foreach ($cmd->lines as $l) {
				$tva = $l->tva_tx.($l->vat_src_code ? ' ('.$l->vat_src_code.')' : '');
				$r = $ticket->addline($l->desc, $l->subprice, $l->qty, $tva, $l->localtax1_tx, $l->localtax2_tx, $l->fk_product, $l->remise_percent, '', '', 0, 0, 0, 'HT', 0, $l->product_type, -1, 0, '', 0, 0, $l->fk_fournprice, $l->pa_ht, '', array(), 100, 0, $l->fk_unit);
				if ($r <= 0) {
					$error = $ticket->error ? $ticket->error : 'addline';
					break;
				}
			}
		}
		if (!$error && $dep->delete($user) <= 0) {
			$error = $dep->error ? $dep->error : 'delete deposit';
		}
		if (!$error && $cmdid > 0 && $cmd->delete($user) <= 0) {
			$error = $cmd->error ? $cmd->error : 'delete order';
		}
		if ($error) {
			$db->rollback();
			return array('ok' => false, 'error' => $error);
		}
		$db->commit();
		return array('ok' => true);
	}

	/**
	 * Commande sans acompte encore annulable depuis la caisse : ni bon d'expedition, ni facture liee autre que des tickets
	 * de caisse brouillons.
	 *
	 * @param  DoliDB $db    Base
	 * @param  int    $cmdid Commande
	 * @return bool
	 */
	public static function orderCancellable($db, $cmdid)
	{
		$resql = $db->query("SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $cmdid)." AND sourcetype = 'commande' AND targettype = 'shipping'");
		$o = $resql ? $db->fetch_object($resql) : null;
		if (!$o || (int) $o->n > 0) {
			return false;
		}
		$sql = "SELECT COUNT(*) as n FROM ".MAIN_DB_PREFIX."facture as f WHERE f.fk_statut > 0 AND f.rowid IN (";
		$sql .= "SELECT fk_target FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $cmdid)." AND sourcetype = 'commande' AND targettype = 'facture'";
		$sql .= " UNION SELECT fk_source FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $cmdid)." AND targettype = 'commande' AND sourcetype = 'facture')";
		$resql = $db->query($sql);
		$o = $resql ? $db->fetch_object($resql) : null;
		return ($o && (int) $o->n == 0);
	}

	/**
	 * Annule la commande sans acompte de la vente en cours : lignes remises sur le ticket, commande passee a l'etat
	 * « Annulee » (elle garde son numero, rien n'est supprime), lien ticket -> commande retire.
	 *
	 * @param  DoliDB    $db     Base
	 * @param  User      $user   Utilisateur
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket brouillon
	 * @return array<string,mixed>
	 */
	public static function cancelNoDeposit($db, $user, $langs, Facture $ticket)
	{
		$cmdid = self::pendingOrderFor($db, $ticket);
		if ($cmdid <= 0) {
			return array('ok' => true);
		}
		$cmd = new Commande($db);
		if ($cmd->fetch($cmdid) <= 0) {
			return array('ok' => false, 'error' => 'Order not found');
		}
		if (!self::orderCancellable($db, $cmdid)) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrCancelShipped'));
		}
		$db->begin();
		$error = '';
		foreach ($cmd->lines as $l) {
			$tva = $l->tva_tx.($l->vat_src_code ? ' ('.$l->vat_src_code.')' : '');
			$r = $ticket->addline($l->desc, $l->subprice, $l->qty, $tva, $l->localtax1_tx, $l->localtax2_tx, $l->fk_product, $l->remise_percent, '', '', 0, 0, 0, 'HT', 0, $l->product_type, -1, 0, '', 0, 0, $l->fk_fournprice, $l->pa_ht, '', array(), 100, 0, $l->fk_unit);
			if ($r <= 0) {
				$error = $ticket->error ? $ticket->error : 'addline';
				break;
			}
		}
		if (!$error && $cmd->cancel($user) <= 0) {
			$error = $cmd->error ? $cmd->error : implode(', ', $cmd->errors);
		}
		if (!$error && !$db->query("DELETE FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $ticket->id)." AND sourcetype = 'facture' AND fk_target = ".((int) $cmdid)." AND targettype = 'commande'")) {
			$error = $db->lasterror();
		}
		if ($error) {
			$db->rollback();
			return array('ok' => false, 'error' => $error);
		}
		$db->commit();
		return array('ok' => true);
	}

	/**
	 * Juste avant le premier reglement : valide la commande (CO...) et l'acompte (AC..., numerotation des acomptes et
	 * pas celle des tickets, qui s'applique a toute facture marquee caisse).
	 *
	 * @param  DoliDB    $db     Base
	 * @param  User      $user   Utilisateur
	 * @param  Translate $langs  Langues
	 * @param  Facture   $ticket Ticket
	 * @return array<string,mixed>
	 */
	public static function confirm($db, $user, $langs, Facture $ticket)
	{
		$depid = self::depositIdOf($db, $ticket->id);
		if ($depid <= 0) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrNoPending'));
		}
		$dep = new Facture($db);
		$dep->fetch($depid);
		$cmdid = self::orderIdOf($db, $depid);
		$cmd = new Commande($db);
		if ($cmdid <= 0 || $cmd->fetch($cmdid) <= 0) {
			return array('ok' => false, 'error' => 'Order not found');
		}
		if ((int) $cmd->socid != (int) $ticket->socid || (int) $dep->socid != (int) $ticket->socid) {
			return array('ok' => false, 'error' => $langs->transnoentitiesnoconv('AdvTakeposOdErrCustomerChanged'));
		}
		if ((int) $cmd->status != Commande::STATUS_DRAFT && (int) $dep->status != Facture::STATUS_DRAFT) {
			return array('ok' => true, 'order' => (string) $cmd->ref, 'deposit' => (string) $dep->ref);
		}
		$db->begin();
		$error = '';
		if ((int) $cmd->status == Commande::STATUS_DRAFT) {
			if ($cmd->valid($user, 0) <= 0) {
				$error = $cmd->error ? $cmd->error : implode(', ', $cmd->errors);
			} else {
				$cmd->fetch($cmd->id);
			}
		}
		if (!$error && (int) $dep->status == Facture::STATUS_DRAFT) {
			// Libelle des lignes avec le numero definitif de la commande (le brouillon portait une reference provisoire).
			$cmdttc = (float) price2num($cmd->total_ttc, 'MT');
			$pct = $cmdttc > 0 ? round(100 * (float) $dep->total_ttc / $cmdttc) : 0;
			$db->query("UPDATE ".MAIN_DB_PREFIX."facturedet SET description = '".$db->escape($langs->transnoentitiesnoconv('AdvTakeposOdDepositLine', $pct, $cmd->ref))."' WHERE fk_facture = ".((int) $dep->id));
			// Vendeur du ticket au moment du reglement (il a pu etre choisi ou change apres la creation).
			if (!empty($ticket->array_options['options_fk_vendeur'])
				&& (empty($dep->array_options['options_fk_vendeur']) || $dep->array_options['options_fk_vendeur'] != $ticket->array_options['options_fk_vendeur'])) {
				$dep->array_options['options_fk_vendeur'] = $ticket->array_options['options_fk_vendeur'];
				if ($dep->insertExtraFields() < 0) {
					$error = $dep->error ? $dep->error : 'extrafields';
				}
			}
			if (!$error) {
				$soc = new Societe($db);
				$soc->fetch($dep->socid);
				$tmp = clone $dep;
				$tmp->module_source = '';
				$num = $tmp->getNextNumRef($soc);
				if (empty($num) || $num == -1) {
					$error = $tmp->error ? $tmp->error : 'NotConfigured';
				} elseif ($dep->validate($user, $num) <= 0) {
					$error = $dep->error ? $dep->error : implode(', ', $dep->errors);
				}
			}
		}
		if (!$error) {
			$dep->fetch($dep->id);
			$db->query("UPDATE ".MAIN_DB_PREFIX."commande SET note_private = '".$db->escape(trim($cmd->note_private."\n".$langs->transnoentitiesnoconv('AdvTakeposOdOrderNoteDeposit', $dep->ref)))."' WHERE rowid = ".((int) $cmd->id));
		}
		if ($error) {
			$db->rollback();
			return array('ok' => false, 'error' => $error);
		}
		$db->commit();
		return array('ok' => true, 'order' => (string) $cmd->ref, 'deposit' => (string) $dep->ref);
	}

	/**
	 * Acompte de caisse regle : credit du client (« (DEPOSIT) », un par taux de TVA), comme Paiement::create(..., 1).
	 * Rien si l'acompte est deja converti. Appele par le trigger BILL_PAYED.
	 *
	 * @param  DoliDB  $db   Base
	 * @param  User    $user Utilisateur
	 * @param  Facture $dep  Acompte
	 * @return int           <0 erreur, 0 rien a faire, >0 credits crees
	 */
	public static function convertToCredit($db, $user, Facture $dep)
	{
		if ((int) $dep->type !== Facture::TYPE_DEPOSIT || (string) $dep->module_source !== 'takepos') {
			return 0;
		}
		$check = new DiscountAbsolute($db);
		$check->fetch(0, $dep->id);
		if (!empty($check->id)) {
			return 0;
		}
		if (empty($dep->lines)) {
			$dep->fetch_lines();
		}
		$buckets = array();
		foreach ($dep->lines as $line) {
			if ((int) $line->product_type == 9 || (float) $line->total_ht == 0) {
				continue;
			}
			$k = $line->tva_tx.'|'.(string) $line->vat_src_code;
			if (!isset($buckets[$k])) {
				$buckets[$k] = array('ht' => 0.0, 'tva' => 0.0, 'ttc' => 0.0, 'mht' => 0.0, 'mtva' => 0.0, 'mttc' => 0.0);
			}
			$buckets[$k]['ht'] += (float) $line->total_ht;
			$buckets[$k]['tva'] += (float) $line->total_tva;
			$buckets[$k]['ttc'] += (float) $line->total_ttc;
			$buckets[$k]['mht'] += (float) $line->multicurrency_total_ht;
			$buckets[$k]['mtva'] += (float) $line->multicurrency_total_tva;
			$buckets[$k]['mttc'] += (float) $line->multicurrency_total_ttc;
		}
		$n = 0;
		foreach ($buckets as $k => $b) {
			list($tva_tx, $vat_src_code) = explode('|', $k, 2);
			$d = new DiscountAbsolute($db);
			$d->description = '(DEPOSIT)';
			$d->fk_soc = $dep->socid;
			$d->socid = $dep->socid;
			$d->fk_facture_source = $dep->id;
			$d->amount_ht = $d->total_ht = abs($b['ht']);
			$d->amount_tva = $d->total_tva = abs($b['tva']);
			$d->amount_ttc = $d->total_ttc = abs($b['ttc']);
			$d->multicurrency_amount_ht = $d->multicurrency_total_ht = abs($b['mht']);
			$d->multicurrency_amount_tva = $d->multicurrency_total_tva = abs($b['mtva']);
			$d->multicurrency_amount_ttc = $d->multicurrency_total_ttc = abs($b['mttc']);
			$d->tva_tx = abs((float) $tva_tx);
			$d->vat_src_code = $vat_src_code;
			if ($d->create($user) < 0) {
				dol_syslog('advancedtakepos: deposit '.$dep->ref.' credit creation failed: '.$d->error, LOG_ERR);
				return -1;
			}
			$n++;
		}
		dol_syslog('advancedtakepos: deposit '.$dep->ref.' converted into '.$n.' credit(s)', LOG_NOTICE);
		return $n;
	}

	/**
	 * Ticket brouillon supprime : la commande et l'acompte encore brouillons qu'il portait sont supprimes avec lui.
	 *
	 * @param  DoliDB  $db     Base
	 * @param  User    $user   Utilisateur
	 * @param  Facture $ticket Ticket supprime
	 * @return int
	 */
	public static function cleanupDrafts($db, $user, Facture $ticket)
	{
		if ((string) $ticket->module_source !== 'takepos' || (int) $ticket->type == Facture::TYPE_DEPOSIT || (int) $ticket->status != Facture::STATUS_DRAFT) {
			return 0;
		}
		$depid = self::depositIdOf($db, $ticket->id);
		if ($depid <= 0) {
			return 0;
		}
		$dep = new Facture($db);
		$dep->fetch($depid);
		$cmd = new Commande($db);
		$cmdid = self::orderIdOf($db, $depid);
		if ($cmdid > 0) {
			$cmd->fetch($cmdid);
		}
		if ((int) $dep->status == Facture::STATUS_DRAFT) {
			$dep->delete($user);
		}
		if ($cmdid > 0 && (int) $cmd->status == Commande::STATUS_DRAFT) {
			$cmd->delete($user);
		}
		return 1;
	}

	/**
	 * Ticket de caisse : bloc « bon de commande » sous la ligne d'un acompte de caisse (lignes commandees, total,
	 * acompte, reste a payer au retrait, mention du reglage). Texte HTML.
	 *
	 * @param  DoliDB    $db    Base
	 * @param  Translate $langs Langues
	 * @param  Facture   $dep   Acompte
	 * @return string
	 */
	public static function receiptBlock($db, $langs, Facture $dep)
	{
		$cmdid = self::orderIdOf($db, $dep->id);
		if ($cmdid <= 0) {
			return '';
		}
		$cmd = new Commande($db);
		if ($cmd->fetch($cmdid) <= 0) {
			return '';
		}
		// Acomptes de la commande (tous ceux qui lui sont lies), pour le reste a payer.
		$deps = 0.0;
		$cmd->fetchObjectLinked();
		if (!empty($cmd->linkedObjects['facture'])) {
			foreach ($cmd->linkedObjects['facture'] as $f) {
				if ((int) $f->type == Facture::TYPE_DEPOSIT && (int) $f->status > 0) {
					$deps += (float) $f->total_ttc;
				}
			}
		}
		// Le ticket soigne de takeposdirectprint lit le texte de la ligne sans ses retours (<br>) : chaque morceau finit
		// donc par une ponctuation et un espace, pour rester lisible aplati comme sur le ticket standard.
		$cur = function ($v) use ($langs) {
			global $conf;
			return price(price2num($v, 'MT'), 0, $langs, 1, -1, 2, $conf->currency);
		};
		// Court : le detail des articles est sur le bon de commande, imprime a part (« Imprimer la commande »). Un recu long etait
		// coupe en deux pages par l'impression du navigateur (hauteur de page de l'imprimante).
		$h = ' &mdash;<br><small>'.dol_escape_htmltag($langs->transnoentitiesnoconv('AdvTakeposOdReceiptTotal')).' : '.$cur($cmd->total_ttc).' &middot; ';
		$h .= '<b>'.dol_escape_htmltag($langs->transnoentitiesnoconv('AdvTakeposOdReceiptRest')).' : '.$cur((float) $cmd->total_ttc - $deps).'.</b>';
		$note = trim(getDolGlobalString('ADVANCEDTAKEPOS_DEPOSIT_NOTE'));
		if ($note === '') {
			$note = $langs->transnoentitiesnoconv('AdvTakeposOdReceiptNoteShort');
		}
		$h .= '<br> '.nl2br(dol_escape_htmltag($note, 0, 1)).'</small>';
		return $h;
	}

	/**
	 * Documents lies a une vente validee : ticket du comptoir, acompte AC... et commande CO... (Commande + acompte), ou
	 * commande retiree (Retrait commande). Sert a la ligne du haut de la vente, aux impressions et a la fenetre Envoyer.
	 *
	 * @param  DoliDB  $db  Base
	 * @param  Facture $inv Ticket ou acompte affiche
	 * @return array<string,mixed>|null  null s'il n'y a ni acompte ni commande
	 */
	public static function docsFor($db, Facture $inv)
	{
		if ((int) $inv->status == Facture::STATUS_DRAFT) {
			return null;
		}
		$ticketid = 0;
		$depid = 0;
		if ((int) $inv->type == Facture::TYPE_DEPOSIT) {
			$depid = (int) $inv->id;
			// Ticket du comptoir : lien acompte (source) -> ticket (cible), voir depositIdOf().
			$resql = $db->query("SELECT ee.fk_target as id FROM ".MAIN_DB_PREFIX."element_element as ee INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = ee.fk_target"
				." WHERE ee.fk_source = ".((int) $depid)." AND ee.sourcetype = 'facture' AND ee.targettype = 'facture' AND f.fk_statut > 0 AND f.type <> ".Facture::TYPE_DEPOSIT." ORDER BY ee.rowid DESC");
			if ($resql && ($o = $db->fetch_object($resql))) {
				$ticketid = (int) $o->id;
			}
		} else {
			$ticketid = (int) $inv->id;
			$depid = self::depositIdOf($db, $inv->id);
		}
		$cmdid = $depid > 0 ? self::orderIdOf($db, $depid) : 0;
		if ($cmdid <= 0 && $ticketid > 0) {
			// Retrait commande : lien commande (source) -> ticket (cible).
			$resql = $db->query("SELECT fk_source as id FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $ticketid)." AND targettype = 'facture' AND sourcetype = 'commande' ORDER BY rowid DESC");
			if ($resql && ($o = $db->fetch_object($resql))) {
				$cmdid = (int) $o->id;
			}
		}
		if ($cmdid <= 0 && $ticketid > 0) {
			// Commande sans acompte passee pendant la vente : lien ticket (source) -> commande (cible).
			$resql = $db->query("SELECT ee.fk_target as id FROM ".MAIN_DB_PREFIX."element_element as ee INNER JOIN ".MAIN_DB_PREFIX."commande as c ON c.rowid = ee.fk_target"
				." WHERE ee.fk_source = ".((int) $ticketid)." AND ee.sourcetype = 'facture' AND ee.targettype = 'commande' AND c.module_source = 'takepos' ORDER BY ee.rowid DESC");
			if ($resql && ($o = $db->fetch_object($resql))) {
				$cmdid = (int) $o->id;
			}
		}
		if ($depid <= 0 && $cmdid <= 0) {
			return null;
		}
		$out = array('ticket' => null, 'dep' => null, 'order' => null);
		if ($ticketid > 0) {
			$resql = $db->query("SELECT rowid, ref FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".((int) $ticketid));
			if ($resql && ($o = $db->fetch_object($resql))) {
				$out['ticket'] = array('id' => (int) $o->rowid, 'ref' => (string) $o->ref);
			}
		}
		if ($depid > 0) {
			$resql = $db->query("SELECT rowid, ref, fk_statut, paye, total_ttc FROM ".MAIN_DB_PREFIX."facture WHERE rowid = ".((int) $depid));
			if ($resql && ($o = $db->fetch_object($resql)) && (int) $o->fk_statut > 0) {
				$out['dep'] = array('id' => (int) $o->rowid, 'ref' => (string) $o->ref, 'paid' => empty($o->paye) ? 0 : 1, 'total' => (float) price2num($o->total_ttc, 'MT'));
			}
		}
		if ($cmdid > 0) {
			$resql = $db->query("SELECT rowid, ref, fk_statut FROM ".MAIN_DB_PREFIX."commande WHERE rowid = ".((int) $cmdid));
			if ($resql && ($o = $db->fetch_object($resql)) && (int) $o->fk_statut > 0) {
				$out['order'] = array('id' => (int) $o->rowid, 'ref' => (string) $o->ref, 'status' => (int) $o->fk_statut);
			}
		}
		if (!$out['dep'] && !$out['order']) {
			return null;
		}
		// Liens comme celui de la vente en haut du panier de TakePOS (getNomUrl : picto, infobulle, fiche dans le back-office)
		// et etat de chaque piece (libelles des etats de commande : langue « orders », absente de la caisse).
		global $langs;
		if (is_object($langs)) {
			$langs->loadLangs(array('bills', 'orders'));
		}
		foreach (array('ticket', 'dep') as $k) {
			$f = new Facture($db);
			if (!empty($out[$k]) && $f->fetch((int) $out[$k]['id']) > 0) {
				$out[$k]['link'] = $f->getNomUrl(1, '', 0, 0, '', 0, 0, -1, '_backoffice');
				$out[$k]['statusHtml'] = $f->getLibStatut(2);
			}
		}
		$c = new Commande($db);
		if (!empty($out['order']) && $c->fetch((int) $out['order']['id']) > 0) {
			$out['order']['link'] = $c->getNomUrl(1, '', 0, 0, 0, -1, 0, '_backoffice');
			$out['order']['statusHtml'] = $c->getLibStatut(2);
		}
		return $out;
	}

	/**
	 * Ticket « Bon de commande » (80 mm, meme presentation que les tickets X / Z du module) : articles commandes, ce qui
	 * est deja remis, acomptes verses, reste a payer au retrait. Imprime par takeposdirectprint (TPDP.printUrl) ou par
	 * le navigateur (autoprint).
	 *
	 * Reste a payer = valeur des articles pas encore remis (bons d'expedition valides ou clos deduits) - credits des
	 * acomptes de la commande encore disponibles.
	 *
	 * @param  DoliDB    $db        Base
	 * @param  Translate $langs     Langues
	 * @param  Commande  $cmd       Commande
	 * @param  bool      $autoprint Impression a l'ouverture
	 * @return string               Page HTML
	 */
	public static function orderTicketHtml($db, $langs, Commande $cmd, $autoprint = false)
	{
		global $conf, $mysoc, $user;
		$e = function ($v) {
			return dol_escape_htmltag((string) $v);
		};
		$m = function ($v) use ($langs, $conf) {
			return price(price2num((float) $v, 'MT'), 0, $langs, 1, -1, 2, $conf->currency);
		};
		$kv = function ($l, $v, $cls = '') {
			return '<div class="kv'.($cls ? ' '.$cls : '').'"><span>'.$l.'</span><span>'.$v.'</span></div>';
		};
		$cmd->fetch_thirdparty();
		// Quantites deja remises par ligne de commande (bons valides ou clos).
		$done = array();
		$resql = $db->query("SELECT ed.fk_elementdet as l, SUM(ed.qty) as q FROM ".MAIN_DB_PREFIX."expeditiondet as ed INNER JOIN ".MAIN_DB_PREFIX."expedition as e ON e.rowid = ed.fk_expedition"
			." INNER JOIN ".MAIN_DB_PREFIX."commandedet as cd ON cd.rowid = ed.fk_elementdet WHERE cd.fk_commande = ".((int) $cmd->id)." AND e.fk_statut > 0 GROUP BY ed.fk_elementdet");
		while ($resql && ($o = $db->fetch_object($resql))) {
			$done[(int) $o->l] = (float) $o->q;
		}
		$left = 0.0;
		$rows = '';
		foreach ($cmd->lines as $l) {
			$lab = !empty($l->product_label) ? $l->product_label : dol_string_nohtmltag((string) $l->desc);
			$q = (float) $l->qty;
			$d = isset($done[(int) $l->id]) ? min($q, $done[(int) $l->id]) : 0.0;
			if ($q != 0) {
				$left += (float) $l->total_ttc * ($q - $d) / $q;
			}
			$rows .= $kv($e(price2num($q).' x '.dol_trunc($lab, 60)), $m($l->total_ttc), 'b');
			if (!empty($l->product_ref)) {
				$rows .= $kv($e($l->product_ref), '', 'sub');
			}
			if ($d > 0) {
				$rows .= $kv($e($langs->transnoentitiesnoconv('AdvTakeposOdTkDone', price2num($d))), '', 'sub');
			}
		}
		// Acomptes de la commande : montant, regle ou non ; credits encore disponibles.
		$depRows = '';
		$deps = array();
		$sql = "SELECT f.rowid, f.ref, f.total_ttc, f.paye, f.datef FROM ".MAIN_DB_PREFIX."facture as f WHERE f.type = ".Facture::TYPE_DEPOSIT." AND f.fk_statut > 0 AND f.rowid IN (";
		$sql .= "SELECT fk_target FROM ".MAIN_DB_PREFIX."element_element WHERE fk_source = ".((int) $cmd->id)." AND sourcetype = 'commande' AND targettype = 'facture'";
		$sql .= " UNION SELECT fk_source FROM ".MAIN_DB_PREFIX."element_element WHERE fk_target = ".((int) $cmd->id)." AND targettype = 'commande' AND sourcetype = 'facture') ORDER BY f.rowid";
		$resql = $db->query($sql);
		while ($resql && ($o = $db->fetch_object($resql))) {
			$deps[] = (int) $o->rowid;
			$depRows .= $kv($e($o->ref.' · '.dol_print_date($db->jdate($o->datef), 'day')), $m($o->total_ttc), 'b');
			$depRows .= $kv($e($langs->transnoentitiesnoconv(empty($o->paye) ? 'AdvTakeposOdTkDepUnpaid' : 'AdvTakeposOdTkDepPaid')), '', 'sub');
		}
		$credit = 0.0;
		if ($deps) {
			$resql = $db->query("SELECT SUM(amount_ttc) as s FROM ".MAIN_DB_PREFIX."societe_remise_except WHERE fk_soc = ".((int) $cmd->socid)
				." AND fk_facture IS NULL AND fk_facture_line IS NULL AND fk_facture_source IN (".implode(',', $deps).")");
			if ($resql && ($o = $db->fetch_object($resql))) {
				$credit = (float) $o->s;
			}
		}
		$rest = max(0.0, (float) price2num($left - $credit, 'MT'));

		$logo = '';
		if (!empty($mysoc->logo) && is_readable($conf->mycompany->dir_output.'/logos/'.$mysoc->logo)) {
			$logo = DOL_URL_ROOT.'/viewimage.php?modulepart=mycompany&file='.urlencode('logos/'.$mysoc->logo);
		}
		$shop = array_filter(array(trim(str_replace(array("\r\n", "\n", "\r"), ', ', (string) $mysoc->address)), trim($mysoc->zip.' '.$mysoc->town),
			$mysoc->phone ? $langs->transnoentitiesnoconv('PhoneShort').' '.$mysoc->phone : ''));
		$soc = $cmd->thirdparty;
		$phone = is_object($soc) ? ($soc->phone_mobile ? $soc->phone_mobile : $soc->phone) : '';
		$title = $langs->transnoentitiesnoconv('AdvTakeposOdTkTitle');

		$h = '<!doctype html><html lang="'.$e(substr($langs->defaultlang, 0, 2)).'"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">';
		$h .= '<title>'.$e($title.' '.$cmd->ref).'</title><style>
*{box-sizing:border-box}html,body{margin:0;background:#fff;color:#000}
body{font:500 15px/1.35 Roboto,"Helvetica Neue",Arial,sans-serif}
.tk{width:100%;max-width:400px;margin:0 auto;padding:4px 2px 10px}
.logo{text-align:center;margin:0 0 6px}.logo img{width:82%;height:auto}
.shop{text-align:center;font-size:13px;line-height:1.3}.shop .nm{font-size:15px;font-weight:800;text-transform:uppercase;letter-spacing:1px}
.rule{border-top:3px solid #000;margin:8px 0}.dash{border-top:2px dashed #000;margin:8px 0}
.banner{background:#000;color:#fff;text-align:center;font-weight:900;font-size:20px;letter-spacing:4px;padding:4px 0;margin:6px 0 2px}
.under{text-align:center;font-size:16px;font-weight:800;margin-bottom:6px}
.meta{font-size:13px}
.kv{display:flex;justify-content:space-between;align-items:baseline;gap:10px}.kv span:last-child{text-align:right;white-space:nowrap;font-variant-numeric:tabular-nums}
.kv.sub{font-size:13px;padding-left:12px}.kv.b{font-weight:700}.kv.tot{font-weight:900;font-size:18px;border-top:1px solid #000;margin-top:3px;padding-top:3px}
.kv.big{font-weight:900;font-size:21px}
h2{font-size:14px;font-weight:900;text-transform:uppercase;letter-spacing:1px;margin:0 0 4px}
.note{font-size:13px;margin-top:6px}.foot{text-align:center;font-size:12px;margin-top:10px}
</style></head><body><div class="tk">';
		if ($logo) {
			$h .= '<div class="logo"><img src="'.$e($logo).'" alt=""></div>';
		}
		$h .= '<div class="shop"><div class="nm">'.$e($mysoc->name).'</div>';
		foreach ($shop as $sl) {
			$h .= '<div>'.$e($sl).'</div>';
		}
		$h .= '</div><div class="rule"></div><div class="banner">'.$e($title).'</div><div class="under">'.$e($cmd->ref).'</div><div class="meta">';
		$h .= $kv($e($langs->transnoentitiesnoconv('Date')), $e(dol_print_date($cmd->date, 'day')));
		if (is_object($soc)) {
			$h .= $kv($e($langs->transnoentitiesnoconv('Customer')), '<b>'.$e($soc->name).'</b>');
		}
		if ($phone) {
			$h .= $kv($e($langs->transnoentitiesnoconv('Phone')), $e($phone));
		}
		$h .= '</div><div class="dash"></div><h2>'.$e($langs->transnoentitiesnoconv('AdvTakeposOdTkItems')).'</h2>'.$rows;
		$h .= $kv($e($langs->transnoentitiesnoconv('AdvTakeposOdReceiptTotal')), $m($cmd->total_ttc), 'tot');
		if ($depRows !== '') {
			$h .= '<div class="dash"></div><h2>'.$e($langs->transnoentitiesnoconv('AdvTakeposOdTkDeposits')).'</h2>'.$depRows;
		}
		$h .= '<div class="dash"></div>'.$kv($e($langs->transnoentitiesnoconv('AdvTakeposOdReceiptRest')), $m($rest), 'big');
		$note = $deps ? trim(getDolGlobalString('ADVANCEDTAKEPOS_DEPOSIT_NOTE')) : '';
		if ($note === '') {
			$note = $langs->transnoentitiesnoconv($deps ? 'AdvTakeposOdTkNote' : 'AdvTakeposOdTkNoteNoDep');
		}
		$h .= '<div class="note">'.nl2br($e($note)).'</div>';
		$h .= '<div class="rule"></div><div class="foot">'.$e($langs->transnoentitiesnoconv('AdvTakeposZPrinted', dol_print_date(dol_now(), 'dayhour', 'tzuserrel').' '.$user->getFullName($langs))).'</div>';
		$h .= '</div>';
		if ($autoprint) {
			$h .= '<script>window.addEventListener("load",function(){window.print();});</script>';
		}
		return $h.'</body></html>';
	}
}
