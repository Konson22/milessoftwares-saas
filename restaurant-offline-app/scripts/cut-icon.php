<?php
// Regenerate: php -d memory_limit=2G scripts/cut-icon.php assets/images/logo-source.png assets/images
// (do not pipe it into head: PHP is killed before the files are written)
//
// Cuts the offline restaurant app's icon variants from the official logo: a
// chef's hat over a covered plate in a yellow map pin, with a "no signal"
// badge, on an orange-to-red rounded tile drawn on a white page. The tile is
// cropped and its corners filled from its own edge, so the full-bleed
// variants carry the gradient to the corners. The background is a gradient,
// so the artwork is never cut out of it: transparent variants are the
// rounded tile itself.
[$_, $src, $out] = $argv;
$src = imagecreatefrompng($src);
imagepalettetotruecolor($src);
$W = imagesx($src);
$H = imagesy($src);

$rgb = fn ($c) => [($c >> 16) & 255, ($c >> 8) & 255, $c & 255];
// Tile pixels: saturated warm colours (the page is white or near grey).
$isTile = fn (array $p): bool => $p[0] > 120 && $p[0] - $p[2] > 90 && $p[2] < 120;

// The tile: the box of the warm pixels, made square.
[$x0, $y0, $x1, $y1] = [$W, $H, 0, 0];
for ($y = 0; $y < $H; $y++) {
    for ($x = 0; $x < $W; $x++) {
        if ($isTile($rgb(imagecolorat($src, $x, $y)))) {
            [$x0, $y0, $x1, $y1] = [min($x0, $x), min($y0, $y), max($x1, $x), max($y1, $y)];
        }
    }
}
$S = max($x1 - $x0, $y1 - $y0) + 1;
$ox = intdiv($x0 + $x1, 2) - intdiv($S, 2);
$oy = intdiv($y0 + $y1, 2) - intdiv($S, 2);

// Corner radius: where the tile starts along the diagonal from its corner.
$t = 0;
while ($t < $S / 2 && ! $isTile($rgb(imagecolorat($src, $x0 + $t, $y0 + $t)))) {
    $t++;
}
$r = $t / (1 - M_SQRT1_2);
printf("tile %d,%d to %d,%d, side %d, corner radius %.0f\n", $x0, $y0, $x1, $y1, $S, $r);

$tile = imagecreatetruecolor($S, $S);
imagecopy($tile, $src, 0, 0, $ox, $oy, $S, $S);

// The tile's edges inside the square, pulled in 8 px so its fringe goes too.
$in = 8;
[$l, $tp, $rt, $b] = [$x0 - $ox + $in, $y0 - $oy + $in, $x1 - $ox - $in, $y1 - $oy - $in];
$rr = max(4, $r - $in);
// Signed distance from the rounded outline (negative inside).
$dist = function (int $x, int $y) use ($l, $tp, $rt, $b, $rr): array {
    $cx = min(max($x, $l + $rr), $rt - $rr);
    $cy = min(max($y, $tp + $rr), $b - $rr);
    $d = sqrt(($x - $cx) ** 2 + ($y - $cy) ** 2);

    return [$d - $rr, $cx, $cy, $d];
};

// Full bleed: outside the rounded tile takes the colour of the nearest point
// just inside its edge. A rounded, anti-aliased copy for transparent variants.
$bleed = imagecreatetruecolor($S, $S);
imagecopy($bleed, $tile, 0, 0, 0, 0, $S, $S);
$round = imagecreatetruecolor($S, $S);
imagealphablending($round, false);
imagesavealpha($round, true);
for ($y = 0; $y < $S; $y++) {
    for ($x = 0; $x < $S; $x++) {
        [$e, $cx, $cy, $d] = $dist($x, $y);
        if ($e > -3) {
            $k = ($rr - 3) / max($d, 0.001);
            $px = (int) round($cx + ($x - $cx) * $k);
            $py = (int) round($cy + ($y - $cy) * $k);
            imagesetpixel($bleed, $x, $y, imagecolorat($tile, $px, $py));
        }
        $a = max(0, min(1, 0.5 - $e / 3));
        $q = $rgb(imagecolorat($bleed, $x, $y));
        imagesetpixel($round, $x, $y, imagecolorallocatealpha($round, $q[0], $q[1], $q[2], 127 - (int) round($a * 127)));
    }
}

