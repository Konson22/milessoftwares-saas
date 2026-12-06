<?php

// Regenerate: php -d memory_limit=2G scripts/cut-logo.php public/images/logo-original.png public
//
// Cuts the Miles Global Softwares logo variants from the official logo
// (2172×724, white page): a globe mark on the left (blue and green lines,
// a yellow arc, circuit traces, navy "MGS") and, to its right, "Miles
// Global" in navy over "Softwares" in green. The site uses no green text, so
// "Softwares" is recoloured to the logo blue (#0068c8).
//
// The page and the white cells inside the globe are removed (every
// near-white pixel goes), with the fringe within two pixels of them softened
// by colour-to-alpha against white. The -light variants, for dark
// backgrounds, turn the navy ("Miles Global" and "MGS") white and the blue
// "Softwares" yellow (#fcbc00).
//
// The mark (logo-icon, favicons, apple-touch) is the globe, cropped from the
// logo: everything left of x 800.
[$_, $src, $public] = $argv;
$images = "$public/images";

$im = imagecreatefrompng($src);
imagepalettetotruecolor($im);
$W = imagesx($im);
$H = imagesy($im);
$rgb = fn (int $c) => [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];

// 1. Near-white pixels: the page and the cells inside the globe.
$white = array_fill(0, $W * $H, false);
for ($y = 0; $y < $H; $y++) {
    for ($x = 0; $x < $W; $x++) {
        $white[$y * $W + $x] = min($rgb(imagecolorat($im, $x, $y))) > 232;
    }
}

// 2. The logo on transparency; pixels within two of a white one fade with their whiteness.
$cut = imagecreatetruecolor($W, $H);
imagesavealpha($cut, true);
imagealphablending($cut, false);
imagefilledrectangle($cut, 0, 0, $W, $H, imagecolorallocatealpha($cut, 0, 0, 0, 127));
[$bx0, $by0, $bx1, $by1] = [$W, $H, 0, 0];
for ($y = 0; $y < $H; $y++) {
    for ($x = 0; $x < $W; $x++) {
        if ($white[$y * $W + $x]) {
            continue;
        }
        [$r, $g, $b] = $rgb(imagecolorat($im, $x, $y));
        $edge = false;
        for ($dy = -2; $dy <= 2 && ! $edge; $dy++) {
            for ($dx = -2; $dx <= 2; $dx++) {
                $nx = $x + $dx;
                $ny = $y + $dy;
                if ($nx >= 0 && $ny >= 0 && $nx < $W && $ny < $H && $white[$ny * $W + $nx]) {
                    $edge = true;
                    break;
                }
            }
        }
        $a = 0;
        if ($edge) {
            // Colour-to-alpha against white: the least opacity that explains the pixel.
            $op = max((255 - $r), (255 - $g), (255 - $b)) / 255;
            if ($op < 0.04) {
                continue;
            }
            [$r, $g, $b] = array_map(fn ($v) => (int) round(255 - (255 - $v) / $op), [$r, $g, $b]);
            $a = (int) round(127 * (1 - $op));
        }
        imagesetpixel($cut, $x, $y, imagecolorallocatealpha($cut, max(0, $r), max(0, $g), max(0, $b), $a));
        [$bx0, $by0, $bx1, $by1] = [min($bx0, $x), min($by0, $y), max($bx1, $x), max($by1, $y)];
    }
}
printf("logo box %d,%d to %d,%d\n", $bx0, $by0, $bx1, $by1);

// "Softwares": the green lettering right of the globe (x 800 on) in blue.
const TEXT_FROM = 800;
for ($y = 0; $y < $H; $y++) {
    for ($x = TEXT_FROM; $x < $W; $x++) {
        $c = imagecolorat($cut, $x, $y);
        $a = ($c >> 24) & 127;
        [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
        if ($a < 127 && $g > $r + 40 && $g > $b + 40) {
            imagesetpixel($cut, $x, $y, imagecolorallocatealpha($cut, 0x00, 0x68, 0xC8, $a));
        }
    }
}

/**
 * For dark backgrounds: the navy ("Miles Global", "MGS") in white, and the
 * blue "Softwares" (from x `$textFrom` on) in cyan.
 */
function lighten(GdImage $img, int $textFrom = PHP_INT_MAX): GdImage
{
    $w = imagesx($img);
    $h = imagesy($img);
    $out = imagecreatetruecolor($w, $h);
    imagesavealpha($out, true);
    imagealphablending($out, false);
    imagecopy($out, $img, 0, 0, 0, 0, $w, $h);
    for ($y = 0; $y < $h; $y++) {
        for ($x = 0; $x < $w; $x++) {
            $c = imagecolorat($img, $x, $y);
            $a = ($c >> 24) & 127;
            [$r, $g, $b] = [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
            if ($a === 127) {
                continue;
            }
            if ($x >= $textFrom && $r === 0x00 && $g === 0x68 && $b === 0xC8) {
                imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, 0xFC, 0xBC, 0x00, $a));
            } elseif ($r < 60 && $g < 70 && $b < 140 && $b > $r + 30) {
                imagesetpixel($out, $x, $y, imagecolorallocatealpha($out, 255, 255, 255, $a));
            }
        }
    }

    return $out;
}

