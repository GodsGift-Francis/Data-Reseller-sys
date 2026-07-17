<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Banner;
use App\Models\Product;
use Intervention\Image\Drivers\Imagick\Driver;
use Intervention\Image\ImageManager;
use Intervention\Image\Typography\FontFactory;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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

        $headline ??= $product->volume_label . ' for GHS '
            . number_format($product->selling_price_pesewas / 100, 2);

        $subline ??= $product->network->name . ' data. ' . $product->validity_label . '.';

        $manager = new ImageManager(new Driver());

        $brand = $product->network->brand_color ?: '#0f766e';

        $image = $manager->create($width, $height)->fill('#0b1220');

        /* A brand-coloured bar rather than a full brand-coloured canvas: MTN yellow
           behind white text is unreadable, and half of these get viewed at night. */
        $image->drawRectangle(0, 0, function ($rect) use ($width, $height, $brand) {
            $rect->size($width, (int) ($height * 0.18));
            $rect->background($brand);
        });

        $font = resource_path('fonts/Inter-Bold.ttf');
        $fontRegular = resource_path('fonts/Inter-Regular.ttf');

        $image->text($headline, (int) ($width / 2), (int) ($height * 0.45), function (FontFactory $f) use ($font, $width) {
            $f->filename($font);
            $f->size((int) ($width * 0.075));
            $f->color('#ffffff');
            $f->align('center');
            $f->valign('middle');
            $f->wrap((int) ($width * 0.85));
        });

        $image->text($subline, (int) ($width / 2), (int) ($height * 0.58), function (FontFactory $f) use ($fontRegular, $width) {
            $f->filename($fontRegular);
            $f->size((int) ($width * 0.038));
            $f->color('#cbd5e1');
            $f->align('center');
            $f->valign('middle');
        });

        $cta = 'Dial ' . app(SettingsService::class)->get('business.ussd', '*415*13*1226#');

        $image->text($cta, (int) ($width / 2), (int) ($height * 0.88), function (FontFactory $f) use ($font, $width) {
            $f->filename($font);
            $f->size((int) ($width * 0.035));
            $f->color('#34d399');
            $f->align('center');
            $f->valign('middle');
        });

        $path = 'banners/' . Str::uuid() . '.jpg';

        Storage::disk(config('filesystems.default'))->put(
            $path,
            (string) $image->toJpeg(quality: 88),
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
}
