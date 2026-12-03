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
 * \file    core/modules/modGiftvoucher.class.php
 * \ingroup giftvoucher
 * \brief   Descripteur du module GiftVoucher (bons d'achat / chèques cadeaux au porteur).
 *
 * Bons au porteur avec code-barres : émission (vendu ou avoir), encaissement scanné,
 * blocage du double emploi, suivi consommation/expiration. Reprise de l'historique Kezia.
 */
require_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

class modGiftvoucher extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		global $langs, $conf;

		$this->db = $db;
		$this->numero = 500127;
		$this->rights_class = 'giftvoucher';
		$this->family = 'products';
		$this->module_position = '91';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'GiftVoucherDescription';
		$this->descriptionlong = 'GiftVoucherDescriptionLong';
		$this->editor_name = 'Pichinov';
		$this->editor_url = 'https://www.pichinov.com';
		$this->version = '1.3.0';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'fa-gift';

		$this->module_parts = array('triggers' => 1, 'hooks' => array('thirdpartycard'));
		$this->config_page_url = array('setup.php@giftvoucher');

		$this->hidden = false;
		$this->depends = array();
		$this->requiredby = array();
		$this->conflictwith = array();
		$this->langfiles = array('giftvoucher@giftvoucher');
		$this->phpmin = array(7, 1);

		$this->const = array(
			0 => array('GIFTVOUCHER_CODE_MASK', 'chaine', 'BA{yy}{mm}-{0000}', 'Mask for gift voucher codes', 0, 'current', 0),
			1 => array('GIFTVOUCHER_VALIDITY_MONTHS_GIFT', 'chaine', '12', 'Validity in months for sold gift vouchers', 0, 'current', 0),
			2 => array('GIFTVOUCHER_VALIDITY_MONTHS_CREDIT', 'chaine', '6', 'Validity in months for return credit vouchers', 0, 'current', 0),
			3 => array('GIFTVOUCHER_PAYMENT_MODE_ID', 'chaine', '109', 'llx_c_paiement id used when a voucher is redeemed (BONACH)', 0, 'current', 0),
			// 1.2.0 : éteints à l'installation, à allumer quand la caisse (advancedtakepos) sait les gérer
			4 => array('GIFTVOUCHER_PARTIAL_USE', 'chaine', '0', 'Partial use: the balance stays on the same voucher', 0, 'current', 0),
			5 => array('GIFTVOUCHER_HOLDER_CHECK', 'chaine', '0', 'Nominative vouchers: alert when used for another customer, seller can override', 0, 'current', 0),
		);

		// Droits
		$this->rights = array();
		$r = 0;
		$this->rights[$r][0] = 5001271;
		$this->rights[$r][1] = 'Read gift vouchers';
		$this->rights[$r][4] = 'read';
		$r++;
		$this->rights[$r][0] = 5001272;
		$this->rights[$r][1] = 'Create/consume gift vouchers';
		$this->rights[$r][4] = 'write';
		$r++;
		$this->rights[$r][0] = 5001273;
		$this->rights[$r][1] = 'Delete gift vouchers';
		$this->rights[$r][4] = 'delete';

		// Menus : entrée gauche sous Produits|Services
		$this->menu = array();
		$r = 0;
		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=products',
			'type' => 'left', 'titre' => 'GiftVouchers', 'prefix' => img_picto('', 'fa-gift', 'class="paddingright pictofixedwidth"'),
			'mainmenu' => 'products', 'leftmenu' => 'giftvoucher',
			'url' => '/giftvoucher/giftvoucher_list.php',
			'langs' => 'giftvoucher@giftvoucher', 'position' => 1000,
			'enabled' => 'isModEnabled("giftvoucher")', 'perms' => '$user->hasRight("giftvoucher","read")',
			'target' => '', 'user' => 2,
		);
		$r++;
		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=products,fk_leftmenu=giftvoucher',
			'type' => 'left', 'titre' => 'GiftVoucherScan',
			'mainmenu' => 'products', 'leftmenu' => 'giftvoucher_scan',
			'url' => '/giftvoucher/giftvoucher_scan.php',
			'langs' => 'giftvoucher@giftvoucher', 'position' => 1001,
			'enabled' => 'isModEnabled("giftvoucher")', 'perms' => '$user->hasRight("giftvoucher","write")',
			'target' => '', 'user' => 2,
		);
		$r++;
		$this->menu[$r] = array(
			'fk_menu' => 'fk_mainmenu=products,fk_leftmenu=giftvoucher',
			'type' => 'left', 'titre' => 'NewGiftVoucher',
			'mainmenu' => 'products', 'leftmenu' => 'giftvoucher_new',
			'url' => '/giftvoucher/giftvoucher_card.php?action=create',
			'langs' => 'giftvoucher@giftvoucher', 'position' => 1002,
			'enabled' => 'isModEnabled("giftvoucher")', 'perms' => '$user->hasRight("giftvoucher","write")',
			'target' => '', 'user' => 2,
		);
	}

	/**
	 * @param string $options Options when enabling module
	 * @return int 1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/giftvoucher/sql/');
		if ($result < 0) {
			return -1;
		}
		if ($this->upgradeSchema() < 0) {
			return -1;
		}
		$sql = array();
		return $this->_init($sql, $options);
	}

	/**
	 * Mise à niveau des données à la réactivation (idempotente, rejouable).
	 *
	 * 1.2.0 : colonne amount_remaining (solde), remplie pour les bons existants ; table d'historique
	 * llx_giftvoucher_use (créée par _load_tables), avec une ligne pour chaque bon déjà consommé.
	 * 1.3.0 : événements de l'agenda déclarés, liens entre les bons existants et leurs factures.
	 *
	 * @return int <0 KO, >=0 OK
	 */
	private function upgradeSchema()
	{
		$t = MAIN_DB_PREFIX.'giftvoucher';
		$res = $this->db->query("SHOW COLUMNS FROM ".$t." LIKE 'amount_remaining'");
		if (!$res) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if (!$this->db->num_rows($res)) {
			if (!$this->db->query("ALTER TABLE ".$t." ADD COLUMN amount_remaining double(24,8) NULL AFTER amount")) {
				$this->error = $this->db->lasterror();
				return -1;
			}
		}
		// Solde des bons existants : tout leur montant s'ils ne sont pas consommés (un bon annulé garde le sien
		// pour une éventuelle réactivation)
		if (!$this->db->query("UPDATE ".$t." SET amount_remaining = CASE WHEN status = 2 THEN 0 ELSE amount END WHERE amount_remaining IS NULL")) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		// Historique : une ligne pour chaque bon consommé qui n'en a pas encore
		$sql = "INSERT INTO ".MAIN_DB_PREFIX."giftvoucher_use";
		$sql .= " (entity, fk_giftvoucher, date_use, amount, remaining_after, fk_facture, fk_paiement, fk_soc, fk_user, holder_override, note, import_key)";
		$sql .= " SELECT g.entity, g.rowid, COALESCE(g.date_exerce, g.tms), g.amount, 0, g.fk_facture, g.fk_paiement, NULL, g.fk_user_exerce, 0,";
		$sql .= " 'Utilisation enregistrée avant la version 1.2.0', 'GV120'";
		$sql .= " FROM ".$t." as g WHERE g.status = 2";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".MAIN_DB_PREFIX."giftvoucher_use as u WHERE u.fk_giftvoucher = g.rowid)";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		if ($this->upgradeAgendaTriggers() < 0) {
			return -1;
		}
		if ($this->upgradeInvoiceLinks() < 0) {
			return -1;
		}
		return 1;
	}

	/**
	 * 1.3.0 : événements du bon proposés dans Agenda > Configuration > Événements automatiques
	 * (llx_c_action_trigger). Un événement déclaré pour la première fois est activé ; un événement déjà déclaré
	 * garde le choix fait dans l'agenda (une réactivation du module ne le rallume pas).
	 *
	 * @return int <0 KO, >=0 OK
	 */
	private function upgradeAgendaTriggers()
	{
		global $conf;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';

		$triggers = array(
			'GIFTVOUCHER_CREATE' => array('Gift voucher issued', 'Executed when a gift voucher or a credit voucher is issued'),
			'GIFTVOUCHER_USE' => array('Gift voucher used', 'Executed when a gift voucher is used to pay (all or part of its balance)'),
			'GIFTVOUCHER_CANCEL' => array('Gift voucher canceled', 'Executed when a gift voucher is canceled'),
			'GIFTVOUCHER_REOPEN' => array('Gift voucher reopened', 'Executed when a gift voucher is reopened (balance restored)'),
			'GIFTVOUCHER_DELETE' => array('Gift voucher deleted', 'Executed when a gift voucher that was never used is deleted'),
			'GIFTVOUCHER_RESTORE' => array('Gift voucher amount restored', 'Executed when a payment made with a gift voucher is deleted and its amount goes back to the voucher'),
		);
		$rang = 58100;
		foreach ($triggers as $code => $txt) {
			$rang++;
			$res = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."c_action_trigger WHERE code = '".$this->db->escape($code)."'");
			if (!$res) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			if ($this->db->num_rows($res)) {
				continue;
			}
			$sql = "INSERT INTO ".MAIN_DB_PREFIX."c_action_trigger (elementtype, code, label, description, rang)";
			$sql .= " VALUES ('giftvoucher', '".$this->db->escape($code)."', '".$this->db->escape($txt[0])."', '".$this->db->escape($txt[1])."', ".((int) $rang).")";
			if (!$this->db->query($sql)) {
				$this->error = $this->db->lasterror();
				return -1;
			}
			dolibarr_set_const($this->db, 'MAIN_AGENDA_ACTIONAUTO_'.$code, '1', 'chaine', 0, '', $conf->entity);
		}
		return 1;
	}

	/**
	 * 1.3.0 : liens (objets liés) entre les bons déjà enregistrés et leurs factures : la facture qui a vendu le bon
	 * et chaque facture réglée avec lui (historique). Seules les factures qui existent sont liées ; un lien déjà
	 * présent n'est pas recréé.
	 *
	 * @return int <0 KO, >=0 OK
	 */
	private function upgradeInvoiceLinks()
	{
		$t = MAIN_DB_PREFIX.'giftvoucher';
		$ee = MAIN_DB_PREFIX.'element_element';
		$sql = "INSERT INTO ".$ee." (fk_source, sourcetype, fk_target, targettype)";
		$sql .= " SELECT x.fk_facture, 'facture', x.fk_giftvoucher, 'giftvoucher' FROM (";
		$sql .= " SELECT u.fk_facture, u.fk_giftvoucher FROM ".MAIN_DB_PREFIX."giftvoucher_use as u WHERE u.fk_facture > 0";
		$sql .= " UNION SELECT g.fk_facture_emission, g.rowid FROM ".$t." as g WHERE g.fk_facture_emission > 0";
		$sql .= " UNION SELECT g.fk_facture, g.rowid FROM ".$t." as g WHERE g.fk_facture > 0";
		$sql .= " ) as x";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."facture as f ON f.rowid = x.fk_facture";
		$sql .= " WHERE NOT EXISTS (SELECT 1 FROM ".$ee." as e WHERE e.fk_source = x.fk_facture AND e.sourcetype = 'facture'";
		$sql .= " AND e.fk_target = x.fk_giftvoucher AND e.targettype = 'giftvoucher')";
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$ee." as e2 WHERE e2.fk_source = x.fk_giftvoucher AND e2.sourcetype = 'giftvoucher'";
		$sql .= " AND e2.fk_target = x.fk_facture AND e2.targettype = 'facture')";
		if (!$this->db->query($sql)) {
			$this->error = $this->db->lasterror();
			return -1;
		}
		return 1;
	}
}
