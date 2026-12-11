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
 * \file    class/actions_advancedtakepos.class.php
 * \ingroup advancedtakepos
 * \brief   Hooks TakePOS : stock, prix public TTC + %, largeur produits, niveau de prix, police.
 *
 * Reproduit par hooks le rendu du port coeur (commit 45491d4, "NEW TakePOS can show
 * the stock and the public price"), sans modifier le coeur, plus quelques extras Serious
 * (% d'ecart, niveau de prix dans le titre, police reduite, pleine largeur sans categories).
 */

/**
 * Class ActionsAdvancedTakepos
 */
class ActionsAdvancedTakepos
{
	/** @var string Lu par le HookManager (PHP 8.2 : plus de propriete dynamique) */
	public $error = '';
	/** @var string[] Idem */
	public $warnings = array();
	/** @var DoliDB */
	public $db;
	/** @var string Lu par HookManager::executeHooks() (hooks 'output') */
	public $resprints;
	/** @var array<string,mixed> Lu par HookManager::executeHooks() pour fusionner dans resArray */
	public $results = array();
	/** @var string[] */
	public $errors = array();

	/** @var array<int,float|null> Cache du prix TTC de reference par produit (evite une requete par ligne) */
	private static $refpricecache = array();

	/** @var array<int,int> Cache niveau de prix par tiers (evite un fetch par ligne) */
	private static $levelcache = array();

	/** @var bool|null Promotions datees disponibles (option + module Promotions + attributs de ligne) */
	private static $promoenabled = null;

	/** @var array<string,array{ht:float,ttc:float}|null> Prix normal du client par niveau et produit (promotions) */
	private static $promobasecache = array();

	/** @var array<int,Societe|null> Clients charges pour le calcul des promotions */
	private static $promosoccache = array();

	/** Nombre de produits au-dela duquel un mot de la recherche etendue reste en sous-requete */
	const EXTENDED_SEARCH_MAX_IDS = 5000;

	/** @var int[] Produits trouves par un code secondaire pour la recherche en cours (printFieldListWhere) */
	private $altBarcodeIds = array();

	/** @var string Code cherche quand il a trouve des produits par un code secondaire */
	private $altBarcodeTerm = '';

	/** Types de liens productfamily dont le parent est une fiche famille (ADVANCEDTAKEPOS_FAMILY_EXPAND) */
	const FAMILY_LINK_TYPES = "'kezia','parent'";

	/** @var string Condition sur p.rowid des declinaisons proposees a la place des familles masquees ('' si aucune) */
	private $familyChildIn = '';

	/** @var string Texte cherche quand des declinaisons remplacent une famille (jamais d'ajout direct au panier) */
	private $familyTerm = '';

	/**
	 * @param DoliDB $db Database handler
	 */
	public function __construct($db)
	{
		$this->db = $db;
		$this->overrideTerminalSettings();
		$this->ensureDrawerFence();
	}

	/**
	 * Caisse de l'ecran TakePOS en cours, dans le meme ordre que takepos/index.php : caisse demandee, sinon celle de
	 * la session, sinon le cookie (le hook est instancie avant que index.php ne range la caisse en session).
	 *
	 * @return int Numero de caisse, 0 si inconnu
	 */
	private function currentTerminal()
	{
		$term = GETPOSTINT('setterminal');
		if ($term <= 0 && !empty($_SESSION['takeposterminal'])) {
			$term = (int) $_SESSION['takeposterminal'];
		}
		if ($term <= 0 && !empty($_COOKIE['takeposterminal'])) {
			$term = (int) $_COOKIE['takeposterminal'];
		}
		return $term;
	}

	/**
	 * Caisses qui partagent le tiroir de la caisse $term (ADVANCEDTAKEPOS_DRAWER_GROUP, ex. "1,2"), dans l'ordre du
	 * reglage : la premiere est la caisse principale, qui porte l'ecart du tiroir a la cloture.
	 *
	 * @param  string|int $term Numero de caisse
	 * @return string[]         Caisses du tiroir, vide si la caisse n'est dans aucun tiroir commun
	 */
	public static function drawerGroup($term)
	{
		$group = array_values(array_unique(array_filter(array_map('trim', explode(',', getDolGlobalString('ADVANCEDTAKEPOS_DRAWER_GROUP'))), 'strlen')));
		return (count($group) > 1 && in_array((string) $term, $group, true)) ? $group : array();
	}

	/**
	 * Tiroir commun (ADVANCEDTAKEPOS_DRAWER_GROUP) : la premiere caisse du tiroir lancee dans la journee ouvre le tiroir
	 * (popup d'ouverture du coeur, fond de caisse). Quand une autre caisse du tiroir est lancee ensuite, elle recoit ici
	 * sa propre ouverture du jour, a 0 et sur la meme periode, AVANT le controle d'ouverture de takepos/index.php : elle
	 * n'affiche donc pas la popup. Chaque caisse garde ainsi sa cloture legale (totaux et cumuls par caisse).
	 *
	 * @return void
	 */
	private function ensureDrawerFence()
	{
		global $conf, $user;

		$script = isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : '';
		if (!preg_match('/\/takepos\/index\.php$/', $script) || !getDolGlobalString('TAKEPOS_CONTROL_CASH_OPENING')) {
			return;
		}
		if (empty($user->id) || !$user->hasRight('takepos', 'run')) {
			return;
		}
		$term = $this->currentTerminal();
		$group = self::drawerGroup($term);
		if ($term <= 0 || empty($group)) {
			return;
		}
		$in = "'".implode("','", array_map(array($this->db, 'escape'), $group))."'";
		$sql = "SELECT rowid, posnumber, status, day_close, month_close, year_close, hour_close, min_close, sec_close";
		$sql .= " FROM ".MAIN_DB_PREFIX."pos_cash_fence";
		$sql .= " WHERE entity = ".((int) $conf->entity)." AND posmodule = 'takepos' AND posnumber IN (".$in.")";
		$sql .= " AND date_creation > '".$this->db->idate(dol_get_first_hour(dol_now()))."'";
		$sql .= " ORDER BY rowid";
		$resql = $this->db->query($sql);
		if (!$resql) {
			return;
		}
		$open = null;
		while ($obj = $this->db->fetch_object($resql)) {
			if ((string) $obj->posnumber === (string) $term) {
				return; // Cette caisse a deja une ouverture aujourd'hui (ouverte ou cloturee) : comportement du coeur.
			}
			if ((int) $obj->status == 0 && $open === null) {
				$open = $obj;
			}
		}
		if ($open === null) {
			return; // Tiroir pas encore ouvert (ou deja cloture) : popup d'ouverture du coeur.
		}
		require_once DOL_DOCUMENT_ROOT.'/compta/cashcontrol/class/cashcontrol.class.php';
		$cc = new CashControl($this->db);
		$cc->opening = 0;
		$cc->posmodule = 'takepos';
		$cc->posnumber = (string) $term;
		foreach (array('day_close', 'month_close', 'year_close', 'hour_close', 'min_close', 'sec_close') as $f) {
			$cc->$f = $open->$f;
		}
		$this->db->begin();
		if ($cc->create($user) > 0) {
			$this->db->commit();
			dol_syslog('advancedtakepos: tiroir commun, ouverture a 0 de la caisse '.$term.' (tiroir ouvert par l\'ouverture '.$open->rowid.')');
		} else {
			$this->db->rollback();
			dol_syslog('advancedtakepos: tiroir commun, echec de l\'ouverture de la caisse '.$term.' : '.$cc->error, LOG_ERR);
		}
	}

	/**
	 * Reglages propres a CET appareil et a CETTE caisse, poses en memoire pour la requete en cours.
	 *
	 * Le coeur ne connait qu'une valeur globale de TAKEPOS_NB_MAXPRODUCT et de TAKEPOS_ROOT_CATEGORY_ID, et
	 * takepos/index.php les lit juste apres initHooks('takeposfrontend'), sans hook entre les deux : on les
	 * surcharge donc a l'instanciation de la classe, dans $conf->global seulement (rien n'est ecrit en base).
	 * - taille de grille : cookie advtpgrid pose par le JS selon la classe d'appareil, sur toutes les pages
	 *   TakePOS (le CSS du pager, rendu aussi par invoice.php, doit suivre la meme valeur) ;
	 * - categorie racine : ADVANCEDTAKEPOS_ROOT_CATEGORY_ID<n> de la caisse n, sur l'ecran de caisse
	 *   seulement (la recherche de ajax.php reste ouverte a tout le catalogue).
	 *
	 * @return void
	 */
	private function overrideTerminalSettings()
	{
		global $conf;

		$script = isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : '';
		if (strpos($script, '/takepos/') === false) {
			return;
		}
		$gridmanaged = getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_MOBILE') > 0 || getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_TABLET') > 0 || getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP') > 0;
		$grid = isset($_COOKIE['advtpgrid']) ? (int) $_COOKIE['advtpgrid'] : 0;
		if ($gridmanaged && $grid >= 6 && $grid <= 60) {
			$conf->global->TAKEPOS_NB_MAXPRODUCT = $grid;
		}
		if (!preg_match('/\/takepos\/index\.php$/', $script)) {
			return;
		}
		$term = $this->currentTerminal();
		$root = $term > 0 ? getDolGlobalInt('ADVANCEDTAKEPOS_ROOT_CATEGORY_ID'.$term) : 0;
		if ($root > 0) {
			$conf->global->TAKEPOS_ROOT_CATEGORY_ID = $root;
		}
	}

	/**
	 * Niveau de prix du CLIENT de la vente en cours.
	 *
	 * En contexte ajax, le client courant est passe via thirdpartyid (il surcharge le
	 * client par defaut du terminal) ; sinon on retombe sur le client par defaut du terminal.
	 * C'est ce niveau qui gouverne les prix affiches, donc c'est lui qu'il faut refleter.
	 *
	 * @return int Niveau de prix (>=1)
	 */
	private function getCustomerLevel()
	{
		$socid = GETPOSTINT('thirdpartyid');
		if ($socid <= 0) {
			$socid = $this->terminalDefaultSocid();
		}
		return $this->priceLevelOfSocid($socid);
	}

	/**
	 * Niveau de prix servant de reference "prix public" (prix affiche a cote et % d'ecart).
	 * Par defaut le niveau 1 ; configurable par ADVANCEDTAKEPOS_PUBLIC_PRICE_LEVEL quand le prix
	 * public conseille ne vit pas sur le niveau 1. Borne au nombre de niveaux actifs.
	 *
	 * @return int niveau de prix (>= 1)
	 */
	private function publicPriceLevel()
	{
		$level = getDolGlobalInt('ADVANCEDTAKEPOS_PUBLIC_PRICE_LEVEL', 1);
		$max = getDolGlobalInt('PRODUIT_MULTIPRICES_LIMIT');
		if ($max < 1) {
			$max = 1;
		}
		if ($level < 1 || $level > $max) {
			$level = 1;
		}
		return $level;
	}

	/**
	 * Hook completeTakePosAddLine : facturer la ligne au prix de reference (le PPC) et porter
	 * l'ecart en remise, pour que le ticket lise "PPC - remise = net" au lieu du seul net.
	 * Le montant net est rigoureusement inchange : seule la presentation change, et les
	 * statistiques de remise deviennent exploitables.
	 *
	 * Le coeur (takepos/invoice.php) remplace sa ligne par notre tableau quand le hook rend 0
	 * et que resArray n'est pas vide ; on renseigne donc $this->results.
	 *
	 * @param  array<string,mixed>  $parameters  Contient 'prod' et 'line'
	 * @param  CommonObject         $object      La facture en cours
	 * @param  string               $action      Action
	 * @param  HookManager          $hookmanager Gestionnaire de hooks
	 * @return int                               0 (on laisse le coeur ajouter la ligne)
	 */
	public function completeTakePosAddLine($parameters, &$object, &$action, $hookmanager)
	{
		$this->results = array();
		$descshort = (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_SHORT') == 1);
		if (!$descshort && getDolGlobalInt('ADVANCEDTAKEPOS_LINE_AT_PUBLIC_PRICE') != 1 && getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL') <= 0) {
			return 0;
		}
		$prod = isset($parameters['prod']) ? $parameters['prod'] : null;
		$line = isset($parameters['line']) ? $parameters['line'] : null;
		if (!is_object($prod) || !is_array($line)) {
			return 0;
		}
		// Description de la ligne (ADVANCEDTAKEPOS_LINE_DESC_SHORT) : le coeur y recopie toute la description de la fiche,
		// souvent plusieurs paragraphes HTML repris du site, imprimes en entier sur la facture PDF. On ne garde qu'une
		// seule ligne courte (texte simple), sinon rien. Les reglages de prix ci-dessous partent de cette ligne.
		if ($descshort && isset($line['description'])) {
			$nd = self::shortLineDesc($line['description']);
			if ($nd !== (string) $line['description']) {
				$line['description'] = $nd;
				$this->results = $line;
			}
		}
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_AT_PUBLIC_PRICE') != 1 && getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL') <= 0) {
			return 0;
		}
		// Prix promo (ADVANCEDTAKEPOS_PROMO_LEVEL = niveau promo, 0 = inactif) : la ligne reste
		// AU PRIX APPLIQUE (le prix boutique du niveau du client) et l'ecart vers le niveau promo
		// est porte en remise quand ce niveau existe et est inferieur -> le ticket lit
		// "prix boutique - remise = prix promo". Une remise deja posee n'est jamais ecrasee.
		$promolevel = getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL');
		if ($promolevel > 0 && empty($line['remise_percent'])) {
			$promoht  = empty($prod->multiprices[$promolevel]) ? 0 : (float) $prod->multiprices[$promolevel];
			$promottc = empty($prod->multiprices_ttc[$promolevel]) ? 0 : (float) $prod->multiprices_ttc[$promolevel];
			$netht  = (float) $line['price'];
			$netttc = (float) $line['price_ttc'];
			$base = 0; $cible = 0;
			if ($promottc > 0 && $netttc > 0 && $promottc < $netttc) {
				$base = $netttc; $cible = $promottc;
			} elseif ($promoht > 0 && $netht > 0 && $promoht < $netht) {
				$base = $netht; $cible = $promoht;
			}
			if ($base > 0) {
				$remise = (1 - $cible / $base) * 100;
				$arrondi = round($remise, 2);
				$line['remise_percent'] = (abs($base * (1 - $arrondi / 100) - $cible) < 0.005) ? $arrondi : round($remise, 4);
				$this->results = $line;
				return 0;
			}
		}
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_AT_PUBLIC_PRICE') != 1) {
			return 0;
		}
		// Niveau du client de la vente : la facture porte le tiers, plus sur que le parametre d'URL.
		$level = (is_object($object) && !empty($object->socid)) ? $this->priceLevelOfSocid($object->socid) : $this->getCustomerLevel();
		$publevel = $this->publicPriceLevel();
		if ($publevel == $level) {
			return 0;	// rien a montrer : le prix de reference EST le prix applique
		}
		// Une remise deja posee (ligne libre, promotion) n'est jamais ecrasee.
		if (!empty($line['remise_percent'])) {
			return 0;
		}
		$pubht  = empty($prod->multiprices[$publevel]) ? 0 : (float) $prod->multiprices[$publevel];
		$pubttc = empty($prod->multiprices_ttc[$publevel]) ? 0 : (float) $prod->multiprices_ttc[$publevel];
		$netht  = (float) $line['price'];
		$netttc = (float) $line['price_ttc'];
		// On calcule le taux sur la base qui porte le prix, et seulement si le PPC est au-dessus.
		if ($pubttc > 0 && $netttc > 0) {
			if ($pubttc <= $netttc) {
				return 0;
			}
			$remise = (1 - $netttc / $pubttc) * 100;
		} elseif ($pubht > 0 && $netht > 0) {
			if ($pubht <= $netht) {
				return 0;
			}
			$remise = (1 - $netht / $pubht) * 100;
		} else {
			return 0;	// pas de prix de reference sur ce produit : on ne touche a rien
		}

		$line['price'] = $pubht > 0 ? $pubht : $line['price'];
		$line['price_ttc'] = $pubttc > 0 ? $pubttc : $line['price_ttc'];
		// Un taux a deux decimales se lit sur un ecran de caisse, quatre non. Mais le net encaisse
		// prime sur la presentation : on ne garde l'arrondi que s'il redonne exactement le meme
		// montant, sinon on conserve la precision.
		$base = ($pubttc > 0 && $netttc > 0) ? $pubttc : $pubht;
		$cible = ($pubttc > 0 && $netttc > 0) ? $netttc : $netht;
		$arrondi = round($remise, 2);
		$line['remise_percent'] = (abs($base * (1 - $arrondi / 100) - $cible) < 0.005) ? $arrondi : round($remise, 4);

		$this->results = $line;
		return 0;
	}

	/**
	 * Description de ligne courte : HTML retire, une seule ligne de 80 caracteres au plus, sinon chaine vide.
	 * (Releve du 04/12 a PecheCenter : les descriptions gardees font au plus 63 caracteres, les autres au moins 119.)
	 *
	 * @param  string $desc Description
	 * @return string       Une ligne de texte simple, ou ''
	 */
	public static function shortLineDesc($desc)
	{
		$t = preg_replace('/<br\s*\/?>|<\/p>|<\/div>|<\/li>/i', "\n", (string) $desc);
		$t = dol_string_nohtmltag($t, 0);
		$t = html_entity_decode($t, ENT_QUOTES, 'UTF-8');
		$t = preg_replace('/[ \t\x{00A0}]+/u', ' ', $t);
		$t = trim(preg_replace('/\n\s*\n+/', "\n", $t));
		if ($t === '' || strpos($t, "\n") !== false || dol_strlen($t) > 80) {
			return '';
		}
		return $t;
	}

	/**
	 * Promotions datees (module Promotions) disponibles : option du module, module Promotions actif avec son calcul de
	 * caisse et les attributs de ligne promotions_ref / promotions_rate. Le module Promotions calcule seulement ; c'est
	 * ce module-ci qui compose la ligne (compositeur unique, conception Promotions § 5).
	 *
	 * @return bool
	 */
	private function promotionsEnabled()
	{
		if (self::$promoenabled === null) {
			self::$promoenabled = false;
			if (getDolGlobalInt('ADVANCEDTAKEPOS_PROMOTIONS') == 1 && isModEnabled('promotions')) {
				if (!class_exists('PromotionResolver')) {
					dol_include_once('/promotions/class/promotionresolver.class.php');
				}
				self::$promoenabled = class_exists('PromotionResolver') && method_exists('PromotionResolver', 'forPos') && method_exists('PromotionResolver', 'forTiles')
					&& $this->columnExists(MAIN_DB_PREFIX.'facturedet_extrafields', 'promotions_ref')
					&& $this->columnExists(MAIN_DB_PREFIX.'facturedet_extrafields', 'promotions_rate');
			}
		}
		return self::$promoenabled;
	}

	/**
	 * Taux de remise qui mene de $base a $cible : deux decimales quand elles retombent au centime, quatre sinon
	 * (meme regle que l'ajout de ligne et que le bouton de tarif initial du popup).
	 *
	 * @param  float $base  Prix de depart
	 * @param  float $cible Prix vise
	 * @return float        Taux en %
	 */
	private static function rateBetween($base, $cible)
	{
		$base = (float) $base;
		if ($base <= 0) {
			return 0.0;
		}
		$r = (1 - (float) $cible / $base) * 100;
		$r2 = round($r, 2);
		return (abs($base * (1 - $r2 / 100) - (float) $cible) < 0.005) ? $r2 : round($r, 4);
	}

	/**
	 * Prix normal du client pour un produit, base des promotions : prix de son niveau, repli sur le niveau 1 quand le
	 * niveau est vide (repli d'advancedmultiprix), sinon prix de la fiche. Lecture directe de product_price, en cache.
	 *
	 * @param  int $fk_product Produit
	 * @param  int $level      Niveau de prix du client
	 * @return array{ht:float,ttc:float}|null
	 */
	private function promoBasePrice($fk_product, $level)
	{
		$fk_product = (int) $fk_product;
		$level = (int) $level;
		$key = $level.'-'.$fk_product;
		if (array_key_exists($key, self::$promobasecache)) {
			return self::$promobasecache[$key];
		}
		$out = null;
		$levels = array();
		if (getDolGlobalString('PRODUIT_MULTIPRICES') && $level > 0) {
			$levels[] = $level;
			if ($level > 1) {
				$levels[] = 1;
			}
		}
		foreach ($levels as $lv) {
			$sql = "SELECT price, price_ttc FROM ".MAIN_DB_PREFIX."product_price";
			$sql .= " WHERE fk_product = ".$fk_product." AND price_level = ".((int) $lv);
			$sql .= " AND entity IN (".getEntity('productprice').")";
			$sql .= " ORDER BY date_price DESC, rowid DESC LIMIT 1";
			$res = $this->db->query($sql);
			if ($res && ($o = $this->db->fetch_object($res)) && ((float) $o->price_ttc > 0 || (float) $o->price > 0)) {
				$out = array('ht' => (float) $o->price, 'ttc' => (float) $o->price_ttc);
				break;
			}
		}
		if ($out === null) {
			$res = $this->db->query("SELECT price, price_ttc FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".$fk_product);
			if ($res && ($o = $this->db->fetch_object($res)) && ((float) $o->price_ttc > 0 || (float) $o->price > 0)) {
				$out = array('ht' => (float) $o->price, 'ttc' => (float) $o->price_ttc);
			}
		}
		self::$promobasecache[$key] = $out;
		return $out;
	}

	/**
	 * Client charge une fois par requete pour le calcul des promotions.
	 *
	 * @param  int          $socid Tiers
	 * @return Societe|null
	 */
	private function promoCustomer($socid)
	{
		$socid = (int) $socid;
		if ($socid <= 0) {
			return null;
		}
		if (!array_key_exists($socid, self::$promosoccache)) {
			require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
			$soc = new Societe($this->db);
			self::$promosoccache[$socid] = ($soc->fetch($socid) > 0) ? $soc : null;
		}
		return self::$promosoccache[$socid];
	}

	/**
	 * Ligne telle que l'ajout en caisse la poserait maintenant pour ce produit et ce client : prix du coeur
	 * (Product::getSellPrice, comme l'action addline de takepos/invoice.php), puis crochets completeTakePosAddLine des
	 * modules actifs (prix de reference, advancedmultiprix : repli de niveau, plancher, remise du client). Meme calcul
	 * que ajax/resetline.php. Les promotions datees n'y entrent pas : elles sont posees ensuite par requalifyPromotions(),
	 * par Facture::updateline, et jamais par le crochet d'ajout ou deux modules qui rendent une ligne la corrompraient.
	 *
	 * @param  Facture      $invoice    Vente
	 * @param  int          $fk_product Produit
	 * @param  Societe|null $customer   Client de la vente
	 * @return array<string,mixed>|null Ligne (description, price, price_ttc, remise_percent, tva_tx..., price_base_type)
	 */
	private function addStateLine(&$invoice, $fk_product, $customer)
	{
		global $mysoc, $hookmanager;
		if (!is_object($customer)) {
			return null;
		}
		require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
		$prod = new Product($this->db);
		if ($prod->fetch((int) $fk_product) <= 0) {
			return null;
		}
		$datap = $prod->getSellPrice($mysoc, $customer, 0);
		$tva_tx = $datap['tva_tx'];
		$tva_npr = (int) $datap['tva_npr'];
		$line = array(
			'description' => $prod->description,
			'price' => $datap['pu_ht'],
			'tva_tx' => $tva_tx,
			'localtax1_tx' => get_localtax($tva_tx, 1, $customer, $mysoc, $tva_npr),
			'localtax2_tx' => get_localtax($tva_tx, 2, $customer, $mysoc, $tva_npr),
			'remise_percent' => $customer->remise_percent,
			'price_ttc' => $datap['pu_ttc'],
			'array_options' => array(),
		);
		if (is_object($hookmanager)) {
			$parameters = array('prod' => $prod, 'line' => $line);
			$act = 'addline';
			$reshook = $hookmanager->executeHooks('completeTakePosAddLine', $parameters, $invoice, $act);
			if ($reshook < 0) {
				return null;
			}
			if (empty($reshook) && !empty($hookmanager->resArray)) {
				$line = $hookmanager->resArray;
			}
			$hookmanager->resArray = array();
		}
		// Une ligne corrompue par deux modules (valeurs devenues tableaux) n'est pas une base de calcul.
		foreach (array('price', 'price_ttc', 'remise_percent') as $f) {
			if (isset($line[$f]) && is_array($line[$f])) {
				dol_syslog(__METHOD__.' ligne d ajout incoherente pour le produit '.((int) $fk_product).' (champ '.$f.')', LOG_WARNING);
				return null;
			}
		}
		$line['price_base_type'] = empty($datap['price_base_type']) ? 'HT' : $datap['price_base_type'];
		return $line;
	}

	/**
	 * Promotions datees sur la vente affichee : requalifie les lignes du brouillon. Appelee par le crochet
	 * completeTakePosInvoiceHeader, qui suit toutes les actions de takepos/invoice.php (ajout, quantite, client, rescan
	 * regroupe...) et precede le rendu des lignes et du total : la promotion est donc posee des l'ajout de l'article,
	 * dans la meme requete, et suit la quantite minimale, le client et le debut ou la fin de la promotion.
	 *
	 * Regles :
	 * - brouillon d'une vente (type standard) seulement, jamais un avoir ni une vente deja encaissee en partie ;
	 * - une ligne recoit la promotion quand elle est encore dans son etat d'ajout (ni prix ni remise retouches) et que le
	 *   net promo est strictement plus bas que son net d'ajout (remise du client, plancher, repli compris) : pas de cumul ;
	 * - presentation : PU de la ligne d'ajout (le PPC chez Argonaute) moins une remise unique ; promotions_ref et
	 *   promotions_rate (le taux pose) sont ecrits sur la ligne ;
	 * - une ligne dont la remise ou le PU a ete retouche depuis (remise <> promotions_rate) n'est plus jamais touchee ;
	 * - promotion terminee, quantite sous le minimum ou remise du client devenue meilleure : la ligne revient a son
	 *   etat d'ajout ;
	 * - idempotent : rien n'est ecrit quand la ligne est deja juste.
	 *
	 * @param  Facture $object Vente affichee (rechargee quand une ligne change)
	 * @return int             Nombre de lignes reecrites
	 */
	private function requalifyPromotions(&$object)
	{
		if (!is_object($object) || !($object instanceof Facture) || empty($object->id) || empty($object->lines)) {
			return 0;
		}
		if ((int) $object->status != Facture::STATUS_DRAFT || (int) $object->type != Facture::TYPE_STANDARD) {
			return 0;
		}
		$soc = $this->promoCustomer($object->socid);
		$level = !empty($object->socid) ? $this->priceLevelOfSocid($object->socid) : 1;
		$custremise = is_object($soc) ? (float) $soc->remise_percent : 0.0;
		$publevel = $this->publicPriceLevel();
		$resolver = new PromotionResolver($this->db);
		$now = dol_now();
		$paid = null;
		$changed = 0;
		foreach ($object->lines as $line) {
			$pid = (int) $line->fk_product;
			if ($pid <= 0 || (float) $line->qty <= 0 || (float) $line->subprice <= 0) {
				continue;
			}
			$opts = is_array($line->array_options) ? $line->array_options : array();
			if (!empty($opts['options_sav_dossierdet'])) {
				continue;	// ligne d'un dossier SAV : son prix est celui du dossier
			}
			$ref = isset($opts['options_promotions_ref']) ? trim((string) $opts['options_promotions_ref']) : '';
			$rate = (isset($opts['options_promotions_rate']) && $opts['options_promotions_rate'] !== '' && $opts['options_promotions_rate'] !== null) ? (float) $opts['options_promotions_rate'] : null;
			$k = 1 + (float) $line->tva_tx / 100;
			$unit = (float) $line->subprice * $k;
			$net = $unit * (1 - (float) $line->remise_percent / 100);
			$base = $this->promoBasePrice($pid, $level);
			if ($base === null) {
				continue;
			}
			$basettc = $base['ttc'] > 0 ? $base['ttc'] : $base['ht'] * $k;
			if ($ref !== '') {
				// Ligne posee par une promotion puis retouchee a la main (remise, ou PU hors prix du client et PPC) : on n'y touche plus.
				if ($rate === null || abs((float) $line->remise_percent - $rate) > 0.00005) {
					continue;
				}
				$pub = ($publevel != $level) ? $this->levelPriceTtc($pid, $publevel) : null;
				if (abs($unit - $basettc) > 0.011 && ($pub === null || abs($unit - (float) $pub) > 0.011)) {
					continue;
				}
			}
			$promo = $resolver->forPos($pid, $soc, (float) $line->qty, $base['ht'], $basettc, 0, $now);
			$promottc = ($promo !== null) ? (float) $promo['ttc'] : null;
			if ($ref === '') {
				if ($promottc === null || $promottc >= $net - 0.005) {
					continue;	// rien de plus bas que la ligne actuelle (remise du client comprise)
				}
			} elseif ($promottc !== null && (string) $promo['promotion_ref'] === $ref && abs($promottc - $net) < 0.006) {
				// Meme promotion au meme prix : seule une remise du client devenue meilleure (client change) la fait tomber.
				if ($custremise <= 0 || $basettc * (1 - $custremise / 100) >= $promottc - 0.005) {
					continue;
				}
			}
			$add = $this->addStateLine($object, $pid, $soc);
			if ($add === null) {
				continue;
			}
			$addunit = (float) $add['price_ttc'] > 0 ? (float) $add['price_ttc'] : (float) $add['price'] * $k;
			$addremise = (float) $add['remise_percent'];
			$addnet = $addunit * (1 - $addremise / 100);
			if ($ref === '' && (abs($unit - $addunit) > 0.011 || abs((float) $line->remise_percent - $addremise) > 0.0001)) {
				continue;	// ligne retouchee a la main depuis l'ajout : la promotion ne la remplace pas
			}
			if ($promottc !== null && $addunit > 0 && $promottc < $addnet - 0.005) {
				$remise = self::rateBetween($addunit, $promottc);
				$newref = (string) $promo['promotion_ref'];
				$newrate = $remise;
			} elseif ($ref !== '') {
				$remise = $addremise;
				$newref = '';
				$newrate = '';
			} else {
				continue;
			}
			if ($newref === $ref && abs($unit - $addunit) < 0.006 && abs((float) $line->remise_percent - $remise) < 0.00005) {
				continue;	// deja juste
			}
			// Une vente dont l'encaissement a commence ne change plus de montant.
			if ($paid === null) {
				$paid = (float) $object->getSommePaiement();
			}
			if ($paid != 0) {
				return $changed;
			}
			$opts['options_promotions_ref'] = $newref;
			$opts['options_promotions_rate'] = $newrate;
			$pbt = $add['price_base_type'];
			$pu = ($pbt == 'TTC') ? (float) $add['price_ttc'] : (float) $add['price'];
			$res = $object->updateline($line->id, $line->desc, $pu, $line->qty, $remise, $line->date_start, $line->date_end, $line->tva_tx, $line->localtax1_tx, $line->localtax2_tx, $pbt, $line->info_bits, $line->product_type, $line->fk_parent_line, 0, $line->fk_fournprice, $line->pa_ht, $line->label, $line->special_code, $opts, $line->situation_percent, $line->fk_unit);
			if ($res > 0) {
				$changed++;
			} else {
				dol_syslog(__METHOD__.' ligne '.((int) $line->id).' : '.$object->error, LOG_WARNING);
			}
		}
		if ($changed > 0) {
			$object->fetch($object->id);
		}
		return $changed;
	}

	/**
	 * Vignette d'un produit en promotion datee : prix du client barre et prix promo dessous (comme le niveau Promo),
	 * quand la promotion donne un prix plus bas que la remise du client.
	 *
	 * @param  array<string,mixed> $row Ligne de la vignette (completee)
	 * @param  int                 $pid Produit
	 * @return bool                     true si une promotion est montree
	 */
	private function tilePromotion(&$row, $pid)
	{
		global $conf, $langs;
		$socid = GETPOSTINT('thirdpartyid');
		if ($socid <= 0) {
			$socid = $this->terminalDefaultSocid();
		}
		$soc = $this->promoCustomer($socid);
		$resolver = new PromotionResolver($this->db);
		$res = $resolver->forTiles(array((int) $pid), $soc);
		if (empty($res[(int) $pid])) {
			return false;
		}
		$p = $res[(int) $pid];
		$sale = (float) $p['base_ttc'];
		$remise = is_object($soc) ? (float) $soc->remise_percent : 0.0;
		if ($sale <= 0 || (float) $p['ttc'] >= $sale * (1 - $remise / 100) - 0.005) {
			return false;
		}
		$pctsuffix = '';
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_PRICE_DIFF') == 1) {
			$pctsuffix = ' (-'.abs(round(($sale - (float) $p['ttc']) / $sale * 100)).'%)';
		}
		$row['public_price_formated'] = price(price2num($p['ht'], 'MT'), 1, $langs, 1, -1, -1, $conf->currency).$pctsuffix;
		$row['public_price_ttc_formated'] = price(price2num($p['ttc'], 'MT'), 1, $langs, 1, -1, -1, $conf->currency).$pctsuffix;
		$row['advtp_mainstrike'] = 1;
		$row['advtp_promo'] = (string) $p['label'];
		return true;
	}

	/**
	 * Onglets proposes pour la fiche produit ouverte depuis la caisse : cle => debut d'URL, a completer par l'id.
	 *
	 * @return array<string,string>
	 */
	public static function productCardTabs()
	{
		return array(
			'card' => '/product/card.php?id=',
			'stock' => '/product/stock/product.php?id=',
			'price' => '/product/price.php?id=',
			'suppliers' => '/product/price_suppliers.php?id=',
			'referers' => '/product/stats/facture.php?showmessage=1&id=',
			'stats' => '/product/stats/index.php?id=',
			'documents' => '/product/document.php?id=',
			'agenda' => '/product/agenda.php?id=',
		);
	}

	/**
	 * Onglets proposes pour la fiche tiers ouverte depuis la caisse : cle => debut d'URL, a completer par le socid.
	 *
	 * @return array<string,string>
	 */
	public static function thirdpartyCardTabs()
	{
		return array(
			'card' => '/societe/card.php?socid=',
			'customer' => '/comm/card.php?socid=',
			'contact' => '/societe/contact.php?socid=',
			'consumption' => '/societe/consumption.php?socid=',
			'note' => '/societe/note.php?socid=',
			'documents' => '/societe/document.php?socid=',
			'agenda' => '/societe/agenda.php?socid=',
		);
	}

	/**
	 * Debut d'URL de la fiche produit, sur l'onglet choisi dans la configuration (ADVANCEDTAKEPOS_PRODUCT_CARD_TAB).
	 *
	 * @return string URL a completer par l'id du produit
	 */
	private function productCardUrlPrefix()
	{
		$tabs = self::productCardTabs();
		$tab = getDolGlobalString('ADVANCEDTAKEPOS_PRODUCT_CARD_TAB', 'card');
		return DOL_URL_ROOT.(isset($tabs[$tab]) ? $tabs[$tab] : $tabs['card']);
	}

	/**
	 * Tiers par defaut du terminal courant.
	 *
	 * @return int socid (0 si aucun)
	 */
	private function terminalDefaultSocid()
	{
		$term = empty($_SESSION['takeposterminal']) ? 1 : (int) $_SESSION['takeposterminal'];
		return getDolGlobalInt('CASHDESK_ID_THIRDPARTY'.$term);
	}

	/**
	 * Niveau de prix d'un tiers (mis en cache).
	 *
	 * @param  int $socid Id tiers
	 * @return int        Niveau de prix (>=1)
	 */
	private function priceLevelOfSocid($socid)
	{
		$socid = (int) $socid;
		if ($socid <= 0) {
			return 1;
		}
		if (isset(self::$levelcache[$socid])) {
			return self::$levelcache[$socid];
		}
		$level = 1;
		require_once DOL_DOCUMENT_ROOT.'/societe/class/societe.class.php';
		$tp = new Societe($this->db);
		if ($tp->fetch($socid) > 0 && (int) $tp->price_level > 0) {
			$level = (int) $tp->price_level;
		}
		self::$levelcache[$socid] = $level;
		return $level;
	}

	/**
	 * Libelle "Niveau N - Nom" pour un niveau de prix donne.
	 *
	 * @param  int    $level Niveau de prix
	 * @return string        Libelle
	 */
	private function levelText($level)
	{
		// Format "N - Nom" (ex. "1 - Prix Public") ; sans prefixe "Niveau" (inutile).
		$name = getDolGlobalString('PRODUIT_MULTIPRICES_LABEL'.$level);
		return $level.($name !== '' ? ' - '.$name : '');
	}

	/**
	 * Entrepot du terminal courant.
	 *
	 * @return int fk_entrepot (0 si aucun)
	 */
	private function getTerminalWarehouse()
	{
		$term = empty($_SESSION['takeposterminal']) ? 1 : (int) $_SESSION['takeposterminal'];
		return getDolGlobalInt('CASHDESK_ID_WAREHOUSE'.$term);
	}

	/**
	 * Somme du stock reel d'un produit (tous entrepots, ou un entrepot precis).
	 * Deux sous-requetes plutot que load_stock() qui ferait une requete par produit.
	 *
	 * @param  int      $fk_product  Id produit
	 * @param  int      $fk_entrepot 0 = tous entrepots
	 * @return float|null            Somme, ou null si aucune ligne
	 */
	private function stockSum($fk_product, $fk_entrepot = 0)
	{
		$sql = "SELECT SUM(reel) as reel FROM ".MAIN_DB_PREFIX."product_stock";
		$sql .= " WHERE fk_product = ".((int) $fk_product);
		if ($fk_entrepot > 0) {
			$sql .= " AND fk_entrepot = ".((int) $fk_entrepot);
		}
		$resql = $this->db->query($sql);
		if (!$resql) {
			return null;
		}
		$obj = $this->db->fetch_object($resql);
		if (!$obj || $obj->reel === null) {
			return null;
		}
		return (float) $obj->reel;
	}

	/**
	 * Le stock de cet article est-il gere ? Non pour un service (sauf STOCK_SUPPORTS_SERVICES) et pour un article
	 * non stockable (case « Produit stockable » decochee). Resultat garde pour la requete.
	 *
	 * @param int $fk_product Produit
	 * @return bool
	 */
	private function isStockManaged($fk_product)
	{
		static $cache = array();
		$fk_product = (int) $fk_product;
		if (!isset($cache[$fk_product])) {
			$managed = true;
			$resql = $this->db->query("SELECT fk_product_type, stockable_product FROM ".MAIN_DB_PREFIX."product WHERE rowid = ".$fk_product);
			$o = $resql ? $this->db->fetch_object($resql) : null;
			if ($o) {
				if (((int) $o->fk_product_type == 1 && !getDolGlobalString('STOCK_SUPPORTS_SERVICES')) || (isset($o->stockable_product) && (int) $o->stockable_product == 0)) {
					$managed = false;
				}
			}
			$cache[$fk_product] = $managed;
		}
		return $cache[$fk_product];
	}

	/**
	 * Hook data : enrichit chaque ligne produit renvoyee par l'ajax TakePOS
	 * (contexte takeposproductsearch) avec le prix public (niveau de reference configurable) + % d'ecart et le stock
	 * (local a l'entrepot du terminal + total tous entrepots).
	 *
	 * @param  array<string,mixed>  $parameters  Contient 'row' et 'obj'
	 * @param  CommonObject         $object      Objet courant
	 * @param  string               $action      Action
	 * @param  HookManager          $hookmanager Gestionnaire de hooks
	 * @return int                               1 pour remplacer la ligne enrichie, 0 sinon
	 */
	public function takeposCompleteProductOrCategory($parameters, &$object, &$action, $hookmanager)
	{
		// Nom retenu par le coeur a partir de la 25.0 (PR Dolibarr #40810) : l ancien
		// completeAjaxReturnArray ne disait rien de son contexte. On garde les deux methodes,
		// le module devant servir les versions anterieures comme les suivantes.
		return $this->completeAjaxReturnArray($parameters, $object, $action, $hookmanager);
	}

	public function completeAjaxReturnArray($parameters, &$object, &$action, $hookmanager)
	{
		if (empty($parameters['context']) || strpos($parameters['context'], 'takeposproductsearch') === false) {
			return 0;
		}
		global $conf, $langs;

		$row = isset($parameters['row']) ? $parameters['row'] : array();
		$obj = isset($parameters['obj']) ? $parameters['obj'] : null;

		// Ne traiter que les vrais produits (les categories passent aussi par ici).
		if (empty($row) || !is_object($obj) || empty($obj->rowid) || (isset($row['object']) && $row['object'] !== 'product')) {
			return 0;
		}

		// Nombre total de produits trouves (ADVANCEDTAKEPOS_SEARCH_COUNT), calcule par la requete de recherche.
		if (isset($obj->advtp_total)) {
			$row['advtp_total'] = (int) $obj->advtp_total;
		}

		// Produit trouve par un code secondaire : on renvoie le code scanne comme code-barres, pour que TakePOS
		// l'ajoute directement au panier comme sur un code-barres de fiche (resultat unique egal a la saisie).
		$altchanged = false;
		if ($this->familyTerm === '' && $this->altBarcodeTerm !== '' && in_array((int) $obj->rowid, $this->altBarcodeIds) && (string) $row['barcode'] !== $this->altBarcodeTerm) {
			$row['barcode'] = $this->altBarcodeTerm;
			$altchanged = true;
		}
		// Declinaisons proposees a la place d'une famille (ADVANCEDTAKEPOS_FAMILY_EXPAND) : le caissier choisit toujours
		// lui-meme, meme s'il ne reste qu'une declinaison. TakePOS (et le scan par l'appareil photo) ajoute au panier un
		// resultat unique dont le code-barres est egal a la saisie : un espace de largeur nulle rompt cette egalite sans
		// changer ce qui s'affiche.
		if ($this->familyTerm !== '' && (string) $row['barcode'] === $this->familyTerm) {
			$row['barcode'] .= "\u{200B}";
			$altchanged = true;
		}

		$showpublic = (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_PUBLIC_PRICE') == 1);
		$showstock  = (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_STOCK') == 1);
		$showpromos = $this->promotionsEnabled();
		if (!$showpublic && !$showstock && !$showpromos) {
			if ($altchanged || isset($row['advtp_total'])) {
				$this->results = $row;
				return 1;
			}
			return 0;
		}

		// Promotion datee (module Promotions) : prix du client barre et prix promo, a la place du prix public.
		$promoshown = $showpromos && $this->tilePromotion($row, (int) $obj->rowid);

		// Prix public : necessite les multiprices du produit.
		if ($showpublic && !$promoshown) {
			require_once DOL_DOCUMENT_ROOT.'/product/class/product.class.php';
			$p = new Product($this->db);
			if ($p->fetch((int) $obj->rowid) > 0) {
				$level = $this->getCustomerLevel();
				// Le "prix public" de reference n'est pas forcement le niveau 1 : le niveau 1 est le defaut
				// de tous les tiers, il peut donc porter le tarif courant (Internet) et le prix public
				// conseille vivre sur un autre niveau. D'ou un niveau de reference configurable.
				$publevel = $this->publicPriceLevel();
				$pubttc  = !empty($p->multiprices_ttc[$publevel]) ? $p->multiprices_ttc[$publevel] : $p->price_ttc;
				$pubht   = !empty($p->multiprices[$publevel]) ? $p->multiprices[$publevel] : $p->price;
				$salettc = !empty($p->multiprices_ttc[$level]) ? $p->multiprices_ttc[$level] : $p->price_ttc;
				// Mode promo : la vignette montre le prix applique (magasin) BARRE et le prix
				// promo dessous, a la place du prix de reference (PPC).
				$promolevel = getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL');
				$promottc = ($promolevel > 0 && !empty($p->multiprices_ttc[$promolevel])) ? (float) $p->multiprices_ttc[$promolevel] : 0;
				$promoht  = ($promolevel > 0 && !empty($p->multiprices[$promolevel])) ? (float) $p->multiprices[$promolevel] : 0;
				if ($promottc > 0 && (float) $salettc > 0 && $promottc < (float) $salettc - 0.0001) {
					$pctsuffix = '';
					if (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_PRICE_DIFF') == 1) {
						$pct = round((((float) $salettc - $promottc) / (float) $salettc) * 100);
						$pctsuffix = ' (-'.abs($pct).'%)';
					}
					$row['public_price_formated'] = price(price2num($promoht, 'MT'), 1, $langs, 1, -1, -1, $conf->currency).$pctsuffix;
					$row['public_price_ttc_formated'] = price(price2num($promottc, 'MT'), 1, $langs, 1, -1, -1, $conf->currency).$pctsuffix;
					$row['advtp_mainstrike'] = 1;
				} elseif ((float) $pubttc > 0 && abs((float) $pubttc - (float) $salettc) > 0.0001) {
					// suffixe % d'ecart (extra Serious, gate a part)
					$pctsuffix = '';
					if (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_PRICE_DIFF') == 1) {
						$pct = round((((float) $pubttc - (float) $salettc) / (float) $pubttc) * 100);
						$pctsuffix = ' ('.($pct >= 0 ? '-' : '+').abs($pct).'%)';
					}
					$row['public_price_formated'] = price(price2num($pubht, 'MT'), 1, $langs, 1, -1, -1, $conf->currency).$pctsuffix;
					$row['public_price_ttc_formated'] = price(price2num($pubttc, 'MT'), 1, $langs, 1, -1, -1, $conf->currency).$pctsuffix;
				}
			}
		}

		// Stock : deux sous-requetes legeres (local entrepot terminal + total).
		if ($showstock) {
			if (getDolGlobalInt('ADVANCEDTAKEPOS_SERVICE_BADGE') == 1 && !$this->isStockManaged((int) $obj->rowid)) {
				// Pas de stock gere : badge « Service » au lieu d'un stock a 0 qui ne veut rien dire.
				$row['advtp_service'] = 1;
				$row['stock_local'] = null;
				$row['stock_total'] = null;
			} else {
				$fkwh = $this->getTerminalWarehouse();
				$row['stock_local'] = $fkwh > 0 ? $this->stockSum((int) $obj->rowid, $fkwh) : null;
				$total = $this->stockSum((int) $obj->rowid, 0);
				$row['stock_total'] = ($total === null) ? 0 : $total;
			}
		}

		$this->results = $row;
		return 1; // mode remplacement : la ligne enrichie remplace l'originale
	}

	/**
	 * Recherche TakePOS (ajax.php, contexte takeposproductsearch) : ajoute le nombre total de produits trouves a chaque
	 * ligne (COUNT(*) OVER (), calcule avant la limite de la page), pour l'afficher a cote du champ de recherche.
	 * Avec TAKEPOS_PRODUCT_IN_STOCK sans entrepot de caisse, le coeur repete ce hook dans son GROUP BY : rien n'est
	 * ajoute dans ce cas (pas de compteur).
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject|null   $object      Non utilise
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListSelect($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = '';
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SEARCH_COUNT') != 1 || empty($parameters['context']) || strpos($parameters['context'], 'takeposproductsearch') === false
			|| GETPOST('action', 'aZ09') != 'search') {
			return 0;
		}
		$term = empty($_SESSION['takeposterminal']) ? 1 : (int) $_SESSION['takeposterminal'];
		if (getDolGlobalInt('TAKEPOS_PRODUCT_IN_STOCK') == 1 && !getDolGlobalInt('CASHDESK_ID_WAREHOUSE'.$term)) {
			return 0;
		}
		$this->resprints = ', COUNT(*) OVER () as advtp_total';
		return 0;
	}

	/**
	 * Recherche TakePOS (ajax.php, contexte takeposproductsearch) : trouve aussi les produits par leurs codes
	 * secondaires (ADVANCEDTAKEPOS_ALT_BARCODES), et, mot par mot, par leurs references fournisseur, le nom de leur
	 * fournisseur, les valeurs de leurs attributs de variante ou leurs caracteristiques (module productsfeatures).
	 * Le coeur ne cherche que dans la reference, le libelle et le code-barres de la fiche.
	 *
	 * Le coeur ajoute la sortie de ce hook juste apres sa clause natural_search, sans parentheses : on y ajoute
	 * donc une branche OR complete, qui reprend ses filtres (entite, en vente, categorie racine, stock).
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject|null   $object      Non utilise
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListWhere($parameters, &$object, &$action, $hookmanager)
	{
		$ret = $this->searchWhere($parameters);
		// Tri des resultats (ADVANCEDTAKEPOS_PRODUCT_SORT) : reference ou code-barres exact d'abord, puis le tri choisi
		// a la caisse. Ce hook est le dernier de la requete de recherche (contexte cree apres « main ») : l'ORDER BY
		// precede directement la limite de page, sauf quand le coeur ajoute un GROUP BY (stock sans entrepot de caisse).
		// Declinaisons proposees a la place d'une famille : triees par stock decroissant, meme sans le tri de la caisse.
		if (!empty($parameters['context']) && strpos($parameters['context'], 'takeposproductsearch') !== false
			&& GETPOST('action', 'aZ09') == 'search' && (getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_SORT') == 1 || $this->familyChildIn !== '')
			&& trim(GETPOST('search_term', 'alphanohtml')) !== '' && !$this->searchHasGroupBy()) {
			$this->resprints .= $this->searchOrderSql(trim(GETPOST('search_term', 'alphanohtml')));
		}
		return $ret;
	}

	/**
	 * Recherche TakePOS : jointure du tri choisi (ventes des 12 derniers mois), placee par le coeur avant le WHERE.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject|null   $object      Non utilise
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListTables($parameters, &$object, &$action, $hookmanager)
	{
		$this->resprints = '';
		if (empty($parameters['context']) || strpos($parameters['context'], 'takeposproductsearch') === false
			|| GETPOST('action', 'aZ09') != 'search' || getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_SORT') != 1 || $this->searchHasGroupBy()) {
			return 0;
		}
		$sql = $this->productSortSql(self::productSortRequested(), 'p');
		$this->resprints = $sql['join'];
		return 0;
	}

	/**
	 * Le coeur regroupe les resultats de recherche (GROUP BY ... HAVING) quand il filtre sur le stock sans entrepot de
	 * caisse : aucun ORDER BY ne peut alors etre place par hook.
	 *
	 * @return bool
	 */
	private function searchHasGroupBy()
	{
		$term = empty($_SESSION['takeposterminal']) ? 1 : (int) $_SESSION['takeposterminal'];
		return getDolGlobalInt('TAKEPOS_PRODUCT_IN_STOCK') == 1 && !getDolGlobalInt('CASHDESK_ID_WAREHOUSE'.$term);
	}

	/**
	 * Tris proposes a la caisse. « promo » n'existe que si un niveau de prix promo est regle.
	 *
	 * @return string[] Codes de tri, dans l'ordre du menu
	 */
	public static function productSortCodes()
	{
		$codes = array('default', 'best', 'worst', 'price_asc', 'price_desc');
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL') > 0) {
			$codes[] = 'promo';
		}
		return array_merge($codes, array('new', 'old', 'stock'));
	}

	/**
	 * Tri demande par la caisse (parametre advtpsort), « default » si absent ou inconnu.
	 *
	 * @return string
	 */
	public static function productSortRequested()
	{
		$sort = GETPOST('advtpsort', 'aZ09');
		return in_array($sort, self::productSortCodes(), true) ? $sort : 'default';
	}

	/**
	 * Prix TTC d'un niveau de prix (dernier enregistre), en sous-requete sur l'alias du produit. La ligne la plus
	 * recente est prise par rowid : les prix d'un niveau s'ajoutent dans l'ordre (Product::fetch trie par date puis
	 * rowid, ce qui revient au meme hors saisie antidatee).
	 *
	 * @param string $alias Alias de la table produit
	 * @param int    $level Niveau de prix
	 * @return string       Expression SQL (NULL si le niveau n'a pas de prix)
	 */
	private function levelPriceSql($alias, $level)
	{
		$P = MAIN_DB_PREFIX;
		return '(SELECT advtp_pp.price_ttc FROM '.$P.'product_price as advtp_pp WHERE advtp_pp.rowid = (SELECT MAX(advtp_pp2.rowid) FROM '.$P.'product_price as advtp_pp2'
			.' WHERE advtp_pp2.fk_product = '.$alias.'.rowid AND advtp_pp2.price_level = '.((int) $level).' AND advtp_pp2.entity IN ('.getEntity('productprice').')))';
	}

	/**
	 * Prix de vente TTC affiche sur la vignette : niveau du client de la vente (multiprix), sinon prix de la fiche.
	 * Meme regle que completeAjaxReturnArray().
	 *
	 * @param string $alias Alias de la table produit
	 * @return string       Expression SQL
	 */
	private function salePriceSql($alias)
	{
		if (!getDolGlobalString('PRODUIT_MULTIPRICES')) {
			return $alias.'.price_ttc';
		}
		return 'COALESCE(NULLIF('.$this->levelPriceSql($alias, $this->getCustomerLevel()).', 0), '.$alias.'.price_ttc)';
	}

	/**
	 * SQL d'un tri des produits de la caisse.
	 *  - best / worst : quantites vendues sur 12 mois dans ce magasin (factures validees, avoirs deduits) ;
	 *  - price_asc / price_desc : prix de vente TTC de la vignette ;
	 *  - promo : produits en promotion d'abord (prix du niveau promo plus bas que le prix de vente), plus forte remise
	 *    en tete ;
	 *  - new / old : date de creation du produit ;
	 *  - stock : en stock dans l'entrepot de la caisse d'abord (les services sont toujours disponibles) ;
	 *  - default : rien (ordre du reglage TakePOS).
	 * L'appelant ajoute le libelle et l'id en dernieres cles, pour un ordre stable d'une page a l'autre.
	 *
	 * @param string $sort  Code de tri
	 * @param string $alias Alias de la table produit
	 * @return array{join:string,keys:string[]}
	 */
	public function productSortSql($sort, $alias)
	{
		$P = MAIN_DB_PREFIX;
		$a = $alias;
		$join = '';
		$keys = array();
		if ($sort == 'best' || $sort == 'worst') {
			$since = $this->db->idate(dol_now() - 365 * 86400);
			$join = ' LEFT JOIN (SELECT advtp_fd.fk_product, SUM(CASE WHEN advtp_f.type = 2 THEN -advtp_fd.qty ELSE advtp_fd.qty END) as advtp_qty'
				.' FROM '.$P.'facturedet as advtp_fd INNER JOIN '.$P.'facture as advtp_f ON advtp_f.rowid = advtp_fd.fk_facture'
				.' WHERE advtp_f.entity IN ('.getEntity('invoice').') AND advtp_f.fk_statut IN (1, 2) AND advtp_f.type IN (0, 1, 2)'
				." AND advtp_f.datef >= '".$this->db->escape($since)."' AND advtp_fd.fk_product > 0"
				.' GROUP BY advtp_fd.fk_product) as advtp_sales ON advtp_sales.fk_product = '.$a.'.rowid';
			$keys[] = 'COALESCE(advtp_sales.advtp_qty, 0) '.($sort == 'best' ? 'DESC' : 'ASC');
		} elseif ($sort == 'price_asc' || $sort == 'price_desc') {
			$keys[] = $this->salePriceSql($a).' '.($sort == 'price_asc' ? 'ASC' : 'DESC');
		} elseif ($sort == 'promo' && getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL') > 0) {
			$sale = $this->salePriceSql($a);
			$promo = 'COALESCE('.$this->levelPriceSql($a, getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL')).', 0)';
			$is = '('.$promo.' > 0 AND '.$promo.' < '.$sale.' - 0.0001)';
			$keys[] = 'CASE WHEN '.$is.' THEN 0 ELSE 1 END';
			$keys[] = 'CASE WHEN '.$is.' THEN ('.$sale.' - '.$promo.') / '.$sale.' ELSE 0 END DESC';
		} elseif ($sort == 'new' || $sort == 'old') {
			$keys[] = $a.'.datec '.($sort == 'new' ? 'DESC' : 'ASC');
		} elseif ($sort == 'stock') {
			$wh = $this->getTerminalWarehouse();
			$stock = $wh > 0 ? '(SELECT COALESCE(SUM(advtp_ps.reel), 0) FROM '.$P.'product_stock as advtp_ps WHERE advtp_ps.fk_product = '.$a.'.rowid AND advtp_ps.fk_entrepot = '.((int) $wh).')' : $a.'.stock';
			$keys[] = 'CASE WHEN '.$a.'.fk_product_type = 1 OR '.$stock.' > 0 THEN 0 ELSE 1 END';
		}
		return array('join' => $join, 'keys' => $keys);
	}

	/**
	 * ORDER BY de la recherche : reference ou code-barres exact (et ses formes UPC/EAN, codes secondaires trouves)
	 * d'abord, puis le tri choisi, puis l'ordre du reglage TakePOS, puis l'id.
	 *
	 * @param string $term Texte cherche
	 * @return string       Clause ORDER BY
	 */
	private function searchOrderSql($term)
	{
		$codes = array();
		foreach (self::barcodeVariants($term) as $v) {
			$codes[] = "'".$this->db->escape($v)."'";
		}
		$exact = "p.ref = '".$this->db->escape($term)."'";
		if ($codes) {
			$exact .= ' OR p.barcode IN ('.implode(',', $codes).')';
		}
		if ($this->altBarcodeIds) {
			$exact .= ' OR p.rowid IN ('.implode(',', array_map('intval', $this->altBarcodeIds)).')';
		}
		$sql = $this->productSortSql(getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_SORT') == 1 ? self::productSortRequested() : 'default', 'p');
		$keys = array_merge(array('CASE WHEN '.$exact.' THEN 0 ELSE 1 END'), $sql['keys']);
		// Declinaisons proposees a la place d'une famille : stock decroissant (entrepot de la caisse, puis stock total),
		// apres le tri choisi a la caisse s'il y en a un.
		if ($this->familyChildIn !== '') {
			$wh = $this->getTerminalWarehouse();
			if ($wh > 0) {
				$keys[] = '(SELECT COALESCE(SUM(advtp_fs.reel), 0) FROM '.MAIN_DB_PREFIX.'product_stock as advtp_fs WHERE advtp_fs.fk_product = p.rowid AND advtp_fs.fk_entrepot = '.((int) $wh).') DESC';
			}
			$keys[] = 'COALESCE(p.stock, 0) DESC';
		}
		$field = preg_replace('/[^a-z_]/', '', getDolGlobalString('TAKEPOS_SORTPRODUCTFIELD', 'rowid'));
		if ($field !== '' && $field != 'rowid') {
			$keys[] = 'p.'.$field;
		}
		$keys[] = 'p.rowid';
		return ' ORDER BY '.implode(', ', $keys);
	}

	/**
	 * Clause de recherche etendue (voir printFieldListWhere) : codes secondaires et sources mot par mot.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @return int
	 */
	private function searchWhere($parameters)
	{
		$this->resprints = '';
		if (empty($parameters['context']) || strpos($parameters['context'], 'takeposproductsearch') === false) {
			return 0;
		}
		global $filteroncategids;

		$this->altBarcodeIds = array();
		$this->altBarcodeTerm = '';
		$this->familyChildIn = '';
		$this->familyTerm = '';
		$term = trim(GETPOST('search_term', 'alphanohtml'));
		if ($term === '') {
			return 0;
		}
		$family = $this->familyExpandEnabled();
		// Codes (egalite stricte, ajout direct au panier) et references (jetons ref:..., cherchees mot par mot).
		$codesources = array();
		$refsources = array();
		foreach (explode(',', getDolGlobalString('ADVANCEDTAKEPOS_ALT_BARCODES')) as $src) {
			$src = trim($src);
			if (strpos($src, 'ref:') === 0) {
				$refsources[] = substr($src, 4);
			} elseif ($src !== '') {
				$codesources[] = $src;
			}
		}
		$ids = array();
		// Un code se scanne d'un bloc : pas d'espace, au moins 6 caracteres (la recherche part a chaque touche).
		// Les autres formes du code-barres de la fiche (UPC-A 12 chiffres <-> EAN-13 « 0... ») sont cherchees meme sans
		// source de codes secondaires : la douchette d'Argonaute lit 768225040262, la fiche porte 0768225040262.
		if (preg_match('/^[0-9A-Za-z._-]{6,64}$/', $term)) {
			$variants = self::barcodeVariants($term);
			if ($codesources || count($variants) > 1) {
				$ids = $this->altBarcodeProductIds($variants, implode(',', $codesources));
			}
		}
		$words = $this->extendedSearchSql($term, $refsources);
		// Familles vides (ADVANCEDTAKEPOS_FAMILY_EXPAND) : masquees partout, et leurs declinaisons proposees a la place
		// quand la recherche porte sur leur code, leur reference ou leur libelle.
		$hide = '';
		$childin = '';
		if ($family) {
			$hide = $this->familyHiddenSql('p');
			$childin = $this->familyChildrenIn($term, $ids);
		}
		if (empty($ids) && $words['where'] === '' && !$family) {
			return 0;
		}

		$base = 'p.entity IN ('.getEntity('product').') AND p.tosell = 1';
		if (!empty($filteroncategids)) {
			$base .= ' AND EXISTS (SELECT cp.fk_product FROM '.MAIN_DB_PREFIX.'categorie_product as cp WHERE cp.fk_product = p.rowid AND cp.fk_categorie IN ('.$this->db->sanitize($filteroncategids).'))';
		}
		$term_wh = empty($_SESSION['takeposterminal']) ? 0 : getDolGlobalInt('CASHDESK_ID_WAREHOUSE'.$_SESSION['takeposterminal']);
		if (getDolGlobalInt('TAKEPOS_PRODUCT_IN_STOCK') == 1 && $term_wh > 0) {
			$base .= ' AND ps.reel > 0';
		}
		$branches = array();
		if ($ids) {
			$branches[] = 'p.rowid IN ('.implode(',', $ids).')';
		}
		if ($words['where'] !== '') {
			$branches[] = $words['where'];
		}
		if ($childin !== '') {
			$branches[] = $childin;
		}

		$this->altBarcodeIds = $ids;
		$this->altBarcodeTerm = $ids ? $term : '';
		$this->familyChildIn = $childin;
		$this->familyTerm = ($childin !== '') ? $term : '';
		// La branche etendue contient deja tout ce que trouve la clause du coeur (reference, libelle et code-barres y
		// sont cherches mot par mot) : « AND 1 = 0 » eteint la branche du coeur, que MariaDB/MySQL elimine a la
		// preparation, et les LIKE ne sont evalues qu'une fois par produit. Elle eteint aussi, pour un !mot, les
		// produits que le coeur garderait alors qu'une source etendue les designe.
		// Sinon, la condition des familles masquees s'ajoute a la branche du coeur (sortie placee juste apres sa clause,
		// sans parentheses : le AND s'y rattache).
		$out = '';
		if ($words['where'] !== '') {
			$out .= ' AND 1 = 0';
		} elseif ($hide !== '') {
			$out .= ' AND '.$hide;
		}
		if ($branches) {
			$out .= ' OR ('.$base.' AND ('.implode(' OR ', $branches).')'.($hide !== '' ? ' AND '.$hide : '').')';
		}
		$this->resprints = $out;
		return 0;
	}

	/**
	 * Regle des familles vides (ADVANCEDTAKEPOS_FAMILY_EXPAND) : option active et module productfamily present.
	 *
	 * @return bool
	 */
	private function familyExpandEnabled()
	{
		return getDolGlobalInt('ADVANCEDTAKEPOS_FAMILY_EXPAND') == 1 && isModEnabled('productfamily')
			&& $this->columnExists(MAIN_DB_PREFIX.'productfamily_link', 'fk_parent');
	}

	/**
	 * Condition SQL vraie pour un produit qui n'est PAS une famille vide. Une famille vide est le parent d'un lien
	 * productfamily (types kezia et parent), sans stock (stock total <= 0), qui a au moins une declinaison en vente
	 * a proposer a sa place. Une famille qui a encore du stock reste visible ; une famille sans declinaison en vente
	 * aussi (elle resterait sinon introuvable).
	 *
	 * @param string $alias Alias de la table produit
	 * @return string
	 */
	private function familyHiddenSql($alias)
	{
		$P = MAIN_DB_PREFIX;
		return 'NOT (COALESCE('.$alias.'.stock, 0) <= 0 AND EXISTS (SELECT 1 FROM '.$P.'productfamily_link as advtp_fl'
			.' INNER JOIN '.$P.'product as advtp_fc ON advtp_fc.rowid = advtp_fl.fk_child AND advtp_fc.tosell = 1'
			.' WHERE advtp_fl.fk_parent = '.$alias.'.rowid AND advtp_fl.link_type IN ('.self::FAMILY_LINK_TYPES.')))';
	}

	/**
	 * Declinaisons en vente des familles vides que designe la recherche : par leur code (code-barres de la fiche, ou
	 * code secondaire deja trouve dans $codeids : prix fournisseur, ean_kezia, codes du module multibarcode...), leur
	 * reference ou leur libelle (memes mots que la recherche du coeur).
	 *
	 * @param string $term    Texte cherche
	 * @param int[]  $codeids Produits trouves par un code secondaire
	 * @return string         Condition 'p.rowid IN (...)', '' si aucune famille vide n'est designee
	 */
	private function familyChildrenIn($term, $codeids)
	{
		$P = MAIN_DB_PREFIX;
		$match = natural_search(array('f.ref', 'f.label', 'f.barcode'), $term, 0, 1);
		if ($codeids) {
			$match = '('.($match !== '' ? $match.' OR ' : '').'f.rowid IN ('.implode(',', array_map('intval', $codeids)).'))';
		}
		if ($match === '') {
			return '';
		}
		$sql = 'SELECT DISTINCT fl.fk_child as id FROM '.$P.'productfamily_link as fl'
			.' INNER JOIN '.$P.'product as f ON f.rowid = fl.fk_parent'
			.' INNER JOIN '.$P.'product as c ON c.rowid = fl.fk_child'
			.' WHERE fl.link_type IN ('.self::FAMILY_LINK_TYPES.')'
			.' AND f.entity IN ('.getEntity('product').') AND f.tosell = 1 AND COALESCE(f.stock, 0) <= 0'
			.' AND c.entity IN ('.getEntity('product').') AND c.tosell = 1'
			.' AND '.$match;
		$resql = $this->db->query($sql.$this->db->plimit(self::EXTENDED_SEARCH_MAX_IDS + 1));
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_WARNING);
			return '';
		}
		$ids = array();
		while ($o = $this->db->fetch_object($resql)) {
			$ids[(int) $o->id] = (int) $o->id;
		}
		if (count($ids) > self::EXTENDED_SEARCH_MAX_IDS) {
			return 'p.rowid IN ('.$sql.')';
		}
		return $ids ? 'p.rowid IN ('.implode(',', $ids).')' : '';
	}

	/**
	 * Sources cherchees mot par mot en plus de la reference, du libelle et du code-barres : chacune est une
	 * sous-requete qui rend des identifiants de produits (colonne id), et les colonnes ou chercher le mot.
	 *
	 * @param string[] $refsources Sources de references (jetons ref: de ADVANCEDTAKEPOS_ALT_BARCODES, sans le prefixe)
	 * @return array<int,array{sql:string,fields:string[]}> Le texte __WHERE__ de sql recoit la clause du mot
	 */
	private function extendedSearchSources($refsources)
	{
		$sources = array();
		$pfp = MAIN_DB_PREFIX.'product_fournisseur_price';
		// Reference fournisseur et nom du fournisseur : une seule lecture des prix fournisseurs (voir la fusion plus bas).
		$pfpsql = 'SELECT pfp.fk_product as id FROM '.$pfp.' as pfp LEFT JOIN '.MAIN_DB_PREFIX.'societe as s ON s.rowid = pfp.fk_soc'
			.' WHERE pfp.fk_product IS NOT NULL AND pfp.entity IN ('.getEntity('productsupplierprice').') AND __WHERE__';
		foreach ($refsources as $src) {
			$m = array();
			if ($src === 'pfp') {
				$sources[] = array('sql' => $pfpsql, 'fields' => array('pfp.ref_fourn'));
			} elseif (preg_match('/^ef:([a-zA-Z0-9_]+)$/', $src, $m) && $this->columnExists(MAIN_DB_PREFIX.'product_extrafields', $m[1])) {
				$sources[] = array('sql' => 'SELECT ef.fk_object as id FROM '.MAIN_DB_PREFIX.'product_extrafields as ef WHERE ef.fk_object IS NOT NULL AND __WHERE__', 'fields' => array('ef.'.$m[1]));
			}
		}
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SEARCH_SUPPLIER')) {
			$sources[] = array('sql' => $pfpsql, 'fields' => array('s.nom', 's.name_alias'));
		}
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SEARCH_ATTRIBUTES') && isModEnabled('variants')) {
			$sources[] = array('sql' => 'SELECT pac.fk_product_child as id FROM '.MAIN_DB_PREFIX.'product_attribute_combination as pac'
				.' INNER JOIN '.MAIN_DB_PREFIX.'product_attribute_combination2val as pac2v ON pac2v.fk_prod_combination = pac.rowid'
				.' INNER JOIN '.MAIN_DB_PREFIX.'product_attribute_value as pav ON pav.rowid = pac2v.fk_prod_attr_val'
				.' WHERE pac.fk_product_child IS NOT NULL AND pac.entity IN ('.getEntity('product').') AND __WHERE__', 'fields' => array('pav.value'));
		}
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SEARCH_FEATURES') && isModEnabled('productsfeatures') && $this->columnExists(MAIN_DB_PREFIX.'productsfeatures_product', 'fk_feature_value')) {
			$sources[] = array('sql' => 'SELECT pfe.fk_product as id FROM '.MAIN_DB_PREFIX.'productsfeatures_product as pfe'
				.' LEFT JOIN '.MAIN_DB_PREFIX.'productsfeatures_value as pfv ON pfv.rowid = pfe.fk_feature_value'
				.' WHERE pfe.fk_product IS NOT NULL AND pfe.entity IN ('.getEntity('product').') AND __WHERE__', 'fields' => array('pfv.label', 'pfe.custom_value'));
		}
		// Deux sources sur la meme requete n'en font qu'une, avec leurs colonnes reunies.
		$merged = array();
		foreach ($sources as $src) {
			if (isset($merged[$src['sql']])) {
				$merged[$src['sql']]['fields'] = array_merge($merged[$src['sql']]['fields'], $src['fields']);
			} else {
				$merged[$src['sql']] = $src;
			}
		}
		return array_values($merged);
	}

	/**
	 * Recherche mot par mot, avec la syntaxe de natural_search : espace = tous les mots, | = l'un ou l'autre,
	 * !mot = sans ce mot, ^ et $ = debut et fin, * = n'importe quelle suite. Chaque mot peut se trouver dans la
	 * fiche (reference, libelle, code-barres) ou dans l'une des sources etendues.
	 *
	 * Un mot de moins de 2 caracteres (hors operateurs) n'est cherche que dans la fiche, sauf s'il est ancre des
	 * deux cotes (^L$ = valeur exactement L).
	 *
	 * @param string   $term       Texte saisi
	 * @param string[] $refsources Sources de references
	 * @return array{where:string} where = condition de la branche etendue ('' si aucun mot ne touche une source)
	 */
	private function extendedSearchSql($term, $refsources)
	{
		$out = array('where' => '');
		$sources = $this->extendedSearchSources($refsources);
		if (empty($sources)) {
			return $out;
		}
		$value = preg_replace('/\s*\|\s*/', '|', $term);
		$parts = array();
		$extended = false;
		foreach (explode(' ', $value) as $word) {
			if ($word === '') {
				continue;
			}
			$core = natural_search(array('p.ref', 'p.label', 'p.barcode'), $word, 0, 1);
			$neg = (strpos($word, '!') === 0);
			$pos = $neg ? substr($word, 1) : $word;
			$bare = str_replace(array('|', '*', '^', '$', '%', '!'), '', $pos);
			$in = '';
			if (dol_strlen($bare) >= 2 || (dol_strlen($bare) >= 1 && preg_match('/^\^[^|]+\$$/', $pos))) {
				$in = $this->extendedWordIn($sources, $pos);
			}
			if ($in === '') {
				$parts[] = $core;
				continue;
			}
			$extended = true;
			if ($neg) {
				$parts[] = '('.$core.' AND NOT ('.$in.'))';
			} else {
				$parts[] = '('.$core.' OR '.$in.')';
			}
		}
		if ($extended && $parts) {
			$out['where'] = '('.implode(' AND ', $parts).')';
		}
		return $out;
	}

	/**
	 * Condition sur p.rowid pour un mot cherche dans les sources etendues. Les produits trouves sont lus d'abord
	 * (une requete UNION par mot) et passes en liste : une sous-requete placee dans un OR serait reevaluee pour
	 * chaque produit du catalogue. Au-dela de EXTENDED_SEARCH_MAX_IDS produits, on garde la sous-requete.
	 *
	 * @param array<int,array{sql:string,fields:string[]}> $sources Sources (extendedSearchSources)
	 * @param string                                       $word    Mot sans le ! d'exclusion
	 * @return string                                               'p.rowid IN (...)', ou '' si aucun produit
	 */
	private function extendedWordIn($sources, $word)
	{
		$subs = array();
		foreach ($sources as $src) {
			$clause = natural_search($src['fields'], $word, 0, 1);
			if ($clause !== '') {
				$subs[] = str_replace('__WHERE__', $clause, $src['sql']);
			}
		}
		if (empty($subs)) {
			return '';
		}
		$union = 'SELECT u.id FROM ('.implode(' UNION ', $subs).') as u';
		$resql = $this->db->query($union.$this->db->plimit(self::EXTENDED_SEARCH_MAX_IDS + 1));
		if (!$resql) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_WARNING);
			return '';
		}
		$ids = array();
		while ($o = $this->db->fetch_object($resql)) {
			if ((int) $o->id > 0) {
				$ids[(int) $o->id] = (int) $o->id;
			}
		}
		if (count($ids) > self::EXTENDED_SEARCH_MAX_IDS) {
			return 'p.rowid IN ('.$union.')';
		}
		return $ids ? 'p.rowid IN ('.implode(',', $ids).')' : '';
	}

	/**
	 * Produits portant l'un des codes $terms dans l'une des sources de codes secondaires, ou dans le code-barres
	 * de la fiche sous une autre forme (UPC-A a 12 chiffres et EAN-13 a zero de tete designent le meme article).
	 *
	 * Sources (liste separee par des virgules) :
	 * - pfp : code-barres des prix fournisseurs ;
	 * - ef:<champ> : champ complementaire produit ;
	 * - tbl:<table>:<colonne code>:<colonne produit> : table de correspondance (prefixe llx_ remplace par
	 *   celui de l'instance). Une table ou une colonne absente est ignoree.
	 *
	 * @param string[] $terms   Code saisi ou scanne, suivi de ses autres formes
	 * @param string   $sources Liste des sources
	 * @return int[]            Identifiants de produits (au plus 20 par source)
	 */
	private function altBarcodeProductIds($terms, $sources)
	{
		$ids = array();
		$in = "'".implode("','", array_map(array($this->db, 'escape'), $terms))."'";
		$queries = array();
		if (count($terms) > 1) {
			// Le code-barres de la fiche sous une autre forme (la recherche du coeur ne le compare qu'en LIKE).
			$others = "'".implode("','", array_map(array($this->db, 'escape'), array_slice($terms, 1)))."'";
			$queries[] = "SELECT rowid as id FROM ".MAIN_DB_PREFIX."product WHERE barcode IN (".$others.")";
		}
		foreach (explode(',', $sources) as $src) {
			$src = trim($src);
			$m = array();
			$sql = '';
			if ($src === 'pfp') {
				$sql = "SELECT fk_product as id FROM ".MAIN_DB_PREFIX."product_fournisseur_price WHERE barcode IN (".$in.")";
			} elseif ($src === 'multibarcode') {
				// Codes secondaires du module multibarcode : seulement les codes actifs (un code archive est aussi porte
				// par un autre produit).
				if (isModEnabled('multibarcode') && $this->columnExists(MAIN_DB_PREFIX.'product_barcode_alias', 'active')) {
					$sql = "SELECT fk_product as id FROM ".MAIN_DB_PREFIX."product_barcode_alias WHERE active = 1 AND entity IN (".getEntity('product').") AND barcode IN (".$in.")";
				}
			} elseif (preg_match('/^ef:([a-zA-Z0-9_]+)$/', $src, $m)) {
				if ($this->columnExists(MAIN_DB_PREFIX.'product_extrafields', $m[1])) {
					$sql = "SELECT fk_object as id FROM ".MAIN_DB_PREFIX."product_extrafields WHERE ".$m[1]." IN (".$in.")";
				}
			} elseif (preg_match('/^tbl:([a-zA-Z0-9_]+):([a-zA-Z0-9_]+):([a-zA-Z0-9_]+)$/', $src, $m)) {
				$table = preg_replace('/^llx_/', MAIN_DB_PREFIX, $m[1]);
				if ($this->columnExists($table, $m[2]) && $this->columnExists($table, $m[3])) {
					$sql = "SELECT ".$m[3]." as id FROM ".$table." WHERE ".$m[2]." IN (".$in.")";
				}
			}
			if ($sql !== '') {
				$queries[] = $sql;
			}
		}
		foreach ($queries as $sql) {
			$resql = $this->db->query($sql.$this->db->plimit(20));
			if ($resql) {
				while ($o = $this->db->fetch_object($resql)) {
					if ((int) $o->id > 0) {
						$ids[(int) $o->id] = (int) $o->id;
					}
				}
			}
		}
		return array_values($ids);
	}

	/**
	 * Le code et ses autres formes : un lecteur rend un UPC-A sur 12 chiffres ou en EAN-13 avec un zero de tete
	 * selon son reglage, et un GTIN-14 de carton commence souvent par 0.
	 *
	 * @param string $term Code saisi ou scanne
	 * @return string[]    Le code d'abord, puis ses variantes
	 */
	private static function barcodeVariants($term)
	{
		$variants = array($term);
		if (preg_match('/^\d{12}$/', $term)) {
			$variants[] = '0'.$term;
		}
		if (preg_match('/^0\d{12,13}$/', $term)) {
			$variants[] = substr($term, 1);
		}
		return array_values(array_unique($variants));
	}

	/**
	 * Colonne presente dans la table (resultat garde pour la requete).
	 *
	 * @param string $table  Nom complet de la table
	 * @param string $column Nom de la colonne
	 * @return bool
	 */
	private function columnExists($table, $column)
	{
		static $cache = array();
		$key = $table.'.'.$column;
		if (!isset($cache[$key])) {
			$resql = $this->db->DDLDescTable($table, $column);
			$cache[$key] = ($resql && $this->db->num_rows($resql) > 0);
		}
		return $cache[$key];
	}

	/**
	 * Hook rendu : JS injecte dans les boucles d'affichage produit (contexte takeposfrontend).
	 * Variables JS en scope : caller 'loadProducts' -> ishow/parseInt(idata) ; 'search2' -> i/i.
	 *
	 * @param  array<string,mixed>  $parameters  Contient 'caller'
	 * @param  CommonObject         $object      Objet courant
	 * @param  string               $action      Action
	 * @param  HookManager          $hookmanager Gestionnaire de hooks
	 * @return int                               0 (ajout via resprints)
	 */
	public function completeJSProductDisplay($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $conf;
		$langs->load('advancedtakepos@advancedtakepos');

		$caller = isset($parameters['caller']) ? $parameters['caller'] : '';
		if ($caller === 'search2') {
			$el = 'i';
			$dx = 'i';
		} else {
			$el = 'ishow';
			$dx = 'parseInt(idata)';
		}
		// Le prix affiche par le coeur suit TAKEPOS_CHANGE_PRICE_HT ; on aligne le prix public dessus.
		$pubkey = getDolGlobalInt('TAKEPOS_CHANGE_PRICE_HT') ? 'public_price_formated' : 'public_price_ttc_formated';

		$js = '';

		// HOTFIX bug coeur (bande <768px) : Search2/MoreProducts remplissent les vignettes sans retirer la
		// classe divempty, que le CSS mobile masque -> les resultats de recherche restent invisibles.
		$js .= "if(data[$dx]){\$('#prodiv'+$el).removeClass('divempty');}\n";
		// Decorations d'une vignette (badge stock, prix public ou promo, icone fiche) dans une fonction unique,
		// window.advtpDecorate(pos, produit) : le coeur n'execute ce hook qu'au chargement d'une categorie et dans la
		// recherche, pas dans MoreProducts (pages suivantes, rechargement apres un tri). onceJs() la rappelle donc
		// apres chaque reponse getProducts.
		$dec = '';

		// --- Stock : badge dedie, reproduit takeposSetStock() du port ---
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_STOCK') == 1) {
			$sttitle = dol_escape_js($langs->trans('AdvTakeposStockHelp'));
			$svclabel = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposServiceBadge'));
			$svctitle = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposServiceBadgeHelp'));
			$dec .= "(function(){";
			$dec .= " if(d&&d['advtp_service']==1){if(\$('#prostock'+pos).length===0){\$('#proprice'+pos).after('<div id=\"prostock'+pos+'\"></div>');}\$('#prostock'+pos).attr('class','productstock advtakeposstock advtp-svcbadge').attr('title','".$svctitle."').text('".$svclabel."');return;}";
			$dec .= " if(!d||typeof d['stock_total']==='undefined'||d['stock_total']===null){\$('#prostock'+pos).attr('class','').attr('title','').html('');return;}";
			// Reutilise l'element #prostock du coeur s'il existe (port applique), sinon le cree apres le prix.
			$dec .= " if(\$('#prostock'+pos).length===0){\$('#proprice'+pos).after('<div id=\"prostock'+pos+'\"></div>');}";
			$dec .= " var total=d['stock_total'],local=d['stock_local'];";
			// Le stock suit le NOMBRE DE LIGNES du prix : 2 lignes si le prix public s'affiche (prix sur 2 lignes),
			// sinon 1 ligne -- pour que les deux badges gardent la meme hauteur.
			$dec .= " var hastwo=(d['$pubkey']!==undefined&&d['$pubkey']!==null&&d['$pubkey']!=='');";
			$dec .= " var html;";
			$dec .= " if(typeof local==='undefined'||local===null||local===total){html=String(total);}";
			$dec .= " else if(hastwo){html=local+'<span class=\"advtp-stocktotal\">'+total+'</span>';}";
			$dec .= " else{html=local+' <span class=\"advtp-stockinline\">/ '+total+'</span>';}";
			// Pas de prefixe 'Stock:' (l'info-bulle l'explique) pour rester compact et ne pas chevaucher le prix.
			$dec .= " \$('#prostock'+pos).attr('class','productstock advtakeposstock').attr('title','".$sttitle."').html(html);";
			$dec .= "})();\n";
		}

		// --- Prix public (+ % eventuel deja dans la donnee) : reproduit takeposAppendPublicPrice() ---
		// Sert aussi aux promotions datees (prix barre + prix promo), meme sans affichage du prix public.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_PUBLIC_PRICE') == 1 || $this->promotionsEnabled()) {
			$dec .= "(function(){if(!d)return;";
			$dec .= " var pub=d['$pubkey']; if(typeof pub==='undefined'||pub===null||pub==='')return;";
			$dec .= " var el=\$('#proprice'+pos); if(el.length===0||el.html()===pub)return;";
			$dec .= " if(el.find('.productpublicprice').length>0)return;";
			$dec .= " if(d['advtp_mainstrike']==1){el.wrapInner('<span class=\"advtp-mainprice advtp-strike\"></span>');}";
			$dec .= " el.append(' <span class=\"productpublicprice'+(d['advtp_mainstrike']==1?' advtp-promoline':'')+'\">'+pub+'</span>');";
			$dec .= " if(d['advtp_promo']){el.find('.productpublicprice').attr('title',d['advtp_promo']);}";
			$dec .= "})();\n";
		}

		// --- Fiche produit en popup : icone (i) sur chaque vignette, ouvre product/card.php en modale ---
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_CARD_POPUP') == 1) {
			$cardurl = dol_escape_js($this->productCardUrlPrefix());
			$dec .= "(function(){var pd=\$('#prodiv'+pos);if(!pd.length)return;";
			$dec .= " if(!d||!d.rowid||pd.attr('data-iscat')=='1'){pd.find('.advtp-pinfo').remove();return;}";
			$dec .= " var ic=pd.find('.advtp-pinfo');";
			$dec .= " if(ic.length===0){pd.append('<span class=\"advtp-pinfo advtp-cardlink fa fa-info-circle\"></span>');ic=pd.find('.advtp-pinfo');}";
			$dec .= " ic.attr('data-advtp-url','".$cardurl."'+d.rowid).attr('data-advtp-title',d.label||'');";
			$dec .= "})();\n";
		}

		// (Le niveau de prix est mis a jour cote invoice.php via completeTakePosInvoiceHeader, qui se recharge
		//  a chaque Refresh() — donc a chaque changement de panier/client. Rien a faire par vignette ici.)

		// --- Bloc execute une seule fois (aussi pose par l'en-tete du panier, voir onceJs()) ---
		$js .= "if(!window.advtpDecorate){window.advtpDecorate=function(pos,d){".$dec."};}\n";
		$js .= "window.advtpDecorate($el,data[$dx]);\n";

		$js .= $this->onceJs();

		$this->resprints = $js;
		return 0;
	}

	/**
	 * Hook invoice.php (contexte takeposinvoice) : met a jour le badge "Niveau" de la barre de titre
	 * avec le niveau de prix du CLIENT de la vente en cours. invoice.php est recharge par Refresh() a
	 * chaque changement de panier / de client, donc le niveau suit dynamiquement (a l'entree ET aux bascules).
	 *
	 * @param  array<string,mixed>  $parameters  Contexte
	 * @param  CommonObject         $object      La facture TakePOS en cours ($invoice)
	 * @param  string               $action      Action
	 * @param  HookManager          $hookmanager Gestionnaire de hooks
	 * @return int                               0 (ajout via resprints)
	 */
	/**
	 * Prix TTC du niveau de reference pour un produit, mis en cache.
	 * Lecture directe de product_price : on evite un Product::fetch complet par ligne du ticket,
	 * qui declencherait une requete par niveau de prix.
	 *
	 * @param  int        $fk_product  Identifiant produit
	 * @return float|null              Prix TTC, ou null si le produit n a pas de prix sur ce niveau
	 */
	private function refPriceTtc($fk_product)
	{
		return $this->levelPriceTtc($fk_product, $this->publicPriceLevel());
	}

	/**
	 * Prix TTC d un niveau donne pour un produit, mis en cache.
	 *
	 * @param  int        $fk_product  Identifiant produit
	 * @param  int        $level       Niveau de prix
	 * @return float|null              Prix TTC, ou null si le produit n a pas de prix sur ce niveau
	 */
	private function levelPriceTtc($fk_product, $level)
	{
		$fk_product = (int) $fk_product;
		$level = (int) $level;
		if ($fk_product <= 0 || $level <= 0) {
			return null;
		}
		$cle = $level.'-'.$fk_product;
		if (array_key_exists($cle, self::$refpricecache)) {
			return self::$refpricecache[$cle];
		}
		$sql = "SELECT price_ttc FROM ".MAIN_DB_PREFIX."product_price";
		$sql .= " WHERE fk_product = ".$fk_product." AND price_level = ".((int) $level);
		$sql .= " AND entity IN (".getEntity('productprice').")";
		$sql .= " ORDER BY date_price DESC, rowid DESC LIMIT 1";	// meme regle que Product::fetch
		$val = null;
		$res = $this->db->query($sql);
		if ($res && ($o = $this->db->fetch_object($res)) && (float) $o->price_ttc > 0) {
			$val = (float) $o->price_ttc;
		}
		self::$refpricecache[$cle] = $val;
		return $val;
	}

	/**
	 * JS execute une seule fois par page TakePOS (garde window.__advtakeposOnce) : styles du module, fil d'Ariane,
	 * compteur et options de la recherche, couleurs des categories, pager, popups de saisie...
	 * Pose a la fois par le rendu des vignettes produit (completeJSProductDisplay) et par l'en-tete du panier
	 * (completeTakePosInvoiceHeader) : le coeur n'imprime le premier que dans la boucle des articles, il ne s'executait
	 * donc pas tant qu'aucun article n'etait affiche (premiere categorie sans article, avec seulement des sous-categories).
	 *
	 * @return string JS
	 */
	private function onceJs()
	{
		global $langs, $conf;
		$langs->load('advancedtakepos@advancedtakepos');
		$once = '';
		$css = $this->buildCss();
		$once .= "if(\$('#advtakepos-style').length===0){\$('head').append('<style id=\"advtakepos-style\">".$css."</style>');}\n";
		// Recherche validee par Entree (douchette ou clavier) : le texte reste selectionne s'il n'a pas ete consomme (aucun
		// ajout direct), pour que le scan suivant le remplace au lieu de s'y coller (768225040262768225040262...).
		$once .= "\$(document).on('keydown','#search',function(e){if(e.key==='Enter'||e.keyCode===13){window.advtpEnterSearch=1;}});";
		$once .= "jQuery(document).ajaxComplete(function(e,x,st){if(window.advtpEnterSearch&&st&&st.url&&st.url.indexOf('action=search')>=0){window.advtpEnterSearch=0;";
		$once .= "setTimeout(function(){var s=document.getElementById('search');if(s&&s.value!==''&&document.activeElement===s){s.select();}},0);}});\n";
		// Nos badges #prostock ne sont pas connus du coeur : on nettoie UNIQUEMENT ceux des vignettes qui
		// ne montrent plus un produit (categorie ou case vide) - jamais ceux des produits encore affiches.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_STOCK') == 1) {
			$once .= "window.advtpCleanBadges=function(){\$('[id^=prostock]').each(function(){var pos=this.id.replace('prostock','');var pd=\$('#prodiv'+pos);if(!pd.length)return;if(pd.attr('data-iscat')=='1'||!pd.attr('data-rowid')){\$(this).empty().attr('class','').attr('title','');}});};\n";
			// Point deterministe : ajaxComplete se declenche APRES les callbacks de rendu de la recherche
			// et du chargement de categorie - plus aucune course avec des minuteries.
			$once .= "jQuery(document).ajaxComplete(function(e,x,st){if(st&&st.url&&(st.url.indexOf('action=search')>=0||st.url.indexOf('action=getProducts')>=0)){window.advtpCleanBadges();}});\n";
		}
		// Meme principe pour les icones fiche produit : retirees des vignettes qui ne montrent plus un produit.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_CARD_POPUP') == 1) {
			$once .= "window.advtpCleanPinfo=function(){\$('.advtp-pinfo').each(function(){var pd=\$(this).closest('[id^=prodiv]');if(!pd.length)return;if(pd.attr('data-iscat')=='1'||!pd.attr('data-rowid')){\$(this).remove();}});};\n";
			$once .= "jQuery(document).ajaxComplete(function(e,x,st){if(st&&st.url&&(st.url.indexOf('action=search')>=0||st.url.indexOf('action=getProducts')>=0)){window.advtpCleanPinfo();}});\n";
		}
		// Vignettes remplies par MoreProducts (pages suivantes, rechargement apres un tri) : le coeur n'y execute pas
		// completeJSProductDisplay. Apres chaque reponse getProducts, chaque vignette produit est redecoree a partir de
		// la reponse (la decoration est sans effet sur une vignette deja decoree).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_STOCK') == 1 || getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_PUBLIC_PRICE') == 1 || getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_CARD_POPUP') == 1) {
			$once .= "jQuery(document).ajaxComplete(function(e,x,st){if(!st||!st.url||st.url.indexOf('action=getProducts')<0||typeof window.advtpDecorate!=='function'){return;}";
			$once .= "var data=x&&x.responseJSON;if(!Array.isArray(data)){try{data=JSON.parse(x.responseText);}catch(err){return;}}if(!Array.isArray(data)){return;}";
			$once .= "var by={};data.forEach(function(p){if(p&&p.id){by[String(p.id)]=p;}});";
			$once .= "jQuery('.div5 [id^=prodiv]').each(function(){var m=/^prodiv(\\d+)$/.exec(this.id);if(!m||this.getAttribute('data-iscat')=='1'){return;}var r=this.getAttribute('data-rowid');window.advtpDecorate(m[1],r?(by[r]||null):null);});});\n";
		}
		// Couleur des categories (ADVANCEDTAKEPOS_CATEGORY_COLORS) : le coeur n'utilise que l'image. Le fond des
		// vignettes de categorie (zone des categories) et de sous-categorie (zone produits) prend la couleur saisie
		// sur la categorie ; sans image (TILES_NO_IMAGE), le texte passe en noir ou blanc selon le contraste.
		// Repeint apres PrintCategories (pagination des categories) et apres chaque chargement de la zone produits.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CATEGORY_COLORS') == 1) {
			$noimg = (getDolGlobalInt('ADVANCEDTAKEPOS_TILES_NO_IMAGE') == 1) ? 1 : 0;
			$once .= "window.advtpCatColor=function(){var m={};";
			$once .= "\$.each((typeof categories!=='undefined'&&categories)||{},function(i,v){if(v&&v.color){m[v.rowid]=v.color;}});";
			$once .= "\$.each((typeof subcategories!=='undefined'&&subcategories)||{},function(i,v){if(v&&v.color){m[v.rowid]=v.color;}});";
			$once .= "var paint=function(el,col){var c=col?String(col).replace('#',''):'';if(!/^[0-9a-fA-F]{6}\$/.test(c)){el.style.removeProperty('background-color');el.style.removeProperty('color');el.classList.remove('advtp-catcol');return;}";
			$once .= "var l=(0.299*parseInt(c.substr(0,2),16)+0.587*parseInt(c.substr(2,2),16)+0.114*parseInt(c.substr(4,2),16))/255;";
			$once .= "el.style.setProperty('background-color','#'+c,'important');if(".$noimg."){el.style.setProperty('color',l>0.5?'#1b1f26':'#fff','important');}el.classList.add('advtp-catcol');};";
			$once .= "\$('.div4 [id^=catdiv]').each(function(){if(!/^catdiv\\d+\$/.test(this.id))return;var id=\$(this).attr('data-rowid');paint(this,(String(this.className).indexOf('divempty')<0&&id)?m[id]:null);});";
			$once .= "\$('.div5 [id^=prodiv]').each(function(){if(!/^prodiv\\d+\$/.test(this.id))return;var id=\$(this).attr('data-rowid');paint(this,(\$(this).attr('data-iscat')=='1'&&id)?m[id]:null);});};\n";
			$once .= "if(typeof PrintCategories==='function'&&!PrintCategories.__advtpCol){var advtpPC=PrintCategories;window.PrintCategories=function(){var r=advtpPC.apply(this,arguments);window.advtpCatColor();return r;};window.PrintCategories.__advtpCol=1;}\n";
			// Fleches de pagination des categories : MoreCategories reecrit les vignettes sans passer par PrintCategories.
			$once .= "if(typeof MoreCategories==='function'&&!MoreCategories.__advtpCol){var advtpMC=MoreCategories;window.MoreCategories=function(){var r=advtpMC.apply(this,arguments);window.advtpCatColor();return r;};window.MoreCategories.__advtpCol=1;}\n";
			$once .= "jQuery(document).ajaxComplete(function(e,x,st){if(st&&st.url&&(st.url.indexOf('action=search')>=0||st.url.indexOf('action=getProducts')>=0)){window.advtpCatColor();}});\n";
			$once .= "window.advtpCatColor();\n";
		}
		// Photos des vignettes (ADVANCEDTAKEPOS_TILES_PHOTOS, avec TILES_NO_IMAGE) : une vignette montre sa photo quand elle
		// en a une, la vignette texte sinon. ajax/tileimages.php applique la regle de takepos/genimg aux vignettes affichees
		// (reponses gardees en memoire) ; classe advtp-hasimg reposee apres chaque affichage de categories, de produits ou
		// de resultats de recherche. global:false : la requete ne relance pas les ecouteurs ajaxComplete.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_TILES_NO_IMAGE') == 1 && getDolGlobalInt('ADVANCEDTAKEPOS_TILES_PHOTOS') == 1) {
			$once .= 'window.advtpTileImg=(function(){var K={cat:{},pro:{}},U='.json_encode(dol_buildpath('/advancedtakepos/ajax/tileimages.php', 1)).';'
				.'function L(){var o=[];'
				.'jQuery(".div4 [id^=catdiv]").each(function(){if(!/^catdiv\\d+$/.test(this.id)){return;}var id=parseInt(jQuery(this).attr("data-rowid"),10)||0;if(String(this.className).indexOf("divempty")>=0){id=0;}o.push({e:this,t:"cat",id:id});});'
				.'jQuery(".div5 [id^=prodiv]").each(function(){if(!/^prodiv\\d+$/.test(this.id)){return;}var id=parseInt(jQuery(this).attr("data-rowid"),10)||0;o.push({e:this,t:(jQuery(this).attr("data-iscat")=="1"?"cat":"pro"),id:id});});'
				.'return o;}'
				.'function A(o){o.forEach(function(x){x.e.classList.toggle("advtp-hasimg",!!(x.id&&K[x.t][x.id]===1));});}'
				.'return function(){var o=L();A(o);var n={cat:[],pro:[]};'
				.'o.forEach(function(x){if(x.id&&K[x.t][x.id]===undefined){K[x.t][x.id]=-1;n[x.t].push(x.id);}});'
				.'if(!n.cat.length&&!n.pro.length){return;}'
				.'jQuery.ajax({url:U,dataType:"json",global:false,data:{cat:n.cat.join(","),pro:n.pro.join(",")}}).done(function(d){'
				.'n.cat.forEach(function(i){K.cat[i]=0;});n.pro.forEach(function(i){K.pro[i]=0;});'
				.'((d&&d.cat)||[]).forEach(function(i){K.cat[i]=1;});((d&&d.pro)||[]).forEach(function(i){K.pro[i]=1;});A(L());'
				.'}).fail(function(){n.cat.forEach(function(i){delete K.cat[i];});n.pro.forEach(function(i){delete K.pro[i];});});};})();'."\n";
			$once .= 'if(typeof PrintCategories==="function"&&!PrintCategories.__advtpImg){var advtpPCi=PrintCategories;window.PrintCategories=function(){var r=advtpPCi.apply(this,arguments);window.advtpTileImg();return r;};window.PrintCategories.__advtpImg=1;}'."\n";
			$once .= 'if(typeof MoreCategories==="function"&&!MoreCategories.__advtpImg){var advtpMCi=MoreCategories;window.MoreCategories=function(){var r=advtpMCi.apply(this,arguments);window.advtpTileImg();return r;};window.MoreCategories.__advtpImg=1;}'."\n";
			$once .= 'jQuery(document).ajaxComplete(function(e,x,st){if(st&&st.url&&(st.url.indexOf("action=search")>=0||st.url.indexOf("action=getProducts")>=0)){window.advtpTileImg();}});'."\n";
			$once .= 'window.advtpTileImg();'."\n";
		}
		// Description des lignes repliee sous un lien « Description » (ADVANCEDTAKEPOS_LINE_DESC_FOLD) : js/descfold.js.php.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_FOLD') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/descfold.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/descfold.js.php'))."');\n";
		}
		// Lignes modifiables au clic (ADVANCEDTAKEPOS_LINE_CLICK_EDIT), pour les postes a souris et clavier : js/linecells.js.php.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_CLICK_EDIT') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/linecells.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/linecells.js.php'))."');\n";
		}
		// Tri des produits (ADVANCEDTAKEPOS_PRODUCT_SORT) : bouton « Trier » et appels du coeur completes (js/prodsort.js.php).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_SORT') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/prodsort.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/prodsort.js.php'))."');\n";
		}
		// Dossiers SAV (ADVANCEDTAKEPOS_SAV, module SAV) : fenetre SAV, scan SAV-, controle au clic sur Payer (js/sav.js.php).
		if ($this->savEnabled()) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/sav.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/sav.js.php'))."');\n";
		}
		// Commande + acompte (ADVANCEDTAKEPOS_ORDER_DEPOSIT) : fenetres de commande et de reglement (js/orderdeposit.js.php).
		if ($this->orderDepositEnabled()) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/orderdeposit.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/orderdeposit.js.php'))."');\n";
		}
		// Retrait commande (phase 3 de Commande + acompte) : colis prets, chargement sur le ticket (js/pickup.js.php).
		if ($this->pickupEnabled()) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/pickup.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/pickup.js.php'))."');\n";
		}
		// Selection de plusieurs lignes du panier (ADVANCEDTAKEPOS_LINE_MULTISELECT) : remise et suppression groupees.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_MULTISELECT') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/multisel.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/multisel.js.php'))."');\n";
		}
		// Fil d'Ariane des categories (ADVANCEDTAKEPOS_CATEGORY_BREADCRUMB) : js/catnav.js.php.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CATEGORY_BREADCRUMB') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/catnav.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/catnav.js.php'))."');\n";
		}
		// Nombre de produits trouves par la recherche (ADVANCEDTAKEPOS_SEARCH_COUNT) : pastille apres le champ de
		// recherche. Le total vient de la requete de recherche elle-meme (printFieldListSelect, advtp_total).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SEARCH_COUNT') == 1) {
			$langs->load('advancedtakepos@advancedtakepos');
			$one = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposSearchCountOne'));
			// %s remplace par un repere : transnoentitiesnoconv() passe toujours par sprintf.
			$many = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposSearchCountMany', '__N__'));
			$once .= "if(\$('#advtpSearchCount').length===0&&\$('#search').length){\$('#search').after('<span id=\"advtpSearchCount\" class=\"advtp-searchcount\"></span>');}\n";
			$once .= "window.advtpSearchCountHide=function(){\$('#advtpSearchCount').hide();};\n";
			$once .= "jQuery(document).ajaxComplete(function(e,x,st){if(!st||!st.url){return;}";
			$once .= "if(st.url.indexOf('action=search')>=0){var d=x&&x.responseJSON;if(!d){try{d=JSON.parse(x.responseText);}catch(er){d=null;}}";
			$once .= "var n=null;if(\$.isArray(d)){if(d.length===0){n=0;}\$.each(d,function(i,r){if(r&&r.advtp_total!==undefined){n=Math.max(n||0,parseInt(r.advtp_total,10)||0);}});}";
			$once .= "var b=\$('#advtpSearchCount');if(n===null||\$('#search').val()===''){b.hide();}else{b.text(n===1?'".$one."':'".$many."'.replace('__N__',n)).show();}}";
			$once .= "else if(st.url.indexOf('action=getProducts')>=0){window.advtpSearchCountHide();}});\n";
			$once .= "\$(document).on('input','#search',function(){if(this.value===''){window.advtpSearchCountHide();}});\n";
			// ClearSearch(false) (croix du champ, ajout d'un produit trouve) vide le champ mais garde les resultats : la pastille
			// reste ; ClearSearch(true) vide aussi la grille.
			$once .= "if(typeof ClearSearch==='function'&&!ClearSearch.__advtpCnt){var advtpCS=ClearSearch;window.ClearSearch=function(c){if(c){window.advtpSearchCountHide();}return advtpCS.apply(this,arguments);};window.ClearSearch.__advtpCnt=1;}\n";
		}
		// Lecture d'un code-barres par l'appareil photo (ADVANCEDTAKEPOS_CAMERA_SCAN) : bouton camera a cote de la recherche
		// sur telephone et tablette (js/camscan.js.php, ZXing charge au premier usage).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CAMERA_SCAN') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/camscan.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/camscan.js.php'))."');\n";
		}
		// Bon d'achat scanne dans l'ecran de vente : reconnu au lieu de partir dans la recherche d'articles (js/gvscan.js.php).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_GIFTVOUCHER') == 1 && isModEnabled('giftvoucher')) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/gvscan.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/gvscan.js.php'))."');\n";
		}
		// Douchette : la recherche se lance toute seule, meme quand le champ de recherche n'a plus le focus (js/scanwedge.js.php).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SCAN_ANYWHERE') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/scanwedge.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/scanwedge.js.php'))."');\n";
		}
		// Changer le mode de paiement d'un ticket (js/paymode.js.php) : bouton de la caisse et lignes de la cloture.
		if ($this->payModeFixEnabled()) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/paymode.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/paymode.js.php'))."');\n";
		}
		// Aide a la cloture de caisse (ADVANCEDTAKEPOS_CLOSING_AID) : decompte et pointage dans la fenetre de cloture du
		// coeur, cloture du tiroir commun (js/cashclose.js.php).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CLOSING_AID') == 1 || getDolGlobalInt('ADVANCEDTAKEPOS_CASH_MOVES') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/cashclose.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/cashclose.js.php'))."');\n";
		}
		// Ecran principal (js/posui.js.php) : grille d'actions (fonctions de caisse en deuxieme page ; avec les couleurs de
		// marque, Encaisser + reste du sur deux cases, Supprimer la vente loin d'Encaisser) et sous-titre de la touche C.
		if ($this->posUiLoaded()) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/posui.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/posui.js.php'))."');\n";
		}
		// Historique : le coeur ne liste que module_source=takepos ; les tickets repris de Kezia (PecheCenter : module_source
		// « kezia ») n'y figuraient pas, donc ni reimpression ni retour possible en caisse. Meme fenetre, filtre « takepos|kezia »
		// (natural_search : OU). Sans ticket Kezia dans la base, le resultat est inchange.
		$once .= "if(typeof window.History==='function'&&!window.advtpHistKz){window.advtpHistKz=1;window.History=function(){";
		$once .= "jQuery.colorbox({href:'../compta/facture/list.php?contextpage=poslist&search_module_source='+encodeURIComponent('takepos|kezia'),width:'90%',height:'80%',transition:'none',iframe:'true',title:".json_encode($langs->transnoentitiesnoconv('History'), JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP)."});};}\n";
		// Ecran tactile vu comme un ordinateur (Chrome de l'ELO : UA X11, layout classic) : le coeur remet le focus sur
		// #search apres chaque clic (ClearSearch -> setFocusOnSearchField), Android ouvre alors son clavier et sa barre de
		// navigation (ADVANCEDTAKEPOS_SEARCH_NO_SOFT_KEYBOARD). inputmode="none" garde le focus, donc la douchette, sans
		// clavier ; un tap volontaire dans le champ rend le clavier, un tap ailleurs le range (le blur est voulu : le coeur
		// remet ensuite le focus, sans clavier). Postes sans ecran tactile : rien ne change.
		// Caisse tactile sans clavier a l'ecran (ADVANCEDTAKEPOS_NO_SOFT_KEYBOARD, ELO a clavier USB et douchette) : a chaque
		// touche, Chrome demande le clavier d'Android (SHOW_SOFT_INPUT) des que le champ n'a pas inputmode="none". Android
		// ouvre alors une fenetre de clavier vide (clavier coupe dans Gboard), remontre sa barre de navigation, et Chrome
		// y ajoute sa barre de remplissage (mots de passe, cartes, adresses). Ici inputmode="none" et autocomplete="off"
		// sont poses sur TOUS les champs de saisie, ceux de la page comme ceux ajoutes plus tard et ceux des fenetres
		// (iframes de la colorbox, meme origine), sans exception au toucher. Prend le pas sur l'option ci-dessous.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_NO_SOFT_KEYBOARD') == 1) {
			$once .= <<<'JS'
(function(){
if(window.advtpNoImeAll){return;}
if(!((window.matchMedia&&window.matchMedia('(pointer: coarse)').matches)||navigator.maxTouchPoints>0)){return;}
window.advtpNoImeAll=1;
var SEL='input:not([type]),input[type="text"],input[type="search"],input[type="number"],input[type="tel"],input[type="email"],input[type="url"],textarea';
function fix(el){
	if(!el||el.nodeType!==1||!el.matches||!el.matches(SEL)){return;}
	if(el.getAttribute('inputmode')!=='none'){el.setAttribute('inputmode','none');}
	if(el.getAttribute('autocomplete')!=='off'){el.setAttribute('autocomplete','off');}
	if(el.getAttribute('spellcheck')!=='false'){el.setAttribute('autocorrect','off');el.setAttribute('autocapitalize','off');el.setAttribute('spellcheck','false');}
}
function frame(f){
	if(f.advtpNoIme){return;}
	f.advtpNoIme=1;
	var go=function(){try{arm(f.contentDocument);}catch(e){}};
	f.addEventListener('load',go);
	go();
}
function scan(root){
	if(!root){return;}
	if(root.nodeType===1){fix(root);if(root.tagName==='IFRAME'){frame(root);}}
	if(!root.querySelectorAll){return;}
	var l=root.querySelectorAll(SEL),i;
	for(i=0;i<l.length;i++){fix(l[i]);}
	l=root.querySelectorAll('iframe');
	for(i=0;i<l.length;i++){frame(l[i]);}
}
function arm(doc){
	if(!doc||!doc.documentElement||doc.advtpNoIme){return;}
	doc.advtpNoIme=1;
	scan(doc);
	var h=function(e){fix(e.target);};
	doc.addEventListener('pointerdown',h,true);
	doc.addEventListener('focusin',h,true);
	doc.addEventListener('keydown',function(){fix(doc.activeElement);},true);
	var MO=(doc.defaultView&&doc.defaultView.MutationObserver)||window.MutationObserver;
	if(MO){new MO(function(ms){for(var i=0;i<ms.length;i++){for(var k=0;k<ms[i].addedNodes.length;k++){if(ms[i].addedNodes[k].nodeType===1){scan(ms[i].addedNodes[k]);}}}}).observe(doc.documentElement,{childList:true,subtree:true});}
}
arm(document);
var s=document.getElementById('search');
if(s&&document.activeElement===s){s.blur();setTimeout(function(){s.focus();},0);}
})();

JS;
		} elseif (getDolGlobalInt('ADVANCEDTAKEPOS_SEARCH_NO_SOFT_KEYBOARD') == 1) {
			$once .= "(function(){var s=document.getElementById('search');if(!s||s.dataset.advtpNoIme){return;}";
			$once .= "if(!((window.matchMedia&&window.matchMedia('(pointer: coarse)').matches)||navigator.maxTouchPoints>0)){return;}";
			$once .= "s.dataset.advtpNoIme='1';s.setAttribute('inputmode','none');";
			$once .= "if(document.activeElement===s){s.blur();setTimeout(function(){s.focus();},0);}";
			$once .= "s.addEventListener('pointerdown',function(){if(s.getAttribute('inputmode')==='none'){s.removeAttribute('inputmode');if(document.activeElement===s){s.blur();setTimeout(function(){s.focus();},0);}}});";
			$once .= "document.addEventListener('pointerdown',function(e){if(e.target===s||s.getAttribute('inputmode')==='none'){return;}s.setAttribute('inputmode','none');if(document.activeElement===s){s.blur();}},true);})();\n";
		}
		// (Masquage date + Devise + nom client agrandi + badge niveau : geres cote invoice.php par
		//  completeTakePosInvoiceHeader, qui tourne DES LE CHARGEMENT et a chaque changement de panier.)
		// Pager produits : deux boutons flottants < > sur la zone produits ; MoreProducts() pagine les
		// categories ET delegue a Search2 en mode recherche (les tuiles-fleches natives sont vidées par
		// la boucle de reset de Search2 : inutilisables en recherche).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PAGER') == 1) {
			$pagerhost = (getDolGlobalInt('ADVANCEDTAKEPOS_PAGER_POS') == 1) ? '.div3' : '.div5';
			$once .= "if(\$('#advtp-pager').length===0&&\$('".$pagerhost."').length){\$('".$pagerhost."').append('<div id=\"advtp-pager\"><button type=\"button\" class=\"advtp-pgbtn\" id=\"advtp-pgprev\">&lsaquo;</button><button type=\"button\" class=\"advtp-pgbtn\" id=\"advtp-pgnext\">&rsaquo;</button></div>');";
			unset($pagerhost);
			$once .= "\$('#advtp-pgprev').on('click',function(){if(typeof MoreProducts==='function'){MoreProducts('less');}});";
			$once .= "\$('#advtp-pgnext').on('click',function(){if(typeof MoreProducts==='function'){MoreProducts('more');}});}\n";
		}

		// Taille de grille par appareil : le coeur ne connait qu'un TAKEPOS_NB_MAXPRODUCT global. La taille voulue
		// pour CET appareil part dans un cookie, que overrideTerminalSettings() applique en memoire aux requetes
		// suivantes ; si la grille rendue differe, on recharge (une fois). La constante en base n'est plus touchee,
		// donc un telephone ne change plus la grille des grands ecrans.
		$gm = getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_MOBILE');
		$gt = getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_TABLET');
		$gd = getDolGlobalInt('ADVANCEDTAKEPOS_MAXPRODUCT_DESKTOP');
		if ($gm > 0 || $gt > 0 || $gd > 0) {
			$once .= "(function(){var want=window.matchMedia('(max-width:767px)').matches?".$gm.":(window.matchMedia('(max-width:1024px)').matches?".$gt.":".$gd.");";
			$once .= "if(want<=0){document.cookie='advtpgrid=;path=/;max-age=0';return;}";
			$once .= "document.cookie='advtpgrid='+want+';path=/;max-age=31536000;SameSite=Lax';";
			$once .= "var slots=0;jQuery('.div5 [id^=prodiv]').each(function(){if(/^prodiv\\d+\$/.test(this.id))slots++;});";
			$once .= "if(slots>0&&slots!==want&&sessionStorage.getItem('advtpGrid')!=String(want)){sessionStorage.setItem('advtpGrid',String(want));location.reload();}})();\n";
		}

		// Fenetre Description de la ligne (bouton Description de la barre d'actions).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_EDIT') == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/linedesc.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/linedesc.js.php'))."');\n";
		}
		// Bouton Envoyer : popup de choix facture PDF / ticket pour la vente affichee (placeid, pose par invoice.php).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SEND_BUTTON') == 1) {
			$sendurl = dol_buildpath('/advancedtakepos/ajax/sendchoice.php', 1);
			$sendtitle = dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposSend'));
			$once .= "window.advtpSend=function(){var id=(typeof placeid!=='undefined')?parseInt(placeid,10):0;if(!id){return;}";
			$once .= "jQuery.colorbox({href:'".$sendurl."?facid='+id,width:'70%',height:'60%',transition:'none',iframe:true,title:'".$sendtitle."'});};\n";
		}

		// Mode de saisie : 0 natif brut ; 1 clavier natif + badge en perspective sur la ligne ;
		// 2 popup + clavier complet ; 3 popup seule (clavier reduit aux boutons d'action).
		$inputmode = getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2);
		if ($inputmode >= 2) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/editpopup.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/editpopup.js.php'))."');\n";
		} elseif ($inputmode == 1) {
			$once .= "jQuery.getScript('".dol_buildpath('/advancedtakepos/js/editinline.js.php', 1)."');\n";
		}
		return "if(typeof window.__advtakeposOnce==='undefined'){window.__advtakeposOnce=1;\n".$once."}\n";
	}

	/**
	 * Hook completeTakePosInvoiceLine : colonne du prix de reference (PPC) en TTC sur chaque ligne.
	 * La cellule est TOUJOURS emise quand l option est active, meme vide : une cellule manquante
	 * decalerait les colonnes du ticket.
	 *
	 * @param  array<string,mixed>  $parameters  Contient 'line'
	 * @param  CommonObject         $object      Objet courant
	 * @param  string               $action      Action
	 * @param  HookManager          $hookmanager Gestionnaire de hooks
	 * @return int                               0
	 */
	public function completeTakePosInvoiceLine($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $conf;

		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_PUBLIC_PRICE_COL') != 1) {
			$this->resprints = '';
			return 0;
		}
		$line = isset($parameters['line']) ? $parameters['line'] : null;
		$ttc = is_object($line) && !empty($line->fk_product) ? $this->refPriceTtc($line->fk_product) : null;

		// Remise "par defaut" : celle deduite du prix de reference par LINE_AT_PUBLIC_PRICE. On la
		// reconnait a ce que le prix unitaire de la ligne EST le prix de reference. Une remise saisie
		// par le caissier s'applique, elle, sur un prix unitaire quelconque.
		$auto = 0;
		if ($ttc !== null && is_object($line) && !empty($line->remise_percent) && !empty($line->fk_product)) {
			$puttc = (float) $line->subprice * (1 + (float) $line->tva_tx / 100);
			$net = $puttc * (1 - (float) $line->remise_percent / 100);
			$niveau1 = $this->levelPriceTtc($line->fk_product, 1);
			// deux conditions : le prix unitaire EST le prix de reference, et le net retombe
			// exactement sur le niveau applique. Une remise accordee a la main descend plus bas.
			$auto = ($niveau1 !== null && abs($puttc - (float) $ttc) < 0.011 && abs($net - (float) $niveau1) < 0.011) ? 1 : 0;
		}
		// PU TTC de la ligne, embarque pour la reecriture de la colonne native (P.U. HT -> TTC)
		$puttcattr = '';
		if (getDolGlobalInt('ADVANCEDTAKEPOS_UNIT_PRICE_TTC') == 1 && is_object($line)) {
			$v = (float) $line->subprice * (1 + (float) $line->tva_tx / 100);
			$puttcattr = ' data-advtp-puttc="'.dol_escape_htmltag(price(price2num($v, 'MT'), 0, $langs, 1, -1, -1).' '.$langs->getCurrencySymbol($conf->currency)).'"';
			// Prix NET unitaire de la ligne (remise deduite), affiche dans la cellule P.U. TTC (demande de Jose du 26/11) :
			// un changement de prix devient une remise (modes 1 et 2), la cellule montre le prix paye ; le prix officiel
			// est sur le bouton « Tarif initial » du popup. Le mode natif 0 (remise gardee a la saisie) garde le P.U.
			// data-advtp-puttc reste le P.U. avant remise : c'est la base de conversion du prix saisi en remise.
			if (getDolGlobalInt('ADVANCEDTAKEPOS_PRICE_DISCOUNT_MODE', 1) >= 1) {
				$vn = $v * (1 - (float) $line->remise_percent / 100);
				$puttcattr .= ' data-advtp-netttc="'.dol_escape_htmltag(price(price2num($vn, 'MT'), 0, $langs, 1, -1, -1).' '.$langs->getCurrencySymbol($conf->currency)).'"';
			}
		}
		// Tarif initial de la ligne (bouton reset du popup) : prix catalogue du niveau du client
		// + prix promo eventuel -- le JS recalcule "PU = catalogue, remise = ecart vers la promo".
		if (is_object($line) && !empty($line->fk_product)) {
			$lvl = (is_object($object) && !empty($object->socid)) ? $this->priceLevelOfSocid($object->socid) : $this->getCustomerLevel();
			$basettc = $this->levelPriceTtc((int) $line->fk_product, (int) $lvl);
			$prttc = null;
			$promolvl = getDolGlobalInt('ADVANCEDTAKEPOS_PROMO_LEVEL');
			if ($promolvl > 0) {
				$prttc = $this->levelPriceTtc((int) $line->fk_product, $promolvl);
			}
			// Sans promo effective, et quand la ligne est facturee au prix de reference
			// (LINE_AT_PUBLIC_PRICE), le tarif initial est celui que pose l'ajout de la ligne :
			// PU = PPC, remise = ecart vers le prix du client. Le PPC devient la base et le prix du
			// client la cible, sinon le bouton remettrait la ligne au net sans remise.
			$promoeffective = ($prttc !== null && $prttc > 0 && $basettc !== null && $prttc < $basettc);
			if (!$promoeffective && getDolGlobalInt('ADVANCEDTAKEPOS_LINE_AT_PUBLIC_PRICE') == 1 && $basettc !== null && $basettc > 0) {
				$publevel = $this->publicPriceLevel();
				if ($publevel != $lvl) {
					$pubttc = $this->levelPriceTtc((int) $line->fk_product, $publevel);
					if ($pubttc !== null && $pubttc > $basettc) {
						$prttc = $basettc;
						$basettc = $pubttc;
					}
				}
			}
			// Promotion datee posee sur la ligne : le tarif initial du popup est la promotion elle-meme (PU de presentation
			// moins le taux pose), pour que le bouton la retrouve au lieu de l'effacer.
			if ($this->promotionsEnabled() && !empty($line->array_options['options_promotions_ref']) && isset($line->array_options['options_promotions_rate']) && $line->array_options['options_promotions_rate'] !== '') {
				$pres = ($basettc !== null) ? (float) $basettc : null;
				$publevel = $this->publicPriceLevel();
				if ($publevel != $lvl) {
					$pubttc = $this->levelPriceTtc((int) $line->fk_product, $publevel);
					if ($pubttc !== null && ($pres === null || $pubttc > $pres)) {
						$pres = $pubttc;
					}
				}
				if ($pres !== null && $pres > 0) {
					$basettc = $pres;
					$prttc = $pres * (1 - (float) $line->array_options['options_promotions_rate'] / 100);
				}
				// Remise de la promotion encore en place : automatique, donc en gras comme la remise de reference.
				if (abs((float) $line->remise_percent - (float) $line->array_options['options_promotions_rate']) <= 0.00005) {
					$auto = 1;
					$puttcattr .= ' data-advtp-promo="'.dol_escape_htmltag((string) $line->array_options['options_promotions_ref']).'"';
				}
			}
			if ($basettc !== null && $basettc > 0) { $puttcattr .= ' data-advtp-basettc="'.price2num($basettc, 'MT').'"'; }
			if ($prttc !== null && $prttc > 0) { $puttcattr .= ' data-advtp-promottc="'.price2num($prttc, 'MT').'"'; }
		}
		// Valeurs brutes de la ligne pour la fenetre de saisie et la saisie dans les cellules : lues ici plutot que dans
		// les cellules du tableau, dont l'index ne correspond pas toujours a celui de l'en-tete (colonnes ajoutees par
		// d'autres modules, vendeur...). Prix net unitaire TTC = ce que le client paie a l'unite.
		if (is_object($line)) {
			$unitttc = (float) $line->subprice * (1 + (float) $line->tva_tx / 100);
			$puttcattr .= ' data-advtp-netunit="'.price2num($unitttc * (1 - (float) $line->remise_percent / 100), 'MT').'"';
			$puttcattr .= ' data-advtp-unit="'.price2num($unitttc, 'MT').'"';
			$puttcattr .= ' data-advtp-qty="'.((float) $line->qty).'"';
			$puttcattr .= ' data-advtp-remise="'.((float) $line->remise_percent).'"';
			$puttcattr .= ' data-advtp-product="'.((int) $line->fk_product).'"';
		}
		$out = '<td class="linecolqty right advtpppc nowraponall" data-advtp-auto="'.$auto.'"'.$puttcattr.'>';
		if ($ttc !== null) {
			// price2num('MT') d'abord : sans arrondi a la devise, un prix de niveau a plus de deux
			// decimales sortirait tel quel (35,375 EUR). Meme traitement que price_ttc_formated du coeur.
			$out .= '<span class="advtpppcval">'.price(price2num($ttc, 'MT'), 1, $langs, 1, -1, -1, $conf->currency).'</span>';
		} else {
			$out .= '<span class="opacitymedium">-</span>';
		}
		$out .= '</td>';

		$this->resprints = $out;
		return 0;
	}

	public function completeTakePosInvoiceHeader($parameters, &$object, &$action, $hookmanager)
	{
		if (empty($parameters['context']) || strpos($parameters['context'], 'takeposinvoice') === false) {
			return 0;
		}
		// Promotions datees : requalification des lignes du brouillon AVANT tout calcul sur la vente (reste a payer,
		// badges...) et avant le rendu des lignes et du total par invoice.php, qui suivent ce crochet.
		if ($this->promotionsEnabled()) {
			$this->requalifyPromotions($object);
		}
		global $langs;
		$showlevel = (getDolGlobalInt('ADVANCEDTAKEPOS_SHOW_LEVEL_IN_TITLE') == 1);
		$showcart  = (getDolGlobalInt('ADVANCEDTAKEPOS_CART_CUSTOMER') == 1);
		$hidedate  = (getDolGlobalInt('ADVANCEDTAKEPOS_HIDE_TERMINAL_DATE') == 1);
		$hidecurr  = (getDolGlobalInt('ADVANCEDTAKEPOS_HIDE_CURRENCY') == 1);

		$js = '';
		// Bloc une fois du module (styles compris) des le chargement de la page, sans attendre l'affichage d'un article :
		// les vignettes ne tournent pas a l'entree quand la premiere categorie n'a pas d'article.
		$js .= $this->onceJs();

		// Bouton « Credits disponibles » du coeur (CreditList) : grise et inactif quand le client de la vente n'a aucun credit
		// utilisable (meme requete que takepos/creditnote_apply.php), sinon le montant disponible s'affiche dessus.
		// Recalcule a chaque rendu du panier (changement de client, avoir applique).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CREDIT_BUTTON_STATE') == 1) {
			global $conf;
			$langs->load('advancedtakepos@advancedtakepos');
			$nb = 0;
			$avail = 0;
			if (!empty($object->id) && !empty($object->socid) && $object->socid > 0) {
				$sql = "SELECT COUNT(*) as nb, SUM(amount_ttc) as ttc FROM ".MAIN_DB_PREFIX."societe_remise_except";
				$sql .= " WHERE entity = ".((int) $conf->entity)." AND discount_type = 0 AND fk_soc = ".((int) $object->socid);
				$sql .= " AND fk_facture IS NULL AND fk_facture_line IS NULL";
				$resql = $this->db->query($sql);
				if ($resql && ($o = $this->db->fetch_object($resql))) {
					$nb = (int) $o->nb;
					$avail = (float) $o->ttc;
				}
			}
			$amount = $nb > 0 ? price(price2num($avail, 'MT'), 0, $langs, 1, -1, 2, $conf->currency) : '';
			$title = $nb > 0 ? $langs->transnoentitiesnoconv('AdvTakeposCreditsAvail', $nb, $amount) : $langs->transnoentitiesnoconv('AdvTakeposCreditsNone');
			$js .= "(function(){var b=jQuery('.div3 button.actionbutton').filter(function(){return /CreditList\\(/.test(this.getAttribute('onclick')||'');}).get(0);if(!b){return;}";
			$js .= "var on=".($nb > 0 ? 1 : 0).";b.disabled=!on;b.style.opacity=on?'':'.4';b.style.cursor=on?'':'not-allowed';b.title='".dol_escape_js($title)."';";
			$js .= "var s=b.querySelector('.advtp-credit-amt');if(!s){s=document.createElement('div');s.className='advtp-credit-amt';s.style.cssText='font-size:12px;font-weight:700;margin-top:2px';b.appendChild(s);}";
			$js .= "s.textContent='".dol_escape_js($amount)."';s.style.display=on?'':'none';})();";
		}

		// Mode 3 : bouton Description de ligne dans la colonne Qte / Prix / Remise ligne, sous Remise ligne.
		// La fenetre (js/linedesc.js.php) est chargee au premier clic si les vignettes ne l'ont pas encore chargee.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_EDIT') == 1 && getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2) == 3) {
			$langs->load('advancedtakepos@advancedtakepos');
			$descurl = dol_buildpath('/advancedtakepos/js/linedesc.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/linedesc.js.php'));
			$desclabel = dol_escape_js(dol_escape_htmltag($langs->transnoentitiesnoconv('AdvTakeposLineDesc')));
			$js .= "if(jQuery('#advtpDescBtn').length===0&&jQuery('#reduction').length){";
			$js .= "jQuery('#reduction').after('<button type=\"button\" id=\"advtpDescBtn\" class=\"calcbutton2\">".$desclabel."</button>');";
			$js .= "jQuery('#advtpDescBtn').on('click',function(){if(window.advtpEditDesc){advtpEditDesc();}else{jQuery.getScript('".$descurl."',function(){if(window.advtpEditDesc){advtpEditDesc();}});}});}";
		}

		// Masquage Devise + date, et report de la largeur LIBEREE sur la zone client.
		// On MESURE la largeur reelle de chaque champ masque (dans le vrai navigateur) puis on l'ajoute a la zone
		// client. Mesure/masquage une seule fois (window.__advtpFreed) ; report a CHAQUE Refresh (zone client recreee).
		if ($hidecurr || $hidedate) {
			$measure = '';
			$hideops = '';
			if ($hidecurr) {
				$measure .= "var mc=jQuery('#multicurrency');if(mc.length&&mc.is(':visible')){freed+=mc.outerWidth(true)||0;}";
				$hideops .= "jQuery('#multicurrency').hide();";
			}
			if ($hidedate) {
				$measure .= "jQuery('.topnav-terminalhour span').each(function(){if(/^\\s*-\\s*\\d/.test(jQuery(this).text())){freed+=jQuery(this).outerWidth(true)||0;}});";
				$hideops .= "jQuery('.topnav-terminalhour span').each(function(){if(/^\\s*-\\s*\\d/.test(jQuery(this).text())){jQuery(this).remove();}});";
			}
			// setTimeout : attendre le layout de la barre. Mesure/masquage une seule fois (et re-mesure si 0, au cas ou
			// le layout n'etait pas pret). Report a chaque Refresh via setProperty !important (sinon tdoverflowmax100 gagne).
			$js .= "setTimeout(function(){";
			$js .= "if(typeof window.__advtpFreed==='undefined'||window.__advtpFreed===0){var freed=0;".$measure."if(freed>0){".$hideops."window.__advtpFreed=Math.round(freed);console.log('advtp freed='+window.__advtpFreed);}}";
			$js .= "if(window.__advtpFreed>0 && window.matchMedia('(min-width:1025px)').matches){var cz=jQuery('#customerandsales a').first();if(cz.length){var base=parseInt(getComputedStyle(cz[0]).maxWidth)||100;cz[0].style.setProperty('max-width',(base+window.__advtpFreed)+'px','important');}}";
			$js .= "},60);";
		}

		// Bouton client : classe advtp-cust-set quand la vente n'est pas sur le client par defaut du terminal.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CUSTOMER_BUTTON') == 1) {
			$custsoc = (is_object($object) && !empty($object->socid)) ? (int) $object->socid : 0;
			$custset = ($custsoc > 0 && $custsoc != $this->terminalDefaultSocid());
			$js .= "jQuery('#customerandsales').toggleClass('advtp-cust-set',".($custset ? 'true' : 'false').");";
		}

		// Niveau de prix du client de la vente : cree/maj le badge a chaque Refresh() (entree + changement de panier).
		if ($showlevel) {
			$socid = (is_object($object) && !empty($object->socid)) ? (int) $object->socid : $this->terminalDefaultSocid();
			$txt = dol_escape_js($this->levelText($this->priceLevelOfSocid($socid)));
			$js .= "var lb=jQuery('#advtakepos-level');";
			$js .= "if(lb.length===0){jQuery('#customerandsales').after('<span id=\"advtakepos-level\" class=\"advtakepos-level\"></span>');lb=jQuery('#advtakepos-level');}";
			$js .= "lb.text('".$txt."');";
		}

		// Entrepot : remplace le bloc texte par une icone compacte, nom en info-bulle et au clic (comme le terminal).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LIGHT_HEADER') == 1) {
			$js .= "setTimeout(function(){var iw=jQuery('#infowarehouse');if(iw.length){var wt=iw.text().replace(/\\s+/g,' ').trim().replace(/^Entrep[o\\u00f4]t ?/i,'');";
			$js .= "if(jQuery('#advtp-wh').length===0&&jQuery('#advtakepos-level').length){jQuery('#advtakepos-level').after('<span id=\"advtp-wh\" class=\"advtp-wh fa fa-warehouse\"></span>');}";
			$js .= "jQuery('#advtp-wh').attr('title',wt);}},200);";
		}

		// Popup de saisie Qte / Prix / Remise : chargee d'ICI (le hook invoice tourne des le chargement
		// et a chaque Refresh), car le bloc 'une fois' des vignettes ne court que si des produits s'affichent.
		$inputmode = getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2);
		if ($inputmode >= 2) {
			$js .= "if(!window.__advtpEditPopupLoaded){jQuery.getScript('".dol_buildpath('/advancedtakepos/js/editpopup.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/editpopup.js.php'))."');}";
		} elseif ($inputmode == 1) {
			$js .= "if(!window.__advtpEditInlineLoaded){jQuery.getScript('".dol_buildpath('/advancedtakepos/js/editinline.js.php', 1)."');}";
		}

		// Categories masquees : le coeur n'auto-charge aucun produit au demarrage (il attend un clic
		// categorie qui n'existe plus) -> ecran vide. On declenche une recherche '*' si la grille est vide.
		if (getDolGlobalInt('TAKEPOS_HIDE_CATEGORIES') == 1 && getDolGlobalInt('ADVANCEDTAKEPOS_FULLWIDTH_NO_CAT') == 1) {
			$js .= "if(!window.__advtpAutoload){window.__advtpAutoload=1;setTimeout(function(){";
			$js .= "var filled=jQuery('.div5 [id^=prodiv]').filter(function(){return /^prodiv\\d+\$/.test(this.id)&&(jQuery(this).attr('data-rowid')||'')!=='';}).length;";
			$js .= "if(filled===0&&jQuery('#search').length&&jQuery('#search').val()===''){jQuery('#search').val('*');if(typeof Search2==='function'){Search2('',null);}}";
			$js .= "},700);}";
		}

		// Nom du client dans l'info-bulle des paniers.
		if ($showcart) {
			$js .= $this->cartCustomerJs();
		}
		// Panier fractionne en attente : le coeur ne l'affiche jamais parmi les paniers.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SPLIT_TAB') == 1) {
			$js .= $this->splitTabJs(is_object($object) ? (int) $object->id : 0);
		}
		// En-tete : « Total TTC » devient le reste du (total moins reglements et avoirs imputes). Meme montant sur un
		// brouillon, le reste apres un reglement partiel, 0 sur une vente soldee.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_HEADER_REMAIN') == 1 && is_object($object) && !empty($object->id)) {
			global $conf;
			$langs->load('advancedtakepos@advancedtakepos');
			$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
			$remainv = $object->getRemainToPay();
			// Commande + acompte : l'acompte encore a regler s'encaisse avec le ticket (version A), il compte dans le reste du.
			if ($this->orderDepositEnabled()) {
				$remainv = AdvtpOrderDeposit::combinedRemain($this->db, $object);
			}
			// Vente soldee rappelee (Historique, ticket encaisse) : le reste du vaut 0, le total de la vente est plus utile.
			// On laisse alors l'en-tete natif « Total TTC » avec le montant du ticket.
			$soldee = ((int) $object->status != Facture::STATUS_DRAFT && abs((float) price2num($remainv, 'MT')) < 0.005);
		}
		if (getDolGlobalInt('ADVANCEDTAKEPOS_HEADER_REMAIN') == 1 && is_object($object) && !empty($object->id) && empty($soldee)) {
			$remain = price(price2num($remainv, 'MT'), 1, '', 1, -1, -1, $conf->currency);
			$js .= "setTimeout(function(){var lb=".json_encode($langs->transnoentitiesnoconv('TotalTTCShort'), $flags).";";
			$js .= "jQuery('td.linecolht').each(function(){var l=jQuery(this).find('span.opacitymedium').first();if(!l.length||jQuery.trim(l.text())!==lb){return;}";
			$js .= "l.text(".json_encode($langs->transnoentitiesnoconv('AdvTakeposTotalRemain'), $flags).").css('white-space','normal');";
			$js .= "jQuery(this).find('#linecolht-span-total').first().html(".json_encode($remain, $flags).");});},0);";
		}
		// Lignes d'articles sans stock gere : le coeur affiche « (stock 0) » pour toute ligne de produit.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SERVICE_BADGE') == 1 && is_object($object) && !empty($object->lines)) {
			$svcids = array();
			foreach ($object->lines as $line) {
				if ((int) $line->fk_product > 0 && !$this->isStockManaged((int) $line->fk_product)) {
					$svcids[] = (int) $line->id;
				}
			}
			if ($svcids) {
				$langs->load('advancedtakepos@advancedtakepos');
				$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
				$js .= "setTimeout(function(){var ids=".json_encode($svcids).",st=".json_encode($langs->transnoentitiesnoconv('Stock'), $flags).",lb=".json_encode($langs->transnoentitiesnoconv('AdvTakeposServiceBadge'), $flags).";";
				$js .= "ids.forEach(function(id){var tr=document.getElementById(String(id));if(!tr){return;}";
				$js .= "jQuery(tr).find('span.opacitylow').filter(function(){return (this.getAttribute('title')||'').indexOf(st)===0;}).each(function(){jQuery(this).replaceWith(jQuery('<span class=\"advtp-svcline\"></span>').text(lb));});});},0);";
			}
		}
		// Avoirs appliques sur un brouillon : ils baissent le total mais ne valident pas la vente. Un bandeau le
		// rappelle tant que la vente n'est pas passee par Reglement.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CREDIT_HELP') == 1) {
			$notice = '';
			if (is_object($object) && !empty($object->id) && (int) $object->status == Facture::STATUS_DRAFT && self::countCreditLines($object) > 0) {
				$langs->load('advancedtakepos@advancedtakepos');
				$notice = $langs->transnoentitiesnoconv(abs((float) $object->total_ttc) < 0.005 ? 'AdvTakeposCreditNoticeZero' : 'AdvTakeposCreditNotice');
			}
			$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
			$js .= "setTimeout(function(){jQuery('.advtp-creditnotice').remove();var t=".json_encode($notice, $flags).";if(!t){return;}";
			$js .= "var n=jQuery('<div class=\"advtp-creditnotice\"></div>').text(t);var tb=jQuery('#poslines table').first();if(tb.length){tb.before(n);}else{jQuery('#poslines').prepend(n);}},0);";
		}
		// Vente deja validee (reglee) : le coeur refuse en silence de modifier ses lignes (Facture::updateline ne
		// traite que les brouillons). Les boutons de ligne sont grises et un clic explique pourquoi.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LOCK_PAID_LINES') == 1) {
			$js .= $this->lockedLinesJs($object);
		}
		// Dossiers SAV : contexte de la vente pour la fenetre SAV et le controle au clic sur Payer (js/sav.js.php).
		if ($this->savEnabled()) {
			$js .= $this->savCtxJs($object);
		}
		// Commande + acompte : acompte en attente sur la vente affichee (bandeau du panier, « Encaisser » detourne vers
		// la fenetre de reglement ticket + acompte de js/orderdeposit.js.php).
		if ($this->orderDepositEnabled()) {
			$js .= $this->orderDepositCtxJs($object);
		}
		// Retrait commande : colis charges sur la vente affichee, articles retires et acomptes deduits (js/pickup.js.php).
		if ($this->pickupEnabled()) {
			$js .= $this->pickupCtxJs($object);
		}

		// Ouverture de caisse lancee depuis la caisse : terminal de la session preselectionne et seul propose.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CASHCONTROL_TERMINAL') == 1 && !empty($_SESSION['takeposterminal'])) {
			$js .= $this->cashControlTerminalJs((int) $_SESSION['takeposterminal']);
		}
		// Fenetres de la caisse : taille ajustee au contenu (controle de caisse) et fermeture par Echap.
		$popupfit = (getDolGlobalInt('ADVANCEDTAKEPOS_POPUP_FIT') == 1);
		$popupesc = (getDolGlobalInt('ADVANCEDTAKEPOS_POPUP_ESC') == 1);
		if ($popupfit || $popupesc) {
			$js .= $this->popupJs($popupfit, $popupesc);
		}
		// Statut de la caisse du jour dans l'en-tete, cliquable (ouvrir, rapport, fiche pour rouvrir).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CASH_STATUS') == 1 && !empty($_SESSION['takeposterminal'])) {
			$js .= $this->cashStatusJs((int) $_SESSION['takeposterminal']);
		}

		// Fiche produit / fiche tiers en popup (pattern quicklistobjectview, en autonome).
		$prodpopup = (getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_CARD_POPUP') == 1);
		$socpopup  = (getDolGlobalInt('ADVANCEDTAKEPOS_THIRDPARTY_CARD_POPUP') == 1);
		if ($prodpopup || $socpopup) {
			$js .= $this->cardPopupJs($object, $prodpopup, $socpopup);
		}

		// Lignes du panier : le stock natif "( picto N )" dans la colonne Qte wrappe sur 3 lignes quand la
		// colonne est etroite. Le bloc stock devient une unite insecable (inline-block nowrap) mais la cellule
		// reste cassable entre qty et le bloc : jamais 3 lignes, et pas d'elargissement de table (pas de scroll).
		$js .= "jQuery('#poslines td span.opacitylow').css({'white-space':'nowrap','display':'inline-block'});";

		// Rafraichit la vue produits quand le CLIENT change (les prix affiches dependent de son niveau) :
		// les vignettes ne sont pas rechargees par Refresh(), donc leurs prix resteraient ceux de l'ancien client.
		// #thirdpartyid vient d'etre reecrit par invoice.php ; Search2/MoreProducts le lisent a la requete.
		$cursoc = (is_object($object) && !empty($object->socid)) ? (int) $object->socid : $this->terminalDefaultSocid();
		$js .= "if(window.__advtpLastSoc===undefined){window.__advtpLastSoc=".$cursoc.";}";
		$js .= "else if(window.__advtpLastSoc!==".$cursoc."){window.__advtpLastSoc=".$cursoc.";";
		$js .= "setTimeout(function(){var sv=jQuery('#search').val();";
		$js .= "if(sv&&sv!==''){if(typeof Search2==='function'){Search2('','');}}";
		$js .= "else if(typeof currentcat!=='undefined'&&currentcat!==undefined&&typeof MoreProducts==='function'){MoreProducts(0);}";
		$js .= "},150);}";

		// Recherche videe (retour apres reglement : invoice.php appelle ClearSearch(true) ; saisie effacee) : le coeur
		// vide les vignettes sans requete ajax, donc nos badges de stock et icones fiche restaient sur des cases vides.
		// On les retire, et en option on reaffiche la categorie en cours au lieu d'une grille vide.
		$restorecat = (getDolGlobalInt('ADVANCEDTAKEPOS_RESTORE_CATEGORY') == 1);
		$js .= "if(typeof window.Search2==='function'&&!window.advtpS2){window.advtpS2=1;var advtpS2o=window.Search2;";
		$js .= "window.Search2=function(k,m){var r=advtpS2o.apply(this,arguments);";
		$js .= "if((m===null||typeof m==='undefined')&&jQuery('#search').val()===''){";
		$js .= "if(window.advtpCleanBadges){window.advtpCleanBadges();}if(window.advtpCleanPinfo){window.advtpCleanPinfo();}";
		if ($restorecat) {
			$js .= "if(typeof currentcat!=='undefined'&&currentcat!==undefined&&currentcat!=='supplements'&&typeof LoadProducts==='function'){";
			$js .= "var cp=-1;jQuery('[id^=catdiv]').each(function(){if(/^catdiv\\d+\$/.test(this.id)&&String(jQuery(this).data('rowid'))===String(currentcat)){cp=parseInt(this.id.replace('catdiv',''),10);return false;}});";
			// Sous-categorie : sa vignette a ete remplacee par la recherche, LoadProducts(n, true) relit l'id sur #prodiv<n>.
			$js .= "if(cp>=0){LoadProducts(cp);}else{jQuery('#prodiv0').data('rowid',currentcat);LoadProducts(0,true);}}";
		}
		$js .= "}return r;};}";

		// Bons a imprimer des que TakePOS reaffiche la vente, une seule fois chacun :
		// - bon de reliquat cree au reglement par bon d'achat (trigger du module, file $_SESSION['advtp_gv_print']) ;
		// - bons VENDUS par cette vente (produit bon d'achat, emis par le trigger giftvoucher a la validation,
		//   fk_facture_emission = la vente), releves a l'affichage qui suit l'encaissement (action=valid) : le trigger de
		//   ce module passe avant celui de giftvoucher, le bon n'existe pas encore quand il tourne.
		$gvids = array();
		if (!empty($_SESSION['advtp_gv_print']) && is_array($_SESSION['advtp_gv_print']) && isModEnabled('giftvoucher')) {
			$gvids = array_map('intval', $_SESSION['advtp_gv_print']);
			unset($_SESSION['advtp_gv_print']);
		}
		if ($action == 'valid' && getDolGlobalInt('ADVANCEDTAKEPOS_GIFTVOUCHER') == 1 && isModEnabled('giftvoucher') && is_object($object) && !empty($object->id)
			&& in_array((int) $object->status, array(Facture::STATUS_VALIDATED, Facture::STATUS_CLOSED)) && (int) $object->type == Facture::TYPE_STANDARD
			&& $this->columnExists(MAIN_DB_PREFIX.'giftvoucher', 'fk_facture_emission')) {
			$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."giftvoucher WHERE fk_facture_emission = ".((int) $object->id)." AND status = 1");
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$gvids[] = (int) $o->rowid;
			}
		}
		if ($gvids) {
			if (!isset($_SESSION['advtp_gv_printed']) || !is_array($_SESSION['advtp_gv_printed'])) {
				$_SESSION['advtp_gv_printed'] = array();
			}
			$gvids = array_values(array_diff(array_unique($gvids), array_keys($_SESSION['advtp_gv_printed'])));
		}
		if ($gvids) {
			$resql = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."giftvoucher WHERE rowid IN (".implode(',', $gvids).") AND status = 1");
			$printurl = dol_buildpath('/giftvoucher/giftvoucher_print.php', 1);
			while ($resql && ($o = $this->db->fetch_object($resql))) {
				$_SESSION['advtp_gv_printed'][(int) $o->rowid] = dol_now();
				// Impression directe de la caisse (module takeposdirectprint) si elle sait imprimer une page, sinon
				// boite d'impression du navigateur dans une colorbox.
				$url = $printurl."?id=".((int) $o->rowid);
				$js .= "(function(){var u='".dol_escape_js($url)."';var fb=function(){jQuery.colorbox({href:u,width:'420px',height:'90%',transition:'none',iframe:true});};";
				$js .= "if(window.TPDP&&typeof TPDP.printUrl==='function'){TPDP.printUrl(u,fb);}else{fb();}})();";
			}
		}

		// Solde restant sur le meme bon apres un reglement par bon d'achat (GiftVoucher 1.2.0, GIFTVOUCHER_PARTIAL_USE) :
		// file posee par le trigger du module ($_SESSION['advtp_gv_left']), annoncee une fois au reaffichage de la caisse,
		// avec l'impression du bon a la demande (pas de reimpression automatique).
		if (!empty($_SESSION['advtp_gv_left']) && is_array($_SESSION['advtp_gv_left']) && isModEnabled('giftvoucher')) {
			global $conf, $user;
			$langs->load('advancedtakepos@advancedtakepos');
			$jf = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
			$canprint = $user->hasRight('giftvoucher', 'read');
			$printurl = dol_buildpath('/giftvoucher/giftvoucher_print.php', 1);
			dol_include_once('/giftvoucher/class/giftvoucher.class.php');
			foreach ($_SESSION['advtp_gv_left'] as $l) {
				// Reglement bien enregistre (pas annule par un refus plus loin) et solde relu sur le bon.
				$resp = $this->db->query("SELECT rowid FROM ".MAIN_DB_PREFIX."paiement WHERE rowid = ".((int) $l['pid']));
				$gv = class_exists('GiftVoucher') ? new GiftVoucher($this->db) : null;
				if (!$resp || !$this->db->fetch_object($resp) || !$gv || $gv->fetch((int) $l['id']) <= 0 || !method_exists($gv, 'getRemaining')
					|| (float) $gv->getRemaining() <= 0.004) {
					continue;
				}
				$msg = $langs->transnoentitiesnoconv('AdvTakeposGvLeftAfter', $gv->ref, price((float) $gv->getRemaining(), 0, $langs, 1, -1, 2, $conf->currency));
				$js .= "(function(){var m=".json_encode($msg, $jf).",u=".json_encode($printurl.'?id='.((int) $l['id']), $jf).";";
				$js .= "var p=function(){var fb=function(){jQuery.colorbox({href:u,width:'420px',height:'90%',transition:'none',iframe:true});};";
				$js .= "if(window.TPDP&&typeof TPDP.printUrl==='function'){TPDP.printUrl(u,fb);}else{fb();}};";
				$js .= "if(window.advtpAlert){window.advtpAlert(m".($canprint ? ",{label:".json_encode($langs->transnoentitiesnoconv('AdvTakeposGvPrint'), $jf).",fn:p}" : "").");}else{window.alert(m);}})();";
			}
			unset($_SESSION['advtp_gv_left']);
		}

		// Retour sur un ticket repris de l'ancienne caisse (Kezia) : bouton « Creer facture avoir », voir importedCreditNoteJs().
		$js .= $this->importedCreditNoteJs($action, $object);
		// Retour / echange (ADVANCEDTAKEPOS_RETURNS) : bouton sur un ticket regle affiche, voir returnsButtonJs().
		$js .= $this->returnsButtonJs($action, $object);
		// Vente d'echange en attente (avoir a deduire) : bandeau et reglement de l'echange avant la fenetre Reglement.
		$js .= $this->exchangePendingJs($object);

		// Ticket vide apres l'encaissement (ADVANCEDTAKEPOS_AFTER_PAY_EMPTY), voir afterPayJs().
		if (getDolGlobalInt('ADVANCEDTAKEPOS_AFTER_PAY_EMPTY') == 1) {
			$js .= $this->afterPayJs($action, $object);
		}

		// Fonction JS de suppression du panier courant (appelee par le bouton ajoute via le hook ActionButtons).
		// Definie ici car invoice.php tourne des le chargement (le bouton peut etre clique avant l'affichage produits).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_DELETE_SALE') == 1) {
			$langs->load('advancedtakepos@advancedtakepos');
			$confirm = dol_escape_js($langs->transnoentitiesnoconv('ConfirmDeletionOfThisPOSSale'));
			$url = dol_escape_js(dol_buildpath('/advancedtakepos/ajax/deletesale.php', 1));
			$tok = newToken();
			// Vraie suppression du brouillon (l'onglet disparait), puis bascule sur le panier principal.
			$js .= "window.advtpDeleteSale=function(){if(typeof place==='undefined')return;";
			$js .= "var advtpDoDel=function(){jQuery.getJSON('".$url."?token=".$tok."&place='+encodeURIComponent(place),function(d){";
			$js .= "if(d&&d.ok){place='0';invoiceid=0;if(typeof ClearSearch==='function'){ClearSearch(false);}jQuery('#idcustomer').val('');if(typeof Refresh==='function'){Refresh();}}";
			$js .= "else{var m=(d&&d.error)?d.error:'Erreur suppression du panier';if(window.advtpAlert){window.advtpAlert(m);}else{window.alert(m);}}});};";
			// Confirmation via la modale stylee si dispo (pattern vendeur), sinon confirm() natif.
			$js .= "if(window.advtpConfirm){window.advtpConfirm('".$confirm."',advtpDoDel);}else if(confirm('".$confirm."')){advtpDoDel();}};";
		}

		// Confirmations natives du coeur remplacees par la modale du module (advtpConfirm, js/editpopup.js.php) : un
		// confirm() natif fait sortir l'application installee du plein ecran sur les caisses Android (ELO : barres Chrome
		// et Android visibles le temps du dialogue). « Supprimer la vente » (DeleteSale) et « Nouveau » (New) refont le
		// meme appel que le coeur (takepos/index.php 24.0.3) apres la modale ; sans modale chargee, la fonction d'origine.
		if (!empty($parameters['context']) && strpos($parameters['context'], 'takeposinvoice') !== false) {
			$langs->load('cashdesk');
			$cdel = dol_escape_js($langs->transnoentitiesnoconv('ConfirmDeletionOfThisPOSSale'));
			$cdis = dol_escape_js($langs->transnoentitiesnoconv('ConfirmDiscardOfThisPOSSale'));
			$ctok = newToken();
			$js .= "if(!window.__advtpNativeConfirms){window.__advtpNativeConfirms=1;";
			$js .= "if(typeof window.DeleteSale==='function'){var advtpODel=window.DeleteSale;window.DeleteSale=function(){";
			$js .= "if(typeof place==='undefined')return;if(typeof window.advtpConfirm!=='function'){return advtpODel.apply(this,arguments);}";
			$js .= "window.advtpConfirm('".$cdel."',function(){jQuery('#poslines').load('invoice.php?action=discardsale&token=".$ctok."&place='+place,function(){";
			$js .= "place='0';invoiceid=0;if(typeof ClearSearch==='function'){ClearSearch(false);}jQuery('#idcustomer').val('');if(typeof Refresh==='function'){Refresh();}});});};}";
			$js .= "if(typeof window.New==='function'){var advtpONew=window.New;window.New=function(){";
			$js .= "var iid=jQuery('#invoiceid').val();if(!iid||typeof window.advtpConfirm!=='function'){return advtpONew.apply(this,arguments);}invoiceid=iid;";
			$js .= "jQuery.getJSON('".dol_escape_js(DOL_URL_ROOT)."/takepos/ajax/ajax.php?action=getInvoice&token=".$ctok."&id='+encodeURIComponent(iid),function(data){";
			$js .= "var go=function(){jQuery('#poslines').load('invoice.php?action=delete&token=".$ctok."&place='+place);if(typeof ClearSearch==='function'){ClearSearch(false);}jQuery('#idcustomer').val('');};";
			$js .= "if(data&&parseInt(data['paye'],10)===1){go();}else{window.advtpConfirm(parseInt(place,10)>0?'".$cdel."':'".$cdis."',go);}});};}";
			$js .= "}";
		}

		// La remise deduite du prix de reference est mise en gras, pour la distinguer d'une remise
		// accordee a la main. On repere la colonne par son libelle dans l'en-tete, comme le fait la
		// popup de saisie, puis on stylise la cellule de MEME INDEX sur les lignes marquees.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_PUBLIC_PRICE_COL') == 1) {
			$lblred = dol_escape_js($langs->transnoentitiesnoconv('ReductionShort'));
			$js .= "window.advtpBoldAuto=function(){";
			$js .= "var hs=jQuery('#poslines table tr:first td'),idx=-1;";
			$js .= "hs.each(function(i){if(idx<0&&jQuery(this).text().indexOf('".$lblred."')>=0){idx=i;}});";
			$js .= "if(idx<0)return;";
			$js .= "jQuery('#poslines tr.posinvoiceline').each(function(){";
			$js .= "var f=jQuery(this).find('td.advtpppc').attr('data-advtp-auto');";
			$js .= "var c=this.cells[idx];if(!c)return;";
			$js .= "c.style.fontWeight=(f==='1')?'bold':'';var pr=jQuery(this).find('td.advtpppc').attr('data-advtp-promo');if(pr){c.title=pr;}});};";
			$js .= "window.advtpBoldAuto();";
		}

		// Colonne native du prix unitaire en TTC (option) : l en-tete PriceUHT est repere par son
		// libelle (meme technique que la colonne Reduction) et chaque cellule prend le PU TTC
		// embarque par completeTakePosInvoiceLine. Rejoue a chaque rechargement du panier.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_UNIT_PRICE_TTC') == 1) {
			$js .= "window.advtpPuTtc=function(){var lbl=".json_encode($langs->trans('PriceUHT')).";var nl=".json_encode($langs->trans('PriceUTTC')).";";
			$js .= "var idx=-1;jQuery('#poslines tr.liste_titre td').each(function(i){var t=jQuery(this).text().trim();if(t===lbl||t===nl){idx=i;jQuery(this).html('<span class=\"opacitymedium small\">'+nl+'</span>');return false;}});";
			$js .= "if(idx<0){return;}jQuery('#poslines tr.posinvoiceline').each(function(){var td=jQuery(this).find('td.advtpppc');var v=td.attr('data-advtp-netttc')||td.attr('data-advtp-puttc');var c=this.cells[idx];if(c&&v){c.textContent=v;}});};";
			$js .= "window.advtpPuTtc();";
		}

		// Entete de la colonne du prix de reference : le libelle du niveau s il est nomme, sinon "PPC".
		$head = '';
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_PUBLIC_PRICE_COL') == 1) {
			$lab = getDolGlobalString('PRODUIT_MULTIPRICES_LABEL'.$this->publicPriceLevel());
			if ($lab === '') {
				$lab = $langs->trans('AdvTakeposPublicPriceShort');
			}
			$head = '<td class="linecolqty right advtpppc"><span class="opacitymedium small">'.dol_escape_htmltag($lab).'</span></td>';
		}

		// invoice.php est charge via jQuery.load() qui execute les <script> inline.
		$this->resprints = $head."<script>if(window.jQuery){".$js."}</script>";
		return 0;
	}

	/**
	 * Ticket vide apres l'encaissement (ADVANCEDTAKEPOS_AFTER_PAY_EMPTY).
	 *
	 * TakePOS laisse la vente reglee a l'ecran jusqu'au prochain article (« Nouveau » la retire), ce qui ressemble a une
	 * vente en cours. Deux temps, dans le crochet d'en-tete du panier :
	 * 1) affichage qui suit l'encaissement (action=valid) d'une vente soldee : on garde ses boutons de ticket (ceux du
	 *    coeur, tels qu'il les a choisis : mode d'impression, ticket cadeau, envoi) puis on recharge le panier vide, comme
	 *    Refresh() du coeur, avec advtplast=<id> ;
	 * 2) panier vide recharge : rappel de la vente (montant, reglements, monnaie rendue, boutons gardes), qui disparait au
	 *    premier article puisque le panier est alors recharge. placeid reprend l'id de la vente reglee, comme l'ecran natif
	 *    apres encaissement : les boutons de la grille (Imprimer ticket, Envoyer, Changer le paiement) visent cette vente.
	 *    invoiceid est remis a zero : un Refresh() ne fait plus revenir la vente reglee.
	 * Factures d'acompte exclues (parcours Commande + acompte).
	 *
	 * @param  string       $action Action d'invoice.php
	 * @param  Facture|null $object Vente affichee par invoice.php
	 * @return string               JS (vide si rien a faire)
	 */
	private function afterPayJs($action, $object)
	{
		global $langs, $conf;

		if ($action == 'valid') {
			if (!is_object($object) || empty($object->id) || (int) $object->type == Facture::TYPE_DEPOSIT
				|| (int) $object->type == Facture::TYPE_CREDIT_NOTE
				|| (int) $object->status != Facture::STATUS_CLOSED || empty($object->paye)) {
				return '';
			}
			// Vente avec acompte ou commande liee (option Commande + acompte) : la vente reglee reste affichee, car ses
			// documents (TC / AC / CO, recu d'acompte, commande, envoi, Tout imprimer) ne sont poses que sur elle.
			if (getDolGlobalInt('ADVANCEDTAKEPOS_ORDER_DEPOSIT') == 1) {
				dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');
				if (class_exists('AdvtpOrderDeposit') && method_exists('AdvtpOrderDeposit', 'docsFor') && AdvtpOrderDeposit::enabled()
					&& AdvtpOrderDeposit::docsFor($this->db, $object) !== null) {
					return '';
				}
			}
			$id = (int) $object->id;
			// setTimeout : apres les scripts d'invoice.php et le rappel de pay.php (fermeture de la fenetre Reglement).
			$js = "setTimeout(function(){if(typeof place==='undefined'){return;}var bt=[];";
			$js .= "jQuery('#poslines').find('button,a.button').each(function(){var o=String(jQuery(this).attr('onclick')||''),h=String(jQuery(this).attr('href')||'');";
			$js .= "if(/^\\s*(PrintByBrowser|PrintBox|PrintByESCPOS|PrintByESCPOSOld|PrintHTMLToSlashPrint|SendTicket)\\(/.test(o)||(this.tagName==='A'&&h.indexOf('document.php')>=0)){";
			$js .= "var c=jQuery(this).clone();c.removeAttr('id');bt.push(c.prop('outerHTML'));}});";
			// invoiceid (variable de index.php) garde l'id de la vente reglee apres l'encaissement : chaque Refresh() (touche C,
			// choix du client, fenetres du module...) la reaffichait. On la remet a zero, comme ClickProduct() du coeur.
			$js .= "window.advtpLastSale={id:".$id.",btns:bt};invoiceid=0;";
			$js .= "jQuery('#poslines').load('invoice.php?place='+encodeURIComponent(place)+'&advtplast=".$id."');},0);";
			return $js;
		}

		$last = GETPOSTINT('advtplast');
		if ($last <= 0 || $action != '' || (is_object($object) && !empty($object->id))) {
			return '';
		}
		$term = isset($_SESSION['takeposterminal']) ? (string) $_SESSION['takeposterminal'] : '';
		$inv = new Facture($this->db);
		if ($inv->fetch($last) <= 0 || $inv->module_source !== 'takepos' || (string) $inv->pos_source !== $term
			|| (int) $inv->type == Facture::TYPE_DEPOSIT || (int) $inv->status != Facture::STATUS_CLOSED || empty($inv->paye)) {
			return '';
		}
		// date_validation est une DATE (llx_facture.date_valid, minuit) : apres midi, toute vente du jour paraissait vieille de
		// plus de 12 h et l'encadre n'etait jamais affiche. Heure reelle : derniere modification (tms, mise a jour par le
		// reglement), sinon creation.
		$when = max((int) $inv->date_creation, (int) $inv->date_modification);
		if ($when > 0 && dol_now() - $when > 12 * 3600) {
			return '';
		}

		$langs->loadLangs(array('bills', 'advancedtakepos@advancedtakepos'));
		$haschange = $this->columnExists(MAIN_DB_PREFIX.'paiement', 'pos_change');
		$sql = "SELECT cp.code, cp.libelle as label, pf.amount".($haschange ? ", p.pos_change" : "");
		$sql .= " FROM ".MAIN_DB_PREFIX."paiement_facture as pf";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_paiement as cp ON cp.id = p.fk_paiement";
		$sql .= " WHERE pf.fk_facture = ".((int) $inv->id)." ORDER BY p.rowid";
		$pays = array();
		$change = 0;
		$resql = $this->db->query($sql);
		while ($resql && ($o = $this->db->fetch_object($resql))) {
			$k = 'PaymentTypeShort'.$o->code;
			$lab = ($langs->transnoentitiesnoconv($k) != $k) ? $langs->transnoentitiesnoconv($k) : (string) $o->label;
			$pays[] = dol_escape_htmltag($lab).' '.price((float) $o->amount, 0, $langs, 1, -1, 2, $conf->currency);
			if ($haschange) {
				$change += (float) $o->pos_change;
			}
		}

		dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
		$b = advtpBrand();
		// Compact : la zone ticket de l'ELO (1442x901) n'a que ~165 px sous la ligne « Empty » ; l'ancien encadre (~185 px,
		// boutons sous le montant) passait sous la barre des categories. Montant et reglements sur une ligne, boutons a droite.
		$css = '#advtpLastSale{display:flex;flex-wrap:wrap;align-items:center;gap:8px 14px;margin:8px 10px;padding:8px 12px;'
			.'border:1px solid '.$b['border'].';border-left:5px solid '.$b['accent'].';'
			.'border-radius:10px;background:#fff;color:#1d2433;font-size:15px;line-height:1.3}'
			.'#advtpLastSale .i{flex:1 1 220px;min-width:0}'
			.'#advtpLastSale .h{display:flex;align-items:baseline;flex-wrap:wrap;gap:2px 10px;color:'.$b['primary'].';font-size:15px;font-weight:600}'
			.'#advtpLastSale .h .fa{color:'.$b['accentdark'].'}'
			.'#advtpLastSale .ref{color:#5a6478;font-size:12px;font-weight:400}'
			.'#advtpLastSale .l2{display:flex;align-items:baseline;flex-wrap:wrap;gap:2px 12px;margin-top:2px}'
			.'#advtpLastSale .amt{font-size:22px;font-weight:700}'
			.'#advtpLastSale .pay{color:#3d4657;font-size:13px}'
			.'#advtpLastSale .chg{display:inline-block;margin-top:4px;padding:2px 10px;border-radius:8px;background:'.$b['soft'].';color:'.$b['primary'].';font-size:18px;font-weight:700}'
			.'#advtpLastSale .btns{display:flex;flex-wrap:wrap;justify-content:flex-end;gap:6px}'
			.'#advtpLastSale .btns:empty{display:none}'
			.'#advtpLastSale .btns button,#advtpLastSale .btns a.button{min-height:40px;margin:0;padding:6px 14px;border:1px solid '.$b['primary'].';'
			.'border-radius:8px;background:#fff;color:'.$b['primary'].';font-size:14px;font-weight:600;box-shadow:none;cursor:pointer}'
			.'#advtpLastSale .btns button:focus-visible,#advtpLastSale .btns a.button:focus-visible{outline:3px solid '.$b['ring'].';outline-offset:1px}';
		$html = '<div id="advtpLastSale" role="status"><style>'.$css.'</style><div class="i">'
			.'<div class="h"><span><span class="fa fa-check-circle"></span> '.dol_escape_htmltag($langs->transnoentitiesnoconv('AdvTakeposLastSalePaid')).'</span>'
			.'<span class="ref">'.dol_escape_htmltag($inv->ref).'</span></div>'
			.'<div class="l2"><span class="amt">'.price((float) $inv->total_ttc, 0, $langs, 1, -1, 2, $conf->currency).'</span>'
			.($pays ? '<span class="pay">'.implode(', ', $pays).'</span>' : '').'</div>'
			.($change > 0.004 ? '<div class="chg">'.dol_escape_htmltag($langs->transnoentitiesnoconv('AdvTakeposLastSaleChange')).' '.price($change, 0, $langs, 1, -1, 2, $conf->currency).'</div>' : '')
			.'</div><div class="btns"></div></div>';

		$id = (int) $inv->id;
		$js = "setTimeout(function(){placeid=".$id.";invoiceid=0;if(jQuery('#advtpLastSale').length){return;}";
		$js .= "var w=jQuery(".json_encode($html).");var L=window.advtpLastSale;";
		$js .= "if(L&&L.id===".$id."&&L.btns){w.find('.btns').html(L.btns.join(''));}";
		$js .= "var t=jQuery('#poslines #tablelines');if(!t.length){t=jQuery('#poslines table').first();}";
		$js .= "var p=t.closest('.div-table-responsive-no-min');if(p.length){p.after(w);}else if(t.length){t.after(w);}else{jQuery('#poslines').append(w);}";
		// Ecran plus petit : si la zone ticket defile, on la fait defiler jusqu'au bas de l'encadre (jamais la page).
		$js .= "var e=w[0],c=e.parentNode;while(c&&c.nodeType===1&&c!==document.body){var oy=window.getComputedStyle(c).overflowY;";
		$js .= "if((oy==='auto'||oy==='scroll')&&c.scrollHeight>c.clientHeight){var d=e.getBoundingClientRect().bottom-c.getBoundingClientRect().bottom;if(d>0){c.scrollTop+=d+4;}break;}c=c.parentNode;}},0);";
		return $js;
	}

	/**
	 * Ticket repris de l'ancienne caisse (import Kezia : statut Validee + paye = 1, jamais « Payee ») : le coeur ne montre
	 * « Creer facture avoir » que sur une vente au statut Payee (takepos/invoice.php), le retour etait donc impossible en
	 * caisse. On ajoute le meme bouton (meme fenetre ModalCreditNote, meme action creditnote du coeur : avoir brouillon qui
	 * reprend les lignes, a reduire aux articles rendus, puis Reglement pour rembourser et valider avec le retour en stock).
	 *
	 * @param  string        $action Action d'invoice.php
	 * @param  Facture|mixed $object Vente affichee
	 * @return string                JS
	 */
	private function importedCreditNoteJs($action, $object)
	{
		global $langs, $user;

		if (!in_array($action, array('history', 'valid', 'addline')) || !is_object($object) || empty($object->id)
			|| (int) $object->type != Facture::TYPE_STANDARD || (int) $object->status != Facture::STATUS_VALIDATED || empty($object->paye)
			|| getDolGlobalString('TAKEPOS_NO_CREDITNOTE') || !$user->hasRight('takepos', 'run')) {
			return '';
		}
		$langs->load('bills');
		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
		$js = "setTimeout(function(){var P=jQuery('#poslines');if(!P.length||P.find('button').filter(function(){return /ModalCreditNote/.test(this.getAttribute('onclick')||'');}).length){return;}";
		$js .= "var b=jQuery('<button type=\"button\" class=\"advtp-kzcredit\"></button>').text(".json_encode($langs->transnoentitiesnoconv('CreateCreditNote'), $flags).");";
		$js .= "b.on('click',function(){if(typeof ModalBox==='function'){ModalBox('ModalCreditNote');}});";
		$js .= "var c=P.find('#buttonclone');if(c.length){c.before(b);b.after(' ');}else{var t=P.find('#tablelines');if(t.length){t.before(jQuery('<div style=\"margin:6px 0;\"></div>').append(b));}else{P.prepend(b);}}},0);";
		return $js;
	}

	/**
	 * Bouton « Retour / echange » sur un ticket regle affiche (Historique, encaissement) : ouvre la fenetre de
	 * js/returns.js.php (avoir des seules lignes rendues, ou remplacement a prix egal). Charge a la demande.
	 *
	 * @param  string        $action Action d'invoice.php
	 * @param  Facture|mixed $object Vente affichee
	 * @return string                JS
	 */
	private function returnsButtonJs($action, $object)
	{
		global $langs;

		if (getDolGlobalInt('ADVANCEDTAKEPOS_RETURNS') != 1 || !in_array($action, array('history', 'valid', 'addline')) || !is_object($object)
			|| empty($object->id) || (int) $object->type != Facture::TYPE_STANDARD || empty($object->paye)
			|| !in_array((int) $object->status, array(Facture::STATUS_VALIDATED, Facture::STATUS_CLOSED))) {
			return '';
		}
		$langs->load('advancedtakepos@advancedtakepos');
		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
		$url = dol_buildpath('/advancedtakepos/js/returns.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/returns.js.php'));
		$js = "window.advtpReturnsOpen=function(id){if(window.advtpReturns){window.advtpReturns(id);return;}jQuery.getScript(".json_encode($url, $flags).").done(function(){if(window.advtpReturns){window.advtpReturns(id);}});};";
		$js .= "setTimeout(function(){var P=jQuery('#poslines');if(!P.length||P.find('.advtp-rtbtn').length){return;}";
		$js .= "var b=jQuery('<button type=\"button\" class=\"advtp-rtbtn\" style=\"font-weight:600\"></button>').text(".json_encode($langs->transnoentitiesnoconv('AdvTakeposRtTitle'), $flags).");";
		$js .= "b.on('click',function(){window.advtpReturnsOpen(".((int) $object->id).");});";
		$js .= "var c=P.find('#buttonclone');if(c.length){c.before(b);b.after(' ');}else{var t=P.find('#tablelines');if(t.length){t.before(jQuery('<div style=\"margin:6px 0;\"></div>').append(b));}else{P.prepend(b);}}},0);";
		return $js;
	}

	/**
	 * Vente d'echange en attente (ADVANCEDTAKEPOS_RETURNS) : bandeau « avoir de X EUR deduit a l'encaissement » et, avant
	 * la fenetre Reglement du coeur (CloseBill), reglement de l'echange (ajax/returns.php?rt=settle) : avoir valide,
	 * difference rendue en especes si les articles donnes coutent moins, reste deduit de la vente en remise.
	 *
	 * @param  Facture|mixed $object Vente affichee
	 * @return string                JS
	 */
	private function exchangePendingJs($object)
	{
		global $langs, $conf;

		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
		$pend = null;
		if (getDolGlobalInt('ADVANCEDTAKEPOS_RETURNS') == 1 && is_object($object) && !empty($object->id) && (int) $object->type == Facture::TYPE_STANDARD
			&& (int) $object->status == Facture::STATUS_DRAFT) {
			dol_include_once('/advancedtakepos/lib/advancedtakepos_returns.lib.php');
			$pend = AdvtpReturns::pendingExchange($this->db, (int) $object->id);
		}
		if (!$pend) {
			return (getDolGlobalInt('ADVANCEDTAKEPOS_RETURNS') == 1) ? "window.advtpExch=null;" : '';
		}
		$langs->load('advancedtakepos@advancedtakepos');
		$amt = price($pend[1], 0, $langs, 1, -1, 2, $conf->currency);
		$js = "window.advtpExch={sid:".((int) $object->id).",url:".json_encode(dol_buildpath('/advancedtakepos/ajax/returns.php', 1), $flags).",tok:".json_encode(newToken(), $flags)
			.",err:".json_encode($langs->transnoentitiesnoconv('AdvTakeposRtErrExchange'), $flags)."};";
		$js .= "setTimeout(function(){var P=jQuery('#poslines');if(!P.length||P.find('.advtp-exchbanner').length){return;}";
		$js .= "jQuery('<div class=\"advtp-exchbanner\" style=\"margin:6px 8px;padding:8px 12px;border-radius:8px;background:#fff4e0;border:1px solid #e0a030;font-weight:600\"></div>')";
		$js .= ".text(".json_encode($langs->transnoentitiesnoconv('AdvTakeposRtExchangeBanner', $amt), $flags).").prependTo(P);},0);";
		// Une seule enveloppe de CloseBill : elle regle l'echange de la vente affichee, puis ouvre la fenetre Reglement du coeur.
		$js .= "if(typeof window.CloseBill==='function'&&!window.advtpExchWrap){window.advtpExchWrap=1;var advtpCB=window.CloseBill;";
		$js .= "window.CloseBill=function(){var a=arguments,self=this,X=window.advtpExch,cur=parseInt(jQuery('#invoiceid').val()||0,10);";
		$js .= "if(!X||!X.sid||X.sid!==cur){return advtpCB.apply(self,a);}";
		$js .= "var t=(jQuery('#poslines').html()||'').match(/token=([a-f0-9]{32,})/);";
		$js .= "jQuery.ajax({url:X.url+'?rt=settle',type:'POST',dataType:'json',data:{token:t?t[1]:X.tok,sid:X.sid}}).done(function(R){";
		$js .= "if(!R||!R.ok){var m=(R&&R.error)?R.error:X.err;if(window.advtpAlert){window.advtpAlert(m);}else{alert(m);}return;}";
		$js .= "window.advtpExch=null;var go=function(){jQuery('#poslines').load('invoice.php?place='+encodeURIComponent(place)+'&invoiceid='+X.sid,function(){advtpCB.apply(self,a);});};";
		$js .= "if(R.msg){if(window.advtpAlert){window.advtpAlert(R.msg,{label:'OK',fn:go});}else{alert(R.msg);go();}}else{go();}";
		$js .= "}).fail(function(){if(window.advtpAlert){window.advtpAlert(X.err);}else{alert(X.err);}});};}";
		return $js;
	}

	/**
	 * Hook addHtmlHeader (takepos/index.php, dans le <head>) : la grille d'actions reste invisible jusqu'a ce que
	 * js/posui.js.php l'ait rangee (Encaisser en bas sur deux cases, Suivant, disposition des boutons), pour qu'elle ne
	 * saute pas au chargement. Filet : visible au bout de 3 s quoi qu'il arrive.
	 *
	 * @param  array<string,mixed> $parameters  Parametres
	 * @param  CommonObject|null   $object      Objet
	 * @param  string              $action      Action
	 * @param  HookManager         $hookmanager Gestionnaire
	 * @return int                              0
	 */
	public function addHtmlHeader($parameters, &$object, &$action, $hookmanager)
	{
		if (empty($parameters['context']) || strpos($parameters['context'], 'takeposfrontend') === false) {
			return 0;
		}
		$script = isset($_SERVER['PHP_SELF']) ? $_SERVER['PHP_SELF'] : '';
		if (!preg_match('#/takepos/(index\.php)?$#', $script)) {
			return 0;
		}
		if (!$this->posUiLoaded()) {
			return 0;
		}
		$this->resprints = '<style id="advtp-gridhold">.div3:not([data-advtp-ready]) button.actionbutton{visibility:hidden}</style>'
			."<script>setTimeout(function(){var h=document.querySelector('.div3');if(h&&!h.getAttribute('data-advtp-ready')){h.setAttribute('data-advtp-ready','0');}},3000);</script>";
		// Ouverture de caisse : le coeur ouvre d'abord l'etape « Demarrer » (module, terminal, annee, mois, jour) alors que la
		// caisse et le jour sont connus. ControlCashOpening() part directement sur l'etape suivante (action=start, memes valeurs
		// que le formulaire du coeur) ; la fenetre reste masquee jusqu'a ce que js/cashclose.js.php l'ait dessinee (4 s au plus).
		// Ce gestionnaire ready est enregistre dans le <head>, donc avant celui du coeur qui appelle ControlCashOpening().
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CLOSING_AID') == 1 && getDolGlobalString('TAKEPOS_CONTROL_CASH_OPENING') && !empty($_SESSION['takeposterminal'])) {
			global $langs;
			$now = dol_now();
			$url = DOL_URL_ROOT.'/compta/cashcontrol/cashcontrol_card.php?'.http_build_query(array(
				'action' => 'start', 'posmodule' => 'takepos', 'posnumber' => (int) $_SESSION['takeposterminal'],
				'closeyear' => (int) dol_print_date($now, '%Y', 'tzuserrel'), 'closemonth' => (int) dol_print_date($now, '%m', 'tzuserrel'),
				'closeday' => (int) dol_print_date($now, '%d', 'tzuserrel'), 'contextpage' => 'takepos', 'token' => newToken()));
			$this->resprints .= '<style id="advtp-ccwait">#colorbox.advtp-cc-wait iframe{visibility:hidden}</style>'
				.'<script>jQuery(function(){if(typeof window.ControlCashOpening!=="function"){return;}'
				.'window.ControlCashOpening=function(){var c=jQuery("#colorbox").addClass("advtp-cc-wait");setTimeout(function(){c.removeClass("advtp-cc-wait");},4000);'
				.'jQuery.colorbox({href:'.json_encode($url).',width:"90%",height:"90%",transition:"none",iframe:"true",title:'.json_encode($langs->transnoentitiesnoconv('NewCashFence'))
				.',onClosed:function(){c.removeClass("advtp-cc-wait");}});};});</script>';
		}
		// Choix du terminal (fenetre ModalTerminal du coeur) : meme facture que les fenetres du module, une tuile par caisse
		// avec son etat du jour (ouverte depuis, cloturee, a ouvrir) et la caisse en cours cochee. Le gestionnaire ready
		// passe avant celui du coeur, qui ouvre cette fenetre au chargement quand aucune caisse n'est choisie.
		if ((getDolGlobalInt('ADVANCEDTAKEPOS_CLOSING_AID') == 1 || getDolGlobalInt('ADVANCEDTAKEPOS_CASH_MOVES') == 1) && getDolGlobalInt('TAKEPOS_NUM_TERMINALS') > 1) {
			global $langs;
			$langs->load('advancedtakepos@advancedtakepos');
			dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
			$b = advtpBrand();
			$sea = $b['primary'];
			$soft = $b['set'] ? $b['soft'] : '#e8f3f7';
			$css = '#ModalTerminal.modal{background:rgba(16,24,40,.55)}'
				.'#ModalTerminal .modal-content{width:min(640px,94vw);min-width:0;margin:9vh auto 0;padding:0;border:0;border-radius:14px;background:#fff;'
				.'box-shadow:0 18px 48px rgba(16,24,40,.28);overflow:hidden;color:#1d2433}'
				.'#ModalTerminal .modal-header{background:#fff;color:#1d2433;padding:20px 24px 4px;position:relative}'
				.'#ModalTerminal .modal-header h3{margin:0;padding-right:48px;font-size:21px;font-weight:600;line-height:1.3;color:#1d2433}'
				.'#ModalTerminal .advtp-tsub{margin:5px 0 0;font-size:14px;color:#5a6478;font-weight:400;max-width:60ch}'
				.'#ModalTerminal .close{position:absolute;top:12px;right:14px;float:none;width:44px;height:44px;border-radius:50%;display:flex;'
				.'align-items:center;justify-content:center;font-size:28px;font-weight:400;line-height:1;color:#5a6478}'
				.'#ModalTerminal .close:hover,#ModalTerminal .close:focus{background:#f3f5f8;color:#1d2433}'
				.'#ModalTerminal .modal-body{padding:16px 24px 24px;display:grid;grid-template-columns:repeat(auto-fill,minmax(180px,1fr));gap:10px}'
				.'#ModalTerminal .modal-body button.block{display:flex;flex-direction:column;align-items:flex-start;justify-content:center;gap:5px;width:auto;'
				.'min-height:72px;margin:0;padding:10px 16px;border:1px solid #c5ccd7;border-radius:10px;background:#fff;color:#1d2433;font-size:18px;'
				.'font-weight:600;text-align:left;box-shadow:none;cursor:pointer}'
				.'#ModalTerminal .modal-body button.block:hover{border-color:'.$sea.'}'
				.'#ModalTerminal .modal-body button.block:focus-visible{outline:3px solid '.$b['ring'].';outline-offset:1px}'
				.'#ModalTerminal button.block .st{font-size:13px;font-weight:400;color:#5a6478;display:inline-flex;align-items:center;gap:7px}'
				.'#ModalTerminal button.block .st:empty{display:none}'
				.'#ModalTerminal button.block .st::before{content:"";width:9px;height:9px;border-radius:50%;background:#c5ccd7;flex:none}'
				.'#ModalTerminal button.block.st-open .st::before{background:#1f7a4a}#ModalTerminal button.block.st-closed .st::before{background:#5a6478}'
				.'#ModalTerminal button.block.on{border:2px solid '.$sea.';background:'.$soft.';padding:9px 15px}'
				.'#ModalTerminal button.block.on .nm::before{content:"\2713";color:'.$b['accentdark'].';margin-right:8px;font-size:15px}'
				.'@media (max-width:480px){#ModalTerminal .modal-content{margin-top:4vh}#ModalTerminal .modal-body{grid-template-columns:1fr}}';
			$t = array('title' => $langs->transnoentitiesnoconv('AdvTakeposTermSelTitle'), 'hint' => $langs->transnoentitiesnoconv('AdvTakeposTermSelHint'),
				'current' => $langs->transnoentitiesnoconv('AdvTakeposCCTermCurrent'), 'open' => $langs->transnoentitiesnoconv('AdvTakeposCCTermOpen', '__X__'),
				'closed' => $langs->transnoentitiesnoconv('AdvTakeposCCTermClosed'), 'todo' => $langs->transnoentitiesnoconv('AdvTakeposCCTermTodo'));
			$js = 'jQuery(function(){var m=document.getElementById("ModalTerminal");if(!m){return;}'
				.'var CUR='.((int) (empty($_SESSION['takeposterminal']) ? 0 : $_SESSION['takeposterminal'])).',URL='.json_encode(dol_buildpath('/advancedtakepos/ajax/cashclose.php', 1))
				.',T='.json_encode($t, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT).';'
				.'var h=m.querySelector(".modal-header h3");if(h){h.textContent=T.title;var s=document.createElement("p");s.className="advtp-tsub";s.textContent=T.hint;h.parentNode.insertBefore(s,h.nextSibling);}'
				.'[].forEach.call(m.querySelectorAll(".modal-body button.block"),function(b){var x=/setterminal=(\d+)/.exec(b.getAttribute("onclick")||"");'
				.'var nm=b.textContent.trim();b.textContent="";b.setAttribute("data-term",x?x[1]:"");var a=document.createElement("span");a.className="nm";a.textContent=nm;'
				.'var st=document.createElement("span");st.className="st";b.appendChild(a);b.appendChild(st);'
				.'if(x&&+x[1]===CUR){b.classList.add("on");b.setAttribute("aria-current","true");b.title=T.current;}});'
				.'function paint(P){if(!P||!P.terminals){return;}P.terminals.forEach(function(t){var b=m.querySelector("button.block[data-term=\""+(+t.n)+"\"]");if(!b){return;}'
				.'b.classList.remove("st-open","st-closed","st-todo");b.classList.add("st-"+t.state);'
				.'b.querySelector(".st").textContent=t.state==="open"?T.open.replace("__X__",t.at||""):(t.state==="closed"?T.closed:T.todo);});}'
				.'function load(){jQuery.getJSON(URL,{cc:"openprefill",term:CUR}).done(paint);}'
				.'var core=window.ModalBox;if(typeof core==="function"){window.ModalBox=function(id){if(id==="ModalTerminal"){load();}return core.apply(this,arguments);};}'
				.'});';
			$this->resprints .= '<style id="advtp-termsel">'.$css.'</style><script>'.$js.'</script>';
		}
		return 0;
	}

	/**
	 * Changement du mode de paiement d'un ticket propose ? Actif par defaut (ADVANCEDTAKEPOS_PAYMODE_FIX), pour les
	 * caissiers qui peuvent encaisser (droit de creer des factures, comme takepos/invoice.php).
	 *
	 * @return bool
	 */
	private function payModeFixEnabled()
	{
		global $user;
		return getDolGlobalInt('ADVANCEDTAKEPOS_PAYMODE_FIX', 1) == 1 && is_object($user) && $user->hasRight('facture', 'creer');
	}

	/**
	 * Le script de l'ecran principal (js/posui.js.php) est-il charge ? Meme condition qu'onceJs().
	 *
	 * @return bool
	 */
	private function posUiLoaded()
	{
		return getDolGlobalInt('ADVANCEDTAKEPOS_CLOSING_AID') == 1 || getDolGlobalInt('ADVANCEDTAKEPOS_CASH_MOVES') == 1
			|| getDolGlobalInt('ADVANCEDTAKEPOS_C_RESETS_LINE') == 1
			|| (getDolGlobalInt('ADVANCEDTAKEPOS_BRAND_THEME') == 1 && getDolGlobalString('ADVANCEDTAKEPOS_BRAND_PRIMARY') !== '');
	}

	/**
	 * Hook ActionButtons (contexte takeposfrontend) : ajoute un bouton "Supprimer la vente" a la barre d'actions.
	 * Le coeur ajoute les boutons renvoyes dans results (tableau de tableaux de boutons) quand le hook renvoie 0.
	 * Le bouton appelle advtpDeleteSale() (definie par completeTakePosInvoiceHeader), qui reutilise l'action=delete
	 * native avec sa confirmation. En attendant la PR coeur qui offrira ce bouton nativement (TAKEPOS_SHOW_DELETE_SALE).
	 *
	 * @param  array<string,mixed>  $parameters  Contient 'menus'
	 * @param  CommonObject         $object      Objet courant
	 * @param  string               $action      Action
	 * @param  HookManager          $hookmanager Gestionnaire de hooks
	 * @return int                               0 (ajout)
	 */
	public function ActionButtons($parameters, &$object, &$action, $hookmanager)
	{
		if (empty($parameters['context']) || strpos($parameters['context'], 'takeposfrontend') === false) {
			return 0;
		}
		global $langs;
		$langs->load('advancedtakepos@advancedtakepos');
		$buttons = array();
		// Envoyer la facture (PDF) ou le ticket par e-mail, une fois la vente reglee.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SEND_BUTTON') == 1) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-envelope paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposSend')).'</div>',
				'action' => 'advtpSend();',
			);
		}
		// Remplacement sans ticket (ADVANCEDTAKEPOS_RETURNS, decisions de Jose du 04/12) : tout vendeur ; meme article ou article
		// au meme prix ; destination au choix.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_RETURNS') == 1) {
			$rturl = dol_buildpath('/advancedtakepos/js/returns.js.php', 1).'?v='.((int) @filemtime(__DIR__.'/../js/returns.js.php'));
			$buttons[] = array(
				'title'  => '<span class="fa fa-exchange-alt paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposRtNoTicketTitle')).'</div>',
				'action' => "if(window.advtpReplaceNoTicket){advtpReplaceNoTicket();}else{jQuery.getScript('".dol_escape_js($rturl)."').done(function(){advtpReplaceNoTicket();});}",
			);
		}
		// Mouvements d'especes en journee (apport, prelevement, depense) : fenetre de js/cashclose.js.php.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CASH_MOVES') == 1) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-exchange-alt paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposCMTitle')).'</div>',
				'action' => 'if(window.advtpCashMoves){advtpCashMoves();}',
			);
		}
		// Changer le mode de paiement du ticket affiche (encaisse, ou rouvert depuis l'Historique) : js/paymode.js.php.
		if ($this->payModeFixEnabled()) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-random paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposPmBtn')).'</div>',
				'action' => 'if(window.advtpPayChangeCurrent){advtpPayChangeCurrent();}',
			);
		}
		// Description (texte libre) de la ligne selectionnee. En mode 3 (pave reduit aux boutons de ligne), le bouton
		// est place sous Remise ligne par completeTakePosInvoiceHeader : il ne figure pas dans la barre d'actions.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_EDIT') == 1 && getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2) != 3) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-align-left paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposLineDesc')).'</div>',
				'action' => 'if(window.advtpEditDesc){advtpEditDesc();}',
			);
		}
		// Commande + acompte : lignes a commander passees en commande client, acompte encaisse avec le ticket.
		if ($this->orderDepositEnabled()) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-truck-loading paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposOdBtn')).'</div>',
				'action' => 'if(window.advtpOrderDeposit){advtpOrderDeposit();}',
			);
		}
		// Retrait commande : colis prepare par la logistique (expedition « Retrait en magasin » en brouillon) remis en caisse.
		if ($this->pickupEnabled()) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-box-open paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposPuBtn')).'</div>',
				'action' => 'if(window.advtpPickup){advtpPickup();}',
			);
		}
		// Dossiers SAV (module SAV) : recherche, mise dans le ticket, nouveau depot (js/sav.js.php).
		if ($this->savEnabled()) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-tools paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposSav')).'</div>',
				'action' => 'if(window.advtpSav){advtpSav();}',
			);
		}
		if ($this->showDeleteSaleButton($parameters)) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-trash-alt paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposDeleteSale')).'</div>',
				'action' => 'advtpDeleteSale();',
				// !important : le theme TakePOS "colorful" impose background:#FFB100 !important sur .actionbutton.
				'style'  => 'background-color:#d9534f !important;color:#000 !important;',
			);
		}
		// Bon d'achat (module GiftVoucher, reglement par bon actif) : vendre un bon ou consulter un bon (js/gvscan.js.php).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_GIFTVOUCHER') == 1 && isModEnabled('giftvoucher') && getDolGlobalInt('GIFTVOUCHER_PRODUCT_ID') > 0) {
			$buttons[] = array(
				'title'  => '<span class="fa fa-gift paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($langs->trans('AdvTakeposGvBtn')).'</div>',
				'action' => 'if(window.advtpGvMenu){advtpGvMenu();}',
			);
		}
		// Boutons ajoutes dans le reglage des boutons (admin/buttons.php), pour la caisse en cours : ouvrir une page ou
		// afficher un modele sur l'ecran client. Leur place et leur couleur sont appliquees par js/posui.js.php.
		dol_include_once('/advancedtakepos/lib/advancedtakepos_buttons.lib.php');
		$layout = advtpButtonsLayout($this->currentTerminal());
		foreach ($layout['custom'] as $c) {
			$ic = $c['i'] !== '' ? (strpos($c['i'], 'fa-') === 0 ? 'fa '.$c['i'] : $c['i']) : ($c['t'] === 'display' ? 'fa fa-tv' : 'fa fa-external-link-alt');
			$buttons[] = array(
				'title'  => '<span class="'.dol_escape_htmltag($ic).' paddingrightonly"></span><div class="trunc">'.dol_escape_htmltag($c['l']).'</div>',
				'action' => "advtpBtnRun('".$c['id']."');",
			);
		}
		if ($buttons) {
			$this->results = array($buttons);
		}
		return 0;
	}

	/**
	 * Commande + acompte en caisse : option active, modules Commandes et Factures actifs, droits du vendeur.
	 *
	 * @return bool
	 */
	private function orderDepositEnabled()
	{
		global $user;
		dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');
		return AdvtpOrderDeposit::enabled() && AdvtpOrderDeposit::userCan($user);
	}

	/**
	 * Contexte Commande + acompte de la vente affichee, relu a chaque rendu du panier (version A) : pastilles des lignes
	 * que le stock de la caisse ne couvre pas, lignes de la commande grisees et ligne d'acompte sous le ticket, puis
	 * ligne « acompte regle » avec l'impression du recu. Rendu par js/orderdeposit.js.php (advtpOdRender).
	 *
	 * @param  Facture|null $object Vente affichee
	 * @return string               JS
	 */
	private function orderDepositCtxJs($object)
	{
		global $langs;
		$ctx = array('facid' => 0, 'draft' => 0, 'oos' => array(), 'dep' => null);
		if (is_object($object) && !empty($object->id)) {
			$term = isset($_SESSION['takeposterminal']) ? (string) $_SESSION['takeposterminal'] : '';
			$ctx = AdvtpOrderDeposit::panelCtx($this->db, $langs, $object, $term);
		}
		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
		// setTimeout : les lignes du panier sont ecrites par invoice.php apres ce crochet d'en-tete.
		return "window.advtpOdCtx=".json_encode($ctx, $flags).";setTimeout(function(){if(window.advtpOdRender){window.advtpOdRender();}},0);";
	}

	/**
	 * Retrait commande en caisse : option Commande + acompte active, module Expeditions actif, droits du vendeur.
	 *
	 * @return bool
	 */
	private function pickupEnabled()
	{
		global $user;
		dol_include_once('/advancedtakepos/lib/advancedtakepos_pickup.lib.php');
		return AdvtpPickup::enabled() && AdvtpPickup::userCan($user);
	}

	/**
	 * Contexte Retrait commande de la vente affichee, relu a chaque rendu du panier : colis charges (ligne d'information,
	 * « Retirer du ticket »), articles retires et lignes d'acompte deduites. Rendu par js/pickup.js.php (advtpPuRender).
	 *
	 * @param  Facture|null $object Vente affichee
	 * @return string               JS
	 */
	private function pickupCtxJs($object)
	{
		global $langs;
		$ctx = array('facid' => 0, 'draft' => 0, 'parcels' => array(), 'deducted' => array(), 'picked' => array());
		if (is_object($object) && !empty($object->id) && (int) $object->type != Facture::TYPE_DEPOSIT) {
			$ctx = AdvtpPickup::panelCtx($this->db, $langs, $object);
		}
		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
		// setTimeout : les lignes du panier sont ecrites par invoice.php apres ce crochet d'en-tete.
		return "window.advtpPuCtx=".json_encode($ctx, $flags).";setTimeout(function(){if(window.advtpPuRender){window.advtpPuRender();}},0);";
	}

	/**
	 * Dossiers SAV en caisse : option active, module SAV actif et droit de lecture des dossiers.
	 *
	 * @return bool
	 */
	private function savEnabled()
	{
		global $user;
		return getDolGlobalInt('ADVANCEDTAKEPOS_SAV') == 1 && isModEnabled('sav') && is_object($user) && $user->hasRight('sav', 'savdossier', 'read');
	}

	/**
	 * Contexte SAV de la vente affichee, relu a chaque rendu du panier (js/sav.js.php s'en sert) : client (0 = client par
	 * defaut de la caisse), vendeur choisi (takeposvendeur), type de facture et nombre de lignes venues d'un dossier SAV.
	 * Le nombre de lignes evite d'interroger le module SAV au clic sur Payer quand le ticket n'a rien de SAV.
	 *
	 * @param  Facture|null $object Vente affichee
	 * @return string               JS
	 */
	private function savCtxJs($object)
	{
		$ctx = array('facid' => 0, 'socid' => 0, 'vendeur' => 0, 'type' => 0, 'sav' => 0);
		if (is_object($object) && !empty($object->id)) {
			$ctx['facid'] = (int) $object->id;
			$ctx['type'] = (int) $object->type;
			$socid = (int) $object->socid;
			$ctx['socid'] = ($socid > 0 && $socid != $this->terminalDefaultSocid()) ? $socid : 0;
			$ctx['vendeur'] = empty($object->array_options['options_fk_vendeur']) ? 0 : (int) $object->array_options['options_fk_vendeur'];
			if ($this->columnExists(MAIN_DB_PREFIX.'facturedet_extrafields', 'sav_dossierdet')) {
				$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."facturedet as d";
				$sql .= " INNER JOIN ".MAIN_DB_PREFIX."facturedet_extrafields as e ON e.fk_object = d.rowid";
				$sql .= " WHERE d.fk_facture = ".((int) $object->id)." AND e.sav_dossierdet > 0";
				$resql = $this->db->query($sql);
				if ($resql && ($obj = $this->db->fetch_object($resql))) {
					$ctx['sav'] = (int) $obj->nb;
				}
			}
		}
		return "window.advtpSavCtx=".json_encode($ctx).";";
	}

	/**
	 * Bouton Supprimer la vente : seulement si l'option est active et que le coeur ne l'affiche pas deja.
	 *
	 * @param array<string,mixed> $parameters Parametres du hook ActionButtons (barre recue dans 'menus')
	 * @return bool
	 */
	private function showDeleteSaleButton($parameters)
	{
		if (getDolGlobalInt('ADVANCEDTAKEPOS_DELETE_SALE') != 1) {
			return false;
		}
		// Si la PR coeur (#39745) est appliquee, le bouton natif existe deja : on evite le doublon.
		// La version mergee du coeur n'est PAS gardee par une constante : on detecte le bouton
		// lui-meme dans la barre recue par le hook, quel que soit son mode d'activation.
		if (getDolGlobalInt('TAKEPOS_SHOW_DELETE_SALE') == 1) {
			return false;
		}
		if (!empty($parameters['menus']) && is_array($parameters['menus'])) {
			foreach ($parameters['menus'] as $m) {
				if (!empty($m['action']) && strpos((string) $m['action'], 'DeleteSale();') === 0) {
					return false;
				}
			}
		}
		return true;
	}

	/**
	 * Ticket (hook TakeposReceipt) : imprime la description saisie sous le libelle de chaque ligne.
	 *
	 * takepos/receipt.php imprime SEULEMENT la sortie de ce hook quand elle n'est pas vide (le hook sert a
	 * remplacer le ticket) : on n'ecrit donc rien dans resprints. On complete en memoire le libelle des
	 * lignes de la facture, que le ticket standard imprime tel quel juste apres. La description n'est
	 * reprise que si elle differe du libelle et de la description de la fiche produit (texte du caissier).
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param Facture             $object     Facture du ticket
	 * @param string              $action     Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function TakeposReceipt($parameters, &$object, &$action, $hookmanager)
	{
		// Acompte encaisse en caisse (Commande + acompte) : bon de commande sous la ligne d'acompte (articles commandes,
		// total, reste a payer au retrait, mention du reglage).
		if (is_object($object) && !empty($object->lines) && (int) $object->type == Facture::TYPE_DEPOSIT && (string) $object->module_source === 'takepos'
			&& getDolGlobalInt('ADVANCEDTAKEPOS_ORDER_DEPOSIT') == 1) {
			global $langs;
			$langs->load('advancedtakepos@advancedtakepos');
			dol_include_once('/advancedtakepos/lib/advancedtakepos_orderdeposit.lib.php');
			$block = AdvtpOrderDeposit::receiptBlock($this->db, $langs, $object);
			if ($block !== '') {
				$last = end($object->lines);
				$last->desc = (string) $last->desc.$block;
			}
			return 0;
		}
		// Retrait commande : ligne de credit d'acompte imprimee « Acompte AC... deduit (commande CO...) » au lieu de (DEPOSIT).
		if (is_object($object) && !empty($object->lines) && (string) $object->module_source === 'takepos'
			&& getDolGlobalInt('ADVANCEDTAKEPOS_ORDER_DEPOSIT') == 1) {
			global $langs;
			$langs->load('advancedtakepos@advancedtakepos');
			dol_include_once('/advancedtakepos/lib/advancedtakepos_pickup.lib.php');
			AdvtpPickup::receiptLabels($this->db, $langs, $object);
		}
		if (getDolGlobalInt('ADVANCEDTAKEPOS_RECEIPT_LINE_DESC') != 1 || !is_object($object) || empty($object->lines)) {
			return 0;
		}
		foreach ($object->lines as $line) {
			$desc = trim((string) $line->desc);
			if (empty($line->product_label) || $desc === '' || $desc === trim((string) $line->product_label)) {
				continue;
			}
			if (isset($line->product_desc) && $desc === trim((string) $line->product_desc)) {
				continue;
			}
			// keepn=1 : garder les vrais retours a la ligne pour nl2br (sinon ils deviennent un "\n" litteral).
			$line->product_label .= '<br><small>'.nl2br(dol_escape_htmltag($desc, 0, 1)).'</small>';
		}
		return 0;
	}

	/**
	 * Fenetre Reglement (takepos/pay.php, contexte takepospay) : bouton Annuler le dernier reglement.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters ('action_buttons' = boutons du coeur)
	 * @param Facture             $object      Facture a regler
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		if (empty($parameters['context']) || strpos($parameters['context'], 'takepospay') === false || !is_object($object) || empty($object->id)) {
			return 0;
		}
		global $user, $langs;
		$check = self::checkCancelLastPayment($this->db, $user, $object);
		if (!$check['ok']) {
			return 0;
		}
		$langs->load('advancedtakepos@advancedtakepos');
		$this->results = array(array(
			'function' => 'advtpPayCancel();',
			'span' => '',
			'text' => '<span class="fa fa-2x fa-undo iconwithlabel"></span><br>'.dol_escape_htmltag($langs->trans('AdvTakeposPayCancel')),
			'class' => '',
		));
		return 0;
	}

	/**
	 * Liste des clients de la caisse (societe/list.php, contexte poslist) : la ligne entiere choisit le client,
	 * le nom n'y est donc pas un lien. Colonne supplementaire avec un crayon vers la fiche en edition, dans la
	 * meme fenetre ; l'enregistrement ramene a la liste (comme le bouton Nouveau tiers natif).
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @return bool
	 */
	private function posListEditEnabled($parameters)
	{
		global $user;
		return getDolGlobalInt('ADVANCEDTAKEPOS_THIRDPARTY_CARD_POPUP') == 1 && !empty($parameters['context'])
			&& in_array('poslist', explode(':', $parameters['context'])) && $user->hasRight('societe', 'creer');
	}

	/**
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject|null   $object      Object
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListTitle($parameters, &$object, &$action, $hookmanager)
	{
		if (!$this->posListEditEnabled($parameters)) {
			return 0;
		}
		$this->resprints = '<th class="liste_titre"></th>';
		return 0;
	}

	/**
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject|null   $object      Object
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListOption($parameters, &$object, &$action, $hookmanager)
	{
		if (!$this->posListEditEnabled($parameters)) {
			return 0;
		}
		$this->resprints = '<td class="liste_titre"></td>';
		return 0;
	}

	/**
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject|null   $object      Object
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function printFieldListValue($parameters, &$object, &$action, $hookmanager)
	{
		if (!$this->posListEditEnabled($parameters) || empty($parameters['obj']->rowid)) {
			return 0;
		}
		global $langs;
		$langs->load('advancedtakepos@advancedtakepos');
		$back = DOL_URL_ROOT.'/societe/list.php?type=t&contextpage=poslist&nomassaction=1&optioncss=print&place='.urlencode(GETPOST('place', 'aZ09'));
		$url = DOL_URL_ROOT.'/societe/card.php?socid='.((int) $parameters['obj']->rowid).'&action=edit&contextpage=poslist&optioncss=print&advtpback=1&backtopage='.urlencode($back);
		$this->resprints = '<td class="center nowraponall"><a href="'.dol_escape_htmltag($url).'" onclick="event.stopPropagation();" title="'.dol_escape_htmltag($langs->trans('AdvTakeposEditThirdparty')).'"';
		$this->resprints .= ' style="display:inline-block;padding:6px 12px;font-size:1.4em;">'.img_edit($langs->trans('AdvTakeposEditThirdparty')).'</a></td>';
		if (empty($parameters['i']) && isset($parameters['totalarray']['nbfield'])) {
			$parameters['totalarray']['nbfield']++;
		}
		return 0;
	}

	/**
	 * Fiche tiers ouverte en edition depuis la caisse (marqueur advtpback) : le formulaire d'edition du coeur ne
	 * transmet pas backtopage et perd l'affichage sans menus. On les reporte en champs caches, pour que
	 * l'enregistrement (ou l'annulation) revienne a la liste de la caisse ou a la fiche en popup.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param CommonObject|null   $object      Object
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function formObjectOptions($parameters, &$object, &$action, $hookmanager)
	{
		if (empty($parameters['context']) || !in_array('thirdpartycard', explode(':', $parameters['context'])) || $action !== 'edit'
			|| GETPOSTINT('advtpback') != 1 || getDolGlobalInt('ADVANCEDTAKEPOS_THIRDPARTY_CARD_POPUP') != 1) {
			return 0;
		}
		$back = GETPOST('backtopage', 'alpha');
		if ($back === '' || !preg_match('#^'.preg_quote(DOL_URL_ROOT.'/societe/', '#').'(list|card)\.php\?#', $back)) {
			return 0;
		}
		$out = '<input type="hidden" name="backtopage" value="'.dol_escape_htmltag($back).'">';
		$out .= '<input type="hidden" name="backtopageforcancel" value="'.dol_escape_htmltag($back).'">';
		foreach (array('optioncss' => 'aZ09', 'dol_openinpopup' => 'aZ09', 'contextpage' => 'aZ09') as $k => $f) {
			if (GETPOST($k, $f) !== '') {
				$out .= '<input type="hidden" name="'.$k.'" value="'.dol_escape_htmltag(GETPOST($k, $f)).'">';
			}
		}
		$this->resprints = '<tr class="hideobject"><td colspan="4">'.$out.'</td></tr>';
		return 0;
	}

	/**
	 * Fenetre Reglement (takepos/pay.php, contexte takepospay) : confirmation avant chaque encaissement, avec
	 * les reglements deja enregistres, et fenetre d'annulation du dernier reglement partiel.
	 *
	 * Le coeur encaisse des le clic sur un mode de paiement (fonction JS Validate). La fonction est remplacee
	 * par une fenetre qui rappelle le mode, le montant, le rendu et le reste, puis appelle l'originale.
	 *
	 * @param array<string,mixed> $parameters  Hook parameters
	 * @param Facture             $object      Facture a regler
	 * @param string              $action      Action
	 * @param HookManager         $hookmanager Hook manager
	 * @return int
	 */
	public function completePayment($parameters, &$object, &$action, $hookmanager)
	{
		if (empty($parameters['context']) || strpos($parameters['context'], 'takepospay') === false) {
			return 0;
		}
		// Fenetre Reglement aux couleurs du magasin (ADVANCEDTAKEPOS_BRAND_THEME), meme disposition que le coeur.
		$brandcss = $this->payWindowBrandCss();
		if (!is_object($object) || empty($object->id)) {
			$this->resprints = $brandcss;
			return 0;
		}
		global $user, $langs, $conf;
		$confirm = (getDolGlobalInt('ADVANCEDTAKEPOS_PAY_CONFIRM') == 1);
		$cancel = self::checkCancelLastPayment($this->db, $user, $object);
		$gvcode = self::giftVoucherPaymentCode($this->db);
		$credit0 = (getDolGlobalInt('ADVANCEDTAKEPOS_CREDIT_HELP') == 1 && self::isDraftCoveredByCredits($object));
		// Commande + acompte (version A) : le ticket porte un acompte a regler, encaisse dans cette meme fenetre.
		$od = $this->orderDepositEnabled() ? AdvtpOrderDeposit::payCtx($this->db, $object) : null;
		if ($od) {
			$credit0 = false;
		}
		if (!$confirm && !$cancel['ok'] && $gvcode === '' && !$credit0 && !$od) {
			$this->resprints = $brandcss;
			return 0;
		}
		$langs->load('advancedtakepos@advancedtakepos');

		$data = array(
			'confirm' => $confirm,
			'cancel' => $cancel['ok'],
			'payments' => self::invoicePayments($this->db, (int) $object->id),
			'modes' => self::paymentModeLabels($this->db),
			'remain' => (float) $object->getRemainToPay(),
			'total' => (float) $object->total_ttc,
			'type' => (int) $object->type,
			'cur' => $langs->getCurrencySymbol($conf->currency),
			'facid' => (int) $object->id,
			'url' => dol_buildpath('/advancedtakepos/ajax/cancelpayment.php', 1),
			'token' => currentToken(),
			'credit0' => $credit0,
			'gv' => ($gvcode === '' ? null : array(
				'code' => $gvcode,
				'url' => dol_buildpath('/advancedtakepos/ajax/giftvoucher.php', 1),
			)),
		);
		$texts = array();
		foreach (array('title' => 'AdvTakeposPayConfirmTitle', 'titleRefund' => 'AdvTakeposPayConfirmRefund', 'already' => 'AdvTakeposPayAlready',
			'change' => 'AdvTakeposPayChange', 'remainAfter' => 'AdvTakeposPayRemainAfter', 'paidAfter' => 'AdvTakeposPayPaidAfter',
			'delayed' => 'AdvTakeposPayDelayed', 'remain' => 'AdvTakeposPayRemain', 'ok' => 'AdvTakeposPayOk', 'no' => 'AdvTakeposPayBack',
			'cancelTitle' => 'AdvTakeposPayCancelTitle', 'cancelHint' => 'AdvTakeposPayCancelHint', 'cancelOk' => 'AdvTakeposPayCancelOk', 'keep' => 'AdvTakeposPayCancelKeep',
			'gvTitle' => 'AdvTakeposGvTitle', 'gvHint' => 'AdvTakeposGvHint', 'gvValid' => 'AdvTakeposGvValid', 'gvApply' => 'AdvTakeposGvApply',
			'gvRest' => 'AdvTakeposGvRest', 'gvOk' => 'AdvTakeposGvOk', 'gvForce' => 'AdvTakeposGvForce', 'gvClose' => 'AdvTakeposGvClose',
			'credit0' => 'AdvTakeposCreditCovered', 'gvRetTitle' => 'AdvTakeposGvRetTitle', 'gvRetText' => 'AdvTakeposGvRetText', 'gvRetOk' => 'AdvTakeposGvRetOk',
			'gvOrig' => 'AdvTakeposGvOrig', 'gvHolder' => 'AdvTakeposGvHolder', 'gvHolderOk' => 'AdvTakeposGvHolderOk', 'gvLeft' => 'AdvTakeposGvLeft') as $k => $key) {
			$texts[$k] = $langs->transnoentitiesnoconv($key);
		}
		// Duree de validite des bons de type « avoir » du module GiftVoucher (6 mois par defaut).
		$texts['gvRetText'] = $langs->transnoentitiesnoconv('AdvTakeposGvRetText', getDolGlobalInt('GIFTVOUCHER_VALIDITY_MONTHS_CREDIT', 6));
		// Commande + acompte : total et reste du de la fenetre = ticket + acompte ; textes des deux parts.
		if ($od) {
			$od['ep'] = dol_buildpath('/advancedtakepos/ajax/orderdeposit.php', 1);
			$od['inv'] = DOL_URL_ROOT.'/takepos/invoice.php';
			$od['place'] = GETPOST('place', 'aZ09');
			$od['remain'] = (float) price2num($od['tRemain'] + $od['dRemain'], 'MT');
			$data['od'] = $od;
			$data['odpayments'] = self::invoicePayments($this->db, (int) $od['depid']);
			$data['remain'] = $od['remain'];
			$data['total'] = (float) price2num($od['tTotal'] + $od['dTotal'], 'MT');
			foreach (array('odSplit' => 'AdvTakeposOdPaySplit', 'odSplitEmpty' => 'AdvTakeposOdPaySplitEmpty', 'odForTicket' => 'AdvTakeposOdForTicket',
				'odForDeposit' => 'AdvTakeposOdForDeposit', 'odWorking' => 'AdvTakeposOdWorking', 'odErrRetry' => 'AdvTakeposOdErrPayAgain') as $k => $key) {
				// Marqueurs __1__.. : sans parametre, trans() remplace les %s par une chaine vide.
				$texts[$k] = $langs->transnoentitiesnoconv($key, '__1__', '__2__', '__3__');
			}
		}
		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;

		$js = <<<'JS'
(function (D, T) {
	if (window.advtpPayInit || typeof jQuery === 'undefined') { return; }
	window.advtpPayInit = 1;
	var baseValidate = window.Validate;
	// Vente entierement couverte par des avoirs (total 0) : validation sans encaissement. Le mode differe n'exige
	// aucun compte bancaire ; avec un reste du nul, TakePOS classe la vente payee.
	if (D.credit0 && typeof baseValidate === 'function') {
		jQuery(function () {
			var b = jQuery('<button type="button" id="advtpCredit0"></button>').text(T.credit0)
				.css({display: 'block', width: '96%', margin: '8px auto 12px auto', padding: '18px', fontSize: '1.4em', fontWeight: 'bold', background: '#2e7d32', color: '#fff', border: '0', borderRadius: '8px', cursor: 'pointer'})
				.on('click', function () { jQuery(this).prop('disabled', true); baseValidate('delayed'); });
			var anchor = jQuery('.paymentbordline').first();
			if (anchor.length) { anchor.before(b); } else { jQuery('body').prepend(b); }
		});
	}
	var $ = jQuery;
	function fmt(n) { return (Math.round(Math.abs(n) * 100) / 100).toFixed(2).replace('.', ',') + ' ' + D.cur; }
	function esc(s) { return $('<div>').text(String(s)).html(); }
	$('head').append('<style>'
		+ '#advtpPayOv{position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:100000;display:none;align-items:center;justify-content:center;}'
		+ '#advtpPayOv .advtpPayCard{background:#fff;color:#222;border-radius:10px;padding:18px 22px;min-width:300px;max-width:92vw;font-size:1.15em;text-align:center;box-shadow:0 6px 24px rgba(0,0,0,.4);}'
		+ '#advtpPayOv .advtpPayTitle{font-weight:bold;margin-bottom:10px;}'
		+ '#advtpPayOv .advtpPayBig{font-size:1.5em;font-weight:bold;margin:10px 0;}'
		+ '#advtpPayOv .advtpPayRemain{color:#c62828;margin:6px 0;}'
		+ '#advtpPayOv .advtpPayDone{color:#2e7d32;margin:6px 0;font-weight:bold;}'
		+ '#advtpPayOv .advtpPayChange{margin:6px 0;}'
		+ '#advtpPayOv table{margin:0 auto 6px auto;border-collapse:collapse;font-size:.9em;}'
		+ '#advtpPayOv td,#advtpPayOv th{padding:2px 8px;text-align:left;} #advtpPayOv td.r{text-align:right;}'
		+ '#advtpPayOv .advtpPayBtns{margin-top:14px;display:flex;gap:12px;justify-content:center;}'
		+ '#advtpPayOv .advtpPayBtns button{font-size:1.1em;padding:14px 22px;border:0;border-radius:6px;min-width:130px;cursor:pointer;}'
		+ '#advtpPayOv .advtpPayOk{background:#2e7d32;color:#fff;} #advtpPayOv .advtpPayDanger{background:#c62828;color:#fff;} #advtpPayOv .advtpPayNo{background:#ddd;color:#222;}'
		+ '.advtpPayCompo{font-size:.9em;}'
		+ '</style>');
	$('body').append('<div id="advtpPayOv"><div class="advtpPayCard"><div id="advtpPayBody"></div>'
		+ '<div class="advtpPayBtns"><button type="button" id="advtpPayGo"></button><button type="button" id="advtpPayNo" class="advtpPayNo"></button></div></div></div>');
	var pending = null;
	function ask(html, okText, okClass, cb, noText) {
		$('#advtpPayBody').html(html);
		$('#advtpPayGo').text(okText).attr('class', okClass).prop('disabled', false).show();
		$('#advtpPayNo').text(noText || T.no);
		pending = cb;
		$('#advtpPayOv').css('display', 'flex');
	}
	function close() { $('#advtpPayOv').hide(); pending = null; }
	$('#advtpPayNo').on('click', close);
	$('#advtpPayGo').on('click', function () {
		var cb = pending;
		if (!cb) { return; }
		pending = null;
		$(this).prop('disabled', true);
		cb();
	});
	// Reglements deja enregistres a montrer : ceux du ticket, plus ceux de l'acompte quand il s'encaisse ici (D.odpayments).
	// L'annulation du dernier reglement (D.cancel) ne porte, elle, que sur le ticket (D.payments).
	var shown = D.payments.concat(D.odpayments || []);
	function compo() {
		if (!shown.length) { return ''; }
		var h = '<table><tr><th colspan="2">' + esc(T.already) + '</th></tr>';
		$.each(shown, function (i, p) {
			h += '<tr><td>' + esc(p.label) + ' <span class="opacitymedium">' + esc(p.time) + '</span></td><td class="r">' + fmt(p.amount) + '</td></tr>';
		});
		return h + '</table>';
	}
	function modeLabel(code) {
		if (D.modes && D.modes[code]) { return D.modes[code]; }
		var b = $('button').filter(function () { return (this.getAttribute('onclick') || '') === "Validate('" + code + "')"; }).first();
		var t = b.length ? $.trim(b.text()) : '';
		return t !== '' ? t : code;
	}
	// Composition visible dans la fenetre de reglement elle-meme.
	if (shown.length) {
		var line = [];
		$.each(shown, function (i, p) { line.push(esc(p.label) + ' ' + fmt(p.amount)); });
		var block = '<div class="paymentbordline center advtpPayCompo"><span class="takepospay colorwhite">' + esc(T.already) + ' : ' + line.join(' + ') + '</span></div>';
		var anchor = $('.paymentbordlinereceived').first();
		if (anchor.length) { anchor.before(block); }
	}
	// Bon d'achat : le bouton du mode BONACH ouvre la fenetre de scan ; le reglement TakePOS part apres la
	// verification et la mise en reserve du bon (ajax/giftvoucher.php), au montant min(bon, reste).
	function gvDialog(orig) {
		var last = null;
		var h = '<div class="advtpPayTitle">' + esc(T.gvTitle) + '</div>'
			+ '<input type="text" id="advtpGvCode" autocomplete="off" style="font-size:1.3em;padding:8px;width:90%;text-align:center;" placeholder="' + esc(T.gvHint) + '">'
			+ '<div id="advtpGvRes" style="margin-top:10px;min-height:3em;"></div>';
		function arm() {
			if (!last) { return; }
			$.post(D.gv.url, {action: 'arm', token: D.token, facid: D.facid, code: last.ref, force: (last.state === 'expired' ? 1 : 0), holder_ok: (last.holder_block ? 1 : 0)}, function (r) {
				if (r && r.ok) {
					close();
					$('#change1').val(r.apply);
					$('#change2').val(0);
					orig(D.gv.code);
				} else {
					$('#advtpGvRes').html('<div class="advtpPayRemain">' + esc((r && (r.error || r.message)) ? (r.error || r.message) : 'Error') + '</div>');
					$('#advtpPayGo').prop('disabled', true);
				}
			}, 'json').fail(function () { $('#advtpGvRes').html('<div class="advtpPayRemain">Error</div>'); });
		}
		ask(h, T.gvOk, 'advtpPayOk', arm, T.gvClose);
		pending = null;
		$('#advtpPayGo').prop('disabled', true).hide();
		function check() {
			var code = $.trim($('#advtpGvCode').val());
			if (code === '') { return; }
			last = null;
			$('#advtpPayGo').prop('disabled', true).hide();
			$('#advtpGvRes').html('...');
			$.getJSON(D.gv.url, {action: 'check', facid: D.facid, code: code}, function (r) {
				if (!r || !r.ref) {
					$('#advtpGvRes').html('<div class="advtpPayRemain">' + esc(r && (r.message || r.error) ? (r.message || r.error) : 'Error') + '</div>');
				} else if (r.state === 'valid' || (r.state === 'expired' && r.canforce)) {
					last = r;
					// Solde du bon (GiftVoucher 1.2.0) ; valeur d'origine si le bon a deja servi en partie.
					var bal = (typeof r.balance === 'number') ? r.balance : r.amount;
					var html = '<div><b>' + esc(r.ref) + '</b> : ' + fmt(bal) + (r.partial ? ' (' + esc(T.gvOrig) + ' ' + fmt(r.amount) + ')' : '')
						+ (r.validity ? ' &mdash; ' + esc(T.gvValid) + ' ' + esc(r.validity) : '') + '</div>';
					if (r.holder_name) { html += '<div>' + esc(T.gvHolder) + ' : <b>' + esc(r.holder_name) + '</b></div>'; }
					if (r.state === 'expired') { html += '<div class="advtpPayRemain">' + esc(r.message) + '</div>'; }
					// Bon nominatif presente pour un autre client : a la discretion du vendeur.
					if (r.other_holder) { html += '<div class="advtpPayRemain">' + esc(r.holder_msg) + '</div>'; }
					html += '<div class="advtpPayBig">' + esc(T.gvApply) + ' : ' + fmt(r.apply) + '</div>';
					var after = (r.remain - r.apply > 0.004) ? '<div class="advtpPayRemain">' + esc(T.remainAfter) + ' : <b>' + fmt(r.remain - r.apply) + '</b></div>' : '<div class="advtpPayDone">' + esc(T.paidAfter) + '</div>';
					html += (r.rest > 0.004) ? '<div class="advtpPayChange">' + esc(T.gvRest) + ' : <b>' + fmt(r.rest) + '</b></div>'
						: ((r.left > 0.004) ? '<div class="advtpPayChange">' + esc(T.gvLeft) + ' : <b>' + fmt(r.left) + '</b></div>' + after : after);
					$('#advtpGvRes').html(html);
					pending = arm;
					$('#advtpPayGo').text(r.holder_block ? T.gvHolderOk : (r.state === 'expired' ? T.gvForce : T.gvOk)).prop('disabled', false).show();
				} else {
					var bal2 = (r.state !== 'used' && typeof r.balance === 'number') ? r.balance : r.amount;
					$('#advtpGvRes').html('<div><b>' + esc(r.ref) + '</b> : ' + fmt(bal2) + '</div><div class="advtpPayRemain">' + esc(r.message || '') + '</div>');
				}
				$('#advtpGvCode').val('').focus();
			}).fail(function () { $('#advtpGvRes').html('<div class="advtpPayRemain">Error</div>'); });
		}
		// Douchette : le code arrive d'un bloc, suivi ou non de Entree.
		var timer = null;
		$('#advtpGvCode').on('keydown', function (e) { if (e.keyCode === 13) { e.preventDefault(); clearTimeout(timer); check(); } })
			.on('input', function () { clearTimeout(timer); if ($.trim($(this).val()).length >= 6) { timer = setTimeout(check, 500); } }).focus();
	}
	// Bon de retour : remboursement d'un avoir de caisse en bon d'achat de type « avoir » (6 mois), cree et imprime au
	// reglement par le trigger du module (ajax/giftvoucher.php, action retarm, garde le remboursement en session).
	function retDialog(orig) {
		var amt = Math.abs(D.remain);
		var h = '<div class="advtpPayTitle">' + esc(T.gvRetTitle) + '</div>' + compo() + '<div class="advtpPayBig">' + fmt(amt) + '</div>'
			+ '<div>' + esc(T.gvRetText) + '</div><div id="advtpGvRetErr"></div>';
		ask(h, T.gvRetOk, 'advtpPayOk', function () {
			$.post(D.gv.url, {action: 'retarm', token: D.token, facid: D.facid}, function (r) {
				if (r && r.ok) {
					close();
					orig(D.gv.code);
				} else {
					$('#advtpGvRetErr').html('<div class="advtpPayRemain">' + esc((r && r.error) ? r.error : 'Error') + '</div>');
				}
			}, 'json').fail(function () { $('#advtpGvRetErr').html('<div class="advtpPayRemain">Error</div>'); });
		});
	}
	// Commande + acompte (version A) : le ticket porte un acompte a regler. Il s'encaisse ICI, dans la fenetre du coeur :
	// total et reste du = ticket + acompte, recu et rendu calcules sur ce total ; chaque montant va d'abord au ticket, puis
	// a l'acompte, par takepos/invoice.php (action valid), comme le Validate du coeur. Installe AVANT la confirmation
	// ci-dessous, qui l'appelle (orig). La commande et l'acompte sont valides juste avant le premier reglement.
	var odSplit = null;
	if (D.od && typeof window.Validate === 'function') {
		(function (O) {
			function r2(n) { return Math.round(n * 100) / 100; }
			function tr(k) { var s = T[k] || k; for (var i = 1; i < arguments.length; i++) { s = s.split('__' + i + '__').join(String(arguments[i])); } return s; }
			function pj(n) { return (typeof pricejs === 'function') ? pricejs(n, 'MT') : esc(fmt(n)); }
			var R = r2(O.remain), tR = O.tlines > 0 ? r2(O.tRemain) : 0, dR = r2(O.dRemain), busy = false;
			// Affichage : total combine, parts, reste du quand une partie est deja reglee.
			$('#totaldisplay').html(pj(r2(O.tTotal + O.dTotal)));
			var tl = $('.paymentbordlinetotal').first();
			var part = O.tlines > 0 ? tr('odSplit', fmt(O.tTotal), fmt(O.dTotal), O.orderref) : tr('odSplitEmpty', fmt(O.dTotal), O.orderref);
			tl.after('<div class="paymentbordline center advtpOdSplit"><span class="takepospay colorwhite" id="advtpOdSplitTxt">' + esc($.trim(part.replace(/\s+/g, ' '))) + '</span></div>');
			if (Math.abs(R - r2(O.tTotal + O.dTotal)) > 0.004) {
				if (!$('#remaintopaydisplay').length) {
					$('.advtpOdSplit').after('<div class="paymentbordline paymentbordlineremain center"><span class="takepospay colorwhite">' + esc(T.remain) + ' : <span id="remaintopaydisplay" class="colorwhite"></span></span></div>');
				}
				$('#remaintopaydisplay').html(pj(R));
			}
			// Recu / rendu sur le reste combine (le addreceived du coeur compare au seul total du ticket).
			window.addreceived = function (price) {
				if (typeof received === 'string') { received += String(price); } else { received += parseFloat(price); }
				var r = parseFloat(received) || 0, ch = r2(r - R);
				$('.change1').html(pj(r)); $('.change1').val(r);
				if (ch > 0) {
					$('.change2').html(pj(ch)); $('.change2').val(ch);
					$('.change1').removeClass('colorred').addClass('colorgreen'); $('.change2').removeClass('colorwhite').addClass('colorred');
				} else {
					$('.change2').html(pj(0)); $('.change2').val(0);
					$('.change2').removeClass('colorred').addClass('colorwhite');
					if (Math.abs(ch) < 0.005) { $('.change1').removeClass('colorred').addClass('colorgreen'); } else { $('.change1').removeClass('colorgreen').addClass('colorred'); }
				}
				return true;
			};
			// Repartition d'un montant : ticket d'abord, acompte ensuite ; rendu sur les especes seulement. Le bon d'achat et le
			// differe ne servent que le ticket (le bon est rattache au reglement du ticket par le trigger du module).
			function split(payment, amount) {
				if (amount <= 0) { amount = R; }
				if (payment !== 'LIQ' && amount > R) { amount = R; }
				var tonly = (payment === 'delayed') || (D.gv && payment === D.gv.code);
				var tp = r2(Math.min(amount, tR)), dp = tonly ? 0 : r2(Math.min(amount - tp, dR));
				return { amount: r2(amount), tp: tp, dp: dp, change: payment === 'LIQ' ? r2(Math.max(0, amount - tp - dp)) : 0 };
			}
			odSplit = function (payment, amt) {
				var s = split(payment, amt), h = '';
				if (s.tp > 0) { h += '<div>' + esc(T.odForTicket) + ' : <b>' + fmt(s.tp) + '</b></div>'; }
				if (s.dp > 0) { h += '<div>' + esc(T.odForDeposit) + ' : <b>' + fmt(s.dp) + '</b></div>'; }
				return h;
			};
			function coreError(html) {
				try {
					var doc = new DOMParser().parseFromString(String(html || ''), 'text/html'), out = [];
					doc.querySelectorAll('div.error, div.jnotify-error').forEach(function (n) { var t = $.trim(n.textContent || ''); if (t && out.indexOf(t) < 0) { out.push(t); } });
					return out.join(' ');
				} catch (e) { return ''; }
			}
			window.Validate = function (payment) {
				if (busy) { return true; }
				busy = true;
				var s = split(payment, parseFloat($('#change1').val()) || 0);
				$('#advtpOdSplitTxt').text(T.odWorking);
				var fail = function (m) { alert(O.needConfirm ? tr('odErrRetry', m) : m); location.reload(); };
				var confirmStep = function (next) {
					if (!O.needConfirm) { next(); return; }
					$.post(O.ep, { action: 'confirm', token: D.token, place: O.place, invoiceid: O.ticketid }, function (r) {
						if (r && r.ok) { next(); } else { busy = false; alert((r && r.error) ? r.error : 'Error'); location.reload(); }
					}, 'json').fail(function (x) { busy = false; alert('Error ' + x.status); location.reload(); });
				};
				var call = function (invoiceid, amt, excess, next) {
					$.get(O.inv, { place: O.place, action: 'valid', token: D.token, pay: payment, amount: amt.toFixed(2), excess: excess.toFixed(2),
						invoiceid: invoiceid, accountid: $('#selectaccountid').val() || '' })
						.done(function (html) { var e = coreError(html); if (e) { fail(e); return; } next(); })
						.fail(function (x) { fail('Error ' + x.status); });
				};
				var done = function () {
					// Tout est regle (ou differe) : le panier montre le ticket regle (ou l'acompte si tout etait commande), avec
					// la ligne « acompte regle » ; sinon la fenetre se rouvre sur le reste. L'action history d'invoice.php lit placeid.
					if (payment !== 'delayed' && r2(R - s.tp - s.dp) > 0.004) { location.reload(); return; }
					var showid = O.tlines > 0 ? O.ticketid : O.depid;
					parent.$('#poslines').load(O.inv + '?place=' + encodeURIComponent(O.place) + '&action=history&placeid=' + showid, function () {
						parent.$('#invoiceid').val('');
						parent.$.colorbox.close();
					});
				};
				confirmStep(function () {
					var after = function () { if (s.dp <= 0) { done(); return; } call(O.depid, s.dp, s.change, done); };
					if (O.tlines > 0 && (O.tstatus === 0 || s.tp > 0)) { call(O.ticketid, s.tp, s.dp > 0 ? 0 : s.change, after); } else { after(); }
				});
				return true;
			};
		})(D.od);
	}
	if ((D.confirm || D.gv) && typeof window.Validate === 'function') {
		var orig = window.Validate;
		window.Validate = function (payment) {
			// Avoir (remboursement) : le mode Bon d'achat cree un bon de retour au lieu d'en consommer un.
			if (D.gv && payment === D.gv.code) { if (D.type === 2) { retDialog(orig); } else { gvDialog(orig); } return true; }
			if (!D.confirm) { return orig(payment); }
			var remain = Math.abs(D.remain);
			var rec = parseFloat($('#change1').val()) || 0;
			var amt = rec;
			if (amt > Math.abs(D.total)) { amt = Math.abs(D.total); }
			if (amt <= 0 || amt > remain) { amt = remain; }
			var change = parseFloat($('#change2').val()) || 0;
			var h;
			if (payment === 'delayed') {
				h = '<div class="advtpPayBig">' + esc(T.delayed) + '</div>' + compo() + '<div class="advtpPayRemain">' + esc(T.remain) + ' : <b>' + fmt(remain) + '</b></div>';
			} else {
				var after = Math.round((remain - amt) * 100) / 100;
				h = '<div class="advtpPayTitle">' + esc(D.type === 2 ? T.titleRefund : T.title) + '</div>' + compo();
				h += '<div class="advtpPayBig">' + esc(modeLabel(payment)) + ' : ' + fmt(amt) + '</div>';
				// Commande + acompte : part du ticket et part de l'acompte.
				if (odSplit) { h += odSplit(payment, amt); }
				if (change > 0 && payment === 'LIQ') { h += '<div class="advtpPayChange">' + esc(T.change) + ' : <b>' + fmt(change) + '</b></div>'; }
				h += (after > 0.004) ? '<div class="advtpPayRemain">' + esc(T.remainAfter) + ' : <b>' + fmt(after) + '</b></div>' : '<div class="advtpPayDone">' + esc(T.paidAfter) + '</div>';
			}
			ask(h, T.ok, 'advtpPayOk', function () { close(); orig(payment); });
			return true;
		};
	}
	if (D.cancel) {
		window.advtpPayCancel = function () {
			var p = D.payments[D.payments.length - 1];
			if (!p) { return; }
			var h = '<div class="advtpPayTitle">' + esc(T.cancelTitle) + '</div>'
				+ '<div class="advtpPayBig">' + esc(p.label) + ' : ' + fmt(p.amount) + ' <span class="opacitymedium">' + esc(p.time) + '</span></div>'
				+ '<div>' + esc(T.cancelHint) + '</div>';
			ask(h, T.cancelOk, 'advtpPayDanger', function () {
				$.post(D.url, {token: D.token, facid: D.facid, paymentid: p.id}, function (r) {
					if (r && r.ok) {
						try { if (window.parent && typeof window.parent.Refresh === 'function') { window.parent.Refresh(); } } catch (e) {}
						location.reload();
					} else {
						close();
						alert((r && r.error) ? r.error : 'Error');
					}
				}, 'json').fail(function () { close(); alert('Error'); });
			}, T.keep);
		};
	}
	// Bon d'achat scanne dans l'ecran de vente puis « Encaisser avec ce bon » (js/gvscan.js.php) : la fenetre du bon
	// s'ouvre d'elle-meme, le code deja saisi et verifie.
	if (D.gv) {
		var pend = null;
		try { pend = (window.parent && window.parent !== window) ? window.parent.advtpGvPending : null; if (pend) { window.parent.advtpGvPending = null; } } catch (e) { pend = null; }
		if (pend) {
			setTimeout(function () {
				window.Validate(D.gv.code);
				setTimeout(function () { $('#advtpGvCode').val(pend).trigger($.Event('keydown', {keyCode: 13})); }, 60);
			}, 150);
		}
	}
})
JS;
		$this->resprints = $brandcss.'<script>'.$js.'('.json_encode($data, $flags).', '.json_encode($texts, $flags).');</script>';
		return 0;
	}

	/**
	 * Fenetre Reglement de TakePOS (takepos/pay.php) aux couleurs du magasin, comme l'ecran de vente
	 * (ADVANCEDTAKEPOS_BRAND_THEME). Disposition et fonctionnement du coeur inchanges : seules les couleurs, les
	 * bordures et les polices changent (box-sizing pour que les bordures ne decalent pas la grille).
	 * - total dans la couleur principale, reste du dans l'accent, recu et rendu sur fond blanc ;
	 * - pave numerique dans la teinte secondaire, comme le pave de l'ecran de vente ;
	 * - especes, carte et cheque en couleur pleine (accent) : ce sont eux qui terminent la vente ; les autres modes
	 *   au trait de la couleur principale, comme les touches de ligne ;
	 * - touche C neutre, fermeture en rouge doux ; fenetres de confirmation du module dans les memes couleurs.
	 *
	 * @return string Balise style, ou chaine vide sans couleurs de marque
	 */
	private function payWindowBrandCss()
	{
		if (getDolGlobalInt('ADVANCEDTAKEPOS_BRAND_THEME') != 1 || getDolGlobalString('ADVANCEDTAKEPOS_BRAND_PRIMARY') === '') {
			return '';
		}
		dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
		$b = advtpBrand();
		// Especes, carte, cheque : boutons du coeur reperes par leur action (onclick="Validate('LIQ')"...).
		$mainsel = array();
		$mainicon = array();
		foreach (array('LIQ', 'CB', 'CHQ') as $code) {
			// Meme poids que la regle des autres modes (classe + deux :not) plus l'attribut : celle-ci l'emporte.
			$mainsel[] = 'body button.calcbutton2[onclick="Validate(\''.$code.'\')"]:not(.poscolordelete):not(.poscolorblue)';
			$mainicon[] = 'body button.calcbutton2[onclick="Validate(\''.$code.'\')"]:not(.poscolordelete) .fa';
		}
		$css = 'body{background:'.$b['soft'].' !important;}';
		// Bandeaux du haut : total, reste du, recu, rendu.
		$css .= 'div.paymentbordline{background:#fff !important;border:1px solid '.$b['border'].' !important;box-sizing:border-box;}';
		$css .= 'div.paymentbordline .takepospay,div.paymentbordline .colorwhite{color:'.$b['primary'].' !important;}';
		$css .= 'div.paymentbordline .colorred{color:#b3261e !important;font-weight:700;}div.paymentbordline .colorgreen{color:#1d7d47 !important;font-weight:700;}';
		$css .= 'div.paymentbordline.paymentbordlinetotal{background:'.$b['primary'].' !important;border-color:'.$b['primary'].' !important;}';
		$css .= 'div.paymentbordlinetotal .takepospay,div.paymentbordlinetotal .colorwhite{color:'.$b['onprimary'].' !important;font-weight:700;}';
		$css .= 'div.paymentbordline.paymentbordlineremain{background:'.$b['accent'].' !important;border-color:'.$b['accentdark'].' !important;}';
		$css .= 'div.paymentbordlineremain .takepospay,div.paymentbordlineremain .colorwhite{color:'.$b['onaccent'].' !important;font-weight:700;}';
		// Touches : bordure incluse dans la taille du coeur (pas de decalage), coins arrondis.
		$css .= 'button.calcbutton,button.calcbutton2,button.calcbutton3{box-sizing:border-box !important;border-radius:8px !important;}';
		$css .= 'body button.calcbutton:not(.poscolorblue){background:'.$b['secondary'].' !important;color:#fff !important;border:1px solid '.$b['secondary'].' !important;}';
		$css .= 'body button.calcbutton2:not(.poscolordelete):not(.poscolorblue),body button.calcbutton3:not(.poscolordelete):not(.poscolorblue){background:#fff !important;color:'.$b['primary'].' !important;border:2px solid '.$b['primary'].' !important;font-size:11pt !important;}';
		$css .= 'body button.calcbutton2 .fa,body button.calcbutton2 .fas,body button.calcbutton3 .fa{color:'.$b['accentdark'].' !important;}';
		$css .= 'body button.calcbutton2:not(.poscolordelete):active,body button.calcbutton2.clicked{background:'.$b['primary'].' !important;color:'.$b['onprimary'].' !important;}';
		$css .= implode(',', $mainsel).'{background:'.$b['accent'].' !important;color:'.$b['onaccent'].' !important;border:2px solid '.$b['accentdark'].' !important;font-size:12pt !important;}';
		$css .= implode(',', $mainicon).'{color:'.$b['onaccent'].' !important;}';
		// Touches C et fermeture : aussi en calcbutton3 (disposition du coeur quand la derniere colonne est pleine).
		$css .= 'body button.calcbutton.poscolorblue,body button.calcbutton2.poscolorblue,body button.calcbutton3.poscolorblue{background:'.$b['soft'].' !important;color:'.$b['primary'].' !important;border:1px solid '.$b['border'].' !important;}';
		$css .= 'body button.calcbutton2.poscolordelete,body button.calcbutton.poscolordelete,body button.calcbutton3.poscolordelete{background:#fdecea !important;color:#b3261e !important;border:1px solid #f1bdb8 !important;}';
		$css .= 'body button.calcbutton2.poscolordelete *,body button.calcbutton3.poscolordelete *{color:#b3261e !important;}';
		// Fenetres du module dans la fenetre Reglement (confirmation, bon d'achat, annulation).
		$css .= '#advtpPayOv .advtpPayOk{background:'.$b['primary'].' !important;color:'.$b['onprimary'].' !important;}';
		$css .= '#advtpPayOv .advtpPayNo{background:#fff !important;color:'.$b['primary'].' !important;border:1px solid '.$b['border'].' !important;}';
		$css .= '#advtpPayOv .advtpPayCard{color:'.$b['primary'].';}';
		return '<style id="advtp-paybrand">'.$css.'</style>';
	}

	/**
	 * Code du mode de paiement Bon d'achat (GIFTVOUCHER_PAYMENT_MODE_ID) quand le reglement par bon en caisse est
	 * actif, chaine vide sinon.
	 *
	 * @param DoliDB $db Database handler
	 * @return string
	 */
	private static function giftVoucherPaymentCode($db)
	{
		$modeid = getDolGlobalInt('GIFTVOUCHER_PAYMENT_MODE_ID');
		if (getDolGlobalInt('ADVANCEDTAKEPOS_GIFTVOUCHER') != 1 || !isModEnabled('giftvoucher') || $modeid <= 0) {
			return '';
		}
		$resql = $db->query("SELECT code FROM ".MAIN_DB_PREFIX."c_paiement WHERE id = ".((int) $modeid));
		$o = $resql ? $db->fetch_object($resql) : null;
		return $o ? (string) $o->code : '';
	}

	/**
	 * Brouillon de caisse dont des avoirs (lignes de credit) ramenent le total a zero.
	 *
	 * @param Facture $invoice Facture
	 * @return bool
	 */
	private static function isDraftCoveredByCredits($invoice)
	{
		if (!is_object($invoice) || empty($invoice->id) || (int) $invoice->status != Facture::STATUS_DRAFT || abs((float) $invoice->total_ttc) >= 0.005) {
			return false;
		}
		return self::countCreditLines($invoice) > 0;
	}

	/**
	 * Nombre de lignes d'avoir (credit applique, fk_remise_except) de la facture.
	 *
	 * @param Facture $invoice Facture
	 * @return int
	 */
	private static function countCreditLines($invoice)
	{
		$n = 0;
		if (!empty($invoice->lines)) {
			foreach ($invoice->lines as $line) {
				if (!empty($line->fk_remise_except)) {
					$n++;
				}
			}
		}
		return $n;
	}

	/**
	 * Libelle court de chaque mode de paiement, par code (les boutons de la fenetre Reglement peuvent n'avoir
	 * qu'une icone).
	 *
	 * @param DoliDB $db Database handler
	 * @return array<string,string>
	 */
	private static function paymentModeLabels($db)
	{
		global $langs;
		$out = array();
		$resql = $db->query("SELECT code, libelle FROM ".MAIN_DB_PREFIX."c_paiement WHERE entity IN (".getEntity('c_paiement').")");
		if ($resql) {
			while ($o = $db->fetch_object($resql)) {
				$label = $langs->transnoentitiesnoconv('PaymentTypeShort'.$o->code);
				$out[$o->code] = ($label === 'PaymentTypeShort'.$o->code) ? (string) $o->libelle : $label;
			}
		}
		return $out;
	}

	/**
	 * Reglements d'une facture, du plus ancien au plus recent.
	 *
	 * @param DoliDB $db    Database handler
	 * @param int    $facid Facture
	 * @return array<int,array<string,mixed>> id, label (mode), amount, time (heure de saisie)
	 */
	public static function invoicePayments($db, $facid)
	{
		global $langs;
		$out = array();
		$sql = "SELECT p.rowid, p.datec, pf.amount, c.code, c.libelle";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiement_facture as pf";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."c_paiement as c ON c.id = p.fk_paiement";
		$sql .= " WHERE pf.fk_facture = ".((int) $facid);
		$sql .= " ORDER BY p.datec ASC, p.rowid ASC";
		$resql = $db->query($sql);
		if ($resql) {
			while ($o = $db->fetch_object($resql)) {
				$label = $langs->transnoentitiesnoconv('PaymentTypeShort'.$o->code);
				if ($label === 'PaymentTypeShort'.$o->code) {
					$label = (string) $o->libelle;
				}
				$out[] = array(
					'id' => (int) $o->rowid,
					'label' => $label,
					'amount' => (float) $o->amount,
					'time' => dol_print_date($db->jdate($o->datec), 'hour', 'tzuserrel'),
				);
			}
		}
		return $out;
	}

	/**
	 * Le dernier reglement de cette vente TakePOS peut-il etre annule depuis la caisse ?
	 *
	 * Seulement pour corriger une erreur de saisie avant que la vente soit soldee : option active, droits de
	 * caisse et de reglement, vente TakePOS standard validee et non payee, reglement du jour propre a cette
	 * vente, ligne bancaire non rapprochee, caisse du terminal non cloturee aujourd'hui.
	 *
	 * @param DoliDB  $db      Database handler
	 * @param User    $user    Utilisateur
	 * @param Facture $invoice Facture
	 * @return array{ok:bool,error:string,paymentid:int}
	 */
	public static function checkCancelLastPayment($db, $user, $invoice)
	{
		global $langs;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php';
		$ko = function ($msg) {
			return array('ok' => false, 'error' => $msg, 'paymentid' => 0);
		};
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PAY_CANCEL') != 1) {
			return $ko('Disabled');
		}
		if (empty($user->id) || !$user->hasRight('takepos', 'run') || !$user->hasRight('facture', 'paiement')) {
			return $ko($langs->trans('NotEnoughPermissions'));
		}
		if ($invoice->module_source !== 'takepos' || (int) $invoice->type != Facture::TYPE_STANDARD
			|| (int) $invoice->status != Facture::STATUS_VALIDATED || !empty($invoice->paye)) {
			return $ko($langs->trans('AdvTakeposPayCancelNotOpen'));
		}
		$sql = "SELECT p.rowid, p.datec, p.fk_bank, p.fk_paiement, (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."paiement_facture as pf2 WHERE pf2.fk_paiement = p.rowid) as nbinv";
		$sql .= " FROM ".MAIN_DB_PREFIX."paiement_facture as pf";
		$sql .= " INNER JOIN ".MAIN_DB_PREFIX."paiement as p ON p.rowid = pf.fk_paiement";
		$sql .= " WHERE pf.fk_facture = ".((int) $invoice->id);
		$sql .= " ORDER BY p.datec DESC, p.rowid DESC";
		$sql .= $db->plimit(1);
		$resql = $db->query($sql);
		$o = $resql ? $db->fetch_object($resql) : null;
		if (!$o) {
			return $ko($langs->trans('AdvTakeposPayCancelNone'));
		}
		if ((int) $o->nbinv != 1 || dol_print_date($db->jdate($o->datec), '%Y%m%d') != dol_print_date(dol_now(), '%Y%m%d')) {
			return $ko($langs->trans('AdvTakeposPayCancelNotToday'));
		}
		// Reglement par bon d'achat (module GiftVoucher) : avant la 1.3.0, sa suppression ne rend pas le montant au bon (le
		// module n'ecoute pas PAYMENT_CUSTOMER_DELETE), le client perdrait la valeur du bon : pas d'annulation depuis la
		// caisse. A partir de la 1.3.0 (methode GiftVoucher::restorePayment), le module rend le montant au bon dans la
		// transaction de la suppression (et l'annule s'il n'y arrive pas) : l'annulation est permise.
		$gvmode = isModEnabled('giftvoucher') ? getDolGlobalInt('GIFTVOUCHER_PAYMENT_MODE_ID') : 0;
		if ($gvmode > 0 && (int) $o->fk_paiement == $gvmode) {
			dol_include_once('/giftvoucher/class/giftvoucher.class.php');
			if (!class_exists('GiftVoucher') || !method_exists('GiftVoucher', 'restorePayment')) {
				$langs->load('advancedtakepos@advancedtakepos');
				return $ko($langs->trans('AdvTakeposPayCancelVoucher'));
			}
		}
		if ((int) $o->fk_bank > 0) {
			$resql = $db->query("SELECT rappro FROM ".MAIN_DB_PREFIX."bank WHERE rowid = ".((int) $o->fk_bank));
			$b = $resql ? $db->fetch_object($resql) : null;
			if ($b && !empty($b->rappro)) {
				return $ko($langs->trans('AdvTakeposPayCancelReconciled'));
			}
		}
		// Une caisse cloturee a deja compte ce reglement : on ne le retire plus.
		$sql = "SELECT COUNT(*) as nb FROM ".MAIN_DB_PREFIX."pos_cash_fence";
		$sql .= " WHERE entity = ".((int) $invoice->entity)." AND posmodule = 'takepos' AND posnumber = '".$db->escape((string) $invoice->pos_source)."'";
		$sql .= " AND status = 1 AND date_creation > '".$db->idate(dol_get_first_hour(dol_now()))."'";
		$resql = $db->query($sql);
		$f = $resql ? $db->fetch_object($resql) : null;
		if ($f && (int) $f->nb > 0) {
			return $ko($langs->trans('AdvTakeposPayCancelFenceClosed'));
		}
		return array('ok' => true, 'error' => '', 'paymentid' => (int) $o->rowid);
	}

	/**
	 * JS qui ajoute le nom du client a l'info-bulle de chaque onglet panier.
	 * Reproduit cote module la liste des factures POS ouvertes du terminal (meme WHERE qu'invoice.php),
	 * jointe au tiers pour le nom, puis mappe par invoiceid sur les onglets deja rendus.
	 *
	 * @return string JS (vide si rien a faire)
	 */
	private function cartCustomerJs()
	{
		$term = empty($_SESSION['takeposterminal']) ? 1 : (int) $_SESSION['takeposterminal'];
		$defsoc = $this->terminalDefaultSocid(); // client par defaut du terminal (panier "vide")
		$sql = "SELECT f.rowid, f.fk_soc, s.nom as customer, f.datec FROM ".MAIN_DB_PREFIX."facture as f";
		$sql .= " LEFT JOIN ".MAIN_DB_PREFIX."societe as s ON s.rowid = f.fk_soc";
		$sql .= " WHERE f.entity IN (".getEntity('invoice').")";
		if (!getDolGlobalString('TAKEPOS_CAN_EDIT_IF_ALREADY_VALIDATED')) {
			$sql .= " AND f.ref LIKE '(PROV-POS".$this->db->escape((string) $term)."-%'";
		} else {
			$sql .= " AND f.pos_source = '".$this->db->escape((string) $term)."' AND f.module_source = 'takepos'";
		}
		$map = array();
		$resql = $this->db->query($sql);
		if ($resql) {
			while ($o = $this->db->fetch_object($resql)) {
				$map[(int) $o->rowid] = array(
					'n' => (string) $o->customer,
					'd' => dol_print_date($this->db->jdate($o->datec), 'dayhour'),
					// def=1 : client par defaut du terminal (panier neuf/vide) -> on garde l'heure, pas le nom.
					'def' => ((int) $o->fk_soc === (int) $defsoc) ? 1 : 0,
				);
			}
		}
		if (empty($map)) {
			return '';
		}
		$json = json_encode($map, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP);
		// setTimeout : les onglets #shoppingcart sont construits par un autre script ; on agit APRES qu'ils existent.
		// Onglet = NOM DU CLIENT (l'heure seule n'a pas de sens pour un panier vieux de plusieurs jours) ;
		// info-bulle = nom complet + jour/heure + reference.
		$js  = "var advtpCart=".$json.";";
		$js .= "setTimeout(function(){jQuery('#shoppingcart a').each(function(){";
		$js .= "var oc=jQuery(this).attr('onclick')||'';var mm=oc.match(/invoiceid=\\'?(\\d+)/);if(!mm||!advtpCart[mm[1]])return;";
		$js .= "var c=advtpCart[mm[1]];var name=(c.n||'').replace(/\\s*\\[\\d+\\]\\s*\$/,'');";
		$js .= "var oldtitle=jQuery(this).attr('title')||'';var refm=oldtitle.match(/\\(PROV[^)]*\\)/);var ref=refm?refm[0]:'';";
		$js .= "jQuery(this).attr('title',(c.n?c.n+' \\u2014 ':'')+c.d+(ref?' \\u2014 '+ref:''));";
		// Nom sur l'onglet UNIQUEMENT si un vrai client est choisi (pas le client par defaut du terminal) ; sinon on garde l'heure.
		$js .= "if(name&&!c.def){var sp=jQuery(this).find('.basketselected,.basketnotselected').first();if(sp.length){sp.contents().filter(function(){return this.nodeType===3;}).remove();var disp=name.length>16?name.slice(0,15)+'\\u2026':name;sp.append(document.createTextNode(' '+disp));}}";
		$js .= "});},80);";
		return $js;
	}

	/**
	 * JS de la fenetre d'ouverture de caisse (cashcontrol_card.php?action=create&contextpage=takepos). Avec plusieurs
	 * terminaux, le coeur n'y preselectionne aucun terminal ; une ouverture saisie pour un autre terminal ne compte pas
	 * pour cette caisse, qui rouvre alors la fenetre a chaque chargement, en boucle. Le terminal de la session est passe
	 * dans l'URL (preselection native par GETPOST) et c'est le seul laisse dans la liste.
	 *
	 * L'ouverture automatique part au chargement de index.php, avant ce script (charge avec le panier) : l'iframe deja
	 * ouverte est corrigee a la volee, les ouvertures suivantes passent par l'evenement cbox_complete de colorbox.
	 *
	 * @param int $term Terminal de la session TakePOS
	 * @return string   JS
	 */
	private function cashControlTerminalJs($term)
	{
		$js = "window.advtpCashTerm=".((int) $term).";";
		$js .= "if(!window.advtpCashFix){window.advtpCashFix=function(){";
		$js .= "var f=jQuery('#colorbox iframe').get(0);if(!f||!/cashcontrol_card\\.php/.test(f.src||''))return;";
		$js .= "if(!f.advtpCashLock){f.advtpCashLock=1;f.addEventListener('load',function(){window.advtpCashLockSel(f);});}";
		// Formulaire de depart sans terminal : recharge avec celui de la caisse, que le coeur preselectionne (GETPOST).
		$js .= "if(/[?&]action=create/.test(f.src)&&!/[?&]posnumber=/.test(f.src)){f.src=f.src+'&posmodule=takepos&posnumber='+window.advtpCashTerm;return;}";
		$js .= "window.advtpCashLockSel(f);};";
		// Seul le terminal de la caisse reste dans la liste (l'etape suivante n'a plus de liste : rien a faire).
		$js .= "window.advtpCashLockSel=function(f){try{var d=f.contentDocument,s=d&&d.getElementById('posnumber');if(!s||s.tagName!=='SELECT')return;";
		$js .= "var t=String(window.advtpCashTerm);if(!s.querySelector('option[value=\"'+t+'\"]'))return;";
		$js .= "Array.prototype.slice.call(s.options).forEach(function(o){if(o.value!==t){o.parentNode.removeChild(o);}});s.value=t;";
		$js .= "var w=f.contentWindow;if(w&&w.jQuery){w.jQuery(s).trigger('change');}}catch(e){}};";
		$js .= "jQuery(document).on('cbox_complete',function(){window.advtpCashFix();});}";
		$js .= "window.advtpCashFix();";
		return $js;
	}

	/**
	 * JS des fenetres de la caisse (colorbox en iframe, tailles fixes en % dans le coeur).
	 * - $fit : les fenetres du controle de caisse (ouverture, cloture, rapport) prennent la taille de leur contenu, a
	 *   chaque chargement de l'iframe (etape suivante comprise), dans la limite de 95 % x 90 % de l'ecran ;
	 * - $esc : Echap ferme la fenetre meme quand le clavier est dans l'iframe (colorbox ne l'ecoute que sur la page).
	 *   Une touche deja traitee dans l'iframe (liste deroulante, boite de confirmation : preventDefault) est laissee.
	 * Pose une fois ; la fenetre deja ouverte au chargement (ouverture de caisse automatique) est traitee aussitot.
	 *
	 * @param bool $fit Ajuster la taille des fenetres du controle de caisse
	 * @param bool $esc Fermer par Echap
	 * @return string   JS
	 */
	private function popupJs($fit, $esc)
	{
		$js = "window.advtpPopFit=".($fit ? 1 : 0).";window.advtpPopEsc=".($esc ? 1 : 0).";";
		$js .= "if(!window.advtpPopBound){window.advtpPopBound=1;";
		$js .= "window.advtpPopResize=function(f){try{var d=f.contentDocument,b=d&&d.body;if(!b)return;";
		// Les menus de Dolibarr sont encore affiches au chargement de l'iframe : le coeur ne les masque qu'ensuite
		// (lib_head.js.php, page dans une iframe). Ils sont masques le temps des mesures pour ne pas les compter.
		$js .= "var hide=function(){var l=[].slice.call(d.querySelectorAll('.side-nav-vert,.side-nav,.websitebar'));l.forEach(function(e){e.advtpOd=e.style.display;e.style.display='none';});";
		$js .= "return function(){l.forEach(function(e){e.style.display=e.advtpOd;});};};";
		// Largeur naturelle du contenu : le corps en inline-block se reduit a son contenu le temps de la mesure.
		$js .= "var rs=hide(),od=b.style.display;b.style.display='inline-block';var w=Math.ceil(b.getBoundingClientRect().width)+30;b.style.display=od;rs();";
		$js .= "var mw=Math.round(window.innerWidth*0.95),mh=Math.round(window.innerHeight*0.9);w=Math.min(mw,Math.max(480,w));";
		$js .= "jQuery.colorbox.resize({innerWidth:w});";
		$js .= "setTimeout(function(){var rs=hide(),h=Math.ceil(d.documentElement.scrollHeight)+10;rs();jQuery.colorbox.resize({innerWidth:w,innerHeight:Math.min(mh,Math.max(160,h))});},60);";
		$js .= "}catch(e){}};";
		$js .= "window.advtpPopAttach=function(f){var d,p='';try{d=f.contentDocument;p=f.contentWindow.location.pathname;}catch(e){return;}if(!d||!d.documentElement)return;";
		$js .= "if(window.advtpPopEsc&&!d.advtpEsc){d.advtpEsc=1;d.addEventListener('keydown',function(e){if((e.key==='Escape'||e.keyCode===27)&&!e.defaultPrevented){jQuery.colorbox.close();}});}";
		$js .= "if(window.advtpPopFit&&/\\/compta\\/cashcontrol\\/(cashcontrol_card|report)\\.php$/.test(p)){window.advtpPopResize(f);}};";
		$js .= "window.advtpPopHook=function(){var f=jQuery('#colorbox iframe').get(0);if(!f)return;";
		$js .= "if(!f.advtpPopLoad){f.advtpPopLoad=1;f.addEventListener('load',function(){window.advtpPopAttach(f);});}";
		$js .= "if(f.contentDocument&&f.contentDocument.readyState==='complete'){window.advtpPopAttach(f);}};";
		$js .= "jQuery(document).on('cbox_complete',function(){window.advtpPopHook();});}";
		$js .= "window.advtpPopHook();";
		return $js;
	}

	/**
	 * JS de l'indicateur de statut de la caisse du jour, a droite du nom du terminal : « non ouverte » (clic = ouvrir la
	 * caisse), « ouverte » (clic = rapport de caisse) ou « cloturee » (clic = fiche du controle de caisse, ou se trouve le
	 * bouton Rouvrir du coeur). Recalcule a chaque rendu du panier. La derniere ouverture du jour fait foi.
	 *
	 * @param int $term Terminal de la session TakePOS
	 * @return string   JS
	 */
	private function cashStatusJs($term)
	{
		global $conf, $langs;
		require_once DOL_DOCUMENT_ROOT.'/core/lib/date.lib.php'; // dol_get_first_hour(), pas toujours charge par invoice.php
		$langs->load('advancedtakepos@advancedtakepos');
		$rowid = 0;
		$status = -1;
		$sql = "SELECT rowid, status FROM ".MAIN_DB_PREFIX."pos_cash_fence";
		$sql .= " WHERE entity = ".((int) $conf->entity)." AND posnumber = '".$this->db->escape((string) $term)."'";
		$sql .= " AND date_creation > '".$this->db->idate(dol_get_first_hour(dol_now()))."'";
		$sql .= " ORDER BY rowid DESC";
		$resql = $this->db->query($sql.$this->db->plimit(1));
		if ($resql && ($obj = $this->db->fetch_object($resql))) {
			$rowid = (int) $obj->rowid;
			$status = (int) $obj->status;
		}
		if ($status < 0) {
			$state = 'none';
			$label = $langs->transnoentitiesnoconv('AdvTakeposCashStatusNone');
			$title = $langs->transnoentitiesnoconv('AdvTakeposCashStatusNoneHelp');
			$onclick = 'ControlCashOpening();';
			$icon = 'fa-exclamation-triangle';
		} elseif ($status == 0) {
			$state = 'open';
			$label = $langs->transnoentitiesnoconv('AdvTakeposCashStatusOpen');
			$title = $langs->transnoentitiesnoconv('AdvTakeposCashStatusOpenHelp');
			$onclick = 'CashReport('.$rowid.');';
			$icon = 'fa-lock-open';
		} else {
			$state = 'closed';
			$label = $langs->transnoentitiesnoconv('AdvTakeposCashStatusClosed');
			$title = $langs->transnoentitiesnoconv('AdvTakeposCashStatusClosedHelp');
			// Fiche de la cloture (Rouvrir, Imprimer) : pas CloseCashFence(), qui ouvre le formulaire de cloture.
			$onclick = 'advtpCashView('.$rowid.');';
			$icon = 'fa-lock';
		}
		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
		// Place apres le bloc du terminal, pas dans ce bloc : le lien du terminal y flotte et le badge se calait en haut
		// de la barre. Hors du bloc, il est centre dans la barre comme les autres elements.
		// Pastille recalculee quand une fenetre du controle de caisse (ouverture, cloture, fiche, rapport) se ferme : la
		// cloture et la reouverture se font dans la fenetre, sans nouveau rendu du panier.
		$js = "if(!window.__advtpCashRefresh){window.__advtpCashRefresh=1;";
		$js .= "jQuery(document).on('cbox_complete',function(){window.__advtpCashBox=/cashcontrol/.test(jQuery('#colorbox iframe').attr('src')||'');});";
		$js .= "jQuery(document).on('cbox_closed',function(){if(window.__advtpCashBox){window.__advtpCashBox=false;window.__advtpCashReload=1;if(typeof Refresh==='function'){Refresh();}}});";
		$js .= "window.advtpCashView=function(id){jQuery.colorbox({href:".json_encode(DOL_URL_ROOT.'/compta/cashcontrol/cashcontrol_card.php?contextpage=takepos&id=')."+parseInt(id,10),width:'90%',height:'90%',transition:'none',iframe:'true'});};}";
		// Etat different de celui du chargement de la page, fenetre fermee : la page est rechargee, car les boutons d'action
		// (Rapport, Cloturer la caisse) sont generes au chargement selon l'etat de la caisse.
		$js .= "if(window.__advtpCashState0===undefined){window.__advtpCashState0='".$state."';}";
		$js .= "else if(window.__advtpCashReload&&window.__advtpCashState0!=='".$state."'){window.__advtpCashReload=0;location.reload();}";
		$js .= "window.__advtpCashReload=0;";
		$js .= "(function(){var th=jQuery('a.topnav-terminalhour').first();if(!th.length){return;}";
		$js .= "var b=jQuery('#advtpCashState');if(!b.length){b=jQuery('<span id=\"advtpCashState\" class=\"advtp-cashstate\" role=\"button\"></span>');var hb=th.parent('.inline-block');(hb.length?hb:th).after(b);}";
		$js .= "b.attr('class','advtp-cashstate advtp-cashstate-".$state."').attr('title',".json_encode($title, $flags).").empty()";
		$js .= ".append(jQuery('<span class=\"fa ".$icon."\"></span>'),jQuery('<span></span>').text(".json_encode($label, $flags)."));";
		$js .= "b.off('click.advtp').on('click.advtp',function(e){e.preventDefault();e.stopPropagation();".$onclick."});})();";
		return $js;
	}

	/**
	 * JS du verrou des boutons de ligne (colonne .div2 : Qte, Prix, Remise ligne, Description, C, corbeille) quand la
	 * vente affichee n'est plus un brouillon. Ecouteur pose une fois en phase de capture : il arrete le clic avant
	 * les onclick du coeur et des popups du module ; l'etat est remis a jour a chaque rendu d'invoice.php.
	 *
	 * @param Facture|null $object Vente affichee
	 * @return string              JS
	 */
	private function lockedLinesJs($object)
	{
		global $langs;
		$locked = (is_object($object) && !empty($object->id) && (int) $object->status != Facture::STATUS_DRAFT);
		$msg = '';
		if ($locked) {
			$langs->load('advancedtakepos@advancedtakepos');
			$msg = $langs->transnoentitiesnoconv('AdvTakeposLockedSale', $object->ref);
		}
		$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
		$js = "window.advtpLocked=".($locked ? 'true' : 'false').";window.advtpLockedMsg=".json_encode($msg, $flags).";";
		$js .= "jQuery('.div2').toggleClass('advtp-locked',window.advtpLocked);";
		$js .= "if(!window.advtpLockGuard){window.advtpLockGuard=1;";
		$js .= "document.addEventListener('click',function(e){if(!window.advtpLocked||!e.target||!e.target.closest){return;}";
		$js .= "var b=e.target.closest('.div2 button');if(!b){return;}e.preventDefault();e.stopPropagation();";
		$js .= "var ov=document.getElementById('advtpLockBox');if(!ov){jQuery('body').append('<div id=\"advtpLockBox\" class=\"advtp-overlay\"><div class=\"advtp-card\"><div id=\"advtpLockTxt\" style=\"font-size:1.15em;margin-bottom:14px;\"></div><button type=\"button\" class=\"advtp-num advtp-ok\" id=\"advtpLockOk\">OK</button></div></div>');";
		$js .= "jQuery(document).on('click','#advtpLockOk,#advtpLockBox',function(ev){if(ev.target===this){jQuery('#advtpLockBox').hide();}});}";
		$js .= "jQuery('#advtpLockTxt').text(window.advtpLockedMsg);jQuery('#advtpLockBox').css('display','flex');},true);}";
		// Clic sur un PRODUIT (vignette, pas une categorie) pendant qu'une vente reglee est affichee : le coeur refuse l'ajout en
		// silence et reaffiche la vente reglee. Fenetre d'explication, avec « Nouvelle vente avec cet article » : meme appel
		// que New() du coeur pour une vente payee (invoice.php?action=delete&place=...), puis le clic d'origine sur ce produit.
		if ($locked) {
			$addmsg = $langs->transnoentitiesnoconv('AdvTakeposLockedAdd', $object->ref);
			$js .= "window.advtpLockedAddMsg=".json_encode($addmsg, $flags).";";
		}
		$langs->load('advancedtakepos@advancedtakepos');
		$js .= "window.advtpLockedNewLbl=".json_encode($langs->transnoentitiesnoconv('AdvTakeposLockedNew'), $flags).";";
		// « Fermer » (cle du module) et non 'Close' du coeur, traduit « Cloturer » : ambigu en caisse (cloture de caisse).
		$js .= "window.advtpLockedCloseLbl=".json_encode($langs->transnoentitiesnoconv('AdvTakeposPuClose'), $flags).";";
		$js .= "window.advtpLockedTok=".json_encode(currentToken(), $flags).";";
		$js .= "if(!window.advtpLockClick&&typeof window.ClickProduct==='function'){window.advtpLockClick=1;var advtpOrigCP=window.ClickProduct;";
		$js .= "window.ClickProduct=function(position){var a=arguments,self=this;";
		$js .= "var iscat=jQuery('#prodiv'+position).data('iscat')==1;";
		$js .= "if(!window.advtpLocked||iscat){return advtpOrigCP.apply(self,a);}";
		$js .= "if(!document.getElementById('advtpLockAdd')){jQuery('body').append('<div id=\"advtpLockAdd\" class=\"advtp-overlay\"><div class=\"advtp-card\"><div id=\"advtpLockAddTxt\" style=\"font-size:1.15em;margin-bottom:14px;\"></div>'";
		$js .= "+'<button type=\"button\" class=\"advtp-num advtp-ok\" id=\"advtpLockAddNew\"></button><button type=\"button\" class=\"advtp-num\" id=\"advtpLockAddClose\"></button></div></div>');";
		$js .= "jQuery(document).on('click','#advtpLockAddClose,#advtpLockAdd',function(ev){if(ev.target===this){jQuery('#advtpLockAdd').hide();}});}";
		$js .= "jQuery('#advtpLockAddTxt').text(window.advtpLockedAddMsg||window.advtpLockedMsg);jQuery('#advtpLockAddNew').text(window.advtpLockedNewLbl);jQuery('#advtpLockAddClose').text(window.advtpLockedCloseLbl);";
		// invoiceid (global du coeur) remis a 0 : sinon un Refresh() suivant ramenerait la vente reglee (cf. d4045ff).
		$js .= "jQuery('#advtpLockAddNew').off('click').on('click',function(){jQuery('#advtpLockAdd').hide();window.invoiceid=0;";
		$js .= "jQuery('#poslines').load('invoice.php?action=delete&token='+encodeURIComponent(window.advtpLockedTok)+'&place='+encodeURIComponent((typeof place!=='undefined')?place:0),function(){";
		$js .= "jQuery('#idcustomer').val('');if(typeof ClearSearch==='function'){ClearSearch(false);}window.advtpLocked=false;advtpOrigCP.apply(self,a);});});";
		$js .= "jQuery('#advtpLockAdd').css('display','flex');};}";
		return $js;
	}

	/**
	 * JS qui ajoute un onglet orange pour le panier fractionne de la caisse ((PROV-POS<n>-SPLIT)) quand il contient
	 * des lignes. « Fractionner la vente » y deplace des lignes, mais le coeur ne liste que les paniers (PROV-POS<n>-0...) :
	 * une vente fractionnee abandonnee devient invisible, pour tous les utilisateurs de la caisse.
	 *
	 * @param int $currentid Facture affichee (onglet selectionne si c'est le panier fractionne)
	 * @return string        JS (vide si rien a afficher)
	 */
	private function splitTabJs($currentid)
	{
		global $langs;
		$term = empty($_SESSION['takeposterminal']) ? '' : (string) $_SESSION['takeposterminal'];
		if ($term === '') {
			return '';
		}
		$sql = "SELECT f.rowid, f.datec, f.total_ttc, (SELECT COUNT(*) FROM ".MAIN_DB_PREFIX."facturedet as d WHERE d.fk_facture = f.rowid) as nb";
		$sql .= " FROM ".MAIN_DB_PREFIX."facture as f";
		$sql .= " WHERE f.entity IN (".getEntity('invoice').") AND f.fk_statut = 0";
		$sql .= " AND f.ref = '(PROV-POS".$this->db->escape($term)."-SPLIT)'";
		$resql = $this->db->query($sql);
		$o = $resql ? $this->db->fetch_object($resql) : null;
		if (!$o || (int) $o->nb == 0) {
			return '';
		}
		$langs->load('advancedtakepos@advancedtakepos');
		global $conf;
		$label = price(price2num($o->total_ttc, 'MT'), 0, $langs, 1, -1, -1, $conf->currency);
		$title = $langs->transnoentitiesnoconv('AdvTakeposSplitTabTitle', dol_print_date($this->db->jdate($o->datec), 'dayhour', 'tzuser'), (int) $o->nb);
		$cls = ((int) $o->rowid == (int) $currentid) ? 'basketselected' : 'basketnotselected';
		$html = '<a class="valignmiddle advtp-splitcart" title="'.dol_escape_htmltag($title).'" onclick="place=\'SPLIT\'; invoiceid=\''.((int) $o->rowid).'\'; Refresh();">';
		$html .= '<span class="'.$cls.' advtp-splittab"><span class="fa fa-cut paddingright"></span>'.dol_escape_htmltag($label).'</span></a>';
		// setTimeout : apres le script d'invoice.php qui reconstruit #shoppingcart ; avant le bouton « nouveau panier ».
		$js = "setTimeout(function(){var sc=jQuery('#shoppingcart');if(!sc.length||sc.find('.advtp-splitcart').length){return;}";
		$js .= "var h=".json_encode($html, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP).";var plus=sc.find('a').filter(function(){return /invoiceid=0/.test(jQuery(this).attr('onclick')||'');}).last();";
		$js .= "if(plus.length){plus.before(h);}else{sc.append(h);}},90);";
		return $js;
	}

	/**
	 * JS des popups fiche produit / fiche tiers : ouverture de la vraie fiche Dolibarr dans le
	 * colorbox natif de TakePOS (celui de FreeZone), en mode popup du coeur (dol_openinpopup :
	 * la fiche se rend sans menu haut ni menu gauche). Autonome : aucune dependance a un autre module.
	 *
	 * @param  CommonObject|null $object    La facture TakePOS en cours
	 * @param  bool              $prodpopup Icones produit (vignettes + lignes + touche F2)
	 * @param  bool              $socpopup  Icone tiers (uniquement si un vrai client est choisi)
	 * @return string                       JS
	 */
	private function cardPopupJs($object, $prodpopup, $socpopup)
	{
		$js = '';

		// Bloc une fois : ouverture + ecouteur de clic + touche F2.
		$js .= "if(!window.advtpOpenCard){window.advtpOpenCard=function(u,t,onclosed){";
		$js .= "u+=(u.indexOf('?')>=0?'&':'?')+'dol_hide_topmenu=1&dol_hide_leftmenu=1&dol_openinpopup=advtpcard';";
		$js .= "if(window.jQuery&&jQuery.colorbox){jQuery.colorbox({href:u,width:'92%',height:'94%',transition:'none',iframe:true,title:t||'',onClosed:onclosed||null});}";
		$js .= "else{window.open(u,'_blank');}};";
		// Ecouteur en phase CAPTURE : il court AVANT les onclick natifs (ClickProduct de la vignette,
		// selection de la ligne) ; un delegue classique arriverait apres et le produit serait ajoute.
		$js .= "document.addEventListener('click',function(e){var t=e.target;";
		$js .= "while(t&&t!==document){if(t.classList&&t.classList.contains('advtp-cardlink'))break;t=t.parentNode;}";
		$js .= "if(!t||t===document)return;e.preventDefault();e.stopPropagation();";
		$js .= "var u=t.getAttribute('data-advtp-url');if(u){window.advtpOpenCard(u,t.getAttribute('data-advtp-title')||'',";
		$js .= "t.getAttribute('data-advtp-refresh')?function(){if(typeof Refresh==='function'){Refresh();}}:null);}},true);";
		if ($prodpopup) {
			// F2 : fiche du produit de la ligne selectionnee (selectedline est le global TakePOS).
			$js .= "document.addEventListener('keydown',function(e){if(e.key!=='F2')return;";
			$js .= "if(typeof selectedline==='undefined'||!selectedline)return;";
			$js .= "var m=window.advtpLineProd&&window.advtpLineProd[selectedline];";
			$js .= "if(m){e.preventDefault();window.advtpOpenCard(m.u,m.t);}});";
		}
		$js .= "window.__advtpCardReady=1;}";

		// Lignes du ticket : mappe rowid de ligne -> fiche produit, puis pose l'icone dans la description.
		// La carte sert aussi a F2 ; reconstruite a chaque Refresh (les lignes viennent d'etre re-rendues).
		if ($prodpopup) {
			$map = array();
			if (is_object($object) && !empty($object->id)) {
				$sql = "SELECT d.rowid, d.fk_product, p.label FROM ".MAIN_DB_PREFIX."facturedet as d";
				$sql .= " INNER JOIN ".MAIN_DB_PREFIX."product as p ON p.rowid = d.fk_product";
				$sql .= " WHERE d.fk_facture = ".((int) $object->id)." AND d.fk_product > 0";
				$resql = $this->db->query($sql);
				if ($resql) {
					while ($o = $this->db->fetch_object($resql)) {
						$map[(int) $o->rowid] = array(
							'u' => $this->productCardUrlPrefix().(int) $o->fk_product,
							't' => (string) $o->label,
						);
					}
				}
			}
			$js .= "window.advtpLineProd=".json_encode($map, JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG | JSON_HEX_AMP).";";
			// Pas d'icone ajoutee : la REFERENCE (le <b> de la cellule description) devient cliquable, et le
			// picto info NATIF (classfortooltip) ouvre la popup au clic — son info-bulle de survol est conservee.
			// Le reste de la ligne garde son role natif : selectionner.
			// Avec TAKEPOS_SHOW_N_FIRST_LINES, le coeur ecrit la ligne autrement : picto produit puis libelle en texte
			// simple, sans reference en gras ; le picto info qui peut suivre est celui de la DESCRIPTION. Le lien se
			// pose alors sur le picto produit et sur le libelle.
			$nfirstlines = getDolGlobalString('TAKEPOS_SHOW_N_FIRST_LINES') ? 1 : 0;
			$js .= "setTimeout(function(){for(var id in window.advtpLineProd){var tr=document.getElementById(id);if(!tr)continue;";
			$js .= "var td=jQuery(tr).find('td').first();if(!td.length||td.find('.advtp-cardlink').length)continue;";
			$js .= "var m=window.advtpLineProd[id];";
			if ($nfirstlines) {
				$js .= "var pic=null,lab=null,first=null,ns=td[0].childNodes;";
				$js .= "for(var k=0;k<ns.length;k++){var n=ns[k];if(n.nodeType===1&&n.tagName==='BR')break;";
				$js .= "if(n.nodeType===1&&!pic&&/(^|\\s)fa-/.test(n.className||'')){pic=n;continue;}";
				$js .= "if(pic&&n.nodeType===3&&n.nodeValue.trim()!==''){if(!first)first=n;if(n.nodeValue.trim()===(m.t||'').trim()){lab=n;break;}}}";
				$js .= "lab=lab||first;";
				$js .= "if(pic){jQuery(pic).addClass('advtp-cardlink advtp-natinfo').attr('data-advtp-url',m.u).attr('data-advtp-title',m.t||'');}";
				$js .= "if(lab){var sp=document.createElement('span');sp.className='advtp-cardlink advtp-ref';sp.setAttribute('data-advtp-url',m.u);sp.setAttribute('data-advtp-title',m.t||'');";
				$js .= "lab.parentNode.insertBefore(sp,lab);sp.appendChild(lab);}";
			} else {
				$js .= "var ref=td.find('b').first();if(ref.length){ref.addClass('advtp-cardlink advtp-ref').attr('data-advtp-url',m.u).attr('data-advtp-title',m.t||'');}";
				$js .= "var ni=td.find('.classfortooltip').first();if(ni.length){ni.addClass('advtp-cardlink advtp-natinfo').attr('data-advtp-url',m.u).attr('data-advtp-title',m.t||'');}";
			}
			$js .= "}},60);";
		}

		// Tiers : icone apres la zone client, UNIQUEMENT si un vrai client est choisi (pas le client
		// par defaut du terminal). Retiree puis re-posee a chaque Refresh : elle disparait d'elle-meme
		// quand la vente revient au client par defaut.
		if ($socpopup) {
			$js .= "jQuery('#advtp-sinfo').remove();";
			$realsoc = (is_object($object) && !empty($object->socid)) ? (int) $object->socid : 0;
			if ($realsoc > 0 && $realsoc != $this->terminalDefaultSocid()) {
				$sname = '';
				$sclient = 0;
				$resql = $this->db->query("SELECT nom, client FROM ".MAIN_DB_PREFIX."societe WHERE rowid = ".((int) $realsoc));
				if ($resql && ($o = $this->db->fetch_object($resql))) {
					$sname = (string) $o->nom;
					$sclient = (int) $o->client;
				}
				global $user, $langs;
				$langs->load('advancedtakepos@advancedtakepos');
				// Onglet d'ouverture (ADVANCEDTAKEPOS_THIRDPARTY_CARD_TAB). L'onglet Client n'existe que pour un client ou
				// un prospect : sinon, fiche du tiers.
				$stabs = self::thirdpartyCardTabs();
				$stab = getDolGlobalString('ADVANCEDTAKEPOS_THIRDPARTY_CARD_TAB', 'card');
				if (!isset($stabs[$stab]) || ($stab == 'customer' && !in_array($sclient, array(1, 2, 3)))) {
					$stab = 'card';
				}
				$surl = DOL_URL_ROOT.$stabs[$stab].$realsoc;
				if ($stab == 'card' && $user->hasRight('societe', 'creer')) {
					// Fiche en edition ; le formulaire renvoie ensuite sur la fiche, toujours sans menus (formObjectOptions).
					$surl .= '&action=edit&advtpback=1&backtopage='.urlencode(DOL_URL_ROOT.'/societe/card.php?socid='.$realsoc.'&dol_openinpopup=advtpcard');
				}
				$flags = JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP;
				$js .= "setTimeout(function(){if(jQuery('#advtp-sinfo').length===0){";
				$sbtn = dol_escape_js(dol_escape_htmltag($langs->transnoentitiesnoconv('AdvTakeposCustomerCardBtn')));
				$js .= "jQuery('#customerandsales').after('<span id=\"advtp-sinfo\" class=\"advtp-sinfo advtp-cardlink\" role=\"button\" data-advtp-refresh=\"1\"><span class=\"fa fa-address-card\"></span><span class=\"advtp-sinfo-txt\">".$sbtn."</span></span>');";
				// Icone seule : « Fiche » et le nom du client en info-bulle (et pour les lecteurs d'ecran).
				$stitle = $langs->transnoentitiesnoconv('AdvTakeposCustomerCardBtn').' : '.$sname;
				$js .= "jQuery('#advtp-sinfo').attr('data-advtp-url',".json_encode($surl, $flags).").attr('data-advtp-title',".json_encode($sname, $flags).").attr('title',".json_encode($stitle, $flags).").attr('aria-label',".json_encode($stitle, $flags).");}},80);";
			}
		}

		return $js;
	}

	/**
	 * CSS injecte une fois : styles du port (productstock/productpublicprice) + police reduite
	 * + niveau dans le titre + correctif pleine largeur quand les categories sont masquees.
	 *
	 * @return string CSS sur une ligne (echappe pour insertion JS)
	 */
	private function buildCss()
	{
		$css = '';
		// Hauteur de l'ecran de caisse : le coeur additionne un en-tete d'au moins 52 px, une rangee haute de 45 % - 50 px
		// avec 9 px de marge interne, et une rangee basse de 55 % : 11 px de trop, rognes en bas (bas des vignettes coupe,
		// en plein ecran comme hors plein ecran). La rangee haute retire donc 61 px (52 + 9) : tout tient dans la fenetre.
		$css .= '@media screen and (min-width:768px){body .row1withhead{height:calc(45% - 61px);}}';
		// Libelles des vignettes : un mot long (ACCESSOIRES, Historique_Kezia) passe a la ligne au lieu d'etre coupe a droite
		// quand les vignettes sont etroites (ecran plus dense, fenetre reduite).
		$css .= '.div4 .wrapper .description,.div5 .wrapper2 .description{overflow-wrap:anywhere;hyphens:auto;}';
		// Boutons d'action (Historique, Produit non predefini...) : le coeur leur donne 12 px de marge tout autour, et le
		// texte (icone + 2 lignes) debordait par le bas des que la case descendait sous 60 px (ELO hors plein ecran), et
		// « Produit/service » par la droite dans une case etroite. Le contenu reste centre ; si ca ne suffit pas,
		// js/posui.js.php met l'icone a cote du texte puis reduit la police.
		$css .= '@media screen and (min-width:768px){.div3 button.actionbutton:not(.advtp-pay){padding:3px 4px;}}';
		$css .= '.div3 button.actionbutton .trunc{overflow-wrap:anywhere;}';
		$css .= '.div2 button.advtp-fit1 .trunc,.div3 button.advtp-fit1 .trunc{display:inline;}';
		$css .= '.div2 button.advtp-fit2,.div3 button.advtp-fit2{font-size:.88em !important;line-height:1.1 !important;}';
		$css .= '.div2 button.advtp-fit3,.div3 button.advtp-fit3{font-size:.78em !important;line-height:1.05 !important;}';
		// Badge stock : coin haut-gauche, 2 lignes (local / total), compact, borne a 45% : jamais de chevauchement.
		// Polices ALIGNEES sur celles du prix : ligne 1 (local) = taille du prix de vente ; ligne 2 (total) = taille du prix public.
		// Badge stock ALIGNE sur le prix (2em) : ligne 1 (local) = 2em comme le prix de vente ; ligne 2 (total)
		// = 0.85em, comme le prix public. Meme structure => meme HAUTEUR que le badge prix.
		// Meme padding (4px 6px) et meme line-height (1.05) que le badge prix ci-dessous => hauteurs identiques.
		$css .= '.productstock{position:absolute;top:5px;left:5px;max-width:46%;overflow:hidden;text-align:center;line-height:1.05;white-space:nowrap;background:var(--colorbackhmenu1);color:var(--colortextbackhmenu);font-size:2em;padding:4px 6px;border-radius:2px;opacity:0.9;z-index:5;}';
		// Cas 2 lignes : display:block, STRICTEMENT la meme structure que .productpublicprice (2e ligne du prix) ;
		// cas 1 ligne (prix sans public) : span INLINE, tout reste sur la ligne 1 comme le prix.
		$css .= '.productstock .advtp-stocktotal{display:block;opacity:0.9;font-size:0.85em;}';
		$css .= '.productstock .advtp-stockinline{opacity:0.9;font-size:0.85em;}';
		// Prix (coin haut-droite) : meme line-height que le stock ; borne a 55% (44+55 => pas de chevauchement).
		$css .= '.productprice{max-width:55%;text-align:right;line-height:1.05;}';
		// En disposition etroite la vignette devient une ligne : le badge prix, en position absolue a
		// droite, recouvrait la fin du libelle (et l icone de fiche produit qui le suit). On borne donc
		// le libelle pour lui reserver la gouttiere du badge, avec des points de suspension au besoin.
		$css .= '@media screen and (max-width:767px){[id^="prodivdesc"]{max-width:calc(100% - 165px);overflow:hidden;text-overflow:ellipsis;}}';
		// Prix public + % : 2e ligne sous le prix de vente, sur UNE SEULE ligne (nowrap) pour que le badge prix
		// ait exactement 2 lignes, comme le badge stock => meme hauteur par construction (pas de mesure au pixel).
		$css .= '.productpublicprice{display:block;font-size:0.85em;opacity:0.95;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;}';
		$css .= '.advtp-strike{text-decoration:line-through;opacity:0.8;}';
		// Statut de la caisse du jour, a droite du nom du terminal (option ADVANCEDTAKEPOS_CASH_STATUS).
		// Pastille de la hauteur du bouton client, centree dans la barre, icone + libelle.
		$css .= '.advtp-cashstate{display:inline-block;vertical-align:middle;box-sizing:border-box;height:30px;line-height:28px;margin:0 6px 0 2px;padding:0 12px 0 10px;border:1px solid rgba(255,255,255,.35);border-radius:15px;font-size:0.9em;font-weight:bold;color:#fff;cursor:pointer;white-space:nowrap;}';
		$css .= '.advtp-cashstate .fa{margin-right:6px;}.advtp-cashstate:hover{filter:brightness(1.12);}';
		// Fil d'Ariane des categories : bandeau en tete de la zone des categories, vignettes reduites d'autant.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CATEGORY_BREADCRUMB') == 1) {
			$css .= '.advtp-crumb{box-sizing:border-box;height:34px;line-height:34px;padding:0 8px;overflow:hidden;white-space:nowrap;text-overflow:ellipsis;background:var(--colorbackhmenu1);color:var(--colortextbackhmenu);font-size:15px;}';
			$css .= '.advtp-crumb-seg{cursor:pointer;padding:0 3px;}.advtp-crumb-seg:hover{text-decoration:underline;}.advtp-crumb-cur{font-weight:bold;}.advtp-crumb-leaf{cursor:default;text-decoration:none !important;}';
			$css .= '.advtp-crumb-sep{opacity:.6;margin:0 3px;font-size:.75em;}';
			$css .= '@media screen and (min-width:768px){.div4.advtp-hascrumb .wrapper{height:calc((100% - 34px) / 3) !important;}}';
			$css .= '.div4 .wrapper.advtp-catactive{box-shadow:inset 0 0 0 4px var(--colorbackhmenu1);}';
		}
		// Pastille du nombre de produits trouves, apres le champ de recherche.
		$css .= '.advtp-searchcount{display:none;flex:0 0 auto;margin:0 4px;padding:2px 10px;border-radius:12px;background:#fff3e0;color:#5d4037;font-size:0.85em;font-weight:bold;white-space:nowrap;line-height:1.6;}';
		// Vignettes peintes a la couleur de leur categorie : le libelle suit la couleur du texte de la vignette.
		$css .= '.advtp-catcol .description_content,.advtp-catcol .catwatermark{color:inherit !important;}';
		$css .= '.advtp-cashstate-open{background:#2e7d32;}.advtp-cashstate-closed{background:#c62828;}.advtp-cashstate-none{background:#ef6c00;}';
		// Bouton client en pastille pleine (option ADVANCEDTAKEPOS_CUSTOMER_BUTTON) : bleu tant que la vente est sur le
		// client par defaut du terminal, blanc avec le nom quand un client est choisi. Meme hauteur que le statut de caisse.
		// Largeur bornee a 240 px (100 px dans le coeur, padding compris ici) : le nom reste lisible.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CUSTOMER_BUTTON') == 1) {
			$css .= '#customerandsales #customer,#customerandsales #contact{box-sizing:border-box;height:30px;line-height:28px;margin:10px 5px !important;padding:0 14px 0 12px !important;border:1px solid rgba(255,255,255,.35);border-radius:15px;background:#1976d2;color:#fff;font-weight:bold;max-width:240px !important;}';
			$css .= '#customerandsales.advtp-cust-set #customer,#customerandsales.advtp-cust-set #contact{background:#fff;color:var(--colorbackhmenu1);border-color:#fff;}';
			$css .= '#customerandsales #customer:hover,#customerandsales #contact:hover{filter:brightness(1.1);}';
		}
		$css .= '.advtp-promoline{white-space:normal;line-height:1.15;font-weight:bold;}';
		// Description des lignes repliee : lien sous le nom du produit, description depliee en dessous.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_FOLD') == 1) {
			$css .= '#poslines .advtp-ldesc-tg{display:inline-block;box-sizing:border-box;margin-left:6px;width:20px;height:20px;line-height:17px;text-align:center;border-radius:50%;border:1.5px solid var(--advtp-cellline,#1976d2);font-size:11px;font-weight:700;color:var(--advtp-cellline,#1976d2);cursor:pointer;user-select:none;vertical-align:1px;}';
			$css .= '#poslines .advtp-ldesc-tg:hover{background:rgba(25,118,210,.12);}';
			$css .= '#poslines .advtp-ldesc-tg.advtp-ldesc-on{background:var(--advtp-cellline,#1976d2);color:#fff;}';
			$css .= '#poslines .advtp-ldesc{margin-top:4px;}#poslines .advtp-ldesc[hidden]{display:none !important;}';
		}
		// Lignes modifiables au clic : cellules reperables au survol, saisie dans la cellule.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_CLICK_EDIT') == 1) {
			$css .= '#poslines td.advtp-cell{cursor:text;}';
			$css .= '#poslines td.advtp-cell:hover{box-shadow:inset 0 -2px 0 var(--advtp-cellline,#1976d2);background:rgba(25,118,210,.07);}';
			$css .= '#poslines td.advtp-celldesc{cursor:pointer;position:relative;padding-right:30px !important;}';
			$css .= '#poslines .advtp-descbtn{position:absolute;top:50%;transform:translateY(-50%);right:6px;padding:4px;border-radius:4px;color:var(--advtp-cellline,#1976d2);opacity:.55;cursor:pointer;font-size:.95em;}';
			$css .= '#poslines .advtp-descbtn:hover{opacity:1;background:rgba(25,118,210,.1);}';
			$css .= '#poslines td.advtp-celledit{padding:2px !important;}';
			$css .= '#poslines input.advtp-cellinp{width:100%;min-width:64px;box-sizing:border-box;font:inherit;font-weight:700;text-align:right;padding:5px 8px !important;border:2px solid var(--advtp-cellline,#1976d2) !important;border-radius:5px !important;background:#fff !important;color:#000;outline:none;box-shadow:0 0 0 3px rgba(33,150,243,.3) !important;}';
		}
		// Tri des produits : bouton a droite du fil d'Ariane (sinon en haut de la zone produits), fenetre de choix.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_SORT') == 1) {
			$css .= '.advtp-hassort{position:relative;}.advtp-hassort > .advtp-crumb{padding-right:190px;}';
			$css .= '.advtp-sortbtn{position:absolute;top:4px;right:6px;z-index:6;box-sizing:border-box;max-width:180px;height:26px;padding:0 10px;border:1px solid rgba(255,255,255,.55);border-radius:13px;background:transparent;color:var(--colortextbackhmenu);font-size:13px;font-weight:600;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;cursor:pointer;}';
			$css .= '.advtp-sortbtn:not(.advtp-sortbtn-crumb){background:var(--colorbackhmenu1);}';
			$css .= '.advtp-sortbtn.advtp-sort-on{background:#fff;color:var(--colorbackhmenu1);border-color:#fff;}';
			$css .= '.advtp-sortcard{max-width:400px;}.advtp-sortlist{display:grid;grid-template-columns:1fr 1fr;gap:8px;}';
			$css .= '.advtp-sortopt{padding:14px 10px;font-size:1.05em;border:1px solid #ccc;border-radius:8px;background:#f4f4f4;color:#222;cursor:pointer;}';
			$css .= '.advtp-sortopt.advtp-sortopt-on{background:var(--colorbackhmenu1);color:#fff;border-color:var(--colorbackhmenu1);font-weight:700;}';
		}
		// Selection de plusieurs lignes : lignes cochees (contour et coche de la couleur de la caisse), bandeau au-dessus
		// des lignes, touches sans objet grisees, nombre de lignes sur Remise ligne et la corbeille.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_MULTISELECT') == 1) {
			$css .= '#poslines tr.posinvoiceline{-webkit-touch-callout:none;}';
			$css .= 'body.advtp-msel-on #poslines tr.posinvoiceline{cursor:pointer;user-select:none;}';
			// Cadre dessine dans chaque cellule (un contour de ligne passe sous la cellule du nom, en position relative).
			$css .= '#poslines tr.posinvoiceline.advtp-msel > td{box-shadow:inset 0 2px 0 var(--advtp-cellline,#1976d2),inset 0 -2px 0 var(--advtp-cellline,#1976d2) !important;}';
			$css .= '#poslines tr.posinvoiceline.advtp-msel > td:first-child{box-shadow:inset 3px 0 0 var(--advtp-cellline,#1976d2),inset 0 2px 0 var(--advtp-cellline,#1976d2),inset 0 -2px 0 var(--advtp-cellline,#1976d2) !important;}';
			$css .= '#poslines tr.posinvoiceline.advtp-msel > td:last-child{box-shadow:inset -2px 0 0 var(--advtp-cellline,#1976d2),inset 0 2px 0 var(--advtp-cellline,#1976d2),inset 0 -2px 0 var(--advtp-cellline,#1976d2) !important;}';
			$css .= '#poslines tr.posinvoiceline.advtp-msel > td{background-image:linear-gradient(rgba(25,118,210,.14),rgba(25,118,210,.14)) !important;}';
			$css .= '#poslines tr.posinvoiceline.advtp-msel > td:first-child::before{content:"✓";display:inline-block;width:18px;height:18px;line-height:18px;margin-right:6px;border-radius:50%;background:var(--advtp-cellline,#1976d2);color:#fff;font-size:12px;font-weight:700;text-align:center;vertical-align:1px;}';
			$css .= '.advtp-mselbar{display:flex;align-items:center;flex-wrap:wrap;gap:4px 12px;margin:0 0 6px;padding:6px 8px 6px 12px;border-radius:6px;background:var(--advtp-cellline,#1976d2);color:#fff;font-weight:700;}';
			$css .= '.advtp-mselbar-hint{flex:1;font-weight:400;font-size:.9em;opacity:.85;}';
			$css .= '.advtp-mselbar-x{border:0;border-radius:14px;padding:5px 12px;background:#fff;color:var(--advtp-cellline,#1976d2);font-weight:700;cursor:pointer;}';
			$css .= 'body.advtp-msel-multi #qty,body.advtp-msel-multi #price,body.advtp-msel-multi #advtpDescBtn{opacity:.3;filter:grayscale(1);cursor:not-allowed;}';
			$css .= 'body.advtp-msel-multi #reduction[data-advtp-n]::after,body.advtp-msel-multi #delete[data-advtp-n]::after{content:attr(data-advtp-n);display:inline-block;box-sizing:border-box;min-width:20px;height:20px;line-height:20px;margin-left:8px;padding:0 5px;border-radius:10px;background:#fff;color:var(--advtp-cellline,#1976d2);font-size:12px;font-weight:700;vertical-align:2px;}';
			$css .= 'body.advtp-msel-busy #poslines{opacity:.55;pointer-events:none;}';
		}
		// (Masquage Devise + elargissement dynamique de la zone client : geres en JS dans completeTakePosInvoiceHeader,
		//  car on doit MESURER la largeur liberee par les champs masques avant de la reporter sur la zone client.)
		// Niveau de prix dans la barre de titre : couleur claire du menu (le bandeau est sombre) sinon invisible.
		// Titres des colonnes du ticket centres. La cellule de description est exclue : elle porte le
		// bloc vendeur, qui doit rester a gauche. Selecteur plus specifique que la classe .right du
		// coeur, donc pas besoin de !important. Les valeurs des lignes gardent leur propre alignement.
		$css .= '#poslines tr.liste_titre > td:not(.linecoldescription){text-align:center;}';
		// Stock affiche dans la colonne quantite des lignes : le coeur met l icone en pictofixedwidth,
		// soit 19 px de largeur imposee plus 3 px de marge pour un glyphe minuscule, ce qui etire la
		// parenthese. On lui rend sa largeur naturelle : la parenthese passe de 35 a environ 22 px.
		$css .= '#poslines tr.posinvoiceline .opacitylow .pictofixedwidth{width:auto;padding-right:2px;}';
		$css .= '.advtakepos-level{display:inline-block;vertical-align:middle;padding:0 8px;font-weight:bold;color:var(--colortextbackhmenu);opacity:0.9;}';
		// Police ADAPTATIVE sur les vignettes : suit la largeur du viewport (donc de la vignette),
		// bornee pour rester lisible sans deborder. clamp(min, prefere-en-vw, max).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_SMALLER_FONT') == 1) {
			$css .= '[id^="prodesc"]{font-size:clamp(0.62rem,0.82vw,0.95rem) !important;line-height:1.15;overflow-wrap:anywhere;}';
		}
		// Vignettes sans photo : quand le catalogue n a pas d images, le coeur affiche un appareil photo barre
		// qui occupe la vignette et ne laisse au libelle qu une bande de 2 lignes en bas. On masque l image et
		// le libelle occupe toute la vignette, centre, sur ADVANCEDTAKEPOS_TILE_LINES lignes (4 par defaut),
		// sous les badges stock et prix. Desktop et tablette : en disposition etroite la vignette est une ligne.
		// Avec ADVANCEDTAKEPOS_TILES_PHOTOS, seules les vignettes sans photo restent en texte : celles qui ont une photo
		// (classe advtp-hasimg, voir onceJs) la montrent, en plein cadre pour une categorie (bannieres du site recadrees),
		// entiere au-dessus du libelle pour un produit ; libelle en bandeau de 2 lignes en bas.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_TILES_NO_IMAGE') == 1) {
			$lines = getDolGlobalInt('ADVANCEDTAKEPOS_TILE_LINES', 4);
			$nh = (getDolGlobalInt('ADVANCEDTAKEPOS_TILES_PHOTOS') == 1) ? ':not(.advtp-hasimg)' : '';
			$css .= '@media screen and (min-width:768px){';
			$css .= '.div4 .wrapper'.$nh.' .imgwrapper,.div5 .wrapper2'.$nh.' .imgwrapper{display:none !important;}';
			$css .= '.div4 .wrapper'.$nh.' .description,.div5 .wrapper2'.$nh.' .description{top:0;bottom:0;display:flex;align-items:center;justify-content:center;padding:2.6em 4px 4px;box-sizing:border-box;background:none;}';
			$css .= '.div4 .wrapper'.$nh.' .description{padding-top:4px;}';
			$css .= '.div4 .wrapper'.$nh.' .description_content,.div5 .wrapper2'.$nh.' .description_content{-webkit-line-clamp:'.$lines.';line-height:1.2;font-weight:bold;}';
			if ($nh) {
				$css .= '.div4 .wrapper.advtp-hasimg,.div5 .wrapper2.advtp-hasimg{overflow:hidden;}';
				$css .= '.div4 .wrapper.advtp-hasimg .imgwrapper,.div5 .wrapper2.advtp-hasimg[data-iscat="1"] .imgwrapper{display:block !important;position:absolute;inset:0;width:100%;height:100%;max-width:none;max-height:none;object-fit:cover;}';
				$css .= '.div5 .wrapper2.advtp-hasimg[data-iscat="0"] .imgwrapper{display:block !important;position:absolute;left:4px;right:4px;top:2.4em;bottom:3.1em;width:calc(100% - 8px);height:auto;max-width:none;max-height:none;object-fit:contain;}';
				$css .= '.div4 .wrapper.advtp-hasimg .description,.div5 .wrapper2.advtp-hasimg .description{top:auto;bottom:0;display:block;padding:3px 4px;box-sizing:border-box;background:rgba(255,255,255,.93);z-index:2;}';
				// Vignette peinte a la couleur de sa categorie : le bandeau garde cette couleur (et le contraste du texte).
				$css .= '.advtp-catcol.advtp-hasimg .description{background:inherit;}';
				$css .= '.div4 .wrapper.advtp-hasimg .description_content,.div5 .wrapper2.advtp-hasimg .description_content{-webkit-line-clamp:2;line-height:1.2;font-weight:bold;}';
				$css .= '.div5 .wrapper2.advtp-hasimg .productprice,.div5 .wrapper2.advtp-hasimg .productstock{z-index:5;}';
				// Place de l'icone fiche produit (advtp-pinfo, en bas a droite) dans le bandeau.
				$css .= '.div5 .wrapper2.advtp-hasimg[data-iscat="0"] .description{padding-right:24px;}';
			}
			$css .= '}';
		}
		// Boutons d'action compacts : 3 colonnes a la largeur d'une touche du pave (8,5% ecran chacune),
		// la colonne actions (.div3) retrecit de 33% a 25,5% et la largeur LIBEREE va au panneau des
		// lignes de vente (.div1 : 34% -> 41,5%). Desktop uniquement (les media queries <=1024 gardent
		// leur mise en page responsive).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_COMPACT_ACTIONS') == 1) {
			$css .= '@media screen and (min-width:1025px){';
			$css .= '.div1{width:41.5% !important;}';
			$css .= '.div3{width:25.5% !important;}';
			$css .= '.div3 .actionbutton{width:calc(33.33% - 2px) !important;}';
			$css .= '}';
		}
		// Header leger : entrepot masque (sans interet en caisse) + barre de recherche etiree au maximum,
		// icones (effacer, accueil, plein ecran, utilisateur) poussees sur la droite.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_LIGHT_HEADER') == 1) {
			$css .= '#infowarehouse{display:none !important;}';
			$css .= '.topnav{display:flex;align-items:center;flex-wrap:wrap;}';
			$css .= '.topnav-left{float:none;flex:0 1 auto;min-width:0;}';
			$css .= '#topnav-right{float:none;display:flex;align-items:center;flex:1 1 240px;min-width:0;}';
			$css .= '#topnav-right .login_block_other.takepos{display:flex;align-items:center;flex:1 1 auto;min-width:0;gap:2px;}';
			$css .= '#topnav-right #search{flex:1 1 auto;min-width:110px;width:auto;max-width:none !important;}';
			$css .= '.advtp-wh{color:var(--colortextbackhmenu);opacity:0.85;padding:0 6px;vertical-align:middle;cursor:pointer;}';
		}
		// Modale de saisie (pattern vendeur) : voile sombre, carte blanche centree, gros boutons.
		$css .= '.advtp-overlay{display:none;position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:100000;align-items:center;justify-content:center;}';
		$css .= '.advtp-card{background:#fff;padding:24px;border-radius:10px;max-width:420px;width:92%;max-height:85%;overflow:auto;text-align:center;box-shadow:0 4px 20px rgba(0,0,0,.4);}';
		$css .= '.advtp-num{margin:4px;padding:14px 0;font-size:1.25em;border:1px solid #ccc;border-radius:6px;background:#eee;cursor:pointer;min-width:84px;}';
		$css .= '.advtp-num.advtp-ok{background:#4caf50;color:#fff;border-color:#43a047;}';
		$css .= '.advtp-display{font-size:1.7em;font-weight:bold;border:1px solid #ddd;border-radius:6px;padding:8px;margin:10px auto;min-height:1.4em;max-width:290px;}';
		// Pager produits flottant.
		$css .= '.div5{position:relative;}';
		$css .= '#advtp-pager{position:absolute;bottom:10px;right:10px;z-index:8;display:none;gap:8px;}';
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PAGER_POS') == 1) {
			$css .= '.div3 #advtp-pager{position:static;display:flex !important;justify-content:center;margin-top:8px;}';
		}
		$css .= '.advtp-pgbtn{width:48px;height:48px;border-radius:50%;border:1px solid #bbb;background:var(--colorbackhmenu1);color:var(--colortextbackhmenu);font-size:1.6em;line-height:1;cursor:pointer;opacity:.92;box-shadow:0 2px 8px rgba(0,0,0,.25);}';
		// Bande <=1024px (mobile + tablette) : header compact -> les paniers tiennent sur la rangee du haut,
		// a droite de l'icone entrepot (2 rangees de header au lieu de 3).
		$css .= '@media screen and (max-width:1024px){';
		$css .= '.topnav a{margin:2px 3px !important;padding:3px 4px !important;}';
		$css .= '.topnav .inline-block{vertical-align:middle;}';
		$css .= '#topnav-right a{margin:2px !important;padding:3px !important;}';
		$css .= '#search{margin:2px 0 2px 4px !important;}';
		$css .= '#shoppingcart span.basketselected,#shoppingcart span.basketnotselected{max-width:76px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;display:inline-block;vertical-align:middle;}';
		$css .= '#shoppingcart span.advtp-splittab{max-width:none;background:#ef6c00;color:#fff;border-radius:4px;padding:0 6px;}';
		$css .= '.div2.advtp-locked button{opacity:.4;}';
		$css .= '.advtp-creditnotice{background:#fff3e0;border:1px solid #ef6c00;color:#5d4037;border-radius:6px;padding:6px 10px;margin:4px 2px 6px 2px;font-weight:bold;}';
		$css .= '.productstock.advtp-svcbadge{background:#8d8d8d;color:#fff;}';
		$css .= '.advtp-svcline{font-size:.8em;background:#8d8d8d;color:#fff;border-radius:3px;padding:0 5px;margin-left:6px;white-space:nowrap;}';
		$css .= '.advtakepos-level{font-size:0.9em;padding:0 5px;}';
		$css .= '.advtp-cashstate{height:26px;line-height:24px;padding:0 9px 0 8px;font-size:0.85em;}';
		if (getDolGlobalInt('ADVANCEDTAKEPOS_CUSTOMER_BUTTON') == 1) {
			$css .= '#customerandsales #customer,#customerandsales #contact{height:26px;line-height:24px;margin:2px 3px !important;padding:0 10px !important;max-width:160px !important;}';
		}
		$css .= '}';
		// Bande mobile (<768px) : header allege (badge niveau compact, noms des paniers tronques),
		// lignes de vente compactes (padding reduit, description cassable) pour eviter le scroll horizontal.
		$css .= '@media screen and (max-width:767px){';
		$css .= '#advtp-pager{display:flex;}';
		// Rangees produit mobile : badge stock DANS le flux (float gauche) au lieu d'absolu, pour ne
		// jamais recouvrir le libelle quelle que soit la largeur du badge (1/434, 100/5842...).
		$css .= '.div5 .productstock{position:static;float:left;transform:none;margin:6px 8px 6px 4px;max-width:none;}';
		$css .= '.topnav{position:relative;}';
		$css .= '.advtp-wh{position:absolute;top:10px;right:8px;padding:0;}';
		$css .= '#customerandsales a,#customerandsales #customer,#customerandsales #contact{max-width:none !important;}';
		$css .= '#poslines td{padding-left:2px;padding-right:2px;}';
		$css .= '#poslines .linecoldescription{overflow-wrap:anywhere;}';
		$css .= '#poslines td span.opacitylow{font-size:0.85em;}';
		$css .= '}';
		// Badge de saisie en perspective (mode 1) : carte ancree au bord droit de la ligne selectionnee.
		$css .= '#advtpInline{display:none;position:absolute;transform:translate(-100%,-50%);z-index:9000;background:#fff;border:2px solid var(--colorbackhmenu1);border-radius:8px;padding:8px 16px;box-shadow:0 4px 16px rgba(0,0,0,.35);white-space:nowrap;}';
		$css .= '#advtpInline span{font-size:0.9em;color:#555;margin-right:8px;}';
		$css .= '#advtpInline b{font-size:1.6em;color:#1B1F26;font-variant-numeric:tabular-nums;}';
		// Mode 3 : la popup gere la saisie -> clavier reduit aux boutons d'action (Qte, Prix, Remise, C, corbeille).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_INPUT_MODE', 2) == 3) {
			// Colonne des boutons de ligne : Qte / Prix / Remise ligne pleine largeur, C a cote de la corbeille. Toute la
			// hauteur de la rangee (comme le pave natif), donc alignee en bas sur le bloc des boutons d'action.
			$css .= '.div2 button.calcbutton:not(.poscolorblue){display:none !important;}';
			$css .= '.div2{display:grid !important;grid-template-columns:1fr 1fr;grid-template-rows:repeat(4,1fr);gap:3px;height:100% !important;padding:2px;box-sizing:border-box;}';
			$css .= '.div2 button.calcbutton2,.div2 button.calcbutton.poscolorblue{width:auto !important;height:auto !important;font-size:1.05rem !important;margin:0 !important;}';
			$css .= '#qty{grid-column:1/3;grid-row:1;}#price{grid-column:1/3;grid-row:2;}#reduction{grid-column:1/3;grid-row:3;white-space:normal;line-height:1.15;}';
			$css .= '.div2 button.calcbutton.poscolorblue{grid-column:1;grid-row:4;}#delete{grid-column:2;grid-row:4;}';
			if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_DESC_EDIT') == 1) {
				// Bouton Description de ligne sous Remise ligne (meme style, pleine largeur) : 5 rangees, C et corbeille en 5e.
				$css .= '.div2{grid-template-rows:repeat(5,1fr) !important;}#advtpDescBtn{grid-column:1/3;grid-row:4;white-space:normal;line-height:1.15;}';
				$css .= '.div2 button.calcbutton.poscolorblue{grid-row:5;}#delete{grid-row:5;}';
			}
			if (getDolGlobalInt('ADVANCEDTAKEPOS_COMPACT_ACTIONS') == 1) {
				// La colonne pavee retrecit (rangee de 4 lisible), la place va aux lignes (50.5 + 24 + 25.5 = 100).
				$css .= '@media screen and (min-width:1025px){.div1{width:60.5% !important;}.div2{width:14% !important;}}';
			}
			// Tablette : meme retrecissement (la colonne garde sinon ses 33% natifs et tronque les lignes).
			{
				$css .= '@media screen and (min-width:768px) and (max-width:1024px){.div1{width:54% !important;}.div2{width:12% !important;}}';
			}
		}
		// Desktop : remplacer les fleches natives EN GRILLE par le pager flottant (liberer 2 cases -> N-2
		// produits en rangees pleines), et/ou changer le nombre de vignettes par rangee (natif 12,5% = 8).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_DESKTOP_PAGER') == 1) {
			$n = getDolGlobalInt('TAKEPOS_NB_MAXPRODUCT', 24);
			$css .= '@media screen and (min-width:1025px){#prodiv'.($n - 2).',#prodiv'.($n - 1).'{display:none !important;}#advtp-pager{display:flex;}}';
		}
		$tpr = getDolGlobalInt('ADVANCEDTAKEPOS_TILES_PER_ROW_DESKTOP');
		if ($tpr >= 4 && $tpr <= 16) {
			$css .= '@media screen and (min-width:1025px){.div5 .wrapper2{width:'.round(100 / $tpr, 4).'% !important;}}';
		}
		// Pleine largeur des produits quand les categories sont masquees (bug CSS v24).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_FULLWIDTH_NO_CAT') == 1 && getDolGlobalInt('TAKEPOS_HIDE_CATEGORIES') == 1) {
			$css .= '.div5.centpercent{width:100% !important;}';
		}
		// Icones fiche produit / fiche tiers (popups) : vignette (coin bas-droit, sous le prix),
		// ligne du ticket (apres la description) et barre de titre (apres la zone client).
		if (getDolGlobalInt('ADVANCEDTAKEPOS_PRODUCT_CARD_POPUP') == 1 || getDolGlobalInt('ADVANCEDTAKEPOS_THIRDPARTY_CARD_POPUP') == 1) {
			$css .= '.advtp-pinfo{position:absolute;bottom:3px;right:3px;z-index:6;font-size:3em;line-height:1;color:var(--colorbackhmenu1);background:rgba(255,255,255,.85);border-radius:50%;cursor:pointer;padding:2px;}';
			// En disposition etroite la vignette devient une ligne d environ 40 px de haut : le coin
			// bas-droit tombe alors DANS le badge prix, qui occupe toute la hauteur a droite. On sort
			// donc l icone du positionnement absolu pour qu elle suive le libelle du produit.
			$css .= '@media screen and (max-width:767px){.advtp-pinfo{position:static;bottom:auto;right:auto;margin-left:6px;vertical-align:middle;background:none;}}';
			$css .= '.advtp-ref{cursor:pointer;}.advtp-ref:hover{text-decoration:underline;}';
			$css .= '.advtp-natinfo,.advtp-natinfo span{cursor:pointer !important;}';
			$css .= '.advtp-sinfo{display:inline-block;vertical-align:middle;cursor:pointer;color:var(--colortextbackhmenu);opacity:.9;padding:0 5px;font-size:1.1em;}';
			$css .= '.advtp-sinfo-txt{display:none;}';
			// Avec le bouton client en pastille (ADVANCEDTAKEPOS_CUSTOMER_BUTTON) : bouton rond de la meme hauteur, icone seule
			// (« Fiche » en info-bulle), juste apres le nom (le nom, lui, ouvre la liste pour changer de client).
			if (getDolGlobalInt('ADVANCEDTAKEPOS_CUSTOMER_BUTTON') == 1) {
				$css .= '.advtp-sinfo{box-sizing:border-box;width:30px;height:30px;line-height:28px;margin:0 6px 0 0;padding:0;text-align:center;border:1px solid rgba(255,255,255,.6);border-radius:15px;background:rgba(255,255,255,.14);color:#fff;opacity:1;font-size:0.95em;white-space:nowrap;}';
				$css .= '.advtp-sinfo:hover{background:rgba(255,255,255,.28);}';
				$css .= '@media screen and (max-width:1024px){.advtp-sinfo{width:26px;height:26px;line-height:24px;font-size:0.85em;}}';
			}
		}
		// Libelles des boutons d'action sur deux lignes au lieu d'etre coupes (« Produit/service non… »).
		$css .= '.div3 button.actionbutton .trunc{white-space:normal;overflow:hidden;text-overflow:clip;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;line-height:1.2;}';
		// Touche C : sous-titre (js/posui.js.php).
		$css .= '.advtp-ck{display:block;line-height:1.1;}.advtp-cs{display:block;font-size:11px;font-weight:600;opacity:.85;margin-top:3px;}';
		// Couleurs de marque du magasin (ADVANCEDTAKEPOS_BRAND_THEME). Une seule action en couleur pleine : Encaisser (accent,
		// deux cases, reste du). Touches de ligne au trait de la couleur principale, boutons d'action sur le fond clair,
		// touche C neutre, bandeau en couleur principale. Supprimer la vente et la poubelle en rouge doux. Couleurs des
		// categories et etats de la caisse inchanges.
		if (getDolGlobalInt('ADVANCEDTAKEPOS_BRAND_THEME') == 1 && getDolGlobalString('ADVANCEDTAKEPOS_BRAND_PRIMARY') !== '') {
			dol_include_once('/advancedtakepos/lib/advancedtakepos_brand.lib.php');
			$b = advtpBrand();
			$css .= ':root{--advtp-cellline:'.$b['primary'].';}';
			$css .= '.header,.header #topnav{background:'.$b['primary'].' !important;background-color:'.$b['primary'].' !important;}';
			$css .= '.div3 button.actionbutton{background:'.$b['soft'].' !important;color:'.$b['primary'].' !important;border:1px solid '.$b['border'].' !important;}';
			$css .= '.div3 button.actionbutton:not([style*=d9534f]) .fa,.div3 button.actionbutton:not([style*=d9534f]) .fas{color:'.$b['accentdark'].' !important;}';
			// Encaisser : seule action en couleur pleine, deux cases en bas a droite, reste du en gros.
			$css .= '.div3 button.actionbutton.advtp-pay{width:calc(66.66% - 2px) !important;background:'.$b['accent'].' !important;color:'.$b['onaccent'].' !important;border:1px solid '.$b['accentdark'].' !important;padding:8px 12px !important;}';
			$css .= '.div3 button.actionbutton.advtp-pay .far,.div3 button.actionbutton.advtp-pay .fa{color:'.$b['onaccent'].' !important;}';
			$css .= '.advtp-pay-l{display:block;font-size:16px;font-weight:700;}';
			$css .= '.advtp-pay-amt{display:block;font-size:26px;font-weight:800;margin-top:4px;font-variant-numeric:tabular-nums;white-space:nowrap;}';
			$css .= '.advtp-pay-empty .advtp-pay-amt{display:none;}';
			// Derniere rangee libre : Encaisser sur toute la largeur, libelle et montant cote a cote.
			$css .= '.div3 button.actionbutton.advtp-pay.advtp-pay-wide{width:calc(100% - 2px) !important;display:inline-flex;align-items:center;justify-content:center;gap:16px;}';
			$css .= '.advtp-pay-wide .advtp-pay-l{font-size:18px;}.advtp-pay-wide .advtp-pay-amt{margin-top:0;font-size:28px;}';
			$css .= '.div3 button.actionbutton.advtp-danger{background:#fdecea !important;color:#b3261e !important;border:1px solid #f1bdb8 !important;}';
			$css .= '.div3 button.actionbutton.advtp-danger .fa,.div3 button.actionbutton.advtp-danger .fas{color:#b3261e !important;}';
			$css .= '.div3 button.actionbutton.advtp-nav{background:#fff !important;border:1px dashed '.$b['secondary'].' !important;color:'.$b['primary'].' !important;font-weight:600;}';
			$css .= '.div3 button.actionbutton.advtp-nav .fa{color:'.$b['primary'].' !important;font-size:1.2em;vertical-align:-1px;}';
			$css .= '.div3 button.advtp-gap{visibility:hidden !important;}';
			// Touches de ligne : au trait (elles servent souvent mais ne terminent pas la vente) ; pleines quand actives.
			if (getDolGlobalInt('ADVANCEDTAKEPOS_LINE_KEYS_SOLID') == 1) {
				// Touches de ligne en couleur pleine (choix du magasin) ; la touche active passe dans l'accent.
				$css .= 'body .div2 button.calcbutton2:not(.poscolordelete){background:'.$b['primary'].' !important;color:'.$b['onprimary'].' !important;border:2px solid '.$b['primary'].' !important;}';
				$css .= 'body .div2 button.calcbutton2.clicked:not(.poscolordelete){background:'.$b['accent'].' !important;color:'.$b['onaccent'].' !important;border-color:'.$b['accentdark'].' !important;}';
			} else {
				$css .= 'body .div2 button.calcbutton2:not(.poscolordelete){background:#fff !important;color:'.$b['primary'].' !important;border:2px solid '.$b['primary'].' !important;}';
				$css .= 'body .div2 button.calcbutton2.clicked:not(.poscolordelete){background:'.$b['primary'].' !important;color:'.$b['onprimary'].' !important;}';
			}
			$css .= '.calcbutton:not(.poscolorblue){background:'.$b['secondary'].' !important;color:#fff !important;}';
			// Selecteurs renforces : certains themes de TakePOS imposent button.calcbutton.poscolorblue { ... !important }.
			$css .= 'body .div2 button.calcbutton.poscolorblue{background:'.$b['soft'].' !important;background-color:'.$b['soft'].' !important;color:'.$b['primary'].' !important;border:1px solid '.$b['border'].' !important;}';
			$css .= 'body .div2 button.calcbutton2.poscolordelete{background:#fdecea !important;background-color:#fdecea !important;color:#b3261e !important;border:1px solid #f1bdb8 !important;}';
			$css .= 'body .div2 button.calcbutton2.poscolordelete *{color:#b3261e !important;}';
			$css .= '.div4 .wrapper.advtp-catactive{box-shadow:inset 0 0 0 3px '.$b['accent'].' !important;}';
			// Fenetres de saisie du module (Qte, Prix, Remise, confirmations) aux couleurs du magasin.
			$css .= '.advtp-num{background:#fff;border-color:'.$b['border'].';color:'.$b['primary'].';}';
			$css .= '.advtp-num.advtp-ok{background:'.$b['primary'].';color:'.$b['onprimary'].';border-color:'.$b['primary'].';font-weight:700;}';
			$css .= '.advtp-display{border-color:'.$b['border'].';color:'.$b['primary'].';}';
		}
		return $css;
	}
}
