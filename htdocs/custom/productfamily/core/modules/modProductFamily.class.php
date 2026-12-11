<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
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

include_once DOL_DOCUMENT_ROOT.'/core/modules/DolibarrModules.class.php';

/**
 * Product families: links between products and their families, kept in llx_productfamily_link.
 * Two link types: the Kezia family (archive of undeclared children) and the commercial parent
 * (native variant, PrestaShop). Aggregates the family stock and value.
 */
class modProductFamily extends DolibarrModules
{
	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->numero = 104986;
		$this->rights_class = 'productfamily';
		$this->family = 'pichinov';
		$this->familyinfo = array('pichinov' => array('position' => '001', 'label' => 'Pichinov'));
		$this->module_position = '92';
		$this->name = preg_replace('/^mod/i', '', get_class($this));
		$this->description = 'Familles de produits : famille Kezia (historique) et parent commercial, stock total famille';
		$this->editor_name = 'Pichinov';
		$this->version = '1.3.2';
		$this->const_name = 'MAIN_MODULE_'.strtoupper($this->name);
		$this->picto = 'product';
		$this->langfiles = array('productfamily@productfamily');
		// Hooks of the product lists of the documents (PRODUCTFAMILY_SEARCH_EXPAND)
		$this->module_parts = array('hooks' => array('main'));
		$this->const = array(
			array('PRODUCTFAMILY_SEARCH_EXPAND', 'chaine', '0', 'Listes de produits des documents : declinaisons a la place des familles sans stock', 0, 'current', 1),
		);
		$this->tabs = array('product:+pffamily:PfFamilyTab:productfamily@productfamily:1:/productfamily/tab.php?id=__ID__');
		$this->rights = array();

		$this->menu = array();
		$this->menu[0] = array(
			'fk_menu' => 'fk_mainmenu=products',
			'type' => 'left', 'titre' => 'PfMenu', 'mainmenu' => 'products', 'leftmenu' => 'productfamily',
			'url' => '/productfamily/famille.php', 'langs' => 'productfamily@productfamily', 'position' => 1010,
			'enabled' => 'isModEnabled("productfamily")', 'perms' => '$user->hasRight("produit", "lire") || $user->admin', 'target' => '', 'user' => 0,
		);
		$this->menu[1] = array(
			'fk_menu' => 'fk_mainmenu=products,fk_leftmenu=productfamily',
			'type' => 'left', 'titre' => 'PfOrphans', 'mainmenu' => 'products', 'leftmenu' => 'productfamily_orphans',
			'url' => '/productfamily/orphans.php', 'langs' => 'productfamily@productfamily', 'position' => 1011,
			'enabled' => 'isModEnabled("productfamily")', 'perms' => '$user->hasRight("produit", "lire") || $user->admin', 'target' => '', 'user' => 0,
		);
		$this->menu[2] = array(
			'fk_menu' => 'fk_mainmenu=products,fk_leftmenu=productfamily',
			'type' => 'left', 'titre' => 'PfConvert', 'mainmenu' => 'products', 'leftmenu' => 'productfamily_convert',
			'url' => '/productfamily/convert.php', 'langs' => 'productfamily@productfamily', 'position' => 1012,
			'enabled' => 'isModEnabled("productfamily") && isModEnabled("variants")', 'perms' => '$user->hasRight("produit", "creer") || $user->admin', 'target' => '', 'user' => 0,
		);

		$this->cronjobs = array(
			0 => array(
				'label' => 'PfCronSync',
				'jobtype' => 'method',
				'class' => '/productfamily/class/productfamilylink.class.php',
				'objectname' => 'ProductFamilyLink',
				'method' => 'cronSync',
				'parameters' => '',
				'comment' => 'Imports into llx_productfamily_link the family links written only in the native variants or the extrafield variant_parent_ref',
				'frequency' => 1,
				'unitfrequency' => 86400,
				'status' => 1,
				'test' => 'isModEnabled("productfamily")',
				'priority' => 50,
			),
		);
	}

	/**
	 * Enable the module: tables, extrafields, import of the existing links.
	 *
	 * @param string $options Options when enabling module ('', 'noboxes')
	 * @return int            1 if OK, 0 if KO
	 */
	public function init($options = '')
	{
		$result = $this->_load_tables('/productfamily/sql/');
		if ($result < 0) {
			return -1;
		}

		// Legacy extrafields, still read by scancapture, PichiSync and advancedtakepos (idempotent)
		require_once DOL_DOCUMENT_ROOT.'/core/class/extrafields.class.php';
		$extrafields = new ExtraFields($this->db);
		$extrafields->addExtraField('variant_parent_ref', 'Réf famille (pseudo-parent)', 'varchar', 210, '32', 'product', 0, 0, '', '', 1, '', '1', 'Réf du produit famille Kezia (lien de type « kezia » de llx_productfamily_link)', '', 1, 'productfamily@productfamily', '1');
		$extrafields->addExtraField('variant_parent_link', 'Produit parent (famille)', 'link', 101, '', 'product', 0, 0, '', array('options' => array('Product:product/class/product.class.php' => null)), 1, '', '1', '', '', 1, 'productfamily@productfamily', '1');
		// v1.0 showed variant_parent_ref only while this module was on: the other modules write it, so always show it
		$this->db->query("UPDATE ".$this->db->prefix()."extrafields SET enabled = '1' WHERE elementtype = 'product' AND name = 'variant_parent_ref' AND enabled = 'isModEnabled(\"productfamily\")'");

		$result = $this->_init(array(), $options);
		if ($result <= 0) {
			return $result;
		}

		dol_include_once('/productfamily/class/productfamilylink.class.php');
		$link = new ProductFamilyLink($this->db);
		$link->syncFromLegacy();

		return $result;
	}

	/**
	 * Disable the module. The links are kept.
	 *
	 * @param string $options Options when disabling module ('', 'noboxes')
	 * @return int            1 if OK, 0 if KO
	 */
	public function remove($options = '')
	{
		return $this->_remove(array(), $options);
	}
}
