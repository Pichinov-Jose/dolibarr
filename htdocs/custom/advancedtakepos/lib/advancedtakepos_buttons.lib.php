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
 * \file    lib/advancedtakepos_buttons.lib.php
 * \ingroup advancedtakepos
 * \brief   Boutons de droite de la caisse (bloc d'actions de TakePOS) : disposition reglable (ordre, masquage, libelle,
 *          icone, couleur) et boutons ajoutes (ouvrir une page, afficher un modele sur l'ecran client).
 *
 * Disposition = JSON dans ADVANCEDTAKEPOS_BTN_LAYOUT (commune) et ADVANCEDTAKEPOS_BTN_LAYOUT_T<n> (variante d'une caisse,
 * prioritaire quand elle existe) :
 *   {"items":[{"k":"Customer","h":0,"l":"","i":"","c":""},...],
 *    "custom":[{"id":"b1","l":"Site","i":"fa-globe","c":"#21bbef","t":"page","u":"https://...","w":0},
 *              {"id":"b2","l":"Fiche produit","i":"fa-qrcode","c":"","t":"display","m":"product"}]}
 *   Modes de l'ecran client (takeposcustomerdisplay, prefixe tcd) : ticket, welcome, product (ligne selectionnee), signup ;
 *   bascule en caisse par window.tcdSetMode(mode).
 * - items : ordre d'affichage ; k = cle du bouton (voir advtpButtonKey en JS : fonction appelee, + argument texte),
 *   h = masque, l / i / c = libelle, icone Font Awesome, couleur de fond remplaces (vides = ceux d'origine).
 * - custom : boutons ajoutes, cle « advtpBtnRun:<id> ». t = page (u = adresse, w = 1 nouvel onglet au lieu d'une fenetre
 *   par-dessus la caisse) ou display (m = modele de l'ecran client, module takeposcustomerdisplay).
 * Boutons releves a l'ouverture de la caisse (pour la page de reglage) : ADVANCEDTAKEPOS_BTN_SEEN_T<n>
 *   {"at":<horodatage>,"items":[{"k":...,"l":...,"i":...},...]}.
 * « Encaisser » (CloseBill) reste a sa place : il n'est ni classe ni masque.
 */

/**
 * Cle de constante de la disposition : commune (0) ou d'une caisse.
 *
 * @param  int    $term Caisse, 0 = commune
 * @return string
 */
function advtpButtonsConst($term)
{
	return 'ADVANCEDTAKEPOS_BTN_LAYOUT'.((int) $term > 0 ? '_T'.((int) $term) : '');
}

/**
 * Disposition nettoyee (structure sure, valeurs bornees). Rend une disposition vide si rien n'est exploitable.
 *
 * @param  mixed $raw Tableau decode (ou chaine JSON)
 * @return array{items:array<int,array<string,mixed>>,custom:array<int,array<string,mixed>>}
 */
function advtpButtonsClean($raw)
{
	if (is_string($raw)) {
		$raw = json_decode($raw, true);
	}
	$out = array('items' => array(), 'custom' => array());
	if (!is_array($raw)) {
		return $out;
	}
	$str = function ($v, $max) {
		$v = trim(strip_tags((string) $v));
		return function_exists('dol_substr') ? dol_substr($v, 0, $max) : substr($v, 0, $max);
	};
	$icon = function ($v) {
		$v = strtolower(trim((string) $v));
		return preg_match('/^fa[srb]?\s+fa-[a-z0-9-]{1,40}$|^fa-[a-z0-9-]{1,40}$/', $v) ? $v : '';
	};
	$color = function ($v) {
		$v = trim((string) $v);
		return preg_match('/^#[0-9a-fA-F]{6}$/', $v) ? strtolower($v) : '';
	};
	$customids = array();
	if (!empty($raw['custom']) && is_array($raw['custom'])) {
		foreach ($raw['custom'] as $c) {
			if (!is_array($c) || count($out['custom']) >= 30) {
				continue;
			}
			$id = preg_replace('/[^a-z0-9]/', '', strtolower((string) (isset($c['id']) ? $c['id'] : '')));
			$label = $str(isset($c['l']) ? $c['l'] : '', 40);
			$type = (isset($c['t']) && $c['t'] === 'display') ? 'display' : 'page';
			if ($id === '' || strlen($id) > 12 || isset($customids[$id]) || $label === '') {
				continue;
			}
			$b = array('id' => $id, 'l' => $label, 'i' => $icon(isset($c['i']) ? $c['i'] : ''), 'c' => $color(isset($c['c']) ? $c['c'] : ''), 't' => $type);
			if ($type === 'page') {
				$url = trim((string) (isset($c['u']) ? $c['u'] : ''));
				// Adresse absolue http(s) ou chemin du site Dolibarr ; jamais javascript:, data:...
				if (!preg_match('#^(https?://[^\s"\'<>]+|/[^\s"\'<>]*)$#i', $url)) {
					continue;
				}
				$b['u'] = function_exists('dol_substr') ? dol_substr($url, 0, 500) : substr($url, 0, 500);
				$b['w'] = empty($c['w']) ? 0 : 1;
			} else {
				$model = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) (isset($c['m']) ? $c['m'] : ''));
				if ($model === '') {
					continue;
				}
				$b['m'] = substr($model, 0, 40);
			}
			$customids[$id] = true;
			$out['custom'][] = $b;
		}
	}
	$seen = array();
	if (!empty($raw['items']) && is_array($raw['items'])) {
		foreach ($raw['items'] as $it) {
			if (!is_array($it) || count($out['items']) >= 80) {
				continue;
			}
			$k = (string) (isset($it['k']) ? $it['k'] : '');
			if (!preg_match('/^[A-Za-z_$][\w$]{0,60}(:[\w .$-]{1,60})?$/', $k) || isset($seen[$k]) || $k === 'CloseBill' || $k === 'MoreActions') {
				continue;
			}
			// Bouton ajoute supprime : sa ligne disparait avec lui.
			if (strpos($k, 'advtpBtnRun:') === 0 && !isset($customids[substr($k, 12)])) {
				continue;
			}
			$seen[$k] = true;
			$out['items'][] = array('k' => $k, 'h' => empty($it['h']) ? 0 : 1, 'l' => $str(isset($it['l']) ? $it['l'] : '', 40), 'i' => $icon(isset($it['i']) ? $it['i'] : ''), 'c' => $color(isset($it['c']) ? $it['c'] : ''));
		}
	}
	// Un bouton ajoute absent de l'ordre se place a la fin.
	foreach ($out['custom'] as $c) {
		if (!isset($seen['advtpBtnRun:'.$c['id']])) {
			$out['items'][] = array('k' => 'advtpBtnRun:'.$c['id'], 'h' => 0, 'l' => '', 'i' => '', 'c' => '');
		}
	}
	return $out;
}

/**
 * Disposition en vigueur pour une caisse : sa variante si elle existe, sinon la commune.
 *
 * @param  int  $term   Caisse (0 = commune)
 * @param  bool $strict true = seulement la disposition propre a cette caisse (pas de repli sur la commune)
 * @return array{items:array<int,array<string,mixed>>,custom:array<int,array<string,mixed>>,scope:int}
 */
function advtpButtonsLayout($term, $strict = false)
{
	$term = (int) $term;
	if ($term > 0 && getDolGlobalString(advtpButtonsConst($term)) !== '') {
		$l = advtpButtonsClean(getDolGlobalString(advtpButtonsConst($term)));
		$l['scope'] = $term;
		return $l;
	}
	if ($strict && $term > 0) {
		return array('items' => array(), 'custom' => array(), 'scope' => $term);
	}
	$l = advtpButtonsClean(getDolGlobalString(advtpButtonsConst(0)));
	$l['scope'] = 0;
	return $l;
}

/**
 * Boutons releves a la derniere ouverture de la caisse.
 *
 * @param  int $term Caisse
 * @return array{at:int,items:array<int,array<string,string>>}
 */
function advtpButtonsSeen($term)
{
	$raw = json_decode(getDolGlobalString('ADVANCEDTAKEPOS_BTN_SEEN_T'.((int) $term)), true);
	$out = array('at' => 0, 'items' => array());
	if (is_array($raw)) {
		$out['at'] = isset($raw['at']) ? (int) $raw['at'] : 0;
		if (!empty($raw['items']) && is_array($raw['items'])) {
			foreach ($raw['items'] as $it) {
				if (is_array($it) && isset($it['k'])) {
					$out['items'][] = array('k' => (string) $it['k'], 'l' => (string) (isset($it['l']) ? $it['l'] : ''), 'i' => (string) (isset($it['i']) ? $it['i'] : ''));
				}
			}
		}
	}
	return $out;
}

/**
 * Modeles de l'ecran client proposes par le module takeposcustomerdisplay (vide s'il est absent ou ne les expose pas).
 *
 * @return array<string,array{label:string,needs_product:bool,available:bool}>
 */
function advtpButtonsDisplayModels()
{
	if (!isModEnabled('takeposcustomerdisplay')) {
		return array();
	}
	$candidates = array(
		array('/takeposcustomerdisplay/class/takeposcustomerdisplay.class.php', 'TakeposCustomerDisplay'),
		array('/takeposcustomerdisplay/lib/takeposcustomerdisplay.lib.php', ''),
	);
	foreach ($candidates as $c) {
		dol_include_once($c[0]);
	}
	$models = array();
	if (class_exists('TakeposCustomerDisplay') && method_exists('TakeposCustomerDisplay', 'models')) {
		$models = TakeposCustomerDisplay::models();
	} elseif (function_exists('takeposcustomerdisplay_models')) {
		$models = takeposcustomerdisplay_models();
	}
	// Repli : les modes connus du module (session ecran client, 28/11), tant qu'il n'expose pas sa liste.
	if (empty($models)) {
		global $langs;
		$models = array(
			'ticket' => array('label' => $langs->transnoentitiesnoconv('AdvTakeposBtnModeTicket')),
			'welcome' => array('label' => $langs->transnoentitiesnoconv('AdvTakeposBtnModeWelcome')),
			'product' => array('label' => $langs->transnoentitiesnoconv('AdvTakeposBtnModeProduct'), 'needs_product' => true),
			'signup' => array('label' => $langs->transnoentitiesnoconv('AdvTakeposBtnModeSignup')),
		);
	}
	$out = array();
	if (is_array($models)) {
		foreach ($models as $key => $m) {
			$key = preg_replace('/[^a-zA-Z0-9_.-]/', '', (string) $key);
			if ($key === '') {
				continue;
			}
			$out[$key] = array(
				'label' => is_array($m) ? (string) (isset($m['label']) ? $m['label'] : $key) : (string) $m,
				'needs_product' => is_array($m) && !empty($m['needs_product']),
				// takeposcustomerdisplay_models() : available = false quand le modele n'est pas utilisable (ex. signup sans
				// adresse du site reglee dans le module de l'ecran client).
				'available' => !is_array($m) || !array_key_exists('available', $m) || !empty($m['available']),
			);
		}
	}
	return $out;
}
