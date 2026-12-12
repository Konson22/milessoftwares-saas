<?php
// Since 2026-12-11 the wide logos come from the "Sky Blue" lockup (logo-lockup.png) and the
// icons/favicons from the MGS globe mark (logo-original.png): run the lockup mode into a temp
// folder and copy only logo-with-text* and logo-site*; the compose mode writes the icons.
// Regenerate: php -d memory_limit=2G scripts/cut-logo.php public/images/logo-original.png public/images/logo-wordmark.png public
// Lockup:     php -d memory_limit=2G scripts/cut-logo.php public/images/logo-lockup.png - <temp dir>
//
// Cuts the Miles Global Softwares logo variants (2026-12-11: "MGS Globe Swoosh Logo",
// 1536×1024 transparent: navy "MGS", blue globe, orange swoosh; was the 2026-12-09 orbit).
// - logo-original.png: "MGS Orbital Wave Logo" (1254×1254, transparent): navy
//   "MGS" under a navy globe, a sky-to-royal-blue orbit with two circuit
//   nodes, a sky blue and silver wave. It is the mark; the wordmark
//   (logo-wordmark.png, "Miles Global / Softwares") is set beside it:
//   "Miles Global" in the logo navy, "Softwares" in its royal blue.
// - With "-" as the second argument the source is a whole lockup instead,
//   whose left part (x < 728) is the mark (the red logo of 2026-12-07).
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
            $to = $map(($c >> 16) & 255, ($c >> 8) & 255, $c & 255);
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

// The new mark's navy is darker and less blue than the old one.
$isMarkNavy = fn (int $r, int $g, int $b) => $r < 80 && $g < 90 && $b < 130 && $b >= $r + 8;
$lockupMode = $wordSrc === '-';
$source = load($markSrc);
// A white page is taken out; a transparent source passes through.
$hasAlpha = ((imagecolorat($source, 0, 0) >> 24) & 127) > 0;
$source = $hasAlpha ? $source : unwhite($source);
if ($lockupMode) {
    $ring = blank(728, imagesy($source));
    imagecopy($ring, $source, 0, 0, 0, 0, 728, imagesy($source));
    $mark = trim_box($ring);
} else {
    $mark = trim_box($source);
}
// Deep blue (the royal end of the orbit): lifted towards sky blue on navy.
$isDeepBlue = fn (int $r, int $g, int $b) => $r < 40 && $b > 140 && $g < 150;
$lift = fn (int $r, int $g, int $b) => [$r, min(255, $g + 70), min(255, $b + 35)];
$markLight = recolour($mark, function ($r, $g, $b) use ($isMarkNavy, $isDeepBlue, $lift) {
    if ($isMarkNavy($r, $g, $b)) {
        return [255, 255, 255];
    }
    // The logo's silver and sky blue read on navy as they are.
    return $isDeepBlue($r, $g, $b) ? $lift($r, $g, $b) : null;
});

$whole = trim_box($source);
$wholeLight = recolour($whole, function ($r, $g, $b) use ($isMarkNavy, $isDeepBlue, $lift, $lockupMode) {
    if ($isMarkNavy($r, $g, $b)) {
        return [255, 255, 255];
    }

    // A lockup's blues sit in shaded fills (the Softwares pill); lifting part of a shade bands it.
    return $isDeepBlue($r, $g, $b) && ! $lockupMode ? $lift($r, $g, $b) : null;
});
$word = $lockupMode ? $whole : trim_box(load($wordSrc), 0);
$wordDark = recolour($word, function ($r, $g, $b) use ($isNavy) {
    if ($isNavy($r, $g, $b)) {
        return [0x01, 0x21, 0x53];
    }

    return $b > 120 ? [0x00, 0x68, 0xc0] : null;
});
$wordLight = recolour($word, function ($r, $g, $b) use ($isNavy) {
    if ($isNavy($r, $g, $b)) {
        return [255, 255, 255];
    }

    return $b > 120 ? [0x00, 0xb4, 0xf0] : null;
});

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
