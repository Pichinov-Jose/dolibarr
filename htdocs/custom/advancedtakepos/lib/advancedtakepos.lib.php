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
 * \file    lib/advancedtakepos.lib.php
 * \ingroup advancedtakepos
 * \brief   Onglets des pages d'administration du module.
 */

/**
 * Onglets de la page de reglage (admin/setup.php?tab=...) : libelle, description et icone.
 * L'ordre du tableau est celui des onglets.
 *
 * @return array<string,array{label:string,desc:string,icon:string}>
 */
function advancedtakeposSetupTabs()
{
	return array(
		'screen'  => array('label' => 'AdvTakeposTabScreen', 'desc' => 'AdvTakeposTabScreenDesc', 'icon' => 'fa-th'),
		'theme'   => array('label' => 'AdvTakeposTabTheme', 'desc' => 'AdvTakeposTabThemeDesc', 'icon' => 'fa-palette'),
		'lines'   => array('label' => 'AdvTakeposTabLines', 'desc' => 'AdvTakeposTabLinesDesc', 'icon' => 'fa-list'),
		'search'  => array('label' => 'AdvTakeposTabSearch', 'desc' => 'AdvTakeposTabSearchDesc', 'icon' => 'fa-barcode'),
		'payment' => array('label' => 'AdvTakeposTabPayment', 'desc' => 'AdvTakeposTabPaymentDesc', 'icon' => 'fa-coins'),
		'cash'    => array('label' => 'AdvTakeposTabCash', 'desc' => 'AdvTakeposTabCashDesc', 'icon' => 'fa-cash-register'),
	);
}

/**
 * Options marche/arret du module : constante => (onglet, libelle, aide[, module requis]).
 * L'ordre dans chaque onglet est celui de ce tableau. Une option liee a un module (4e valeur) n'est proposee que si ce
 * module est actif : la caisse ne s'en sert pas sans lui.
 *
 * @return array<string,array{0:string,1:string,2:string,3?:string}>
 */
