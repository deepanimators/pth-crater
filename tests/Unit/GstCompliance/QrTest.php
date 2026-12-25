<?php

namespace Tests\Unit\GstCompliance;

use Modules\GstCompliance\Qr\QrEncoder;
use Modules\GstCompliance\Qr\QrRenderer;
use Tests\TestCase;

/**
 * The QR encoder is hand-written (no GD / no library on the Vercel PHP runtime). Besides structural checks the golden hashes
 * below were produced AFTER decoding the generated matrices with an independent decoder (macOS CoreImage CIDetector) for
 * versions 1, 5, 7, 10, 20, 32, 40 and a 1.5 KB JWT-like payload: all decoded to the exact input.
 */
class QrTest extends TestCase
{
    /** [ecc codewords/block, blocks, data codewords of the short blocks, number of long blocks (short+1)] per version, level L (ISO 18004 table 9) */
    private const TABLE_L = [
        1 => [7, 1, 19, 0], 2 => [10, 1, 34, 0], 3 => [15, 1, 55, 0], 4 => [20, 1, 80, 0], 5 => [26, 1, 108, 0], 6 => [18, 2, 68, 0], 7 => [20, 2, 78, 0],
        8 => [24, 2, 97, 0], 9 => [30, 2, 116, 0], 10 => [18, 4, 68, 2], 11 => [20, 4, 81, 0], 12 => [24, 4, 92, 2], 13 => [26, 4, 107, 0], 14 => [30, 4, 115, 1],
        15 => [22, 6, 87, 1], 16 => [24, 6, 98, 1], 17 => [28, 6, 107, 5], 18 => [30, 6, 120, 1], 19 => [28, 7, 113, 4], 20 => [28, 8, 107, 5], 21 => [28, 8, 116, 4],
        22 => [28, 9, 111, 7], 23 => [30, 9, 121, 5], 24 => [30, 10, 117, 4], 25 => [26, 12, 106, 4], 26 => [28, 12, 114, 2], 27 => [30, 12, 122, 4],
        28 => [30, 13, 117, 10], 29 => [30, 14, 116, 7], 30 => [30, 15, 115, 10], 31 => [30, 16, 115, 3], 32 => [30, 17, 115, 0], 33 => [30, 18, 115, 1],
        34 => [30, 19, 115, 6], 35 => [30, 19, 121, 7], 36 => [30, 20, 121, 14], 37 => [30, 21, 122, 4], 38 => [30, 22, 122, 18], 39 => [30, 24, 117, 4], 40 => [30, 25, 118, 6],
    ];

    public function test_block_table_matches_the_standard_for_all_40_versions()
    {
        $this->assertCount(40, QrEncoder::versionTable());

        foreach (self::TABLE_L as $v => [$ecc, $blocks, $shortData, $long]) {
            [$e, $b] = QrEncoder::versionTable()[$v];
            $this->assertSame([$ecc, $blocks], [$e, $b], "version $v ecc/blocks");

            $raw = QrEncoder::totalCodewords($v);
            $shortLen = intdiv($raw, $b);
            $numShort = $b - $raw % $b;
            $this->assertSame($shortData, $shortLen - $e, "version $v short block data length");
            $this->assertSame($long, $b - $numShort, "version $v number of long blocks");
            $this->assertSame($raw - $e * $b, QrEncoder::dataCodewords($v));
        }

        $this->assertSame(2956, QrEncoder::dataCodewords(40)); // known capacity: 2953 bytes in byte mode at level L
        $this->assertSame(17, QrEncoder::dataCodewords(1) - 2 + 0); // 19 data codewords, 17 bytes
    }

    public function test_alignment_pattern_positions()
    {
        $this->assertSame([], QrEncoder::alignmentFor(1));
        $this->assertSame([6, 18], QrEncoder::alignmentFor(2));
        $this->assertSame([6, 22, 38], QrEncoder::alignmentFor(7));
        $this->assertSame([6, 34, 62, 90], QrEncoder::alignmentFor(20));
        $this->assertSame([6, 34, 60, 86, 112, 138], QrEncoder::alignmentFor(32));
        $this->assertSame([6, 30, 58, 86, 114, 142, 170], QrEncoder::alignmentFor(40));
    }

