<?php

namespace App\Modules\Organizations\Support;

use App\Support\Hosts\PlatformHosts;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Business logos, set by the owner in the workspace's general settings.
 *
 * An upload is re-encoded as a PNG no larger than MAX_SIDE on its longest
 * side, keeping its shape and transparency (logos are often wide), which
 * also drops whatever metadata the file carried. It is kept on the private
 * disk and served from the auth host at a URL that never changes meaning (a
 * new logo gets a new name), so organizations.logo_url can be shown by every
 * app, as users.avatar_url is.
 */
final class OrganizationLogos
{
    public const DIRECTORY = 'organization-logos';

    public const MAX_SIDE = 600;

    /** File names this class creates; the serving route accepts only these. */
    public const FILE_PATTERN = '[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.png';

    /** @return list<string> */
    public static function rules(): array
    {
        return ['required', 'image', 'mimes:jpeg,png,webp', 'max:5120', 'dimensions:min_width=32,min_height=32,max_width=8000,max_height=8000'];
    }

    /**
     * Stores the logo and returns its public URL.
     *
     * @throws ValidationException when the file cannot be read as an image
     */
    public static function store(UploadedFile $file, string $field = 'logo'): string
    {
        $png = self::fittedPng((string) file_get_contents($file->getRealPath()));

        if ($png === null) {
            throw ValidationException::withMessages([$field => __('This logo could not be read. Try a PNG or JPEG.')]);
        }

        $name = Str::uuid()->toString().'.png';
        Storage::disk('local')->put(self::DIRECTORY.'/'.$name, $png);

        return self::url($name);
    }

    public static function url(string $name): string
    {
        return PlatformHosts::url(PlatformHosts::auth(), self::DIRECTORY.'/'.$name);
    }

    /** Removes a stored logo's file; any other URL is left alone. */
    public static function delete(?string $url): void
    {
        if (! is_string($url) || ! str_starts_with($url, PlatformHosts::url(PlatformHosts::auth(), self::DIRECTORY.'/'))) {
            return;
        }

        $name = basename((string) parse_url($url, PHP_URL_PATH));
        if (preg_match('/^'.self::FILE_PATTERN.'$/', $name) === 1) {
            Storage::disk('local')->delete(self::DIRECTORY.'/'.$name);
        }
    }

    /** Scaled down to fit MAX_SIDE, transparency kept, as PNG. Null when GD cannot read the bytes. */
    private static function fittedPng(string $bytes): ?string
    {
        if ($bytes === '' || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        $source = @imagecreatefromstring($bytes);
        if ($source === false) {
            return null;
        }

        $width = imagesx($source);
        $height = imagesy($source);
        $scale = min(1, self::MAX_SIDE / max($width, $height));
        $targetWidth = max(1, (int) round($width * $scale));
        $targetHeight = max(1, (int) round($height * $scale));

        $canvas = imagecreatetruecolor($targetWidth, $targetHeight);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefill($canvas, 0, 0, (int) imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        imagecopyresampled($canvas, $source, 0, 0, 0, 0, $targetWidth, $targetHeight, $width, $height);

        ob_start();
        imagepng($canvas, null, 6);
        $png = (string) ob_get_clean();

        imagedestroy($source);
        imagedestroy($canvas);

        return $png === '' ? null : $png;
    }
}
