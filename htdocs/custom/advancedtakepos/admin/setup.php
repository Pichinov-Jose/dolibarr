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
 * \file    admin/setup.php
 * \ingroup advancedtakepos
 * \brief   Page de configuration en onglets : parametres et options marche/arret par theme.
 */

// Load Dolibarr environment
$res = 0;
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if ($i > 0 && !empty($tmp[$i - 1]) && $tmp[$i - 1] == '/' && $j > 0) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && !empty($tmp[$i]) && $tmp[$i] == '/') {
	$res = @include substr($tmp, 0, $i)."/main.inc.php";
}
if (!$res && file_exists("../../main.inc.php")) {
	$res = @include "../../main.inc.php";
}
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

global $conf, $db, $langs, $user;

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
require_once DOL_DOCUMENT_ROOT.'/core/lib/ajax.lib.php';
require_once DOL_DOCUMENT_ROOT.'/categories/class/categorie.class.php';
dol_include_once('/advancedtakepos/class/actions_advancedtakepos.class.php');
dol_include_once('/advancedtakepos/lib/advancedtakepos.lib.php');

// Translations
$langs->loadLangs(array('admin', 'advancedtakepos@advancedtakepos'));

// Access control
if (!$user->admin) {
	accessforbidden();
}

$action = GETPOST('action', 'aZ09');
// Onglet affiche (un theme de reglages par onglet, voir advancedtakeposSetupTabs()).
$tabs = advancedtakeposSetupTabs();
$tab = GETPOST('tab', 'aZ09');
if (!isset($tabs[$tab])) {
	$tab = 'screen';
}

/*
 * Actions
 */
