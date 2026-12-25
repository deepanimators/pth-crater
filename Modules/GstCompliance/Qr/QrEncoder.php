<?php

namespace Modules\GstCompliance\Qr;

/**
 * Dependency-free QR Code (model 2) encoder: byte mode, error correction level L, versions 1-40.
 *
 * Why own code: the e-invoice signed QR (a ~1.5-2.5 KB JWT) must be drawn on the invoice PDF, the Vercel PHP runtime has no
 * GD (so no PNG/JPEG rasterising) and no QR library is installed. The matrix is rendered as an SVG (QrRenderer).
 * Structure follows ISO/IEC 18004; verified in tests by decoding the matrix with an independent decoder (dev only, see docs).
 */
class QrEncoder
{
    /** version => [ecc codewords per block, number of blocks] for level L. */
    private const EC_L = [
        1 => [7, 1], 2 => [10, 1], 3 => [15, 1], 4 => [20, 1], 5 => [26, 1], 6 => [18, 2], 7 => [20, 2], 8 => [24, 2],
        9 => [30, 2], 10 => [18, 4], 11 => [20, 4], 12 => [24, 4], 13 => [26, 4], 14 => [30, 4], 15 => [22, 6], 16 => [24, 6],
        17 => [28, 6], 18 => [30, 6], 19 => [28, 7], 20 => [28, 8], 21 => [28, 8], 22 => [28, 9], 23 => [30, 9], 24 => [30, 10],
        25 => [26, 12], 26 => [28, 12], 27 => [30, 12], 28 => [30, 13], 29 => [30, 14], 30 => [30, 15], 31 => [30, 16],
        32 => [30, 17], 33 => [30, 18], 34 => [30, 19], 35 => [30, 19], 36 => [30, 20], 37 => [30, 21], 38 => [30, 22],
        39 => [30, 24], 40 => [30, 25],
    ];

    /** @var int */
    private $version;
    /** @var int */
    private $size;
    /** @var array<int,array<int,bool>> */
    private $modules = [];
    /** @var array<int,array<int,bool>> */
    private $isFunction = [];

    /**
     * @return array<int,array<int,bool>> rows of dark(true)/light(false) modules, WITHOUT the quiet zone
     */
    public static function encode(string $data): array
    {
        $q = new self();

        return $q->build($data);
    }

    public static function maxBytes(): int
    {
        return self::dataCodewords(40) - 3; // mode + 16 bit count = 20 bits = 2.5 bytes, rounded up
    }

    public static function dataCodewords(int $version): int
    {
        [$ec, $blocks] = self::EC_L[$version];

        return intdiv(self::rawModules($version), 8) - $ec * $blocks;
    }

    public static function totalCodewords(int $version): int
    {
        return intdiv(self::rawModules($version), 8);
    }

    public static function rawModules(int $v): int
    {
        $result = (16 * $v + 128) * $v + 64;
        if ($v >= 2) {
            $a = intdiv($v, 7) + 2;
            $result -= (25 * $a - 10) * $a - 55;
            if ($v >= 7) {
                $result -= 36;
            }
        }

        return $result;
    }

    public static function versionTable(): array
    {
        return self::EC_L;
    }

