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
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/**
 * \file    advancedpurchasehistory/class/actions_advancedpurchasehistory.class.php
 * \ingroup advancedpurchasehistory
 * \brief   Hooks of the AdvancedPurchaseHistory module.
 */

/**
 * Locks the currency rate of a purchase price to 1 when its currency is the company currency.
 *
 * The rate field of the vendor price form is prefilled with 1 and is free text: a "1" typed after it
 * gave 11 (once 1111), and the purchase price, computed as price in currency / rate, was stored
 * 11 times too low (then the weighted average price of the next receptions).
 */
class ActionsAdvancedPurchaseHistory
{
	/**
	 * @var DoliDB
	 */
	public $db;

	/**
	 * @var string
	 */
	public $error = '';

	/**
	 * @var string[]
	 */
	public $errors = array();

	/**
	 * @var array<string,mixed>
	 */
	public $results = array();

	/**
	 * @var string
	 */
	public $resprints = '';

	/**
	 * Constructor
	 *
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
	}

	/**
	 * Whether the hook runs on the vendor price card with multicurrency enabled
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @return bool
	 */
	private function isVendorPriceCard($parameters)
	{
		return isModEnabled('multicurrency') && in_array('pricesuppliercard', explode(':', (string) $parameters['context']));
	}

	/**
	 * Before the vendor price is saved: a rate other than 1 in the company currency is brought back to 1,
	 * and the price follows the price in currency
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject        $object     Product
	 * @param string              $action     Current action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function doActions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;

		if ($action != 'save_price' || !$this->isVendorPriceCard($parameters)) {
			return 0;
		}
		if (GETPOST('multicurrency_code', 'alpha') !== $conf->currency || !GETPOSTISSET('multicurrency_tx')) {
			return 0;
		}
		$rate = (float) price2num(GETPOST('multicurrency_tx', 'alpha'));
		if ($rate == 1) {
			return 0;
		}
		$_POST['multicurrency_tx'] = '1';
		if (GETPOSTISSET('multicurrency_price')) {
			$_POST['price'] = GETPOST('multicurrency_price', 'alpha');
		}
		dol_syslog(__METHOD__.' rate '.$rate.' brought back to 1 for the company currency '.$conf->currency.' (product '.((int) $object->id).')', LOG_WARNING);

		return 0;
	}

	/**
	 * In the vendor price form: the rate field is set to 1 and read only while the company currency is selected
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject        $object     Product
	 * @param string              $action     Current action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		global $conf;

		if (!in_array($action, array('create_price', 'edit_price')) || !$this->isVendorPriceCard($parameters)) {
			return 0;
		}
		$this->resprints = '<script>
jQuery(function ($) {
	var companyCurrency = '.json_encode($conf->currency).';
	function aphLockRate() {
		var rate = $("input[name=\"multicurrency_tx\"]");
		if ($("select[name=\"multicurrency_code\"]").val() === companyCurrency) {
			rate.val("1").prop("readonly", true).addClass("opacitymedium");
		} else {
			rate.prop("readonly", false).removeClass("opacitymedium");
		}
		if (typeof edit_price_from_multicurrency === "function") {
			edit_price_from_multicurrency();
		}
	}
	aphLockRate();
	$("select[name=\"multicurrency_code\"]").on("change", aphLockRate);
});
</script>';

		return 0;
	}
}
