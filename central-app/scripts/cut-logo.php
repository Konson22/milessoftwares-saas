<?php
// Since 2026-12-15 logo-original.png is the whole lockup (1672×941 on white: navy "MGS", ring and
// "Miles Global", red "Softwares" and swooshes; the mark is x < 548), so lockup mode:
// Regenerate: php -d memory_limit=2G scripts/cut-logo.php public/images/logo-original.png - public
//
// - logo-original.png: "MGS Orbital Wave Logo" (1254×1254, transparent): navy
//   "MGS" under a navy globe, a sky-to-royal-blue orbit with two circuit
//   nodes, a sky blue and silver wave. It is the mark; the wordmark
//   (logo-wordmark.png, "Miles Global / Softwares") is set beside it:
//   "Miles Global" in the logo navy, "Softwares" in its royal blue.
// - With "-" as the second argument the source is a whole lockup instead,
//   whose left part (x < $markWidth) is the mark.
//
// The -light variants, for the site's navy bands: navy turns white, the
// deep blues of the orbit lighten so they read on navy, "Softwares" turns
// sky blue; silver stays.
[$_, $markSrc, $wordSrc, $public] = $argv;
$images = "$public/images";

function load(string $path): GdImage
{
    $im = imagecreatefrompng($path);
    imagepalettetotruecolor($im);
    imagesavealpha($im, true);
    imagealphablending($im, false);

    return $im;
}

function blank(int $w, int $h): GdImage
{
    $c = imagecreatetruecolor($w, $h);
    imagesavealpha($c, true);
    imagealphablending($c, false);
    imagefilledrectangle($c, 0, 0, $w, $h, imagecolorallocatealpha($c, 0, 0, 0, 127));

    return $c;
}

/** Crop to the visible pixels, with a margin. */
function trim_box(GdImage $im, int $pad = 4): GdImage
{
    [$W, $H] = [imagesx($im), imagesy($im)];
    [$x0, $y0, $x1, $y1] = [$W, $H, 0, 0];
    for ($y = 0; $y < $H; $y++) {
        for ($x = 0; $x < $W; $x++) {
            if (((imagecolorat($im, $x, $y) >> 24) & 127) < 110) {
                [$x0, $y0, $x1, $y1] = [min($x0, $x), min($y0, $y), max($x1, $x), max($y1, $y)];
            }
        }
    }
    $w = $x1 - $x0 + 1 + 2 * $pad;
    $h = $y1 - $y0 + 1 + 2 * $pad;
    $c = blank($w, $h);
    imagecopy($c, $im, $pad, $pad, $x0, $y0, $x1 - $x0 + 1, $y1 - $y0 + 1);

    return $c;
}

/** Apply $map(r, g, b) => [r, g, b] | null to every visible pixel. */
function recolour(GdImage $im, callable $map): GdImage
{
    [$W, $H] = [imagesx($im), imagesy($im)];
    $out = blank($W, $H);
    imagecopy($out, $im, 0, 0, 0, 0, $W, $H);
    for ($y = 0; $y < $H; $y++) {
        for ($x = 0; $x < $W; $x++) {
            $c = imagecolorat($im, $x, $y);
            $a = ($c >> 24) & 127;
            if ($a === 127) {
                continue;
            }
            $to = $map(($c >> 16) & 255, ($c >> 8) & 255, $c & 255, $x, $y);
            if ($to !== null) {
                imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, $to[0], $to[1], $to[2], $a));
            }
        }
    }

    return $out;
}

function resize(GdImage $img, int $w, int $h, ?array $bg = null): GdImage
{
    $c = blank($w, $h);
    if ($bg) {
        imagefilledrectangle($c, 0, 0, $w, $h, imagecolorallocate($c, ...$bg));
    }
    imagealphablending($c, true);
    $k = min($w / imagesx($img), $h / imagesy($img));
    [$tw, $th] = [(int) round(imagesx($img) * $k), (int) round(imagesy($img) * $k)];
    imagecopyresampled($c, $img, intdiv($w - $tw, 2), intdiv($h - $th, 2), 0, 0, $tw, $th, imagesx($img), imagesy($img));

    return $c;
}