    private function build(string $data): array
    {
        $len = strlen($data);
        $version = null;
        for ($v = 1; $v <= 40; $v++) {
            $countBits = $v <= 9 ? 8 : 16;
            $needBits = 4 + $countBits + 8 * $len;
            if ($needBits <= self::dataCodewords($v) * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === null) {
            throw new \InvalidArgumentException('Data too long for a QR code ('.$len.' bytes)');
        }
        $this->version = $version;
        $this->size = $version * 4 + 17;

        $bits = [];
        $this->appendBits($bits, 0b0100, 4);
        $this->appendBits($bits, $len, $version <= 9 ? 8 : 16);
        for ($i = 0; $i < $len; $i++) {
            $this->appendBits($bits, ord($data[$i]), 8);
        }
        $capBits = self::dataCodewords($version) * 8;
        $this->appendBits($bits, 0, min(4, $capBits - count($bits)));
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $bytes = [];
        for ($i = 0; $i < count($bits); $i += 8) {
            $b = 0;
            for ($j = 0; $j < 8; $j++) {
                $b = ($b << 1) | $bits[$i + $j];
            }
            $bytes[] = $b;
        }
        for ($pad = 0xEC; count($bytes) < self::dataCodewords($version); $pad ^= 0xEC ^ 0x11) {
            $bytes[] = $pad;
        }

        $codewords = $this->interleave($bytes);

        $this->drawFunctionPatterns();
        $this->placeData($codewords);

        $best = -1;
        $bestPenalty = PHP_INT_MAX;
        for ($m = 0; $m < 8; $m++) {
            $this->applyMask($m);
            $this->drawFormat($m);
            $p = $this->penalty();
            if ($p < $bestPenalty) {
                $bestPenalty = $p;
                $best = $m;
            }
            $this->applyMask($m); // undo (xor)
        }
        $this->applyMask($best);
        $this->drawFormat($best);

        return $this->modules;
    }

    public function lastVersion(): ?int
    {
        return $this->version;
    }

    public static function versionFor(string $data): int
    {
        $q = new self();
        $q->build($data);

        return $q->version;
    }

    private function appendBits(array &$bits, int $val, int $n): void
    {
        for ($i = $n - 1; $i >= 0; $i--) {
            $bits[] = ($val >> $i) & 1;
        }
    }

    // ---------------------------------------------------------------- error correction

    private function interleave(array $data): array
    {
        [$eccLen, $numBlocks] = self::EC_L[$this->version];
        $raw = self::totalCodewords($this->version);
        $numShort = $numBlocks - $raw % $numBlocks;
        $shortLen = intdiv($raw, $numBlocks);

        $blocks = [];
        $generator = $this->generator($eccLen);
        $k = 0;
        for ($i = 0; $i < $numBlocks; $i++) {
            $dataLen = $shortLen - $eccLen + ($i < $numShort ? 0 : 1);
            $d = array_slice($data, $k, $dataLen);
            $k += $dataLen;
            $blocks[] = ['data' => $d, 'ecc' => $this->remainder($d, $generator)];
        }

        $out = [];
        $maxData = $shortLen - $eccLen + 1;
        for ($i = 0; $i < $maxData; $i++) {
            foreach ($blocks as $b) {
                if (isset($b['data'][$i])) {
                    $out[] = $b['data'][$i];
                }
            }
        }
        for ($i = 0; $i < $eccLen; $i++) {
            foreach ($blocks as $b) {
                $out[] = $b['ecc'][$i];
            }
        }

        return $out;
    }

    private function generator(int $degree): array
    {
        $result = array_fill(0, $degree, 0);
        $result[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $result[$j] = $this->gfMul($result[$j], $root);
                if ($j + 1 < $degree) {
                    $result[$j] ^= $result[$j + 1];
                }
            }
            $root = $this->gfMul($root, 0x02);
        }

        return $result;
    }

    private function remainder(array $data, array $divisor): array
    {
        $result = array_fill(0, count($divisor), 0);
        foreach ($data as $b) {
            $factor = $b ^ array_shift($result);
            $result[] = 0;
            foreach ($divisor as $i => $c) {
                $result[$i] ^= $this->gfMul($c, $factor);
            }
        }

        return $result;
    }

