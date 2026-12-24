<?php

namespace Tests\Feature\Security\Support;

/**
 * Small real images generated with GD, for the image download tests.
 */
final class TestImages
{
    public static function make(string $type): string
    {
        $img = imagecreatetruecolor(4, 4);
        ob_start();
        match ($type) {
            'png' => imagepng($img),
            'jpg' => imagejpeg($img),
            'webp' => imagewebp($img),
            'gif' => imagegif($img),
        };

        return (string) ob_get_clean();
    }

    public static function php(): string
    {
        return '<?php echo "harmless test";';
    }
}
