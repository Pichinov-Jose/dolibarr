<?php
/* Copyright (C) 2026	Jose Martinez			<jose.martinez@pichinov.com>
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 */

/**
 * Hooks for scancapture (context inventorycard)
 */
class ActionsScanCapture
{
	/**
	 * @var DoliDB Database handler
	 */
	public $db;

	/**
	 * @var string Hook output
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
	 * Add a "Scan" button on the inventory card linking to the capture screen.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Inventory
	 * @param string $action Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0
	 */
	public function addMoreActionsButtons($parameters, &$object, &$action, $hookmanager)
	{
		global $langs, $user;

		$contexts = explode(':', (string) $parameters['currentcontext']);
		if (!in_array('inventorycard', $contexts)) {
			return 0;
		}
		if (!$user->admin && !$user->hasRight('stock', 'creer')) {
			return 0;
		}
		$langs->load('scancapture@scancapture');
		if (!empty($object->id) && $object->status == 1) {
			// product/inventory/card.php executes this hook but never prints resPrint: print directly
			print '<a class="butAction" href="'.dol_buildpath('/scancapture/capture.php', 1).'?fk_inventory='.((int) $object->id).'">'.$langs->trans('ScanCaptureMenu').'</a>';
		}
		return 0;
	}

	/**
	 * Render one total box (same look as the stock-at-date totals).
	 *
	 * @param string $label Label
	 * @param string $value Formatted value
	 * @param string $title Tooltip
	 * @return string HTML
	 */
	private function box($label, $value, $title = '')
	{
		$out = '<div class="boxstatsindicator thumbstat150 nobold nounderline" style="margin:6px;">';
		$out .= '<div class="boxstats130 boxstatsborder" style="margin:0 auto;">';
		$out .= '<div class="boxstatscontent classfortooltip" title="'.dol_escape_htmltag($title).'">';
		$out .= '<span class="boxstatstext">'.dol_escape_htmltag($label).'</span><br>';
		$out .= '<span class="dashboardlineindicator"><strong>'.$value.'</strong></span>';
		$out .= '</div></div></div>';
		return $out;
	}

