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
 * \file    js/paymode.js.php
 * \ingroup advancedtakepos
 * \brief   Changer le mode de paiement d'un ticket (ajax/paymode.php) : depuis le ticket affiche (bouton de la caisse,
 *          ticket encaisse ou rouvert par l'Historique) et depuis la fenetre de cloture (lignes de paiement).
 *          window.advtpPayChange(facid, done, pid) : choix du paiement (s'il y en a plusieurs et que pid n'est pas
 *          donne), puis du nouveau mode ; done(R) est appele apres une correction reussie.
 *          window.advtpPayChangeCurrent() : meme chose pour le ticket affiche (placeid), panier rafraichi ensuite.
 */

if (!defined('NOREQUIREMENU')) {
	define('NOREQUIREMENU', '1');
}
if (!defined('NOREQUIREHTML')) {
	define('NOREQUIREHTML', '1');
}
if (!defined('NOREQUIREAJAX')) {
	define('NOREQUIREAJAX', '1');
}
if (!defined('NOTOKENRENEWAL')) {
	define('NOTOKENRENEWAL', '1');
}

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
if (!$res && file_exists("../../../main.inc.php")) {
	$res = @include "../../../main.inc.php";
}
if (!$res && file_exists("../../../../main.inc.php")) {
	$res = @include "../../../../main.inc.php";
}
if (!$res) {
	die("Include of main fails");
}

top_httphead('text/javascript; charset=UTF-8');

global $langs, $conf;
$langs->loadLangs(array('main', 'advancedtakepos@advancedtakepos'));
$t = array();
foreach (array('AdvTakeposPmTitle', 'AdvTakeposPmNow', 'AdvTakeposPmPickNew', 'AdvTakeposPmPickPay', 'AdvTakeposPmNoTicket', 'AdvTakeposPmNoPayment',
	'AdvTakeposPmNoMode', 'AdvTakeposPmError') as $k) {
	$t[$k] = $langs->transnoentitiesnoconv($k);
}
$cur = $langs->getCurrencySymbol($conf->currency);
?>
(function () {
	if (window.__advtpPayMode) { return; }
	window.__advtpPayMode = 1;
	var URL = <?php echo json_encode(dol_buildpath('/advancedtakepos/ajax/paymode.php', 1)); ?>;
	var EDITURL = <?php echo json_encode(dol_buildpath('/advancedtakepos/js/editpopup.js.php', 1)); ?>;
	var TOKEN = <?php echo json_encode(newToken()); ?>, CUR = <?php echo json_encode($cur); ?>, DEC = <?php echo json_encode($langs->transnoentitiesnoconv('SeparatorDecimal')); ?>;
	var T = <?php echo json_encode($t, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
	var ICON = {LIQ: 'fa-money-bill-wave', CB: 'fa-credit-card', CHQ: 'fa-money-check'};
	function money(v) { return (Math.round((+v || 0) * 100) / 100).toFixed(2).replace('.', DEC || ',') + ' ' + CUR; }
	function say(msg) { if (window.advtpAlert) { window.advtpAlert(msg); } else { window.alert(msg); } }
	// La fenetre de choix vient de js/editpopup.js.php : chargee a la demande si la caisse ne l'a pas deja.
	function withChoose(fn) {
		if (typeof window.advtpChoose === 'function') { fn(); return; }
		jQuery.getScript(EDITURL).always(function () { if (typeof window.advtpChoose === 'function') { fn(); } else { say(T.AdvTakeposPmError); } });
	}

	window.advtpPayChange = function (facid, done, pid) {
		facid = parseInt(facid, 10) || 0;
		if (!facid) { say(T.AdvTakeposPmNoTicket); return; }
		jQuery.getJSON(URL, {pm: 'list', facid: facid}).done(function (L) {
			if (!L || !L.ok) { say(L && L.error ? L.error : T.AdvTakeposPmError); return; }
			if (!L.payments || !L.payments.length) { say(T.AdvTakeposPmNoPayment); return; }
			withChoose(function () { start(L); });
		}).fail(function () { say(T.AdvTakeposPmError); });

		function start(L) {
			var only = pid ? L.payments.filter(function (p) { return String(p.id) === String(pid); }) : [];
			if (only.length) { pick(L, only[0]); return; }
			if (L.payments.length === 1) { pick(L, L.payments[0]); return; }
			var items = L.payments.map(function (p) {
				return {key: String(p.id), label: p.label, icon: ICON[p.code] || 'fa-wallet', hint: money(p.amount) + (p.can ? '' : ' – ' + p.why), disabled: !p.can};
			});
			window.advtpChoose(T.AdvTakeposPmTitle, items, function (k) {
				if (!k) { return; }
				pick(L, L.payments.filter(function (p) { return String(p.id) === k; })[0]);
			}, [{cls: 'head', icon: 'fa-receipt', text: L.ref}, {cls: 'line', text: T.AdvTakeposPmPickPay}]);
		}
		function pick(L, p) {
			if (!p) { return; }
			if (!p.can) { say(p.why); return; }
			var items = L.modes.filter(function (m) { return m.code !== p.code; }).map(function (m) {
				return {key: m.code, label: m.label, icon: ICON[m.code] || 'fa-wallet'};
			});
			if (!items.length) { say(T.AdvTakeposPmNoMode); return; }
			window.advtpChoose(T.AdvTakeposPmTitle, items, function (code) {
				if (!code) { return; }
				jQuery.ajax({url: URL + '?pm=change', type: 'POST', dataType: 'json', data: {token: TOKEN, facid: L.id, pid: p.id, code: code}}).done(function (R) {
					if (R && R.ok) {
						if (typeof done === 'function') { try { done(R); } catch (e) {} }
						say(R.msg);
					} else {
						say(R && R.error ? R.error : T.AdvTakeposPmError);
					}
				}).fail(function () { say(T.AdvTakeposPmError); });
			}, [{cls: 'head', icon: 'fa-receipt', text: L.ref}, {cls: 'big', text: money(p.amount)},
				{cls: 'kv', label: T.AdvTakeposPmNow, text: p.label + ' (' + p.time + ')'}, {cls: 'line', text: T.AdvTakeposPmPickNew}]);
		}
	};

	window.advtpPayChangeCurrent = function () {
		var id = (typeof placeid !== 'undefined') ? parseInt(placeid, 10) : 0;
		window.advtpPayChange(id, function () { if (typeof Refresh === 'function') { Refresh(); } });
	};
})();