if ($action == 'saveparams') {
	// Chaque onglet n'envoie que ses propres champs : on n'enregistre que les champs presents dans le formulaire,
	// sans quoi les valeurs des autres onglets seraient remises a zero.
	$err = 0;
	$set = array();
	$maxlevel = getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT');
	if ($maxlevel < 1) {
		$maxlevel = 1;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_INPUT_MODE')) {
		$imode = GETPOSTINT('ADVANCEDTAKEPOS_INPUT_MODE');
		if (!in_array($imode, array(0, 1, 2, 3))) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_INPUT_MODE'] = $imode;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_PRICE_DISCOUNT_MODE')) {
		$mode = GETPOSTINT('ADVANCEDTAKEPOS_PRICE_DISCOUNT_MODE');
		if (!in_array($mode, array(0, 1, 2))) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_PRICE_DISCOUNT_MODE'] = $mode;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_PUBLIC_PRICE_LEVEL')) {
		$publevel = GETPOSTINT('ADVANCEDTAKEPOS_PUBLIC_PRICE_LEVEL');
		if ($publevel < 1 || $publevel > $maxlevel) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_PUBLIC_PRICE_LEVEL'] = $publevel;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_PROMO_LEVEL')) {
		$promolevel = GETPOSTINT('ADVANCEDTAKEPOS_PROMO_LEVEL');
		if ($promolevel < 0 || $promolevel > $maxlevel) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_PROMO_LEVEL'] = $promolevel;
	}
	foreach (array('ADVANCEDTAKEPOS_MAXPRODUCT_MOBILE', 'ADVANCEDTAKEPOS_MAXPRODUCT_TABLET') as $gk) {
		if (GETPOSTISSET($gk)) {
			$gv = GETPOSTINT($gk);
			if ($gv != 0 && ($gv < 6 || $gv > 60)) {
				$err++;
			}
			$set[$gk] = $gv;
		}
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_DESKTOP_PRESET')) {
		$preset = GETPOSTINT('ADVANCEDTAKEPOS_DESKTOP_PRESET');
		if (!in_array($preset, array(0, 1, 2, 3))) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_DESKTOP_PRESET'] = $preset;
		// Presets grille desktop : A 24 produits (grille 26 + pager), B 30 (grille 32 + 10/rangee), C natif 22.
		if ($preset == 1) {
			$set['ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP'] = 26;
			$set['ADVANCEDTAKEPOS_DESKTOP_PAGER'] = 1;
			$set['ADVANCEDTAKEPOS_TILES_PER_ROW_DESKTOP'] = 0;
		} elseif ($preset == 2) {
			$set['ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP'] = 32;
			$set['ADVANCEDTAKEPOS_DESKTOP_PAGER'] = 1;
			$set['ADVANCEDTAKEPOS_TILES_PER_ROW_DESKTOP'] = 10;
		} elseif ($preset == 3) {
			$set['ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP'] = 24;
			$set['ADVANCEDTAKEPOS_DESKTOP_PAGER'] = 0;
			$set['ADVANCEDTAKEPOS_TILES_PER_ROW_DESKTOP'] = 0;
		} elseif (GETPOSTISSET('ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP')) {
			// Le preset fixe deja la grille desktop : le champ ne compte qu'en mode manuel (sinon il ecrasait le preset).
			$gd = GETPOSTINT('ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP');
			if ($gd != 0 && ($gd < 6 || $gd > 60)) {
				$err++;
			}
			$set['ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP'] = $gd;
		}
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_PAGER_POS')) {
		$set['ADVANCEDTAKEPOS_PAGER_POS'] = (GETPOSTINT('ADVANCEDTAKEPOS_PAGER_POS') == 1 ? 1 : 0);
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_TILE_LINES')) {
		$tilelines = GETPOSTINT('ADVANCEDTAKEPOS_TILE_LINES');
		if ($tilelines < 2 || $tilelines > 6) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_TILE_LINES'] = $tilelines;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_PRODUCT_CARD_TAB')) {
		$prodtab = GETPOST('ADVANCEDTAKEPOS_PRODUCT_CARD_TAB', 'aZ09');
		if (!array_key_exists($prodtab, ActionsAdvancedTakepos::productCardTabs())) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_PRODUCT_CARD_TAB'] = $prodtab;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_THIRDPARTY_CARD_TAB')) {
		$soctab = GETPOST('ADVANCEDTAKEPOS_THIRDPARTY_CARD_TAB', 'aZ09');
		if (!array_key_exists($soctab, ActionsAdvancedTakepos::thirdpartyCardTabs())) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_THIRDPARTY_CARD_TAB'] = $soctab;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_ALT_BARCODES')) {
		// Sources de codes secondaires : jetons pfp, multibarcode, ef:<champ>, tbl:<table>:<code>:<produit> (noms SQL seulement).
		$altsources = preg_replace('/\s+/', '', GETPOST('ADVANCEDTAKEPOS_ALT_BARCODES', 'alphanohtml'));
		$alttoken = '(pfp|multibarcode|ef:[a-zA-Z0-9_]+|tbl:[a-zA-Z0-9_]+:[a-zA-Z0-9_]+:[a-zA-Z0-9_]+|ref:pfp|ref:ef:[a-zA-Z0-9_]+)';
		if ($altsources !== '' && !preg_match('/^'.$alttoken.'(,'.$alttoken.')*$/', $altsources)) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_ALT_BARCODES'] = $altsources;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_DEPOSIT_PERCENT')) {
		// Commande + acompte : pourcentage propose, de 1 a 100 (jamais 0).
		$deppct = GETPOSTINT('ADVANCEDTAKEPOS_DEPOSIT_PERCENT');
		if ($deppct < 1 || $deppct > 100) {
			$err++;
		}
		$set['ADVANCEDTAKEPOS_DEPOSIT_PERCENT'] = $deppct;
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_DEPOSIT_NOTE')) {
		// Mention imprimee sur le bon de commande / recu d'acompte (texte simple).
		$set['ADVANCEDTAKEPOS_DEPOSIT_NOTE'] = dol_string_nohtmltag(GETPOST('ADVANCEDTAKEPOS_DEPOSIT_NOTE', 'restricthtml'));
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_DRAWER_GROUP')) {
		// Tiroir commun : numeros de caisse separes par des virgules (la premiere = caisse principale), au moins deux.
		$drawer = array_values(array_unique(array_filter(explode(',', preg_replace('/[^0-9,]/', '', GETPOST('ADVANCEDTAKEPOS_DRAWER_GROUP', 'alphanohtml'))), 'strlen')));
		$set['ADVANCEDTAKEPOS_DRAWER_GROUP'] = (count($drawer) > 1) ? implode(',', $drawer) : '';
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_RETURNS_DEFECT_WH')) {
		$defwh = GETPOSTINT('ADVANCEDTAKEPOS_RETURNS_DEFECT_WH');
		$set['ADVANCEDTAKEPOS_RETURNS_DEFECT_WH'] = ($defwh > 0 ? $defwh : '');
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_SAFE_ACCOUNT')) {
		$safeacc = GETPOSTINT('ADVANCEDTAKEPOS_SAFE_ACCOUNT');
		$set['ADVANCEDTAKEPOS_SAFE_ACCOUNT'] = ($safeacc > 0 ? $safeacc : '');
	}
	foreach (array('ADVANCEDTAKEPOS_BRAND_PRIMARY', 'ADVANCEDTAKEPOS_BRAND_ACCENT', 'ADVANCEDTAKEPOS_BRAND_SOFT') as $bk) {
		// Couleurs de marque : #rrggbb ou vide.
		if (GETPOSTISSET($bk)) {
			$bv = strtolower(trim(GETPOST($bk, 'alphanohtml')));
			$set[$bk] = preg_match('/^#[0-9a-f]{6}$/', $bv) ? $bv : '';
		}
	}
	if (GETPOSTISSET('ADVANCEDTAKEPOS_EXPENSE_CATEGORIES')) {
		// Categories des depenses de caisse : lignes compte|libelle (comptes alphanumeriques seulement).
		$expcats = array();
		foreach (preg_split('/[\r\n;]+/', GETPOST('ADVANCEDTAKEPOS_EXPENSE_CATEGORIES', 'restricthtml')) as $line) {
			$p = array_map('trim', explode('|', $line, 2));
			if ($p[0] !== '' && preg_match('/^[0-9A-Za-z._-]{1,32}$/', $p[0])) {
				$expcats[] = $p[0].'|'.(isset($p[1]) ? dol_string_nohtmltag($p[1]) : $p[0]);
			}
		}
		$set['ADVANCEDTAKEPOS_EXPENSE_CATEGORIES'] = implode("\n", $expcats);
	}
	// Categorie racine par caisse (0 = celle du reglage TakePOS, commune a toutes les caisses).
	for ($t = 1; $t <= max(1, getDolGlobalInt('TAKEPOS_NUM_TERMINALS')); $t++) {
		if (GETPOSTISSET('ADVANCEDTAKEPOS_ROOT_CATEGORY_ID'.$t)) {
			$rootcat = GETPOSTINT('ADVANCEDTAKEPOS_ROOT_CATEGORY_ID'.$t);
			$set['ADVANCEDTAKEPOS_ROOT_CATEGORY_ID'.$t] = ($rootcat > 0 ? $rootcat : 0);
		}
	}
	if (!$err) {
		foreach ($set as $k => $v) {
			dolibarr_set_const($db, $k, $v, 'chaine', 0, '', $conf->entity);
		}
		setEventMessages($langs->trans('SetupSaved'), null, 'mesgs');
		header('Location: '.$_SERVER['PHP_SELF'].'?tab='.urlencode($tab));
		exit;
	}
	setEventMessages($langs->trans('ErrorBadValue'), null, 'errors');
}

