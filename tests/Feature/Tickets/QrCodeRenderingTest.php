<?php

namespace Tests\Feature\Tickets;

use App\Support\Qr\QrEncoder;
use App\Support\Qr\QrPng;
use Tests\Support\QrImageReader;
use Tests\TestCase;

/** Task 10: the in-house QR encoder used for ticket emails. No database needed. */
final class QrCodeRenderingTest extends TestCase
{
    public function test_ticket_credentials_round_trip_through_the_png(): void
    {
        for ($i = 0; $i < 25; $i++) {
            $credential = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
            $png = QrPng::render($credential);
            $this->assertSame($credential, QrImageReader::decode($png));
            $this->assertSame($png, QrPng::render($credential), 'rendering is deterministic');
        }
    }

    public function test_a_credential_is_version_4_at_level_q(): void
    {
        $matrix = QrEncoder::encode(str_repeat('A', 43));
        $this->assertCount(33, $matrix); // version 4 = 33x33 modules

        $png = QrPng::render(str_repeat('A', 43), 8);
        $size = unpack('Nw/Nh', substr($png, 16, 8));
        $this->assertSame((33 + 2 * QrPng::QUIET_ZONE) * 8, $size['w']);
        $this->assertSame($size['w'], $size['h']);
    }

    public function test_every_level_and_version_up_to_10_round_trips(): void
    {
        foreach ([QrEncoder::ECC_L, QrEncoder::ECC_M, QrEncoder::ECC_Q, QrEncoder::ECC_H] as $level) {
            foreach ([1, 14, 43, 80, 119] as $length) {
                $data = substr(str_repeat('Tickabo-0123456789_xyz ', 10), 0, $length);
                $this->assertSame($data, QrImageReader::decode(QrPng::render($data, 3, $level)), "level {$level}, length {$length}");
            }
        }
    }

    public function test_payload_too_long_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        QrEncoder::encode(str_repeat('x', 400));
    }
}
