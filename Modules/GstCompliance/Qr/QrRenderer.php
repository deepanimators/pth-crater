<?php

namespace Modules\GstCompliance\Qr;

/**
 * Turns text into a QR image that survives the hosting limits: an SVG string / data URI (vector, no GD needed).
 * dompdf draws `<img src="data:image/svg+xml;base64,...">` through php-svg-lib, so the PDF needs no raster image.
 */
class QrRenderer
{
    public static function svg(string $text, int $quiet = 4): string
    {
        $m = QrEncoder::encode($text);

        return self::svgFromMatrix($m, $quiet);
    }

    public static function svgFromMatrix(array $m, int $quiet = 4): string
    {
        $n = count($m);
        $dim = $n + 2 * $quiet;
        $d = '';
        for ($y = 0; $y < $n; $y++) {
            $x = 0;
            while ($x < $n) {
                if (! $m[$y][$x]) {
                    $x++;
                    continue;
                }
                $start = $x;
                while ($x < $n && $m[$y][$x]) {
                    $x++;
                }
                $x0 = $start + $quiet;
                $x1 = $x + $quiet;
                $y0 = $y + $quiet;
                $y1 = $y0 + 1;
                $d .= "M{$x0} {$y0}L{$x1} {$y0}L{$x1} {$y1}L{$x0} {$y1}Z";
            }
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<svg xmlns="http://www.w3.org/2000/svg" version="1.1" width="'.$dim.'" height="'.$dim.'" viewBox="0 0 '.$dim.' '.$dim.'">'
            .'<rect x="0" y="0" width="'.$dim.'" height="'.$dim.'" fill="#ffffff"/>'
            .'<path d="'.$d.'" fill="#000000" stroke="none"/></svg>';
    }

    public static function dataUri(string $text, int $quiet = 4): string
    {
        return 'data:image/svg+xml;base64,'.base64_encode(self::svg($text, $quiet));
    }
}