/*
 * View
 */
$form = new Form($db);

$help_url = '';
$title = $langs->trans('AdvancedTakeposSetup');
llxHeader('', $title, $help_url, '', 0, 0, '', '', '', 'mod-advancedtakepos page-admin-setup');

$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans("BackToModuleList").'</a>';
print load_fiche_titre($title, $linkback, 'title_setup');

$head = advancedtakeposAdminPrepareHead();
print dol_get_fiche_head($head, $tab, '', -1, '');

print '<span class="opacitymedium">'.$langs->trans($tabs[$tab]['desc']).'</span><br><br>';

// --- Parametres (valeurs) de l'onglet ---
$rows = array();
if ($tab == 'lines') {
	$imodes = array(0 => $langs->trans('AdvTakeposIMNative'), 1 => $langs->trans('AdvTakeposIMInline'), 2 => $langs->trans('AdvTakeposIMPopup'), 3 => $langs->trans('AdvTakeposIMPopupOnly'));
	$rows[] = array('AdvTakeposInputMode', 'AdvTakeposInputModeHelp', $form->selectarray('ADVANCEDTAKEPOS_INPUT_MODE', $imodes, getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2), 0));
	$modes = array(0 => $langs->trans('AdvTakeposPDModeNative'), 1 => $langs->trans('AdvTakeposPDModeReset'), 2 => $langs->trans('AdvTakeposPDModeConvert'));
	$rows[] = array('AdvTakeposPriceDiscountMode', 'AdvTakeposPriceDiscountModeHelp', $form->selectarray('ADVANCEDTAKEPOS_PRICE_DISCOUNT_MODE', $modes, getDolGlobalInt('ADVANCEDTAKEPOS_PRICE_DISCOUNT_MODE', 1), 0));
	// Niveau de prix servant de reference au "prix public" affiche a cote du prix applique.
	$maxlevel = getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT');
	if ($maxlevel < 1) {
		$maxlevel = 1;
	}
	$levels = array();
	for ($l = 1; $l <= $maxlevel; $l++) {
		$lab = getDolGlobalString('PRODUIT_MULTIPRICES_LABEL'.$l);
		$levels[$l] = $langs->trans('AdvTakeposLevelN', $l).($lab ? ' - '.$lab : '');
	}
	$rows[] = array('AdvTakeposPublicPriceLevel', 'AdvTakeposPublicPriceLevelHelp', $form->selectarray('ADVANCEDTAKEPOS_PUBLIC_PRICE_LEVEL', $levels, getDolGlobalInt('ADVANCEDTAKEPOS_PUBLIC_PRICE_LEVEL', 1), 0));
	// Niveau promo : l'ecart entre le tarif du client et ce niveau, quand il est inferieur, devient une remise.
	$promolevels = array(0 => $langs->trans('Disabled')) + $levels;
	$rows[] = array('AdvTakeposPromoLevel', 'AdvTakeposPromoLevelHelp', $form->selectarray('ADVANCEDTAKEPOS_PROMO_LEVEL', $promolevels, getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL'), 0));
}
if ($tab == 'payment' && isModEnabled('stock')) {
	// Retour / echange : entrepot ou vont les articles rendus defectueux (un entrepot dedie, distinct de ceux des caisses).
	$whs = array(0 => '');
	$reswh = $db->query("SELECT rowid, ref, lieu FROM ".MAIN_DB_PREFIX."entrepot WHERE entity IN (".getEntity('stock').") AND statut = 1 ORDER BY ref");
	while ($reswh && ($ow = $db->fetch_object($reswh))) {
		$whs[(int) $ow->rowid] = $ow->ref.($ow->lieu ? ' - '.$ow->lieu : '');
	}
	$rows[] = array('AdvTakeposRtDefectWh', 'AdvTakeposRtDefectWhHelp', $form->selectarray('ADVANCEDTAKEPOS_RETURNS_DEFECT_WH', $whs, getDolGlobalInt('ADVANCEDTAKEPOS_RETURNS_DEFECT_WH'), 0));
}
if ($tab == 'payment' && isModEnabled('commande')) {
	$rows[] = array('AdvTakeposDepositPercent', 'AdvTakeposDepositPercentHelp', '<input type="number" min="1" max="100" name="ADVANCEDTAKEPOS_DEPOSIT_PERCENT" value="'.getDolGlobalInt('ADVANCEDTAKEPOS_DEPOSIT_PERCENT', 30).'" class="width75"> %');
	$rows[] = array('AdvTakeposDepositNote', 'AdvTakeposDepositNoteHelp', '<textarea name="ADVANCEDTAKEPOS_DEPOSIT_NOTE" rows="3" class="minwidth300" placeholder="'.dol_escape_htmltag($langs->trans('AdvTakeposOdReceiptNoteDefault')).'">'.dol_escape_htmltag(getDolGlobalString('ADVANCEDTAKEPOS_DEPOSIT_NOTE')).'</textarea>');
}
if ($tab == 'search') {
	$rows[] = array('AdvTakeposAltBarcodes', 'AdvTakeposAltBarcodesHelp', '<input type="text" name="ADVANCEDTAKEPOS_ALT_BARCODES" value="'.dol_escape_htmltag(getDolGlobalString('ADVANCEDTAKEPOS_ALT_BARCODES')).'" class="minwidth300" placeholder="pfp,ef:ean_kezia">');
}
if ($tab == 'cash') {
	$rows[] = array('AdvTakeposDrawerGroup', 'AdvTakeposDrawerGroupHelp', '<input type="text" name="ADVANCEDTAKEPOS_DRAWER_GROUP" value="'.dol_escape_htmltag(getDolGlobalString('ADVANCEDTAKEPOS_DRAWER_GROUP')).'" class="width100" placeholder="1,2">');
	// Compte du coffre (mouvements de caisse et remise en coffre) : un compte de type caisse distinct de ceux des caisses.
	$safeaccounts = array(0 => '');
	$resacc = $db->query("SELECT rowid, ref, label FROM ".MAIN_DB_PREFIX."bank_account WHERE entity IN (".getEntity('bank_account').") AND clos = 0 ORDER BY label");
	while ($resacc && ($oa = $db->fetch_object($resacc))) {
		$safeaccounts[(int) $oa->rowid] = $oa->label.' ('.$oa->ref.')';
	}
	$rows[] = array('AdvTakeposSafeAccount', 'AdvTakeposSafeAccountHelp', $form->selectarray('ADVANCEDTAKEPOS_SAFE_ACCOUNT', $safeaccounts, getDolGlobalInt('ADVANCEDTAKEPOS_SAFE_ACCOUNT'), 0));
	$rows[] = array('AdvTakeposExpenseCategories', 'AdvTakeposExpenseCategoriesHelp', '<textarea name="ADVANCEDTAKEPOS_EXPENSE_CATEGORIES" rows="4" class="minwidth300" placeholder="471|'.dol_escape_htmltag($langs->trans('AdvTakeposCMExpenseDefault')).'">'.dol_escape_htmltag(getDolGlobalString('ADVANCEDTAKEPOS_EXPENSE_CATEGORIES')).'</textarea>');
}
if ($tab == 'theme') {
	foreach (array('ADVANCEDTAKEPOS_BRAND_PRIMARY' => 'AdvTakeposBrandPrimary', 'ADVANCEDTAKEPOS_BRAND_ACCENT' => 'AdvTakeposBrandAccent', 'ADVANCEDTAKEPOS_BRAND_SOFT' => 'AdvTakeposBrandSoft') as $bk => $bl) {
		$bv = getDolGlobalString($bk);
		$rows[] = array($bl, 'AdvTakeposBrandColorsHelp', '<input type="color" value="'.dol_escape_htmltag($bv !== '' ? $bv : '#ffffff').'" oninput="this.nextElementSibling.value=this.value"> '
			.'<input type="text" name="'.$bk.'" value="'.dol_escape_htmltag($bv).'" class="width75" placeholder="#rrggbb" pattern="#[0-9a-fA-F]{6}">');
	}
}
if ($tab == 'screen') {
	$rows[] = array('AdvTakeposGridMobile', 'AdvTakeposGridHelp', '<input type="number" min="0" max="60" name="ADVANCEDTAKEPOS_MAXPRODUCT_MOBILE" value="'.getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_MOBILE').'" class="width75">');
	$rows[] = array('AdvTakeposGridTablet', 'AdvTakeposGridHelp', '<input type="number" min="0" max="60" name="ADVANCEDTAKEPOS_MAXPRODUCT_TABLET" value="'.getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_TABLET').'" class="width75">');
	$presets = array(0 => $langs->trans('AdvTakeposPresetManual'), 1 => $langs->trans('AdvTakeposPresetA'), 2 => $langs->trans('AdvTakeposPresetB'), 3 => $langs->trans('AdvTakeposPresetC'));
	$rows[] = array('AdvTakeposDesktopPreset', 'AdvTakeposDesktopPresetHelp', $form->selectarray('ADVANCEDTAKEPOS_DESKTOP_PRESET', $presets, getDolGlobalInt('ADVANCEDTAKEPOS_DESKTOP_PRESET', 1), 0));
	$ppos = array(0 => $langs->trans('AdvTakeposPagerFloat'), 1 => $langs->trans('AdvTakeposPagerUnderActions'));
	$rows[] = array('AdvTakeposPagerPos', 'AdvTakeposPagerPosHelp', $form->selectarray('ADVANCEDTAKEPOS_PAGER_POS', $ppos, getDolGlobalInt('ADVANCEDTAKEPOS_PAGER_POS'), 0));
	$rows[] = array('AdvTakeposGridDesktop', 'AdvTakeposGridHelp', '<input type="number" min="0" max="60" name="ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP" value="'.getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP').'" class="width75">');
	$rows[] = array('AdvTakeposTileLines', 'AdvTakeposTileLinesHelp', '<input type="number" min="2" max="6" name="ADVANCEDTAKEPOS_TILE_LINES" value="'.getDolGlobalInt('ADVANCEDTAKEPOS_TILE_LINES', 4).'" class="width75">');
	// Onglet d'ouverture des fiches produit et tiers en popup (libelles des onglets du coeur).
	$langs->loadLangs(array('products', 'stocks', 'companies', 'agenda'));
	$prodtabs = array('card' => $langs->trans('Card'), 'stock' => $langs->trans('Stock'), 'price' => $langs->trans('SellingPrices'),
		'suppliers' => $langs->trans('BuyingPrices'), 'referers' => $langs->trans('Referers'), 'stats' => $langs->trans('Statistics'),
		'documents' => $langs->trans('Documents'), 'agenda' => $langs->trans('Events'));
	$rows[] = array('AdvTakeposProductCardTab', 'AdvTakeposProductCardTabHelp', $form->selectarray('ADVANCEDTAKEPOS_PRODUCT_CARD_TAB', $prodtabs, getDolGlobalString('ADVANCEDTAKEPOS_PRODUCT_CARD_TAB', 'card'), 0));
	$soctabs = array('card' => $langs->trans('ThirdParty'), 'customer' => $langs->trans('Customer'), 'contact' => $langs->trans('ContactsAddresses'),
		'consumption' => $langs->trans('Referers'), 'note' => $langs->trans('Notes'), 'documents' => $langs->trans('Documents'), 'agenda' => $langs->trans('Events'));
	$rows[] = array('AdvTakeposThirdpartyCardTab', 'AdvTakeposThirdpartyCardTabHelp', $form->selectarray('ADVANCEDTAKEPOS_THIRDPARTY_CARD_TAB', $soctabs, getDolGlobalString('ADVANCEDTAKEPOS_THIRDPARTY_CARD_TAB', 'card'), 0));
	// Categorie racine par caisse : le reglage natif TAKEPOS_ROOT_CATEGORY_ID vaut pour toutes les caisses.
	for ($t = 1; $t <= max(1, getDolGlobalInt('TAKEPOS_NUM_TERMINALS')); $t++) {
		$tname = getDolGlobalString('TAKEPOS_TERMINAL_NAME_'.$t, $langs->trans('TerminalName', $t));
		$rows[] = array(array('AdvTakeposRootCategory', $tname), 'AdvTakeposRootCategoryHelp',
			$form->select_all_categories(Categorie::TYPE_PRODUCT, getDolGlobalInt('ADVANCEDTAKEPOS_ROOT_CATEGORY_ID'.$t), 'ADVANCEDTAKEPOS_ROOT_CATEGORY_ID'.$t, 64, 0, 0, 0, 'maxwidth200'));
	}
}
if (!empty($rows)) {
	print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'?tab='.urlencode($tab).'">';
	print '<input type="hidden" name="token" value="'.newToken().'">';
	print '<input type="hidden" name="action" value="saveparams">';
	print '<input type="hidden" name="tab" value="'.dol_escape_htmltag($tab).'">';
	print '<div class="div-table-responsive-no-min">';
	print '<table class="noborder centpercent">';
	print '<tr class="liste_titre"><td>'.$langs->trans('AdvTakeposParams').'</td><td class="center" width="220">'.$langs->trans('Value').'</td></tr>';
	foreach ($rows as $r) {
		$label = is_array($r[0]) ? $langs->trans($r[0][0], $r[0][1]) : $langs->trans($r[0]);
		print '<tr class="oddeven"><td>'.$form->textwithpicto($label, $langs->trans($r[1])).'</td><td class="center">'.$r[2].'</td></tr>';
	}
	print '</table></div>';
	print '<div class="center" style="margin:10px 0 18px;"><input type="submit" class="button" value="'.$langs->trans('Save').'"></div>';
	print '</form>';
}

// --- Options marche/arret de l'onglet ---
print '<div class="div-table-responsive-no-min">';
print '<table class="noborder centpercent">';
print '<tr class="liste_titre">';
print '<td>'.$langs->trans('Parameter').'</td>';
print '<td class="center" width="120">'.$langs->trans('Status').'</td>';
print '</tr>';
foreach (advancedtakeposSetupToggles() as $code => $def) {
	if ($def[0] !== $tab || !advancedtakeposToggleAvailable($def)) {
		continue;
	}
	print '<tr class="oddeven"><td>';
	print $form->textwithpicto($langs->trans($def[1]), $langs->trans($def[2]));
	print '</td><td class="center">';
	print ajax_constantonoff($code, array(), $conf->entity, 0, 0, 1, 0);
	print '</td></tr>';
}
print '</table>';
print '</div>';

print dol_get_fiche_end();

// End of page
llxFooter();
$db->close();
