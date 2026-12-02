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
 * \file    admin/buttons.php
 * \ingroup advancedtakepos
 * \brief   Reglage des boutons de droite de la caisse : ordre (glisser-deposer), masquage, libelle, icone, couleur, et
 *          boutons ajoutes (ouvrir une page, afficher un modele sur l'ecran client). Disposition commune ou propre a une
 *          caisse. Voir lib/advancedtakepos_buttons.lib.php.
 */

// Load Dolibarr environment
$res = 0;
if (!$res && !empty($_SERVER["CONTEXT_DOCUMENT_ROOT"])) {
	$res = @include $_SERVER["CONTEXT_DOCUMENT_ROOT"]."/main.inc.php";
}
$tmp = empty($_SERVER['SCRIPT_FILENAME']) ? '' : $_SERVER['SCRIPT_FILENAME'];
$tmp2 = realpath(__FILE__);
$i = strlen($tmp) - 1;
$j = strlen($tmp2) - 1;
while ($i > 0 && $j > 0 && isset($tmp[$i]) && isset($tmp2[$j]) && $tmp[$i] == $tmp2[$j]) {
	$i--;
	$j--;
}
if (!$res && $i > 0 && file_exists(substr($tmp, 0, ($i + 1))."/main.inc.php")) {
	$res = @include substr($tmp, 0, ($i + 1))."/main.inc.php";
}
if (!$res && $i > 0 && file_exists(dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php")) {
	$res = @include dirname(substr($tmp, 0, ($i + 1)))."/main.inc.php";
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

require_once DOL_DOCUMENT_ROOT.'/core/lib/admin.lib.php';
dol_include_once('/advancedtakepos/lib/advancedtakepos_buttons.lib.php');
dol_include_once('/advancedtakepos/lib/advancedtakepos.lib.php');

/**
 * @var Conf $conf
 * @var DoliDB $db
 * @var Translate $langs
 * @var User $user
 */

$langs->loadLangs(array('admin', 'cashdesk', 'advancedtakepos@advancedtakepos'));

if (!$user->admin) {
	accessforbidden();
}

$nbterm = max(1, getDolGlobalInt('TAKEPOS_NUM_TERMINALS', 1));
$term = GETPOSTINT('term');
if ($term < 0 || $term > $nbterm) {
	$term = 0;
}
$action = GETPOST('action', 'aZ09');

/*
 * Actions
 */
if ($action == 'save') {
	$mode = GETPOST('mode', 'aZ09');
	if ($term > 0 && $mode === 'common') {
		dolibarr_del_const($db, advtpButtonsConst($term), $conf->entity);
		setEventMessages($langs->trans('AdvTakeposBtnSavedCommon'), null, 'mesgs');
	} else {
		$layout = advtpButtonsClean(GETPOST('layout', 'none'));
		$res = dolibarr_set_const($db, advtpButtonsConst($term), json_encode($layout), 'chaine', 0, '', $conf->entity);
		setEventMessages($res > 0 ? $langs->trans('SetupSaved') : $langs->trans('Error'), null, $res > 0 ? 'mesgs' : 'errors');
	}
	header('Location: '.$_SERVER['PHP_SELF'].'?term='.$term);
	exit;
}
if ($action == 'reset') {
	dolibarr_del_const($db, advtpButtonsConst($term), $conf->entity);
	setEventMessages($langs->trans('AdvTakeposBtnResetDone'), null, 'mesgs');
	header('Location: '.$_SERVER['PHP_SELF'].'?term='.$term);
	exit;
}

/*
 * Data
 */
// Boutons connus : releves a l'ouverture de cette caisse (ou de toutes, pour la disposition commune).
$seen = array();
$seenat = array();
for ($t = 1; $t <= $nbterm; $t++) {
	if ($term > 0 && $t != $term) {
		continue;
	}
	$s = advtpButtonsSeen($t);
	if ($s['at']) {
		$seenat[$t] = $s['at'];
	}
	foreach ($s['items'] as $it) {
		if (!isset($seen[$it['k']])) {
			$seen[$it['k']] = $it;
		}
	}
}
$own = ($term > 0 && getDolGlobalString(advtpButtonsConst($term)) !== '');
// Disposition editee : celle de la caisse si elle en a une, sinon la commune (point de depart d'une variante).
$layout = advtpButtonsLayout($term);
$models = advtpButtonsDisplayModels();

$rows = array();
$done = array();
foreach ($layout['items'] as $it) {
	$k = $it['k'];
	if (strpos($k, 'advtpBtnRun:') === 0) {
		foreach ($layout['custom'] as $c) {
			if ('advtpBtnRun:'.$c['id'] === $k) {
				$rows[] = array('custom' => 1, 'k' => $k, 'h' => $it['h']) + $c;
			}
		}
	} else {
		$o = isset($seen[$k]) ? $seen[$k] : array('l' => '', 'i' => '');
		$rows[] = array('custom' => 0, 'k' => $k, 'h' => $it['h'], 'l' => $it['l'], 'i' => $it['i'], 'c' => $it['c'], 'ol' => $o['l'], 'oi' => $o['i'], 'gone' => !isset($seen[$k]));
	}
	$done[$k] = true;
}
foreach ($seen as $k => $o) {
	if (!isset($done[$k])) {
		$rows[] = array('custom' => 0, 'k' => $k, 'h' => 0, 'l' => '', 'i' => '', 'c' => '', 'ol' => $o['l'], 'oi' => $o['i'], 'gone' => false);
	}
}

/*
 * View
 */
$title = $langs->trans('AdvancedTakeposSetup');
llxHeader('', $langs->trans('AdvTakeposBtnTitle'), '', '', 0, 0, '', '', '', 'mod-advancedtakepos page-admin-buttons');
$linkback = '<a href="'.DOL_URL_ROOT.'/admin/modules.php?restore_lastsearch_values=1">'.$langs->trans('BackToModuleList').'</a>';
print load_fiche_titre($title, $linkback, 'title_setup');
// Page reliee aux onglets du reglage du module (lib/advancedtakepos.lib.php).
print dol_get_fiche_head(advancedtakeposAdminPrepareHead(), 'buttons', '', -1, '');

print '<div class="opacitymedium" style="margin-bottom:10px;">'.$langs->trans('AdvTakeposBtnIntro').'</div>';

// Choix de la caisse
print '<form method="GET" action="'.$_SERVER['PHP_SELF'].'" style="margin-bottom:10px;">';
print $langs->trans('AdvTakeposBtnScope').' : <select name="term" class="flat" onchange="this.form.submit()">';
print '<option value="0"'.($term == 0 ? ' selected' : '').'>'.dol_escape_htmltag($langs->trans('AdvTakeposBtnCommon')).'</option>';
for ($t = 1; $t <= $nbterm; $t++) {
	$name = getDolGlobalString('TAKEPOS_TERMINAL_NAME_'.$t, $langs->trans('TerminalName', $t));
	$flag = getDolGlobalString(advtpButtonsConst($t)) !== '' ? ' *' : '';
	print '<option value="'.$t.'"'.($term == $t ? ' selected' : '').'>'.dol_escape_htmltag($langs->trans('AdvTakeposBtnTerminal', $t, $name)).$flag.'</option>';
}
print '</select> <span class="opacitymedium small">'.$langs->trans('AdvTakeposBtnOwnFlag').'</span>';
print '</form>';

if (empty($seen)) {
	print info_admin($langs->trans($term > 0 ? 'AdvTakeposBtnNoSeenTerm' : 'AdvTakeposBtnNoSeen'));
} else {
	$when = array();
	foreach ($seenat as $t => $at) {
		$when[] = $langs->trans('AdvTakeposBtnTerminalShort', $t).' : '.dol_print_date($at, 'dayhour');
	}
	print '<div class="opacitymedium small" style="margin-bottom:8px;">'.$langs->trans('AdvTakeposBtnSeenAt').' '.dol_escape_htmltag(implode(' ; ', $when)).'</div>';
}

print '<form method="POST" action="'.$_SERVER['PHP_SELF'].'" id="advtpBtnForm">';
print '<input type="hidden" name="token" value="'.newToken().'">';
print '<input type="hidden" name="action" value="save">';
print '<input type="hidden" name="term" value="'.$term.'">';
print '<input type="hidden" name="layout" id="advtpBtnLayout" value="">';

if ($term > 0) {
	print '<div style="margin-bottom:8px;">';
	print '<label><input type="radio" name="mode" value="common"'.($own ? '' : ' checked').'> '.$langs->trans('AdvTakeposBtnUseCommon').'</label> &nbsp; ';
	print '<label><input type="radio" name="mode" value="own"'.($own ? ' checked' : '').'> '.$langs->trans('AdvTakeposBtnUseOwn').'</label>';
	print '</div>';
}

print '<div id="advtpBtnEditor"'.($term > 0 && !$own ? ' style="opacity:.55;"' : '').'>';
print '<table class="noborder centpercent" id="advtpBtnTable">';
print '<thead><tr class="liste_titre">';
print '<th style="width:24px;"></th>';
print '<th>'.$langs->trans('AdvTakeposBtnButton').'</th>';
print '<th>'.$langs->trans('Label').'</th>';
print '<th>'.$langs->trans('AdvTakeposBtnIcon').'</th>';
print '<th>'.$langs->trans('Color').'</th>';
print '<th>'.$langs->trans('AdvTakeposBtnAction').'</th>';
print '<th class="center">'.$langs->trans('AdvTakeposBtnVisible').'</th>';
print '<th></th>';
print '</tr></thead><tbody>';

/**
 * Ligne de l'editeur (bouton existant ou ajoute).
 *
 * @param  array<string,mixed>                                       $r      Ligne
 * @param  array<string,array{label:string,needs_product:bool}>      $models Modeles de l'ecran client
 * @param  Translate                                                 $langs  Traductions
 * @return string
 */
function advtpButtonsRow($r, $models, $langs)
{
	$isc = !empty($r['custom']);
	$h = '<tr class="oddeven advtp-btnrow" data-k="'.dol_escape_htmltag($r['k']).'" data-custom="'.($isc ? 1 : 0).'"'.($isc ? ' data-id="'.dol_escape_htmltag($r['id']).'"' : '').'>';
	$h .= '<td class="advtp-drag" style="cursor:move;" title="'.dol_escape_htmltag($langs->trans('AdvTakeposBtnDrag')).'"><span class="fa fa-grip-vertical opacitymedium"></span></td>';
	if ($isc) {
		$h .= '<td><span class="badge badge-info">'.$langs->trans('AdvTakeposBtnAdded').'</span></td>';
	} else {
		$oi = $r['oi'] !== '' ? '<span class="'.dol_escape_htmltag($r['oi']).' paddingrightonly"></span>' : '';
		$h .= '<td>'.$oi.dol_escape_htmltag($r['ol'] !== '' ? $r['ol'] : $r['k']).' <span class="opacitymedium small">'.dol_escape_htmltag($r['k']).'</span>';
		if (!empty($r['gone'])) {
			$h .= ' <span class="badge badge-warning" title="'.dol_escape_htmltag($langs->trans('AdvTakeposBtnGoneHelp')).'">'.$langs->trans('AdvTakeposBtnGone').'</span>';
		}
		$h .= '</td>';
	}
	$h .= '<td><input type="text" class="flat minwidth150 advtp-l" maxlength="40" value="'.dol_escape_htmltag($r['l']).'"'.($isc ? '' : ' placeholder="'.dol_escape_htmltag($r['ol']).'"').'></td>';
	$h .= '<td class="nowraponall"><span class="advtp-iprev paddingrightonly"></span><input type="text" class="flat width100 advtp-i" maxlength="48" value="'.dol_escape_htmltag($r['i']).'" placeholder="fa-qrcode"></td>';
	$c = (string) $r['c'];
	$h .= '<td class="nowraponall"><input type="checkbox" class="advtp-cset"'.($c !== '' ? ' checked' : '').' title="'.dol_escape_htmltag($langs->trans('AdvTakeposBtnColorSet')).'"> <input type="color" class="advtp-c" value="'.dol_escape_htmltag($c !== '' ? $c : '#21bbef').'"></td>';
	$h .= '<td>';
	if ($isc) {
		$t = $r['t'];
		$h .= '<select class="flat advtp-t">';
		$h .= '<option value="page"'.($t === 'page' ? ' selected' : '').'>'.$langs->trans('AdvTakeposBtnTypePage').'</option>';
		$h .= '<option value="display"'.($t === 'display' ? ' selected' : '').'>'.$langs->trans('AdvTakeposBtnTypeDisplay').'</option>';
		$h .= '</select> ';
		$h .= '<span class="advtp-tpage"'.($t === 'page' ? '' : ' style="display:none;"').'><input type="text" class="flat minwidth300 advtp-u" maxlength="500" value="'.dol_escape_htmltag(isset($r['u']) ? $r['u'] : '').'" placeholder="https://… ou /chemin/dolibarr.php"> ';
		$h .= '<label class="small"><input type="checkbox" class="advtp-w"'.(!empty($r['w']) ? ' checked' : '').'> '.$langs->trans('AdvTakeposBtnNewTab').'</label></span>';
		$h .= '<span class="advtp-tdisplay"'.($t === 'display' ? '' : ' style="display:none;"').'>';
		$m = isset($r['m']) ? (string) $r['m'] : '';
		if ($models) {
			$h .= '<select class="flat advtp-m">';
			foreach ($models as $key => $mod) {
				$h .= '<option value="'.dol_escape_htmltag($key).'"'.($m === $key ? ' selected' : '').'>'.dol_escape_htmltag($mod['label'].($mod['needs_product'] ? ' ('.$langs->transnoentitiesnoconv('AdvTakeposBtnNeedsProduct').')' : '').(empty($mod['available']) ? ' — '.$langs->transnoentitiesnoconv('AdvTakeposBtnModelUnavailable') : '')).'</option>';
			}
			if ($m !== '' && !isset($models[$m])) {
				$h .= '<option value="'.dol_escape_htmltag($m).'" selected>'.dol_escape_htmltag($m).'</option>';
			}
			$h .= '</select>';
		} else {
			$h .= '<input type="text" class="flat width150 advtp-m" maxlength="40" value="'.dol_escape_htmltag($m).'" placeholder="product"> <span class="opacitymedium small">'.$langs->trans('AdvTakeposBtnNoModels').'</span>';
		}
		$h .= '</span>';
	} else {
		$h .= '<span class="opacitymedium small">'.$langs->trans('AdvTakeposBtnOriginal').'</span>';
	}
	$h .= '</td>';
	$h .= '<td class="center"><input type="checkbox" class="advtp-v"'.(empty($r['h']) ? ' checked' : '').'></td>';
	$h .= '<td class="right">'.($isc ? '<a href="#" class="advtp-del" title="'.dol_escape_htmltag($langs->trans('Delete')).'">'.img_delete().'</a>' : '').'</td>';
	$h .= '</tr>';
	return $h;
}

foreach ($rows as $r) {
	print advtpButtonsRow($r, $models, $langs);
}
print '</tbody></table>';
// Modele de ligne pour « Ajouter un bouton »
print '<template id="advtpBtnTpl">'.advtpButtonsRow(array('custom' => 1, 'k' => '', 'id' => '', 'h' => 0, 'l' => '', 'i' => '', 'c' => '', 't' => 'page', 'u' => '', 'w' => 0, 'm' => ''), $models, $langs).'</template>';
print '<div style="margin-top:8px;"><a href="#" class="button smallpaddingimp" id="advtpBtnAdd"><span class="fa fa-plus paddingrightonly"></span>'.$langs->trans('AdvTakeposBtnAdd').'</a>';
print ' <span class="opacitymedium small">'.$langs->trans('AdvTakeposBtnPayFixed').'</span></div>';
print '</div>';

print '<div class="center" style="margin-top:14px;">';
print '<input type="submit" class="button button-save" value="'.dol_escape_htmltag($langs->trans('Save')).'">';
print ' &nbsp; <a class="button button-cancel" href="'.$_SERVER['PHP_SELF'].'?action=reset&term='.$term.'&token='.newToken().'" onclick="return confirm(\''.dol_escape_js($langs->transnoentitiesnoconv('AdvTakeposBtnResetConfirm')).'\');">'.$langs->trans('AdvTakeposBtnReset').'</a>';
print '</div>';
print '</form>';
?>
<style>
#advtpBtnTable tr.ui-sortable-helper { background:#fff; box-shadow:0 2px 8px rgba(0,0,0,.2); }
#advtpBtnTable tr.advtp-off td:not(:last-child):not(:nth-last-child(2)) { opacity:.45; }
.advtp-iprev { display:inline-block; width:18px; text-align:center; }
</style>
<script>
jQuery(function ($) {
	var tb = $('#advtpBtnTable tbody');
	if ($.fn.sortable) { tb.sortable({handle: '.advtp-drag', axis: 'y', items: 'tr.advtp-btnrow'}); }
	function iprev(tr) {
		var v = $.trim(tr.find('.advtp-i').val()), c = /^fa-/.test(v) ? 'fa ' + v : v;
		tr.find('.advtp-iprev').attr('class', 'advtp-iprev paddingrightonly ' + (/^(fa[srb]? )?fa-[a-z0-9-]+$/.test(c) ? c : ''));
	}
	function vis(tr) { tr.toggleClass('advtp-off', !tr.find('.advtp-v').prop('checked')); }
	tb.find('tr.advtp-btnrow').each(function () { iprev($(this)); vis($(this)); });
	tb.on('input', '.advtp-i', function () { iprev($(this).closest('tr')); });
	tb.on('change', '.advtp-v', function () { vis($(this).closest('tr')); });
	tb.on('change', '.advtp-t', function () {
		var tr = $(this).closest('tr'), d = $(this).val() === 'display';
		tr.find('.advtp-tpage').toggle(!d); tr.find('.advtp-tdisplay').toggle(d);
	});
	tb.on('click', '.advtp-del', function (e) { e.preventDefault(); $(this).closest('tr').remove(); });
	$('#advtpBtnAdd').on('click', function (e) {
		e.preventDefault();
		var tr = $($('#advtpBtnTpl').html()), id = 'b' + Date.now().toString(36).slice(-6);
		tr.attr('data-id', id).attr('data-k', 'advtpBtnRun:' + id);
		tb.append(tr); iprev(tr); tr.find('.advtp-l').focus();
	});
	$('input[name=mode]').on('change', function () { $('#advtpBtnEditor').css('opacity', $('input[name=mode]:checked').val() === 'common' ? .55 : 1); });
	$('#advtpBtnForm').on('submit', function () {
		var items = [], custom = [];
		tb.find('tr.advtp-btnrow').each(function () {
			var tr = $(this), k = tr.attr('data-k'), cset = tr.find('.advtp-cset').prop('checked');
			var it = {k: k, h: tr.find('.advtp-v').prop('checked') ? 0 : 1, l: $.trim(tr.find('.advtp-l').val()), i: $.trim(tr.find('.advtp-i').val()), c: cset ? tr.find('.advtp-c').val() : ''};
			if (tr.attr('data-custom') === '1') {
				var c = {id: tr.attr('data-id'), l: it.l, i: it.i, c: it.c, t: tr.find('.advtp-t').val()};
				if (c.t === 'page') { c.u = $.trim(tr.find('.advtp-u').val()); c.w = tr.find('.advtp-w').prop('checked') ? 1 : 0; } else { c.m = $.trim(tr.find('.advtp-m').val()); }
				custom.push(c);
				it = {k: k, h: it.h, l: '', i: '', c: ''};
			}
			items.push(it);
		});
		$('#advtpBtnLayout').val(JSON.stringify({items: items, custom: custom}));
	});
});
</script>
<?php
print dol_get_fiche_end();
llxFooter();
$db->close();