function advancedtakeposSetupToggles()
{
	return array(
		// Ecran de vente : vignettes, grille, categories, en-tete, fenetres
		'ADVANCEDTAKEPOS_SHOW_STOCK'            => array('screen', 'AdvTakeposShowStock', 'AdvTakeposShowStockHelp'),
		'ADVANCEDTAKEPOS_SERVICE_BADGE'         => array('screen', 'AdvTakeposServiceBadgeOpt', 'AdvTakeposServiceBadgeOptHelp'),
		'ADVANCEDTAKEPOS_SHOW_PUBLIC_PRICE'     => array('screen', 'AdvTakeposShowPublicPrice', 'AdvTakeposShowPublicPriceHelp'),
		'ADVANCEDTAKEPOS_SHOW_PRICE_DIFF'       => array('screen', 'AdvTakeposShowPriceDiff', 'AdvTakeposShowPriceDiffHelp'),
		'ADVANCEDTAKEPOS_SHOW_LEVEL_IN_TITLE'   => array('screen', 'AdvTakeposShowLevelInTitle', 'AdvTakeposShowLevelInTitleHelp'),
		'ADVANCEDTAKEPOS_TILES_NO_IMAGE'        => array('screen', 'AdvTakeposTilesNoImage', 'AdvTakeposTilesNoImageHelp'),
		'ADVANCEDTAKEPOS_TILES_PHOTOS'          => array('screen', 'AdvTakeposTilesPhotos', 'AdvTakeposTilesPhotosHelp'),
		'ADVANCEDTAKEPOS_FULLWIDTH_NO_CAT'      => array('screen', 'AdvTakeposFullwidthNoCat', 'AdvTakeposFullwidthNoCatHelp'),
		'ADVANCEDTAKEPOS_PAGER'                 => array('screen', 'AdvTakeposPager', 'AdvTakeposPagerHelp'),
		'ADVANCEDTAKEPOS_PRODUCT_SORT'          => array('screen', 'AdvTakeposProductSort', 'AdvTakeposProductSortHelp'),
		'ADVANCEDTAKEPOS_CATEGORY_BREADCRUMB'   => array('screen', 'AdvTakeposCategoryBreadcrumb', 'AdvTakeposCategoryBreadcrumbHelp'),
		'ADVANCEDTAKEPOS_RESTORE_CATEGORY'      => array('screen', 'AdvTakeposRestoreCategory', 'AdvTakeposRestoreCategoryHelp'),
		'ADVANCEDTAKEPOS_HIDE_TERMINAL_DATE'    => array('screen', 'AdvTakeposHideTerminalDate', 'AdvTakeposHideTerminalDateHelp'),
		'ADVANCEDTAKEPOS_HIDE_CURRENCY'         => array('screen', 'AdvTakeposHideCurrency', 'AdvTakeposHideCurrencyHelp'),
		'ADVANCEDTAKEPOS_CART_CUSTOMER'         => array('screen', 'AdvTakeposCartCustomer', 'AdvTakeposCartCustomerHelp'),
		'ADVANCEDTAKEPOS_CUSTOMER_BUTTON'       => array('screen', 'AdvTakeposCustomerButton', 'AdvTakeposCustomerButtonHelp'),
		'ADVANCEDTAKEPOS_COMPACT_ACTIONS'       => array('screen', 'AdvTakeposCompactActions', 'AdvTakeposCompactActionsHelp'),
		'ADVANCEDTAKEPOS_DELETE_SALE'           => array('screen', 'AdvTakeposDeleteSaleOpt', 'AdvTakeposDeleteSaleOptHelp'),
		'ADVANCEDTAKEPOS_SPLIT_TAB'             => array('screen', 'AdvTakeposSplitTab', 'AdvTakeposSplitTabHelp'),
		'ADVANCEDTAKEPOS_PRODUCT_CARD_POPUP'    => array('screen', 'AdvTakeposProductCardPopup', 'AdvTakeposProductCardPopupHelp'),
		'ADVANCEDTAKEPOS_THIRDPARTY_CARD_POPUP' => array('screen', 'AdvTakeposThirdpartyCardPopup', 'AdvTakeposThirdpartyCardPopupHelp'),
		'ADVANCEDTAKEPOS_POPUP_ESC'             => array('screen', 'AdvTakeposPopupEsc', 'AdvTakeposPopupEscHelp'),
		// Apparence
		'ADVANCEDTAKEPOS_BRAND_THEME'           => array('theme', 'AdvTakeposBrandTheme', 'AdvTakeposBrandThemeHelp'),
		'ADVANCEDTAKEPOS_SMALLER_FONT'          => array('theme', 'AdvTakeposSmallerFont', 'AdvTakeposSmallerFontHelp'),
		'ADVANCEDTAKEPOS_LIGHT_HEADER'          => array('theme', 'AdvTakeposLightHeader', 'AdvTakeposLightHeaderHelp'),
		'ADVANCEDTAKEPOS_LINE_KEYS_SOLID'       => array('theme', 'AdvTakeposLineKeysSolid', 'AdvTakeposLineKeysSolidHelp'),
		'ADVANCEDTAKEPOS_CATEGORY_COLORS'       => array('theme', 'AdvTakeposCategoryColors', 'AdvTakeposCategoryColorsHelp'),
		// Lignes et prix
		'ADVANCEDTAKEPOS_LINE_AT_PUBLIC_PRICE'  => array('lines', 'AdvTakeposLineAtPublicPrice', 'AdvTakeposLineAtPublicPriceHelp'),
		'ADVANCEDTAKEPOS_LINE_PUBLIC_PRICE_COL' => array('lines', 'AdvTakeposLinePublicPriceCol', 'AdvTakeposLinePublicPriceColHelp'),
		'ADVANCEDTAKEPOS_UNIT_PRICE_TTC'        => array('lines', 'AdvTakeposUnitPriceTtc', 'AdvTakeposUnitPriceTtcHelp'),
		'ADVANCEDTAKEPOS_LINE_CLICK_EDIT'       => array('lines', 'AdvTakeposLineClickEdit', 'AdvTakeposLineClickEditHelp'),
		'ADVANCEDTAKEPOS_C_RESETS_LINE'         => array('lines', 'AdvTakeposCResetsLine', 'AdvTakeposCResetsLineHelp'),
		'ADVANCEDTAKEPOS_LINE_MULTISELECT'      => array('lines', 'AdvTakeposLineMultiSelect', 'AdvTakeposLineMultiSelectHelp'),
		'ADVANCEDTAKEPOS_LINE_DESC_EDIT'        => array('lines', 'AdvTakeposLineDescEdit', 'AdvTakeposLineDescEditHelp'),
		'ADVANCEDTAKEPOS_LINE_DESC_FOLD'        => array('lines', 'AdvTakeposLineDescFold', 'AdvTakeposLineDescFoldHelp'),
		'ADVANCEDTAKEPOS_RECEIPT_LINE_DESC'     => array('lines', 'AdvTakeposReceiptLineDesc', 'AdvTakeposReceiptLineDescHelp'),
		'ADVANCEDTAKEPOS_LINE_DESC_SHORT'       => array('lines', 'AdvTakeposLineDescShort', 'AdvTakeposLineDescShortHelp'),
		'ADVANCEDTAKEPOS_LOCK_PAID_LINES'       => array('lines', 'AdvTakeposLockPaidLines', 'AdvTakeposLockPaidLinesHelp'),
		'ADVANCEDTAKEPOS_PROMOTIONS'            => array('lines', 'AdvTakeposPromotionsOpt', 'AdvTakeposPromotionsOptHelp', 'promotions'),
		// Recherche et scan
		'ADVANCEDTAKEPOS_SEARCH_COUNT'          => array('search', 'AdvTakeposSearchCount', 'AdvTakeposSearchCountHelp'),
		'ADVANCEDTAKEPOS_SEARCH_NO_SOFT_KEYBOARD' => array('search', 'AdvTakeposSearchNoSoftKeyboard', 'AdvTakeposSearchNoSoftKeyboardHelp'),
		'ADVANCEDTAKEPOS_NO_SOFT_KEYBOARD'      => array('search', 'AdvTakeposNoSoftKeyboard', 'AdvTakeposNoSoftKeyboardHelp'),
		'ADVANCEDTAKEPOS_SEARCH_SUPPLIER'       => array('search', 'AdvTakeposSearchSupplier', 'AdvTakeposSearchSupplierHelp'),
		'ADVANCEDTAKEPOS_SEARCH_ATTRIBUTES'     => array('search', 'AdvTakeposSearchAttributes', 'AdvTakeposSearchAttributesHelp'),
		'ADVANCEDTAKEPOS_SEARCH_FEATURES'       => array('search', 'AdvTakeposSearchFeatures', 'AdvTakeposSearchFeaturesHelp'),
		'ADVANCEDTAKEPOS_FAMILY_EXPAND'         => array('search', 'AdvTakeposFamilyExpand', 'AdvTakeposFamilyExpandHelp'),
		'ADVANCEDTAKEPOS_CAMERA_SCAN'           => array('search', 'AdvTakeposCamScan', 'AdvTakeposCamScanHelp'),
		'ADVANCEDTAKEPOS_SCAN_ANYWHERE'         => array('search', 'AdvTakeposScanAnywhere', 'AdvTakeposScanAnywhereHelp'),
		// Paiement
		'ADVANCEDTAKEPOS_HEADER_REMAIN'         => array('payment', 'AdvTakeposHeaderRemain', 'AdvTakeposHeaderRemainHelp'),
		'ADVANCEDTAKEPOS_PAY_CONFIRM'           => array('payment', 'AdvTakeposPayConfirmOpt', 'AdvTakeposPayConfirmOptHelp'),
		'ADVANCEDTAKEPOS_PAY_CANCEL'            => array('payment', 'AdvTakeposPayCancelOpt', 'AdvTakeposPayCancelOptHelp'),
		'ADVANCEDTAKEPOS_AFTER_PAY_EMPTY'       => array('payment', 'AdvTakeposAfterPayEmpty', 'AdvTakeposAfterPayEmptyHelp'),
		'ADVANCEDTAKEPOS_RETURNS'               => array('payment', 'AdvTakeposRtOpt', 'AdvTakeposRtOptHelp'),
		'ADVANCEDTAKEPOS_CREDIT_BUTTON_STATE'   => array('payment', 'AdvTakeposCreditButtonState', 'AdvTakeposCreditButtonStateHelp'),
		'ADVANCEDTAKEPOS_CREDIT_HELP'           => array('payment', 'AdvTakeposCreditHelp', 'AdvTakeposCreditHelpHelp'),
		'ADVANCEDTAKEPOS_ORDER_DEPOSIT'         => array('payment', 'AdvTakeposOdOpt', 'AdvTakeposOdOptHelp', 'commande'),
		'ADVANCEDTAKEPOS_GIFTVOUCHER'           => array('payment', 'AdvTakeposGvOpt', 'AdvTakeposGvOptHelp'),
		'ADVANCEDTAKEPOS_GV_ALLOW_EXPIRED'      => array('payment', 'AdvTakeposGvExpiredOpt', 'AdvTakeposGvExpiredOptHelp'),
		'ADVANCEDTAKEPOS_SAV'                   => array('payment', 'AdvTakeposSavOpt', 'AdvTakeposSavOptHelp', 'sav'),
		'ADVANCEDTAKEPOS_SEND_BUTTON'           => array('payment', 'AdvTakeposSendButton', 'AdvTakeposSendButtonHelp'),
		// Ouverture et cloture
		'ADVANCEDTAKEPOS_CASHCONTROL_TERMINAL'  => array('cash', 'AdvTakeposCashTerminal', 'AdvTakeposCashTerminalHelp'),
		'ADVANCEDTAKEPOS_CASH_STATUS'           => array('cash', 'AdvTakeposCashStatus', 'AdvTakeposCashStatusHelp'),
		'ADVANCEDTAKEPOS_CASH_COUNT_DETAIL'     => array('cash', 'AdvTakeposCashCountDetail', 'AdvTakeposCashCountDetailHelp'),
		'ADVANCEDTAKEPOS_CLOSING_AID'           => array('cash', 'AdvTakeposClosingAid', 'AdvTakeposClosingAidHelp'),
		'ADVANCEDTAKEPOS_CASH_MOVES'            => array('cash', 'AdvTakeposCashMoves', 'AdvTakeposCashMovesHelp'),
		'ADVANCEDTAKEPOS_CLOSING_TOSAFE'        => array('cash', 'AdvTakeposClosingToSafe', 'AdvTakeposClosingToSafeHelp'),
		'ADVANCEDTAKEPOS_POPUP_FIT'             => array('cash', 'AdvTakeposPopupFit', 'AdvTakeposPopupFitHelp'),
		'ADVANCEDTAKEPOS_Z_AUTO'                => array('cash', 'AdvTakeposZAuto', 'AdvTakeposZAutoHelp'),
	);
}