$save = function (GdImage $img, string $path) {
    imagesavealpha($img, true);
    str_ends_with($path, '.webp') ? imagewebp($img, $path, 90) : imagepng($img, $path, 9);
    echo basename($path).' '.imagesx($img).'x'.imagesy($img)."\n";
};

// Navy: dark and blue-leaning (the letters, "Miles Global").
$isNavy = fn (int $r, int $g, int $b) => $r < 70 && $g < 90 && $b < 170 && $b > $r + 25 && ($r + $g + $b) < 260;
// Grey: the silver slashes.
$isGrey = fn (int $r, int $g, int $b) => abs($r - $g) < 18 && abs($g - $b) < 18;

/**
 * A white page made transparent by the lowest colour channel: white goes, saturated colour (the pale
 * yellow highlights too) stays opaque, and only the edge ramp is un-blended from white.
 */
function unwhite_solid(GdImage $im): GdImage
{
    [$W, $H] = [imagesx($im), imagesy($im)];
    $out = blank($W, $H);
    for ($y = 0; $y < $H; $y++) {
        for ($x = 0; $x < $W; $x++) {
            $c = imagecolorat($im, $x, $y);
            [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
            $a = max(0.0, min(1.0, (250 - min($r, $g, $b)) / 60));
            if ($a < 0.02) {
                continue;
            }
            $un = fn (int $v) => (int) max(0, min(255, round(($v - 255 * (1 - $a)) / $a)));
            imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, $un($r), $un($g), $un($b), (int) round(127 * (1 - $a))));
        }
    }

    return $out;
}

/** A white page made transparent: colour-to-alpha against white. */
function unwhite(GdImage $im): GdImage
{
    [$W, $H] = [imagesx($im), imagesy($im)];
    $out = blank($W, $H);
    for ($y = 0; $y < $H; $y++) {
        for ($x = 0; $x < $W; $x++) {
            $c = imagecolorat($im, $x, $y);
            [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
            $a = max(255 - $r, 255 - $g, 255 - $b) / 255;
            if ($a < 0.04) {
                continue;
            }
            $un = fn (int $v) => (int) max(0, min(255, round(($v - 255 * (1 - $a)) / $a)));
            imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, $un($r), $un($g), $un($b), (int) round(127 * (1 - $a))));
        }
    }

    return $out;
}

// Since 2026-12-16 logo-original.png is "Navy-gold interlocking M logo.png" (1254x1254 on white, mark only),
// set beside logo-wordmark.png (navy "Miles Global", royal "Softwares", cut from "Miles Global Software Logo.png"):
// php -d memory_limit=2G scripts/cut-logo.php public/images/logo-original.png public/images/logo-wordmark.png public
// With "-" as the second argument the source is a whole lockup instead (mark = x < $markWidth).
// The wordmark navy: white on dark bands. The emblem keeps its own colours.
$isMarkNavy = fn (int $r, int $g, int $b) => $r < 40 && $g < 70 && $b < 130 && $b > $g + 40;
$markWidth = 686;
$lockupMode = $wordSrc === '-';
$source = load($markSrc);
// A white page is taken out; a transparent source passes through.
$hasAlpha = ((imagecolorat($source, 0, 0) >> 24) & 127) > 0;
$source = $hasAlpha ? $source : unwhite_solid($source);
if ($lockupMode) {
    $ring = blank($markWidth, imagesy($source));
    imagecopy($ring, $source, 0, 0, 0, 0, $markWidth, imagesy($source));
    $mark = trim_box($ring);
} else {
    $mark = trim_box($source);
}
// The emblem's navy (#0C2961) vanishes on navy bands: lifted towards a lighter blue, smoothly so the shading does not band.
$liftDeep = function (int $r, int $g, int $b): array {
    // Blue pixels only: the gold's dark shading keeps its colour.
    if ($b < $r + 10) {
        return [$r, $g, $b];
    }
    $lum = 0.3 * $r + 0.59 * $g + 0.11 * $b;
    $k = max(0.0, (100 - $lum) / 100) * 0.62;

    return [(int) round($r + (80 - $r) * $k), (int) round($g + (135 - $g) * $k), (int) round($b + (235 - $b) * $k)];
};
$markLight = recolour($mark, fn ($r, $g, $b) => $liftDeep($r, $g, $b));