function crop(GdImage $img, int $x, int $y, int $w, int $h): GdImage
{
    $c = imagecreatetruecolor($w, $h);
    imagesavealpha($c, true);
    imagealphablending($c, false);
    imagefilledrectangle($c, 0, 0, $w, $h, imagecolorallocatealpha($c, 0, 0, 0, 127));
    imagecopy($c, $img, 0, 0, $x, $y, $w, $h);

    return $c;
}

function resize(GdImage $img, int $w, int $h, ?array $bg = null): GdImage
{
    $c = imagecreatetruecolor($w, $h);
    imagesavealpha($c, true);
    imagealphablending($c, false);
    imagefilledrectangle($c, 0, 0, $w, $h, $bg ? imagecolorallocate($c, ...$bg) : imagecolorallocatealpha($c, 0, 0, 0, 127));
    imagealphablending($c, true);
    // Fit, centred.
    $k = min($w / imagesx($img), $h / imagesy($img));
    [$tw, $th] = [(int) round(imagesx($img) * $k), (int) round(imagesy($img) * $k)];
    imagecopyresampled($c, $img, intdiv($w - $tw, 2), intdiv($h - $th, 2), 0, 0, $tw, $th, imagesx($img), imagesy($img));

    return $c;
}

$save = function (GdImage $img, string $path) {
    str_ends_with($path, '.webp') ? imagewebp($img, $path, 90) : imagepng($img, $path, 9);
    echo basename($path).' '.imagesx($img).'x'.imagesy($img)."\n";
};

$pad = 4;
$full = crop($cut, $bx0 - $pad, $by0 - $pad, $bx1 - $bx0 + 1 + 2 * $pad, $by1 - $by0 + 1 + 2 * $pad);
$fullLight = lighten($full, TEXT_FROM - ($bx0 - $pad));
[$fw, $fh] = [imagesx($full), imagesy($full)];
printf("full %dx%d\n", $fw, $fh);

// Wide logo, 320 px high (png) and 160 px (webp, the public site header).
$h = 320;
$w = (int) round($fw * $h / $fh);
$save(resize($full, $w, $h), "$images/logo-with-text.png");
$save(resize($fullLight, $w, $h), "$images/logo-with-text-light.png");
$save(resize($full, $w, $h), "$images/logo-site.png");
$save(resize($fullLight, $w, $h), "$images/logo-site-light.png");
$h = 160;
$w = (int) round($fw * $h / $fh);
$save(resize($full, $w, $h), "$images/logo-site.webp");
$save(resize($fullLight, $w, $h), "$images/logo-site-light.webp");

// The mark: the globe (left of x 800), cropped square around its box.
[$mx0, $my0, $mx1, $my1] = [$W, $H, 0, 0];
for ($y = 0; $y < $H; $y++) {
    for ($x = 0; $x < 800; $x++) {
        if ((imagecolorat($cut, $x, $y) >> 24 & 127) < 100) {
            [$mx0, $my0, $mx1, $my1] = [min($mx0, $x), min($my0, $y), max($mx1, $x), max($my1, $y)];
        }
    }
}
$side = max($mx1 - $mx0, $my1 - $my0) + 1 + 2 * $pad;
$globe = crop($cut, (int) (($mx0 + $mx1 - $side) / 2), (int) (($my0 + $my1 - $side) / 2), $side, $side);
$globeLight = lighten($globe);
$mark = fn (int $s, ?array $bg = null, bool $light = false) => resize($light ? $globeLight : $globe, $s, $s, $bg);

$save($mark(256), "$images/logo-icon.png");
$save($mark(256, null, true), "$images/logo-icon-light.png");
$save($mark(96), "$public/favicon-96x96.png");
$save($mark(180, [255, 255, 255]), "$public/apple-touch-icon.png");

// favicon.ico: PNG images inside an ICO (16, 32, 48).
$entries = [];
foreach ([16, 32, 48] as $s) {
    ob_start();
    imagepng($mark($s), null, 9);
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