/**
 * Option proposee sur cette instance : sans module requis, ou avec son module actif.
 *
 * @param array{0:string,1:string,2:string,3?:string} $def Definition de l'option (advancedtakeposSetupToggles())
 * @return bool
 */
function advancedtakeposToggleAvailable($def)
{
	return empty($def[3]) || isModEnabled($def[3]);
}

/**
 * Onglets des pages d'administration : un onglet par theme de la page de reglage, puis les boutons de la caisse
 * et la page A propos. Un badge donne le nombre d'options actives de l'onglet.
 *
 * @return array<array{0:string,1:string,2:string}>
 */
function advancedtakeposAdminPrepareHead()
{
	global $langs;

	$langs->loadLangs(array('admin', 'advancedtakepos@advancedtakepos'));

	$active = array();
	foreach (advancedtakeposSetupToggles() as $code => $def) {
		if (!advancedtakeposToggleAvailable($def)) {
			continue;
		}
		$v = getDolGlobalString($code);
		if ($v !== '' && $v !== '0') {
			$active[$def[0]] = (isset($active[$def[0]]) ? $active[$def[0]] : 0) + 1;
		}
	}

	$h = 0;
	$head = array();
	foreach (advancedtakeposSetupTabs() as $key => $tab) {
		$head[$h][0] = dol_buildpath('/advancedtakepos/admin/setup.php', 1).'?tab='.$key;
		$head[$h][1] = '<span class="fa '.$tab['icon'].' paddingrightonly"></span>'.$langs->trans($tab['label']);
		if (!empty($active[$key])) {
			$head[$h][1] .= '<span class="badge marginleftonlyshort">'.$active[$key].'</span>';
		}
		$head[$h][2] = $key;
		$h++;
	}

	$head[$h][0] = dol_buildpath('/advancedtakepos/admin/buttons.php', 1);
	$head[$h][1] = '<span class="fa fa-th-large paddingrightonly"></span>'.$langs->trans('AdvTakeposTabButtons');
	$head[$h][2] = 'buttons';
	$h++;

	$head[$h][0] = dol_buildpath('/advancedtakepos/admin/about.php', 1);
	$head[$h][1] = '<span class="fa fa-info-circle paddingrightonly"></span>'.$langs->trans('About');
	$head[$h][2] = 'about';
	$h++;

	return $head;
}