$whole = trim_box($source);
$wholeLight = recolour($whole, function ($r, $g, $b, $x) use ($isMarkNavy, $liftDeep, $markWidth) {
    // The trimmed lockup starts a few px left of the source, hence the small offset.
    if ($x < $markWidth - 40) {
        return $liftDeep($r, $g, $b);
    }
    if ($isMarkNavy($r, $g, $b)) {
        return [255, 255, 255];
    }

    // "Softwares", royal on light: sky blue on navy.
    return $b > 150 && $r < 120 ? [0x01, 0xC6, 0xFE] : null;
});
$word = $lockupMode ? $whole : trim_box(load($wordSrc), 0);
// The wordmark file is navy "Miles Global" and royal "Softwares" (cut from an earlier lockup); here
// navy #0C2961 and deep gold #C28100 (3.2:1 on white); on dark bands white and gold #FFC20E.
$isRoyal = fn (int $r, int $g, int $b) => $b > 150 && $r < 120;
$wordDark = recolour($word, fn ($r, $g, $b) => $isMarkNavy($r, $g, $b) ? [0x0C, 0x29, 0x61] : ($isRoyal($r, $g, $b) ? [0xC2, 0x81, 0x00] : null));
$wordLight = recolour($word, fn ($r, $g, $b) => $isMarkNavy($r, $g, $b) ? [255, 255, 255] : ($isRoyal($r, $g, $b) ? [0xFF, 0xC2, 0x0E] : null));

/** The mark, then the name, on one line, $h px high. */
$lockup = function (GdImage $m, GdImage $w, int $h): GdImage {
    $mh = $h;
    $mw = (int) round(imagesx($m) * $mh / imagesy($m));
    $wh = (int) round($h * 0.62);
    $ww = (int) round(imagesx($w) * $wh / imagesy($w));
    $gap = (int) round($h * 0.1);
    $c = blank($mw + $gap + $ww, $h);
    imagealphablending($c, true);
    imagecopyresampled($c, $m, 0, 0, 0, 0, $mw, $mh, imagesx($m), imagesy($m));
    imagecopyresampled($c, $w, $mw + $gap, intdiv($h - $wh, 2), 0, 0, $ww, $wh, imagesx($w), imagesy($w));

    return $c;
};

$scaled = fn (GdImage $im, int $h) => resize($im, (int) round(imagesx($im) * $h / imagesy($im)), $h);
$full = $lockupMode ? $scaled($whole, 320) : $lockup($mark, $wordDark, 320);
$fullLight = $lockupMode ? $scaled($wholeLight, 320) : $lockup($markLight, $wordLight, 320);
$save($full, "$images/logo-with-text.png");
$save($fullLight, "$images/logo-with-text-light.png");
$save($full, "$images/logo-site.png");
$save($fullLight, "$images/logo-site-light.png");
$save($scaled($full, 160), "$images/logo-site.webp");
$save($scaled($fullLight, 160), "$images/logo-site-light.webp");

// The mark alone, square.
$square = function (GdImage $m): GdImage {
    $side = max(imagesx($m), imagesy($m));
    $c = blank($side, $side);
    imagecopy($c, $m, intdiv($side - imagesx($m), 2), intdiv($side - imagesy($m), 2), 0, 0, imagesx($m), imagesy($m));

    return $c;
};
$sq = $square($mark);
$sqLight = $square($markLight);
$save(resize($sq, 256, 256), "$images/logo-icon.png");
$save(resize($sqLight, 256, 256), "$images/logo-icon-light.png");
$save(resize($sq, 96, 96), "$public/favicon-96x96.png");
$save(resize($sq, 180, 180, [255, 255, 255]), "$public/apple-touch-icon.png");

$entries = [];
foreach ([16, 32, 48] as $s) {
    ob_start();
    $i = resize($sq, $s, $s);
    imagesavealpha($i, true);
    imagepng($i, null, 9);
    $entries[$s] = ob_get_clean();
}
$ico = pack('vvv', 0, 1, count($entries));
$offset = 6 + 16 * count($entries);
$data = '';
foreach ($entries as $s => $png) {
    $ico .= pack('CCCCvvVV', $s, $s, 0, 0, 1, 32, strlen($png), $offset);
    $offset += strlen($png);
    $data .= $png;
}
file_put_contents("$public/favicon.ico", $ico.$data);
echo "favicon.ico 16/32/48\n";
