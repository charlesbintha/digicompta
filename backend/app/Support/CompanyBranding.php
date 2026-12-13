<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CompanyBranding
{
    public const DEFAULT_COLOR = '#5940c7';

    public const TEMPLATES = [
        'classic' => 'Classique',
        'modern' => 'Moderne',
        'minimal' => 'Minimal',
        'signature' => 'Signature',
        'compact' => 'Compact',
    ];

    public static function metadata(int $company): array
    {
        $row = DB::table('company_branding')->where('company_id', $company)
            ->first(['accent_color', 'invoice_template', 'document_footer', 'logo_version']);

        return [
            'accent_color' => $row?->accent_color ?? self::DEFAULT_COLOR,
            'invoice_template' => $row?->invoice_template ?? 'classic',
            'document_footer' => $row?->document_footer,
            'logo_url' => $row?->logo_version ? '/api/v1/company/logo?v='.$row->logo_version : null,
        ];
    }

    public static function logo(int $company): ?string
    {
        return DB::table('company_branding')->where('company_id', $company)->value('logo_png');
    }

    public static function normalizeLogo(string $path): string
    {
        $size = @getimagesize($path);
        if (! $size || ! in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) ||
            $size[0] > 4096 || $size[1] > 4096 || $size[0] * $size[1] > 12000000) {
            throw ValidationException::withMessages(['logo' => 'Utilisez un PNG, JPEG ou WebP de 4 096 pixels maximum par côté (12 mégapixels maximum).']);
        }

        $source = @imagecreatefromstring(file_get_contents($path));
        if (! $source) {
            throw ValidationException::withMessages(['logo' => 'Cette image ne peut pas être ouverte.']);
        }
        $scale = min(1, 640 / $size[0], 320 / $size[1]);
        $width = max(1, (int) round($size[0] * $scale));
        $height = max(1, (int) round($size[1] * $scale));
        $output = imagecreatetruecolor($width, $height);
        imagealphablending($output, false);
        imagesavealpha($output, true);
        imagecopyresampled($output, $source, 0, 0, 0, 0, $width, $height, $size[0], $size[1]);

        ob_start();
        imagepng($output);
        $png = ob_get_clean();

        return base64_encode($png);
    }

    public static function ink(string $color): string
    {
        $channels = array_map(hexdec(...), str_split(substr($color, 1), 2));
        while (self::luminance($channels) > 0.16) {
            $channels = array_map(fn (int $channel): int => (int) floor($channel * 0.92), $channels);
        }

        return sprintf('#%02x%02x%02x', ...$channels);
    }

    private static function luminance(array $channels): float
    {
        [$r, $g, $b] = array_map(function (int $channel): float {
            $value = $channel / 255;

            return $value <= 0.04045 ? $value / 12.92 : (($value + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return $r * 0.2126 + $g * 0.7152 + $b * 0.0722;
    }
}
