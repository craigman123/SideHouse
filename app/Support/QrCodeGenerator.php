<?php

namespace App\Support;

use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use RuntimeException;

class QrCodeGenerator
{
    public static function svg(string $data, int $size = 200): string
    {
        $renderer = new ImageRenderer(
            new RendererStyle($size),
            new SvgImageBackEnd()
        );

        $writer = new Writer($renderer);

        return $writer->writeString($data);
    }

    public static function png(string $data, int $moduleScale = 8, int $quietZone = 4): string
    {
        if ($moduleScale < 1 || $quietZone < 0) {
            throw new \InvalidArgumentException('QR image scale and quiet zone must be positive.');
        }

        $matrix = Encoder::encode($data, ErrorCorrectionLevel::M())->getMatrix();
        $moduleCount = $matrix->getWidth();
        $size = ($moduleCount + 2 * $quietZone) * $moduleScale;
        $pixels = '';

        for ($y = 0; $y < $size; $y++) {
            $moduleY = intdiv($y, $moduleScale) - $quietZone;
            $pixels .= "\0";
            for ($x = 0; $x < $size; $x++) {
                $moduleX = intdiv($x, $moduleScale) - $quietZone;
                $dark = $moduleX >= 0
                    && $moduleY >= 0
                    && $moduleX < $moduleCount
                    && $moduleY < $moduleCount
                    && $matrix->get($moduleX, $moduleY) === 1;
                $pixels .= $dark ? "\0\0\0" : "\xFF\xFF\xFF";
            }
        }

        $compressed = gzcompress($pixels, 9);
        if ($compressed === false) {
            throw new RuntimeException('QR image data could not be compressed.');
        }

        return "\x89PNG\r\n\x1a\n"
            . self::pngChunk('IHDR', pack('N2C5', $size, $size, 8, 2, 0, 0, 0))
            . self::pngChunk('IDAT', $compressed)
            . self::pngChunk('IEND', '');
    }

    private static function pngChunk(string $type, string $data): string
    {
        return pack('N', strlen($data))
            . $type
            . $data
            . pack('N', crc32($type . $data));
    }
}