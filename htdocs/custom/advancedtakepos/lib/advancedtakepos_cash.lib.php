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
 * \file    lib/advancedtakepos_cash.lib.php
 * \ingroup advancedtakepos
 * \brief   Fonctions communes de l'ouverture, de la cloture et des mouvements de caisse (tiroir commun, decomptes
 *          gardes dans documents/advancedtakepos, mouvements d'especes en journee : apport, prelevement, depense).
 */

/**
 * Caisses qui partagent le tiroir de la caisse $term (la premiere est la principale), ou la seule caisse $term.
 *
 * @param  string $term Numero de caisse
 * @return string[]     Numeros de caisse
 */
function advtpDrawerTerminals($term)
{
	$group = array_values(array_unique(array_filter(array_map('trim', explode(',', getDolGlobalString('ADVANCEDTAKEPOS_DRAWER_GROUP'))), 'strlen')));
	return (count($group) > 1 && in_array((string) $term, $group, true)) ? $group : array((string) $term);
}

/**
 * Fichier du detail de cloture d'une ouverture de caisse.
 *
 * @param  int    $fenceid Ouverture de caisse
 * @return string          Chemin
 */
function advtpCashCloseFile($fenceid)
{
	return DOL_DATA_ROOT.'/advancedtakepos/cashclose/'.((int) $fenceid).'.json';
}

/**
 * Fichier du decompte du fond a l'ouverture d'une caisse pour un jour.
 *
 * @param  string $term Numero de caisse
 * @param  string $ymd  Jour AAAAMMJJ
 * @return string       Chemin
 */
function advtpCashOpenFile($term, $ymd)
{
	return DOL_DATA_ROOT.'/advancedtakepos/cashopen/takepos-'.((int) $term).'-'.preg_replace('/[^0-9]/', '', $ymd).'.json';
}

/**
 * Detail de cloture d'une ouverture, en suivant le renvoi d'une caisse secondaire du tiroir vers la principale.
 *
 * @param  int        $fenceid Ouverture de caisse
 * @return array|null          Detail
 */
function advtpCashCloseDetail($fenceid)
{
	$file = advtpCashCloseFile($fenceid);
	$detail = is_readable($file) ? json_decode(file_get_contents($file), true) : null;
	if (is_array($detail) && !empty($detail['see'])) {
		$file = advtpCashCloseFile($detail['see']);
		$detail = is_readable($file) ? json_decode(file_get_contents($file), true) : null;
	}
	return is_array($detail) ? $detail : null;
}

/**
 * Liste [valeur, quantite] propre (valeurs connues, quantites entieres >= 0).
 *
 * @param  mixed $list Liste recue
 * @return array       Liste nettoyee, dans l'ordre des valeurs decroissantes
 */
function advtpCleanDenoms($list)
{
	$allowed = array(500, 200, 100, 50, 20, 10, 5, 2, 1, 0.5, 0.2, 0.1, 0.05, 0.02, 0.01);
	$out = array();
	foreach ($allowed as $v) {
		$out[(string) $v] = 0;
	}
	foreach ((array) $list as $dq) {
		$dq = array_values((array) $dq);
		if (count($dq) == 2 && isset($out[(string) (float) $dq[0]])) {
			$out[(string) (float) $dq[0]] += max(0, (int) $dq[1]);
		}
	}
	$res = array();
	foreach ($allowed as $v) {
		$res[] = array($v, $out[(string) $v]);
	}
	return $res;
}

/**
 * Fichier des mouvements d'especes d'une caisse pour un jour.
 *
 * @param  string $term Numero de caisse
 * @param  string $ymd  Jour AAAAMMJJ
 * @return string       Chemin
 */
function advtpCashMoveFile($term, $ymd)
{
	return DOL_DATA_ROOT.'/advancedtakepos/cashmove/takepos-'.((int) $term).'-'.preg_replace('/[^0-9]/', '', $ymd).'.json';
}

/**
 * Mouvements d'especes d'une caisse pour un jour (annules compris, marques 'deleted').
 *
 * @param  string $term Numero de caisse
 * @param  string $ymd  Jour AAAAMMJJ
 * @return array<int,array<string,mixed>> Mouvements
 */
function advtpCashMovesLoad($term, $ymd)
{
	$file = advtpCashMoveFile($term, $ymd);
	$list = is_readable($file) ? json_decode((string) file_get_contents($file), true) : null;
	return is_array($list) ? $list : array();
}

/**
 * Ajoute ou met a jour un mouvement dans le fichier de la caisse (verrou exclusif pendant l'ecriture).
 *
 * @param  string               $term Numero de caisse
 * @param  string               $ymd  Jour AAAAMMJJ
 * @param  array<string,mixed>  $move Mouvement (cle 'id')
 * @return bool                       Ecrit
 */
