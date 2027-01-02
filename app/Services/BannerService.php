<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banner;
use App\Models\Product;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Typography\FontFactory;

/**
 * Bundle banners, generated rather than designed one by one.
 *
 * The price on the banner is pulled live from the product at render time, so a
 * banner can never advertise a price that is no longer real. That is the whole
 * point of generating rather than exporting from Canva.
 */
class BannerService
{
    public const PRESETS = [
        'square' => [1080, 1080],   // feed
        'story' => [1080, 1920],    // status, reels, TikTok
        'wide' => [1200, 628],      // link preview
    ];

    public function generate(
        Product $product,
        string $preset = 'square',
        ?string $headline = null,
        ?string $subline = null,
    ): Banner {
        [$width, $height] = self::PRESETS[$preset] ?? self::PRESETS['square'];
        $isWide = $preset === 'wide';

        $headline ??= $product->volume_label . ' for GHS '
            . number_format($product->selling_price_pesewas / 100, 2);

        $subline ??= $product->network->name . ' data  •  ' . $product->validity_label;

        $manager = new ImageManager(new Driver());

        $brand = $product->network->brand_color ?: '#047857';
        $onBrand = $this->contrastInk($brand);

        $image = $manager->create($width, $height)->fill('#0b1220');

        /* Brand-coloured top ribbon rather than a full brand-coloured canvas:
           MTN yellow behind white text is unreadable, and half of these get viewed at night. */
        $headerHeight = (int) ($height * ($isWide ? 0.16 : 0.13));
        $image->drawRectangle(0, 0, function ($rect) use ($width, $headerHeight, $brand) {
            $rect->size($width, $headerHeight);
            $rect->background($brand);
        });

        /* Subtle emerald accent hairline separating header ribbon from dark canvas */
        $image->drawRectangle(0, $headerHeight, function ($rect) use ($width) {
            $rect->size($width, 6);
            $rect->background('#059669');
        });

        $fontBold = resource_path('fonts/Inter-Bold.ttf');
        $fontSemi = resource_path('fonts/Inter-SemiBold.ttf');
        $fontRegular = resource_path('fonts/Inter-Regular.ttf');

        if (! is_file($fontSemi)) {
            $fontSemi = $fontBold;
        }

        $padX = (int) ($width * 0.07);
        $topMidY = (int) ($headerHeight / 2);

        /* Carrier name (left) and Datari brand label (right) with automatic contrast ink */
        $image->text(strtoupper($product->network->name), $padX, $topMidY, function (FontFactory $f) use ($fontBold, $headerHeight, $onBrand) {
            $f->filename($fontBold);
            $f->size((int) ($headerHeight * 0.34));
            $f->color($onBrand);
            $f->align('left');
            $f->valign('middle');
        });

        $image->text('DATARI', $width - $padX, $topMidY, function (FontFactory $f) use ($fontBold, $headerHeight, $onBrand) {
            $f->filename($fontBold);
            $f->size((int) ($headerHeight * 0.28));
            $f->color($onBrand);
            $f->align('right');
            $f->valign('middle');
        });

        /* Primary headline — bold selling volume + live GHS price */
        $headlineSize = (int) ($isWide ? $width * 0.062 : $width * 0.078);
        $image->text($headline, (int) ($width / 2), (int) ($height * ($isWide ? 0.44 : 0.45)), function (FontFactory $f) use ($fontBold, $width, $headlineSize) {
            $f->filename($fontBold);
            $f->size($headlineSize);
            $f->color('#ffffff');
            $f->align('center');
            $f->valign('middle');
            $f->wrap((int) ($width * 0.86));
        });

        /* Supporting subline */
        $subSize = (int) ($isWide ? $width * 0.028 : $width * 0.036);
        $image->text($subline, (int) ($width / 2), (int) ($height * ($isWide ? 0.59 : 0.57)), function (FontFactory $f) use ($fontRegular, $subSize) {
            $f->filename($fontRegular);
            $f->size($subSize);
            $f->color('#cbd5e1');
            $f->align('center');
            $f->valign('middle');
        });

        /* Trust line */
        $trustSize = (int) ($isWide ? $width * 0.02 : $width * 0.026);
        $image->text('Instant delivery  •  SMS receipt  •  Auto-refund protection', (int) ($width / 2), (int) ($height * ($isWide ? 0.69 : 0.65)), function (FontFactory $f) use ($fontSemi, $trustSize) {
            $f->filename($fontSemi);
            $f->size($trustSize);
            $f->color('#94a3b8');
            $f->align('center');
            $f->valign('middle');
        });

        /* High-contrast emerald CTA pill anchored cleanly inside social safe area */
        $ussd = app(SettingsService::class)->get('business.ussd', '*415*13*1226#');
        $cta = 'Dial ' . $ussd;
        $pillW = (int) ($width * ($isWide ? 0.42 : 0.62));
        $pillH = (int) ($isWide ? 68 : 96);
        $pillX = (int) (($width - $pillW) / 2);
        $pillY = (int) ($height * ($isWide ? 0.78 : 0.80));

        $image->drawRectangle($pillX, $pillY, function ($rect) use ($pillW, $pillH) {
            $rect->size($pillW, $pillH);
            $rect->background('#047857');
        });

        $ctaSize = (int) ($isWide ? $width * 0.026 : $width * 0.036);
        $image->text($cta, (int) ($width / 2), (int) ($pillY + $pillH / 2), function (FontFactory $f) use ($fontBold, $ctaSize) {
            $f->filename($fontBold);
            $f->size($ctaSize);
            $f->color('#ffffff');
            $f->align('center');
            $f->valign('middle');
        });

        $path = 'banners/' . Str::uuid() . '.jpg';

        Storage::disk(config('filesystems.default'))->put(
            $path,
            (string) $image->toJpeg(quality: 90),
        );

        return Banner::create([
            'user_id' => Auth::id(),
            'product_id' => $product->id,
            'preset' => $preset,
            'headline' => $headline,
            'subline' => $subline,
            'path' => $path,
            'meta' => ['width' => $width, 'height' => $height],
        ]);
    }

    /**
     * Pick dark ink for bright carrier ribbons (e.g. MTN #FFCB05) and white for dark ones.
     */
    private function contrastInk(string $hex): string
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) !== 6) {
            return '#ffffff';
        }

        $r = hexdec(substr($hex, 0, 2)) / 255;
        $g = hexdec(substr($hex, 2, 2)) / 255;
        $b = hexdec(substr($hex, 4, 2)) / 255;

        $lin = static fn (float $c): float => $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        $luminance = 0.2126 * $lin($r) + 0.7152 * $lin($g) + 0.0722 * $lin($b);

        return $luminance > 0.45 ? '#111827' : '#ffffff';
    }
}