    public function test_symbol_structure()
    {
        $m = QrEncoder::encode('HELLO');
        $this->assertCount(21, $m); // version 1
        $this->assertCount(21, $m[0]);

        // three finder patterns: 7x7 ring with a 3x3 core, one light module separator
        foreach ([[0, 0], [14, 0], [0, 14]] as [$x0, $y0]) {
            $this->assertTrue($m[$y0][$x0] && $m[$y0 + 6][$x0 + 6] && $m[$y0 + 3][$x0 + 3]);
            $this->assertFalse($m[$y0 + 1][$x0 + 1]);
        }
        // timing patterns alternate on row/column 6 between the finders
        for ($i = 8; $i < 13; $i++) {
            $this->assertSame($i % 2 === 0, $m[6][$i]);
            $this->assertSame($i % 2 === 0, $m[$i][6]);
        }
        $this->assertTrue($m[21 - 8][8], 'dark module');
    }

    public function test_format_information_is_a_valid_bch_codeword()
    {
        foreach (['HELLO', str_repeat('x', 100), str_repeat('y', 700)] as $text) {
            $m = QrEncoder::encode($text);
            $bits = 0;
            for ($i = 0; $i <= 5; $i++) {
                $bits |= ($m[$i][8] ? 1 : 0) << $i;
            }
            $bits |= ($m[7][8] ? 1 : 0) << 6;
            $bits |= ($m[8][8] ? 1 : 0) << 7;
            $bits |= ($m[8][7] ? 1 : 0) << 8;
            for ($i = 9; $i < 15; $i++) {
                $bits |= ($m[8][14 - $i] ? 1 : 0) << $i;
            }
            $data = ($bits ^ 0x5412) >> 10;
            $this->assertSame(1, $data >> 3, 'error correction level L');
            $rem = $data;
            for ($i = 0; $i < 10; $i++) {
                $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
            }
            $this->assertSame((($data << 10) | $rem) ^ 0x5412, $bits);
        }
    }

    public function test_versions_grow_with_payload_and_limits_are_enforced()
    {
        $this->assertSame(1, QrEncoder::versionFor(str_repeat('a', 17)));
        $this->assertSame(2, QrEncoder::versionFor(str_repeat('a', 18)));
        $this->assertSame(40, QrEncoder::versionFor(str_repeat('a', 2953)));

        $this->expectException(\InvalidArgumentException::class);
        QrEncoder::encode(str_repeat('a', 2954));
    }

    public function test_golden_matrices_verified_with_an_independent_decoder()
    {
        $hash = function (string $s) {
            return hash('sha256', json_encode(QrEncoder::encode($s)));
        };
        // payload strings are reproducible; the hashes pin the exact module layout that CoreImage decoded back to the input
        $jwtLike = 'eyJhbGciOiJSUzI1NiIsImtpZCI6Ik5JQyJ9.'.str_repeat('eyJTZWxsZXJHc3RpbiI6IjMz', 60).'.c2ln';
        // pinned after the CoreImage decode check; any change to the encoder must re-run that check and re-pin
        $this->assertSame('f97d694a3a759ba091031064eb93a5dfe688d8face560058b0449c4c9608c9b5', $hash('HELLO'));
        $this->assertSame('c0c4eed56f544ea703a5b5ee393a9bf4c568ed12194624d4275e9e226f8491c0', $hash($jwtLike));
        $this->assertSame(28, QrEncoder::versionFor($jwtLike));
    }

    public function test_svg_renderer_output()
    {
        $svg = QrRenderer::svg('HELLO');
        $this->assertStringStartsWith('<?xml', $svg);
        $this->assertStringContainsString('viewBox="0 0 29 29"', $svg); // 21 + 2*4 quiet zone
        $this->assertStringContainsString('<path d="M', $svg);
        $this->assertStringStartsWith('data:image/svg+xml;base64,', QrRenderer::dataUri('HELLO'));
        $this->assertNotFalse(simplexml_load_string($svg));
    }

    public function test_svg_qr_renders_in_dompdf_without_gd_images()
    {
        $options = new \Dompdf\Options();
        $options->set('isRemoteEnabled', false);
        $dompdf = new \Dompdf\Dompdf($options);
        $jwt = rtrim(strtr(base64_encode(random_bytes(1100)), '+/', '-_'), '=');
        $dompdf->loadHtml('<html><body><img src="'.QrRenderer::dataUri($jwt).'" width="104" height="104"></body></html>');
        $dompdf->render();
        $pdf = $dompdf->output();

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(1500, strlen($pdf));
    }
}