function advtpCashMoveStore($term, $ymd, $move)
{
	$file = advtpCashMoveFile($term, $ymd);
	dol_mkdir(dirname($file));
	$fh = fopen($file, 'c+');
	if (!$fh || !flock($fh, LOCK_EX)) {
		return false;
	}
	$raw = stream_get_contents($fh);
	$list = $raw ? json_decode($raw, true) : array();
	if (!is_array($list)) {
		$list = array();
	}
	$found = false;
	foreach ($list as $k => $m) {
		if (isset($m['id']) && $m['id'] === $move['id']) {
			$list[$k] = $move;
			$found = true;
		}
	}
	if (!$found) {
		$list[] = $move;
	}
	ftruncate($fh, 0);
	rewind($fh);
	$ok = (fwrite($fh, json_encode($list, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) !== false);
	fflush($fh);
	flock($fh, LOCK_UN);
	fclose($fh);
	return $ok;
}

/**
 * Mouvements d'especes du tiroir (toutes ses caisses) pour un jour, hors annules et hors remise en coffre de cloture.
 *
 * @param  string[] $group Caisses du tiroir
 * @param  string   $ymd   Jour AAAAMMJJ
 * @return array<int,array<string,mixed>> Mouvements tries par heure
 */
function advtpCashMovesForDrawer($group, $ymd)
{
	$out = array();
	foreach ((array) $group as $t) {
		foreach (advtpCashMovesLoad($t, $ymd) as $m) {
			if (empty($m['deleted']) && isset($m['type']) && in_array($m['type'], array('in', 'out', 'exp'), true)) {
				$out[] = $m;
			}
		}
	}
	usort($out, function ($a, $b) {
		return strcmp((string) $a['datec'], (string) $b['datec']);
	});
	return $out;
}

/**
 * Effet d'un mouvement sur les especes du tiroir : apport en plus, prelevement et depense en moins.
 *
 * @param  array<string,mixed> $m Mouvement
 * @return float                  Montant signe
 */
function advtpCashMoveSigned($m)
{
	$a = (float) $m['amount'];
	return ($m['type'] === 'in') ? $a : -$a;
}

/**
 * Categories des depenses de caisse : ADVANCEDTAKEPOS_EXPENSE_CATEGORIES, une par ligne ou separees par des
 * points-virgules, au format compte|libelle (par defaut le compte d'attente, a classer par la comptabilite).
 *
 * @return array<string,string> Compte comptable => libelle
 */
function advtpCashExpenseCategories()
{
	global $langs;
	$out = array();
	foreach (preg_split('/[\r\n;]+/', getDolGlobalString('ADVANCEDTAKEPOS_EXPENSE_CATEGORIES')) as $line) {
		$p = array_map('trim', explode('|', $line, 2));
		if ($p[0] !== '' && preg_match('/^[0-9A-Za-z._-]{1,32}$/', $p[0])) {
			$out[$p[0]] = isset($p[1]) && $p[1] !== '' ? $p[1] : $p[0];
		}
	}
	if (!$out) {
		$out[getDolGlobalString('ACCOUNTING_ACCOUNT_SUSPENSE', '471')] = $langs->transnoentitiesnoconv('AdvTakeposCMExpenseDefault');
	}
	return $out;
}

/**
 * Virement d'especes entre deux comptes, comme compta/bank/transfer.php : deux ecritures LIQ liees (banktransfert).
 *
 * @param  DoliDB $db     Base
 * @param  User   $user   Utilisateur
 * @param  int    $fromid Compte debite
 * @param  int    $toid   Compte credite
 * @param  float  $amount Montant (> 0)
 * @param  string $label  Libelle
 * @param  int    $date   Date
 * @return array{0:int,1:int}|string Ecritures (debit, credit), ou message d'erreur
 */
function advtpCashTransfer($db, $user, $fromid, $toid, $amount, $label, $date)
{
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	$from = new Account($db);
	$to = new Account($db);
	if ($from->fetch((int) $fromid) <= 0 || $to->fetch((int) $toid) <= 0 || $from->id == $to->id || $amount <= 0) {
		return 'Bad accounts';
	}
	$lfrom = $from->addline($date, 'LIQ', $label, (float) price2num(-1 * $amount), '', 0, $user);
	if (!($lfrom > 0)) {
		return 'addline: '.$from->error;
	}
	$lto = $to->addline($date, 'LIQ', $label, (float) price2num($amount), '', 0, $user);
	if (!($lto > 0)) {
		return 'addline: '.$to->error;
	}
	if ($from->add_url_line($lfrom, $lto, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert') <= 0
		|| $to->add_url_line($lto, $lfrom, DOL_URL_ROOT.'/compta/bank/line.php?rowid=', '(banktransfert)', 'banktransfert') <= 0) {
		return 'add_url_line';
	}
	return array((int) $lfrom, (int) $lto);
}

/**
 * Supprime une ecriture bancaire (refuse si elle est rapprochee).
 *
 * @param  DoliDB $db   Base
 * @param  User   $user Utilisateur
 * @param  int    $id   Ecriture
 * @return string       '' si supprimee, sinon le message d'erreur
 */
function advtpCashDeleteBankLine($db, $user, $id)
{
	require_once DOL_DOCUMENT_ROOT.'/compta/bank/class/account.class.php';
	$line = new AccountLine($db);
	if ($line->fetch((int) $id) <= 0) {
		return 'Bank line '.((int) $id).' not found';
	}
	if (!empty($line->rappro)) {
		return 'Bank line '.((int) $id).' reconciled';
	}
	return ($line->delete($user) > 0) ? '' : 'Bank line '.((int) $id).': '.$line->error;
}
