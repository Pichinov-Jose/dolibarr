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
 * \file    lib/advancedtakepos_brand.lib.php
 * \ingroup advancedtakepos
 * \brief   Couleurs de marque du magasin (ADVANCEDTAKEPOS_BRAND_PRIMARY / _ACCENT / _SOFT) et teintes derivees, pour
 *          les boutons de TakePOS (ADVANCEDTAKEPOS_BRAND_THEME), les ecrans de caisse du module et le decompte imprime.
 *          Les teintes derivees gardent un contraste lisible quelle que soit la marque.
 */

/**
 * Couleur #rrggbb valide, sinon la valeur par defaut.
 *
 * @param  string $c   Couleur saisie
 * @param  string $def Defaut
 * @return string      #rrggbb en minuscules
 */
function advtpBrandHex($c, $def)
{
	$c = strtolower(trim((string) $c));
	return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : $def;
}

/**
 * @param  string $hex #rrggbb
 * @return int[]       r, g, b
 */
function advtpBrandRgb($hex)
{
	return array(hexdec(substr($hex, 1, 2)), hexdec(substr($hex, 3, 2)), hexdec(substr($hex, 5, 2)));
}

/**
 * Luminance relative (WCAG).
 *
 * @param  string $hex #rrggbb
 * @return float
 */
function advtpBrandLum($hex)
{
	$l = array();
	foreach (advtpBrandRgb($hex) as $v) {
		$v /= 255;
		$l[] = ($v <= 0.03928) ? $v / 12.92 : pow(($v + 0.055) / 1.055, 2.4);
	}
	return 0.2126 * $l[0] + 0.7152 * $l[1] + 0.0722 * $l[2];
}

/**
 * Rapport de contraste (WCAG) entre deux couleurs.
 *
 * @param  string $a #rrggbb
 * @param  string $b #rrggbb
 * @return float
 */
function advtpBrandContrast($a, $b)
{
	$x = advtpBrandLum($a);
	$y = advtpBrandLum($b);
	return (max($x, $y) + 0.05) / (min($x, $y) + 0.05);
}

/**
 * Melange de deux couleurs (t = part de $b).
 *
 * @param  string $a #rrggbb
 * @param  string $b #rrggbb
 * @param  float  $t 0..1
 * @return string    #rrggbb
 */
function advtpBrandMix($a, $b, $t)
{
	$p = advtpBrandRgb($a);
	$q = advtpBrandRgb($b);
	$out = '#';
	for ($i = 0; $i < 3; $i++) {
		$out .= sprintf('%02x', (int) round($p[$i] + ($q[$i] - $p[$i]) * $t));
	}
	return $out;
}

/**
 * Assombrit $c vers $toward jusqu'a un contraste minimal sur $bg.
 *
 * @param  string $c      #rrggbb
 * @param  string $bg     Fond
 * @param  float  $ratio  Contraste vise
 * @param  string $toward Couleur cible (noir par defaut)
 * @return string         #rrggbb
 */
function advtpBrandReadable($c, $bg, $ratio, $toward = '#000000')
{
	for ($t = 0; $t <= 1.0001; $t += 0.05) {
		$m = advtpBrandMix($c, $toward, $t);
		if (advtpBrandContrast($m, $bg) >= $ratio) {
			return $m;
		}
	}
	return $toward;
}

/**
 * Palette de marque et teintes derivees.
 *
 * @return array<string,string|bool> primary, accent, soft, primary2 (survol), secondary (pave), accentdark (icones,
 *                                   liseres lisibles sur blanc et sur soft), onaccent (texte sur l'accent), ring, set
 */
function advtpBrand()
{
	$primary = advtpBrandHex(getDolGlobalString('ADVANCEDTAKEPOS_BRAND_PRIMARY'), '#0e6a86');
	$accent = advtpBrandHex(getDolGlobalString('ADVANCEDTAKEPOS_BRAND_ACCENT'), '#0e6a86');
	$soft = advtpBrandHex(getDolGlobalString('ADVANCEDTAKEPOS_BRAND_SOFT'), '#f3f5f8');
	$set = (getDolGlobalString('ADVANCEDTAKEPOS_BRAND_PRIMARY') !== '');
	return array(
		'primary' => $primary,
		'accent' => $accent,
		'soft' => $soft,
		'primary2' => advtpBrandMix($primary, '#000000', 0.2),
		'secondary' => advtpBrandMix($primary, '#ffffff', 0.22),
		'border' => advtpBrandMix($soft, $primary, 0.12),
		'accentdark' => advtpBrandReadable($accent, $soft, 3.0, $primary),
		'onaccent' => (advtpBrandContrast($accent, '#ffffff') >= advtpBrandContrast($accent, $primary)) ? '#ffffff' : $primary,
		'onprimary' => (advtpBrandContrast($primary, '#ffffff') >= 4.5) ? '#ffffff' : '#000000',
		'ring' => advtpBrandMix($accent, '#ffffff', 0.35),
		'set' => $set,
	);
}