	/**
	 * Totals of the whole inventory (all lines, not only the displayed page) shown under the banner:
	 * counted lines, expected and counted valuation, gap, stock left outside the inventory,
	 * and the resulting shop valuation once the inventory is closed.
	 *
	 * @param array<string,mixed> $parameters Hook parameters
	 * @param CommonObject $object Inventory
	 * @param string $action Action
	 * @param HookManager $hookmanager Hook manager
	 * @return int 0
	 */
	public function formConfirm($parameters, &$object, &$action, $hookmanager)
	{
		global $langs;

		$contexts = explode(':', (string) $parameters['currentcontext']);
		if (!in_array('inventorycard', $contexts) || empty($object->id) || $object->element != 'inventory' || !empty($action)) {
			return 0;
		}
		$langs->load('scancapture@scancapture');

		$pmpexpr = getDolGlobalString('INVENTORY_MANAGE_REAL_PMP') ? "COALESCE(NULLIF(d.pmp_real, 0), p.pmp, 0)" : "COALESCE(p.pmp, 0)";
		$sql = "SELECT SUM(d.qty_view > 0) AS nbcounted, SUM(d.qty_view = 0) AS nbzero, SUM(d.qty_view) AS qtycounted,";
		$sql .= " SUM(d.qty_stock * COALESCE(p.pmp, 0)) AS valexpected, SUM(d.qty_view * ".$pmpexpr.") AS valcounted,";
		$sql .= " SUM(d.qty_view > 0 AND ".$pmpexpr." = 0) AS nbnopmp";
		$sql .= " FROM ".$this->db->prefix()."inventorydet AS d INNER JOIN ".$this->db->prefix()."product AS p ON p.rowid = d.fk_product";
		$sql .= " WHERE d.fk_inventory = ".((int) $object->id);
		$res = $this->db->query($sql);
		if (!$res) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_WARNING);
			return 0;
		}
		$t = $this->db->fetch_object($res);

		// Stock of the inventory warehouse that is NOT in the inventory: closing leaves it untouched
		$sql = "SELECT SUM(s.reel > 0) AS nbpos, SUM(CASE WHEN s.reel > 0 THEN s.reel * COALESCE(p.pmp, 0) ELSE 0 END) AS valpos,";
		$sql .= " SUM(s.reel < 0) AS nbneg, SUM(CASE WHEN s.reel < 0 THEN s.reel * COALESCE(p.pmp, 0) ELSE 0 END) AS valneg";
		$sql .= " FROM ".$this->db->prefix()."product_stock AS s INNER JOIN ".$this->db->prefix()."product AS p ON p.rowid = s.fk_product";
		$sql .= " INNER JOIN ".$this->db->prefix()."entrepot AS w ON w.rowid = s.fk_entrepot AND w.entity IN (".getEntity('stock').")";
		$sql .= " WHERE s.reel <> 0";
		if (!empty($object->fk_warehouse)) {
			$sql .= " AND s.fk_entrepot = ".((int) $object->fk_warehouse);
		}
		if (!empty($object->fk_product)) {
			$sql .= " AND s.fk_product = ".((int) $object->fk_product);
		}
		$sql .= " AND NOT EXISTS (SELECT 1 FROM ".$this->db->prefix()."inventorydet AS d WHERE d.fk_inventory = ".((int) $object->id)." AND d.fk_product = s.fk_product)";
		$res = $this->db->query($sql);
		if (!$res) {
			dol_syslog(__METHOD__.' '.$this->db->lasterror(), LOG_WARNING);
			return 0;
		}
		$h = $this->db->fetch_object($res);

		$valout = (float) $h->valpos + (float) $h->valneg;
		$gap = (float) $t->valcounted - (float) $t->valexpected;

		$html = '<div id="scancapture-inv-totals" style="display:flex;justify-content:center;flex-wrap:wrap;gap:8px;margin:10px 0;">';
		$html .= $this->box($langs->trans('SCInvLinesCounted'), ((int) $t->nbcounted).' / '.price(price2num($t->qtycounted, 'MS'), 0, '', 0, 0, 0).' u',
			$langs->trans('SCInvLinesCountedTip', (int) $t->nbzero, (int) $t->nbnopmp));
		$html .= $this->box($langs->trans('SCInvValExpected'), price(price2num($t->valexpected, 'MT'), 0, $langs, 1, -1, 0, 'auto'), $langs->trans('SCInvValExpectedTip'));
		$html .= $this->box($langs->trans('SCInvValCounted'), price(price2num($t->valcounted, 'MT'), 0, $langs, 1, -1, 0, 'auto'), $langs->trans('SCInvValCountedTip'));
		$html .= $this->box($langs->trans('SCInvGap'), price(price2num($gap, 'MT'), 0, $langs, 1, -1, 0, 'auto'));
		$html .= $this->box($langs->trans('SCInvOutside'), price(price2num($valout, 'MT'), 0, $langs, 1, -1, 0, 'auto'),
			$langs->trans('SCInvOutsideTip', (int) $h->nbpos, price(price2num($h->valpos, 'MT')), (int) $h->nbneg, price(price2num($h->valneg, 'MT'))));
		if ($object->status != 2) {
			$html .= $this->box($langs->trans('SCInvShopAfter'), price(price2num((float) $t->valcounted + $valout, 'MT'), 0, $langs, 1, -1, 0, 'auto'), $langs->trans('SCInvShopAfterTip'));
		}
		$html .= '</div>';
		// Show it right under the banner instead of above it
		$html .= '<script>jQuery(function(){var b=jQuery("#scancapture-inv-totals"),a=jQuery(".arearef").first();if(a.length){b.insertAfter(a);}});</script>';

		$this->resprints = $html;
		return 0;
	}
}