// How far the artwork (white hat, badge and steam, yellow pin) reaches from
// the tile's centre, for the Android safe zone.
$reach = 0;
$c0 = ($S - 1) / 2;
for ($y = 0; $y < $S; $y++) {
    for ($x = 0; $x < $S; $x++) {
        if ($dist($x, $y)[0] > -6) {
            continue;
        }
        $p = $rgb(imagecolorat($tile, $x, $y));
        $white = min($p) > 225;
        $yellow = $p[0] > 220 && $p[1] > 170 && $p[2] < 90;
        if ($white || $yellow) {
            $reach = max($reach, sqrt(($x - $c0) ** 2 + ($y - $c0) ** 2));
        }
    }
}
printf("artwork reaches %.0f px from the centre (%.0f%% of the side)\n", $reach, 100 * $reach / $S);

function canvas(int $w, int $h)
{
    $c = imagecreatetruecolor($w, $h);
    imagealphablending($c, false);
    imagesavealpha($c, true);
    imagefill($c, 0, 0, imagecolorallocatealpha($c, 0, 0, 0, 127));

    return $c;
}

function scaled($img, int $size)
{
    $dst = canvas($size, $size);
    imagecopyresampled($dst, $img, 0, 0, 0, 0, $size, $size, imagesx($img), imagesy($img));

    return $dst;
}

// The tile framed so the artwork's reach is `$radius` of the side: around
// the rounded tile, its edge colour carries on outward, so the gradient
// fills the frame with no visible tile edge.
function zoomed($tile, callable $dist, int $size, float $reach, float $radius)
{
    $S = imagesx($tile);
    $P = (int) ceil($reach / $radius);
    $o = intdiv($P - $S, 2);
    $big = imagecreatetruecolor($P, $P);
    for ($y = 0; $y < $P; $y++) {
        for ($x = 0; $x < $P; $x++) {
            [$e, $cx, $cy, $d] = $dist($x - $o, $y - $o);
            $rr = $d - $e;
            if ($e > -3) {
                $k = ($rr - 3) / max($d, 0.001);
                $px = (int) round($cx + ($x - $o - $cx) * $k);
                $py = (int) round($cy + ($y - $o - $cy) * $k);
            } else {
                [$px, $py] = [$x - $o, $y - $o];
            }
            imagesetpixel($big, $x, $y, imagecolorat($tile, $px, $py));
        }
    }

    return scaled($big, $size);
}

function write($img, string $path): void
{
    str_ends_with($path, '.webp') ? imagewebp($img, $path, 90) : imagepng($img, $path, 9);
    echo "$path\n";
}

// Full bleed, as drawn: iOS and launchers round it themselves.
write(scaled($bleed, 1024), "$out/icon.png");
// The rounded tile, transparent outside: web favicon, splash, headers.
write(scaled($round, 196), "$out/favicon.png");
write(scaled($round, 512), "$out/logo-light.png");
write(scaled($round, 1024), "$out/splash-icon.png");

// Android adaptive layers: launchers show the middle 72/108 of the layer and
// a circle mask keeps a radius of a third of it, so the artwork's reach is
// held to 31% of the layer (the "no signal" badge sits far out in the top
// right corner). The gradient is the background, the tile framed to match;
// the foreground is empty.
$adaptive = zoomed($tile, $dist, 1024, $reach, 0.31);
write($adaptive, "$out/android-icon-background.png");
$empty = canvas(1024, 1024);
write($empty, "$out/android-icon-foreground.png");