    private function gfMul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = ($z << 1) ^ (($z >> 7) * 0x11D);
            $z ^= (($y >> $i) & 1) * $x;
        }

        return $z & 0xFF;
    }

    // ---------------------------------------------------------------- matrix

    private function set(int $x, int $y, bool $dark): void
    {
        $this->modules[$y][$x] = $dark;
        $this->isFunction[$y][$x] = true;
    }

    private function drawFunctionPatterns(): void
    {
        $n = $this->size;
        $this->modules = array_fill(0, $n, array_fill(0, $n, false));
        $this->isFunction = array_fill(0, $n, array_fill(0, $n, false));

        for ($i = 0; $i < $n; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }

        foreach ([[3, 3], [$n - 4, 3], [3, $n - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $n && $y >= 0 && $y < $n) {
                        $dist = max(abs($dx), abs($dy));
                        $this->set($x, $y, $dist !== 2 && $dist !== 4);
                    }
                }
            }
        }

        $pos = $this->alignmentPositions();
        $count = count($pos);
        for ($i = 0; $i < $count; $i++) {
            for ($j = 0; $j < $count; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $count - 1) || ($i === $count - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($pos[$i] + $dx, $pos[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }

        $this->drawFormat(0);
        $this->drawVersion();
    }

    public function alignmentPositions(): array
    {
        $v = $this->version;
        if ($v === 1) {
            return [];
        }
        $num = intdiv($v, 7) + 2;
        $step = $v === 32 ? 26 : (int) (ceil(($v * 4 + 4) / ($num * 2 - 2)) * 2);
        $res = [6];
        for ($p = $this->size - 7; count($res) < $num; $p -= $step) {
            array_splice($res, 1, 0, [$p]);
        }

        return $res;
    }

    public static function alignmentFor(int $version): array
    {
        $q = new self();
        $q->version = $version;
        $q->size = $version * 4 + 17;

        return $q->alignmentPositions();
    }

    private function drawFormat(int $mask): void
    {
        $n = $this->size;
        $data = (1 << 3) | $mask; // level L = 01
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        $bits = (($data << 10) | $rem) ^ 0x5412;
        $bit = function ($i) use ($bits) {
            return (($bits >> $i) & 1) !== 0;
        };

        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $bit($i));
        }
        $this->set(8, 7, $bit(6));
        $this->set(8, 8, $bit(7));
        $this->set(7, 8, $bit(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $bit($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($n - 1 - $i, 8, $bit($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $n - 15 + $i, $bit($i));
        }
        $this->set(8, $n - 8, true);
    }

    private function drawVersion(): void
    {
        if ($this->version < 7) {
            return;
        }
        $rem = $this->version;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        $bits = ($this->version << 12) | $rem;
        for ($i = 0; $i < 18; $i++) {
            $b = (($bits >> $i) & 1) !== 0;
            $a = $this->size - 11 + $i % 3;
            $c = intdiv($i, 3);
            $this->set($a, $c, $b);
            $this->set($c, $a, $b);
        }
    }

    private function placeData(array $codewords): void
    {
        $n = $this->size;
        $i = 0;
        $total = count($codewords) * 8;
        for ($right = $n - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $n; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $n - 1 - $vert : $vert;
                    if (! $this->isFunction[$y][$x] && $i < $total) {
                        $this->modules[$y][$x] = (($codewords[$i >> 3] >> (7 - ($i & 7))) & 1) !== 0;
                        $i++;
                    }
                }
            }
        }
    }

    private function applyMask(int $mask): void
    {
        $n = $this->size;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($this->isFunction[$y][$x]) {
                    continue;
                }
                switch ($mask) {
                    case 0: $inv = ($x + $y) % 2 === 0; break;
                    case 1: $inv = $y % 2 === 0; break;
                    case 2: $inv = $x % 3 === 0; break;
                    case 3: $inv = ($x + $y) % 3 === 0; break;
                    case 4: $inv = (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0; break;
                    case 5: $inv = $x * $y % 2 + $x * $y % 3 === 0; break;
                    case 6: $inv = ($x * $y % 2 + $x * $y % 3) % 2 === 0; break;
                    default: $inv = (($x + $y) % 2 + $x * $y % 3) % 2 === 0; break;
                }
                if ($inv) {
                    $this->modules[$y][$x] = ! $this->modules[$y][$x];
                }
            }
        }
    }

    /** Standard four-rule penalty (runs, 2x2 blocks, finder-like patterns, dark balance). */
    private function penalty(): int
    {
        $n = $this->size;
        $m = $this->modules;
        $p = 0;
        $dark = 0;

        $lines = [];
        for ($y = 0; $y < $n; $y++) {
            $lines[] = $m[$y];
            $dark += count(array_filter($m[$y]));
        }
        for ($x = 0; $x < $n; $x++) {
            $lines[] = array_column($m, $x);
        }

        $pat1 = [true, false, true, true, true, false, true, false, false, false, false];
        $pat2 = array_reverse($pat1);
        foreach ($lines as $line) {
            $run = 1;
            for ($i = 1; $i < $n; $i++) {
                if ($line[$i] === $line[$i - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $p += 3 + $run - 5;
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $p += 3 + $run - 5;
            }
            for ($i = 0; $i + 11 <= $n; $i++) {
                $w = array_slice($line, $i, 11);
                if ($w === $pat1 || $w === $pat2) {
                    $p += 40;
                }
            }
        }

        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $c = $m[$y][$x];
                if ($c === $m[$y][$x + 1] && $c === $m[$y + 1][$x] && $c === $m[$y + 1][$x + 1]) {
                    $p += 3;
                }
            }
        }

        $total = $n * $n;
        $k = (int) ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        $p += max(0, $k) * 10;

        return $p;
    }
}
