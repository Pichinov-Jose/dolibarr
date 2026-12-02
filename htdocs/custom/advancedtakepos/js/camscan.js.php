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
 * \file    js/camscan.js.php
 * \ingroup advancedtakepos
 * \brief   Lecture d'un code-barres par l'appareil photo dans la caisse (ADVANCEDTAKEPOS_CAMERA_SCAN), sur telephone et
 *          tablette : bouton camera a cote de la recherche, visee plein ecran, le code lu part dans la recherche comme
 *          un scan de douchette (ajout direct au panier quand il designe un seul produit). Lectures en continu pour
 *          enchainer les articles. Moteurs repris du module scancapture : BarcodeDetector natif (Chrome Android) quand
 *          il lit EAN/UPC et Code 128, sinon ZXing (js/zxing-library.min.js, charge au premier usage). Seule la zone du
 *          cadre de visee est decodee, a la resolution du flux : un code petit dans l'image se lit mal en plein cadre.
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

top_httphead('application/javascript');

$langs->load('advancedtakepos@advancedtakepos');
$t = array();
foreach (array('AdvTakeposCamBtn', 'AdvTakeposCamStarting', 'AdvTakeposCamAim', 'AdvTakeposCamDenied', 'AdvTakeposCamNone', 'AdvTakeposCamBusy', 'AdvTakeposCamError', 'AdvTakeposCamClose', 'AdvTakeposCamTorch') as $k) {
	$t[$k] = dol_escape_js($langs->transnoentitiesnoconv($k));
}
// %s remplace par un repere : transnoentitiesnoconv() passe toujours par sprintf.
foreach (array('AdvTakeposCamAdded', 'AdvTakeposCamNotFound', 'AdvTakeposCamSeveral') as $k) {
	$t[$k] = dol_escape_js($langs->transnoentitiesnoconv($k, '__X__'));
}
$zxing = dol_buildpath('/advancedtakepos/js/zxing-library.min.js', 1).'?v='.((int) @filemtime(__DIR__.'/zxing-library.min.js'));
?>
(function () {
	if (window.__advtpCamScan) { return; }
	window.__advtpCamScan = 1;
	var T = <?php echo json_encode($t, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP); ?>;
	var ZXURL = '<?php echo dol_escape_js($zxing); ?>';
	var search = document.getElementById('search');
	if (!search || !(navigator.mediaDevices && navigator.mediaDevices.getUserMedia)) { return; }
	// Telephone et tablette : ecran tactile. Les postes de bureau gardent la douchette.
	var touch = (window.matchMedia && window.matchMedia('(pointer: coarse)').matches) || navigator.maxTouchPoints > 0;
	if (!touch) { return; }

	var css = '.advtp-cambtn{display:none;flex:0 0 auto;cursor:pointer;color:var(--colortextbackhmenu);padding:0 8px;font-size:1.35em;line-height:1;vertical-align:middle;}'
		+ '@media screen and (max-width:1024px){.advtp-cambtn{display:inline-block;}}'
		+ '#advtpCam{display:none;position:fixed;inset:0;background:#000;z-index:200000;}'
		+ '#advtpCam video{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;}'
		+ '#advtpCam .aim{position:absolute;left:50%;top:42%;transform:translate(-50%,-50%);width:min(80vw,440px);height:150px;border:2px solid rgba(255,255,255,.9);border-radius:10px;box-shadow:0 0 0 100vmax rgba(0,0,0,.35);}'
		+ '#advtpCam .aim:before{content:"";position:absolute;left:8%;right:8%;top:50%;height:2px;background:rgba(229,57,53,.85);}'
		+ '#advtpCamMsg{position:absolute;left:0;right:0;top:max(16px,env(safe-area-inset-top));text-align:center;color:#fff;font-size:1.05em;padding:0 16px;text-shadow:0 1px 3px #000;z-index:1;}'
		+ '#advtpCamRes{position:absolute;left:50%;top:calc(42% + 100px);transform:translateX(-50%);max-width:90vw;text-align:center;color:#fff;font-size:1.15em;font-weight:bold;padding:8px 16px;border-radius:8px;z-index:1;display:none;}'
		+ '#advtpCamRes.ok{background:#2e7d32;}#advtpCamRes.ko{background:#c62828;}#advtpCamRes.info{background:#ef6c00;}'
		+ '#advtpCam .ctl{position:absolute;left:0;right:0;bottom:max(20px,env(safe-area-inset-bottom));display:flex;justify-content:center;gap:22px;z-index:1;}'
		+ '#advtpCam .ctl button{background:rgba(255,255,255,.16);color:#fff;border:1px solid rgba(255,255,255,.6);border-radius:50%;width:64px;height:64px;font-size:1.6em;line-height:1;cursor:pointer;}'
		+ '#advtpCam .ctl button.on{background:#fbc02d;border-color:#fbc02d;color:#000;}';
	jQuery('head').append(jQuery('<style id="advtp-camscan-style"></style>').text(css));
	jQuery('body').append('<div id="advtpCam"><video id="advtpCamVideo" playsinline muted autoplay></video><div class="aim"></div><div id="advtpCamMsg"></div><div id="advtpCamRes"></div>'
		+ '<div class="ctl"><button type="button" id="advtpCamTorch" style="display:none"><span class="fa fa-bolt"></span></button><button type="button" id="advtpCamClose">&times;</button></div></div>');
	jQuery('#advtpCamTorch').attr('title', T.AdvTakeposCamTorch).attr('aria-label', T.AdvTakeposCamTorch);
	jQuery('#advtpCamClose').attr('title', T.AdvTakeposCamClose).attr('aria-label', T.AdvTakeposCamClose);
	var btn = jQuery('<span id="advtpCamBtn" class="advtp-cambtn fa fa-camera" role="button"></span>').attr('title', T.AdvTakeposCamBtn).attr('aria-label', T.AdvTakeposCamBtn);
	jQuery(search).after(btn);
	if (navigator.mediaDevices.enumerateDevices) {
		navigator.mediaDevices.enumerateDevices().then(function (devs) {
			if (!devs.some(function (d) { return d.kind === 'videoinput'; })) { btn.remove(); }
		}).catch(function () {});
	}

	var audio = null, ctrl = null, track = null, open = false, busy = false, lastCode = '', lastAt = 0;
	function beep(ok) {
		try {
			if (!audio) { audio = new (window.AudioContext || window.webkitAudioContext)(); }
			if (audio.state === 'suspended') { audio.resume(); }
			var o = audio.createOscillator(), g = audio.createGain();
			o.type = 'square'; o.frequency.value = ok ? 1400 : 500; g.gain.value = 0.15;
			o.connect(g); g.connect(audio.destination);
			o.start(); o.stop(audio.currentTime + (ok ? 0.12 : 0.3));
		} catch (e) {}
		if (navigator.vibrate) { try { navigator.vibrate(ok ? 80 : [60, 60, 60]); } catch (e) {} }
	}
	function loadZXing() {
		return new Promise(function (res, rej) {
			if (window.ZXing) { res(); return; }
			var s = document.createElement('script');
			s.src = ZXURL;
			s.onload = res;
			s.onerror = function () { rej(new Error('ZXing')); };
			document.head.appendChild(s);
		});
	}
	// Cadre de visee (+ marge) en coordonnees du flux natif, compte tenu du recadrage object-fit: cover.
	function aimRegion(v) {
		var vw = v.videoWidth, vh = v.videoHeight;
		if (!vw || !vh) { return null; }
		var dw = v.clientWidth || window.innerWidth, dh = v.clientHeight || window.innerHeight;
		var scale = Math.max(dw / vw, dh / vh);
		var offX = (vw - dw / scale) / 2, offY = (vh - dh / scale) / 2;
		var aim = document.querySelector('#advtpCam .aim');
		var r = aim ? aim.getBoundingClientRect() : {left: dw * 0.1, top: dh * 0.3, width: dw * 0.8, height: dh * 0.25};
		var mx = r.width * 0.15, my = r.height * 0.35;
		var x = Math.max(0, offX + (r.left - mx) / scale), y = Math.max(0, offY + (r.top - my) / scale);
		return {x: x, y: y, w: Math.min(vw - x, (r.width + 2 * mx) / scale), h: Math.min(vh - y, (r.height + 2 * my) / scale)};
	}
	function getStream() {
		return navigator.mediaDevices.getUserMedia({audio: false, video: {facingMode: {ideal: 'environment'}, width: {ideal: 1920}, height: {ideal: 1080}}});
	}
	// Decodage continu de la zone de visee : onResult(texte) a chaque lecture ; rend {stop, ready}.
	function startZXing(v, onResult) {
		var stopped = false, timer = null, stream = null;
		var ready = loadZXing().then(getStream).then(function (s) {
			if (stopped) { s.getTracks().forEach(function (t) { t.stop(); }); return; }
			stream = s; v.srcObject = s;
			var hints = new Map();
			hints.set(ZXing.DecodeHintType.POSSIBLE_FORMATS, [ZXing.BarcodeFormat.EAN_13, ZXing.BarcodeFormat.UPC_A, ZXing.BarcodeFormat.EAN_8, ZXing.BarcodeFormat.CODE_128]);
			hints.set(ZXing.DecodeHintType.TRY_HARDER, true);
			var reader = new ZXing.MultiFormatReader();
			reader.setHints(hints);
			var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', {willReadFrequently: true});
			function tick() {
				if (stopped) { return; }
				var rg = aimRegion(v);
				if (!busy && rg && rg.w > 50 && rg.h > 20) {
					canvas.width = Math.round(rg.w); canvas.height = Math.round(rg.h);
					ctx.drawImage(v, rg.x, rg.y, rg.w, rg.h, 0, 0, canvas.width, canvas.height);
					try {
						var res = reader.decode(new ZXing.BinaryBitmap(new ZXing.HybridBinarizer(new ZXing.HTMLCanvasElementLuminanceSource(canvas))));
						if (res && !stopped) { onResult(res.getText()); }
					} catch (e) {} // aucune image sans code ne se lit : normal
					reader.reset();
				}
				timer = setTimeout(tick, 120);
			}
			v.play().catch(function () {});
			tick();
		});
		return {stop: function () { stopped = true; if (timer) { clearTimeout(timer); } if (stream) { try { stream.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {} } }, ready: ready};
	}
	// Moteur natif (BarcodeDetector de Chrome Android) quand il lit Code 128 et EAN/UPC, sinon ZXing.
	var nativeFmts = null;
	function nativeCheck() {
		if (!nativeFmts) {
			nativeFmts = ('BarcodeDetector' in window) ? window.BarcodeDetector.getSupportedFormats().then(function (f) {
				var ok = ['ean_13', 'upc_a', 'ean_8', 'code_128'].filter(function (x) { return f.indexOf(x) !== -1; });
				return (ok.indexOf('code_128') !== -1 && ok.length >= 2) ? ok : [];
			}).catch(function () { return []; }) : Promise.resolve([]);
		}
		return nativeFmts;
	}
	nativeCheck();
	function startDecoder(v, onResult) {
		var stopped = false, inner = null, timer = null, stream = null;
		var ready = nativeCheck().then(function (fmts) {
			if (stopped) { return; }
			if (!fmts.length) { inner = startZXing(v, onResult); return inner.ready; }
			var det = new window.BarcodeDetector({formats: fmts});
			return getStream().then(function (s) {
				if (stopped) { s.getTracks().forEach(function (t) { t.stop(); }); return; }
				stream = s; v.srcObject = s;
				var canvas = document.createElement('canvas'), ctx = canvas.getContext('2d', {willReadFrequently: true}), pending = false;
				function tick() {
					if (stopped) { return; }
					var rg = (v.readyState >= 2) ? aimRegion(v) : null;
					if (!busy && !pending && rg && rg.w > 50 && rg.h > 20) {
						canvas.width = Math.round(rg.w); canvas.height = Math.round(rg.h);
						ctx.drawImage(v, rg.x, rg.y, rg.w, rg.h, 0, 0, canvas.width, canvas.height);
						pending = true;
						det.detect(canvas).then(function (codes) {
							pending = false;
							if (!stopped && codes && codes.length && codes[0].rawValue) { onResult(String(codes[0].rawValue).trim()); }
						}).catch(function () { pending = false; });
					}
					timer = setTimeout(tick, 120);
				}
				v.play().catch(function () {});
				tick();
			});
		});
		return {stop: function () { stopped = true; if (timer) { clearTimeout(timer); } if (inner) { try { inner.stop(); } catch (e) {} } if (stream) { try { stream.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {} } }, ready: ready};
	}

	var resTimer = null;
	function showRes(cls, txt) {
		if (resTimer) { clearTimeout(resTimer); }
		jQuery('#advtpCamRes').attr('class', cls).text(txt).show();
		resTimer = setTimeout(function () { jQuery('#advtpCamRes').fadeOut(200); }, 2200);
	}
	function close() {
		open = false; busy = false;
		if (ctrl) { try { ctrl.stop(); } catch (e) {} }
		ctrl = null; track = null;
		var v = document.getElementById('advtpCamVideo');
		if (v && v.srcObject) { try { v.srcObject.getTracks().forEach(function (t) { t.stop(); }); } catch (e) {} v.srcObject = null; }
		jQuery('#advtpCam').hide();
		jQuery('#advtpCamTorch').hide().removeClass('on');
	}
	function fail(e) {
		var n = (e && e.name) || '';
		var m = (n === 'NotAllowedError' || n === 'SecurityError') ? T.AdvTakeposCamDenied
			: ((n === 'NotFoundError' || n === 'OverconstrainedError') ? T.AdvTakeposCamNone
			: (n === 'NotReadableError' ? T.AdvTakeposCamBusy : T.AdvTakeposCamError + ' ' + ((e && e.message) || n)));
		jQuery('#advtpCamMsg').html('<span class="fa fa-exclamation-triangle"></span> ').append(document.createTextNode(m));
	}
	// Le code lu part dans la recherche comme un scan de douchette ; le coeur ajoute le produit au panier quand la
	// recherche ne rend que lui et que son code-barres est le code lu. La reponse dit quoi afficher dans la visee.
	function submit(code) {
		// Code pris en charge ailleurs (dossier SAV-… : js/sav.js.php) : il ne part pas dans la recherche produits.
		if (typeof window.advtpScanIntercept === 'function' && window.advtpScanIntercept(code)) {
			beep(true);
			close();
			return;
		}
		busy = true;
		search.value = code;
		var guard = setTimeout(function () { jQuery(document).off('ajaxComplete.advtpcam'); busy = false; }, 8000); // pas de reponse : on reprend
		jQuery(document).off('ajaxComplete.advtpcam').on('ajaxComplete.advtpcam', function (e, x, st) {
			if (!st || !st.url || st.url.indexOf('action=search') < 0) { return; }
			jQuery(document).off('ajaxComplete.advtpcam');
			clearTimeout(guard);
			var d = x && x.responseJSON;
			if (!d) { try { d = JSON.parse(x.responseText); } catch (er) { d = null; } }
			var n = jQuery.isArray(d) ? d.length : -1;
			if (n === 1 && d[0] && d[0].object === 'product' && String(d[0].barcode) === code) {
				beep(true);
				showRes('ok', T.AdvTakeposCamAdded.replace('__X__', d[0].label || code));
				setTimeout(function () { busy = false; }, 1200);
			} else if (n === 0) {
				beep(false);
				showRes('ko', T.AdvTakeposCamNotFound.replace('__X__', code));
				setTimeout(function () { busy = false; }, 1500);
			} else {
				// Plusieurs produits (ou reponse inattendue) : la liste est affichee, on rend la main pour choisir.
				beep(true);
				close();
			}
		});
		window.advtpEnterSearch = 1;
		if (typeof Search2 === 'function') { Search2('', null); }
	}
	function openCam() {
		if (open) { return; }
		open = true; busy = false; lastCode = ''; lastAt = 0;
		if (document.activeElement && document.activeElement.blur) { document.activeElement.blur(); } // pas de clavier sous la visee
		jQuery('#advtpCamMsg').text(T.AdvTakeposCamStarting);
		jQuery('#advtpCamRes').hide();
		jQuery('#advtpCam').show();
		try { if (!audio) { audio = new (window.AudioContext || window.webkitAudioContext)(); } } catch (e) {} // debloque dans le geste (iOS)
		var v = document.getElementById('advtpCamVideo');
		v.onplaying = function () {
			jQuery('#advtpCamMsg').text(T.AdvTakeposCamAim);
			try {
				track = v.srcObject && v.srcObject.getVideoTracks()[0];
				var caps = track && track.getCapabilities ? track.getCapabilities() : {};
				if (caps.torch) { jQuery('#advtpCamTorch').show(); }
				// Codes 1D : mise au point continue et zoom x2 quand disponibles (iPhone : objectif principal).
				var adv = [];
				if (caps.focusMode && caps.focusMode.indexOf && caps.focusMode.indexOf('continuous') >= 0) { adv.push({focusMode: 'continuous'}); }
				if (caps.zoom && caps.zoom.max >= 2) { adv.push({zoom: Math.max(caps.zoom.min || 1, Math.min(2, caps.zoom.max))}); }
				if (adv.length) { track.applyConstraints({advanced: adv}).catch(function () {}); }
			} catch (e) {}
		};
		try {
			ctrl = startDecoder(v, function (text) {
				if (!open || busy || !text) { return; }
				var now = Date.now();
				if (text === lastCode && now - lastAt < 2500) { return; } // meme etiquette encore dans le cadre
				lastCode = text; lastAt = now;
				submit(text);
			});
		} catch (e) { fail(e); return; }
		if (ctrl && ctrl.ready && ctrl.ready.catch) { ctrl.ready.catch(fail); }
	}
	btn.on('click', function (e) { e.preventDefault(); openCam(); });
	jQuery('#advtpCamClose').on('click', function (e) { e.preventDefault(); close(); });
	jQuery('#advtpCamTorch').on('click', function (e) {
		e.preventDefault();
		if (!track) { return; }
		var on = !jQuery(this).hasClass('on');
		track.applyConstraints({advanced: [{torch: on}]}).then(function () { jQuery('#advtpCamTorch').toggleClass('on', on); }).catch(function () {});
	});
	jQuery(document).on('keydown', function (e) { if (e.key === 'Escape' && open) { close(); } });
})();
