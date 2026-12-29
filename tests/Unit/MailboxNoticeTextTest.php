<?php

namespace Tests\Unit;

use App\Services\MailboxNoticeText as Notice;
use Carbon\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Every number, name and phone here is made up (the check digits are real arithmetic). */
class MailboxNoticeTextTest extends TestCase
{
    private const TZ = 'America/Los_Angeles';

    private const LRM = "\u{200E}";

    private const NNBSP = "\u{202F}";

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow('2026-12-30 20:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @return array<string, ?string> tracking => carrier */
    private function read(string $text): array
    {
        return array_column(Notice::trackingNumbers($text), 'carrier', 'tracking');
    }

    public static function numbers(): array
    {
        return [
            'ups' => ['Llegó 1Z999AA10123456784 hoy', '1Z999AA10123456784', 'ups'],
            'ups lower case' => ['1z999aa10123456784', '1Z999AA10123456784', 'ups'],
            'ups as printed' => ['UPS 1Z 999 AA1 01 2345 6784 box 835', '1Z999AA10123456784', 'ups'],
            'ups printed, letters-only group' => ['1Z 999 AA1 YN 2345 6784', '1Z999AA1YN23456784', 'ups'],
            'usps' => ['9400100000001234567891', '9400100000001234567891', 'usps'],
            'usps as printed' => ['USPS: 9400 1000 0000 1234 5678 91', '9400100000001234567891', 'usps'],
            'usps printed, box after it' => ['9400 1000 0000 1234 5678 91 835', '9400100000001234567891', 'usps'],
            'usps with one stray space' => ['9400100000 001234567891', '9400100000001234567891', 'usps'],
            'usps 26' => ['92612900000001234567890125', '92612900000001234567890125', 'usps'],
            'usps with 420 + zip' => ['420921739400100000001234567891', '9400100000001234567891', 'usps'],
            'usps with 420 + zip9' => ['4209217312349400100000001234567891', '9400100000001234567891', 'usps'],
            'fedex 12' => ['Paquete 770000123455 para Boxly', '770000123455', 'fedex'],
            'fedex as printed' => ['7700 0012 3455', '770000123455', 'fedex'],
            'fedex printed, box after it' => ['7700 0012 3455 835', '770000123455', 'fedex'],
            'fedex 15' => ['770012345678907', '770012345678907', 'fedex'],
            'fedex 15 as printed' => ['7700-1234-5678-907', '770012345678907', 'fedex'],
            'fedex 34' => ['9622080100008275361000770000123455', '770000123455', 'fedex'],
            'fedex 34 as printed' => ['9622 0801 0 (000 827 5361) 0 00 7700 0012 3455', '770000123455', 'fedex'],
            'fedex express 34' => ['1001910564080009217300770000123455', '770000123455', 'fedex'],
            'fedex typo, but named' => ['FedEx: 770000123456', '770000123456', 'fedex'],
            'lasership' => ['1LSCXLV000AB123', '1LSCXLV000AB123', 'lasership'],
            'ontrac' => ['OnTrac C12345678901234', 'C12345678901234', 'ontrac'],
            'amazon' => ['tba123456789012', 'TBA123456789012', 'amazon'],
            'amazon with spaces, box after it' => ['TBA 1234 5678 9012 835', 'TBA123456789012', 'amazon'],
            'dashlink' => ['DDABCDEF2GH4MC0IJ', 'DDABCDEF2GH4MC0IJ', 'dashlink'],
            'gofo' => ['GFUS01234567890123', 'GFUS01234567890123', 'gofo'],
            'gofo with spaces' => ['GFUS 0123 4567 8901 23', 'GFUS01234567890123', 'gofo'],
            'veho' => ['1a2b3c4d5e6f70819', '1a2b3c4d5e6f70819', 'veho'],
            'speedx' => ['SPXSAN123456789012', 'SPXSAN123456789012', 'speedx'],
            'jt' => ['JT12345678901234', 'JT12345678901234', 'jt'],
            'uniuni' => ['UUS5AB1234567890123', 'UUS5AB1234567890123', 'uniuni'],
            'dhl piece' => ['JJD012345678901234567', 'JJD012345678901234567', 'dhl'],
            'dhl waybill, dhl named' => ['DHL 1234567891', '1234567891', 'dhl'],
            's10' => ['LT123456785SG', 'LT123456785SG', 'intl_post'],
            's10 as printed' => ['LT 123 456 785 SG', 'LT123456785SG', 'intl_post'],
            'better trucks' => ['BTS_012345ABCD6', 'BTS_012345ABCD6', 'better_trucks'],
            'tforce' => ['TF123450000312345678', '0000312345678', 'tforce'],
            'ups mail innovations' => ['MI123456789012345678', 'MI123456789012345678', 'ups_mi'],
            'swiftx' => ['SWX123456789012345678', 'SWX123456789012345678', 'swiftx'],
            'whatsapp bold and italic' => ['*1Z999AA10123456784*', '1Z999AA10123456784', 'ups'],
            'whatsapp italic' => ['_1Z999AA10123456784_', '1Z999AA10123456784', 'ups'],
            'invisible marks and odd spaces' => ["\u{202A}7700\u{00A0}0012\u{202F}3455\u{202C}", '770000123455', 'fedex'],
            'tracking link' => ['https://www.fedex.com/fedextrack/?trknbr=770000123455', '770000123455', 'fedex'],
            'unknown, labelled' => ['Tracking: ABC12345678', 'ABC12345678', null],
            'unknown, labelled in Spanish' => ['Número de rastreo: zx-12345-678', 'ZX12345678', null],
            'unknown, labelled bold' => ["*Tracking number:*\nQQ1234567", 'QQ1234567', null],
            'unknown, labelled, with spaces' => ['Tracking # 1234 5678 9012 3456', '1234567890123456', null],
            'pedido is only a word' => ['Su pedido llegó por FedEx 770000123455', '770000123455', 'fedex'],
        ];
    }

    #[DataProvider('numbers')]
    public function test_a_tracking_number_is_read(string $text, string $tracking, ?string $carrier): void
    {
        $this->assertSame([['tracking' => $tracking, 'carrier' => $carrier]], Notice::trackingNumbers($text));
    }

    public static function others(): array
    {
        return array_map(fn ($t) => [$t], [
            '', 'Llegó un paquete para Boxly box 835', '835', 'Box 835, 3 paquetes, $1,234.50 USD', '$770000123455',
            'Tel 619 555 0123', '(619) 555-0123', '+1 619-555-0123', '6195550123', '+52 664 123 4567', '526641234567', '5216641234567', '520000123455',
            'Llamar al 770000123455', 'WhatsApp: 770000123455', 'DHL llama al 619 555 0123',
            '28/12/2026 15:26', '2026-12-28 3:26 p. m.', '20261228', '20261228152610',
            'Order #770000123455', 'Orden: 112-1234567-1234567', 'Número de pedido: 770000123455', 'Invoice 12345678', 'order 100200300400',
            '4111 1111 1111 1111', '7700 0012 3455 1111', '92173-1234', '100 Example Ave, San Ysidro CA 92173',
            'Tracking: pendiente', 'No tracking, call 6195550123', 'Tracking: 28-12-2026', 'Tracking: 619-555-0123',
            'https://www.amazon.com/dp/B0ABCDEFGH?id=770000123455', 'boxly770000123455@example.com 1Z999AA10123456784@example.com',
            '00001234567890123456', '12345678901234567', '27601258511913', '1Z999AA1012345678', '1Z999AA1012345678 a box',
        ]);
    }

    #[DataProvider('others')]
    public function test_other_numbers_are_not_tracking_numbers(string $text): void
    {
        $this->assertSame([], Notice::trackingNumbers($text));
    }

    public function test_several_numbers_come_once_each_in_reading_order(): void
    {
        $this->assertSame(
            ['1Z999AA10123456784' => 'ups', '770000123455' => 'fedex', '770000678904' => 'fedex', '9400100000001234567891' => 'usps'],
            $this->read("3 paquetes:\n1) 1Z999AA10123456784\n2) 7700 0012 3455 7700 0067 8904\n3) 9400 1000 0000 1234 5678 91\n1Z 999 AA1 01 2345 6784 / 420921739400100000001234567891"),
        );
    }

    public function test_a_labelled_list_is_read_to_its_end_and_no_further(): void
    {
        $this->assertSame(
            ['ABC12345678' => null, '1Z999AA10123456784' => 'ups', 'DEF12345678' => null, '770000123456' => null],
            $this->read("Trackings:\n- ABC12345678\n- 1Z999AA10123456784\n- DEF12345678 y 770000123456\n6195550123\nXYZ12345678"),
        );
    }

    public function test_the_key_of_what_the_po_box_scanner_writes(): void
    {
        $this->assertSame('9400100000000000000013', Notice::key('27179400100000000000000013'), 'USPS after the tail of its ZIP');
        $this->assertSame('27179400100000000000000014', Notice::key('27179400100000000000000014'), 'not a USPS number: left alone');
        $this->assertSame('770000123455', Notice::key('00770000123455'), 'FedEx after two zeros');
        $this->assertSame('00770000123456', Notice::key('00770000123456'));
        $text = "Your package is ready for pickup\nTracking Number: 27179400100000000000000013\n\nPickup Location: cc\nPackage Fee: \$1.0\n\nDate Received: Dec 29, 2026 11:08:24 AM\n\nDO NOT REPLY to this message";
        $this->assertSame([['tracking' => '9400100000000000000013', 'carrier' => 'usps']], Notice::trackingNumbers($text));
        $this->assertSame([['tracking' => '770000123455', 'carrier' => 'fedex']], Notice::trackingNumbers('Tracking Number: 00770000123455'));
    }

    public function test_key(): void
    {
        foreach ([
            '1z 999-aa1 01 2345 6784' => '1Z999AA10123456784',
            '420921739400100000001234567891' => '9400100000001234567891',
            "42092173\u{1D}9400100000001234567891" => '9400100000001234567891',
            '4209217312349400100000001234567891' => '9400100000001234567891',
            '4209217393459400100000001234567891' => '9400100000001234567891', // ZIP+4 that looks like the start of a number
            '4209217392612900000001234567890125' => '92612900000001234567890125',
            '9622080100008275361000770000123455' => '770000123455',
            '1001910564080009217300770000123455' => '770000123455',
            '7700 0012 3455' => '770000123455',
            'BTS_012345ABCD6' => 'BTS012345ABCD6',
            '42092173' => '42092173',
            '' => '',
        ] as $tracking => $key) {
            $this->assertSame($key, Notice::key((string) $tracking));
        }
    }

    /** [local time, text] of each message. */
    private function export(string $txt): array
    {
        return array_map(fn ($m) => [$m['received_at']->copy()->setTimezone(self::TZ)->format('Y-m-d H:i:s'), $m['text']], Notice::parseExport($txt, self::TZ));
    }

    public function test_an_ios_export_in_spanish(): void
    {
        [$l, $n] = [self::LRM, self::NNBSP];
        $txt = "\u{FEFF}[28/12/26, 3:25:00{$n}p.{$n}m.] Buzón Boxly: {$l}Los mensajes y las llamadas están cifrados de extremo a extremo.\r\n"
            ."[28/12/26, 3:26:10{$n}p.{$n}m.] Buzón Ejemplo: Llegó 1Z999AA10123456784\r\n2 cajas: chica\r\n\r\ny grande\r\n"
            ."{$l}[28/12/26, 3:27:00{$n}p.{$n}m.] ~{$n}Ana: {$l}imagen omitida\r\n"
            ."[28/12/26, 3:28:00{$n}p.{$n}m.] Ana: Llegó otro {$l}<Se editó este mensaje.>\r\n"
            ."[28/12/26, 3:29:00{$n}p.{$n}m.] Ana: {$l}Se eliminó este mensaje.\r\n"
            ."[28/12/26, 3:29:30{$n}p.{$n}m.] Ana: {$l}Llamada perdida. {$l}Toca para devolver la llamada\r\n"
            ."[29/12/26, 12:05:00{$n}a.{$n}m.] Ana: factura.pdf • {$l}2 páginas {$l}documento omitido\r\n";
        $this->assertSame([
            ['2026-12-28 15:26:10', "Llegó 1Z999AA10123456784\n2 cajas: chica\n\ny grande"],
            ['2026-12-28 15:27:00', null],
            ['2026-12-28 15:28:00', 'Llegó otro'],
            ['2026-12-29 00:05:00', null],
        ], $this->export($txt));
        $first = Notice::parseExport($txt, self::TZ);
        $this->assertSame('UTC', $first[0]['received_at']->getTimezone()->getName());
        $this->assertSame('2026-12-28 23:26:10', $first[0]['received_at']->format('Y-m-d H:i:s'));
        $this->assertSame(['Buzón Ejemplo', 'Ana'], [$first[0]['sender'], $first[1]['sender']]);
    }

    public function test_an_android_export(): void
    {
        $n = self::NNBSP;
        $this->assertSame([
            ['2026-12-28 15:26:00', "Package 1Z999AA10123456784\n28/12/26 is the date"],
            ['2026-12-28 15:27:00', null],
            ['2026-12-28 15:28:00', 'Here it is'],
            ['2026-12-28 15:29:00', null],
        ], $this->export("28/12/26, 15:20 - Messages and calls are end-to-end encrypted. Learn more.\nmore of the notice\n"
            ."28/12/26, 15:21 - Ana Example changed the group name from \"A\" to \"Box: news\"\n"
            ."28/12/26, 15:26 - +1 (619) 555-0123: Package 1Z999AA10123456784\n28/12/26 is the date\n"
            ."28/12/26, 15:27 - Ana: <Media omitted>\n"
            ."28/12/26, 15:28 - Ana: IMG-20261228-WA0001.jpg (file attached)\nHere it is\n"
            ."28/12/26, 15:29 - Ana: null\n"
            ."28/12/26, 15:30 - Ana: This message was deleted\n"));
        $this->assertSame([['2026-12-28 15:26:00', 'Hola']], $this->export("28/12/26, 3:26{$n}p. m. - Ana: Hola"));
        $this->assertSame([['2026-12-28 15:26:00', 'Hi']], $this->export("12/28/26, 3:26{$n}PM - Ana: Hi <This message was edited>"));
        $this->assertSame([['2026-12-05 15:26:00', 'Hi']], $this->export('2026-12-05, 15:26 - Ana: Hi'));
    }

    public function test_the_whole_file_decides_whether_the_month_comes_first(): void
    {
        $days = fn (string $txt) => array_map(fn ($m) => substr($m[0], 0, 10), $this->export($txt));
        // one date over 12 settles every other line
        $this->assertSame(['2026-11-05', '2026-11-28'], $days("11/5/26, 15:26 - A: x\n11/28/26, 15:26 - A: x"));
        $this->assertSame(['2026-11-05', '2026-11-28'], $days("5/11/26, 3:26 PM - A: x\n28/11/26, 3:26 PM - A: x"));
        // also when that date is on a system line
        $this->assertSame(['2026-11-05'], $days("10/28/26, 15:26 - You created this group\n11/5/26, 15:26 - A: x"));
        // no date over 12: a chat moves forward, stays together, and is never in the future
        $this->assertSame(['2026-10-12', '2026-11-01'], $days("10/12/26, 15:26 - A: x\n11/1/26, 15:26 - A: x"));
        $this->assertSame(['2026-12-01', '2026-12-02', '2026-12-03'], $days("1/12/26, 3:26 PM - A: x\n2/12/26, 3:26 PM - A: x\n3/12/26, 3:26 PM - A: x"));
        // one single date: how the hour is written
        $this->assertSame(['2026-05-06'], $days('[5/6/26, 3:26:10 PM] A: x'));
        $this->assertSame(['2026-06-05'], $days('[5/6/26, 3:26:10 p. m.] A: x'));
    }

    public function test_ids_are_stable_in_a_longer_export_and_differ_for_equal_messages(): void
    {
        $ids = fn (string $txt) => array_column(Notice::parseExport($txt, self::TZ), 'external_id');
        $short = "28/12/26, 15:26 - Ana: Llegó un paquete\n28/12/26, 15:26 - Ana: Llegó un paquete\n28/12/26, 15:26 - Ana: Llegó otro\n";
        $a = $ids($short);
        $this->assertCount(3, array_unique($a));
        $this->assertSame($a, $ids($short));
        $long = $ids("27/12/26, 15:26 - Ana: Llegó un paquete\n".$short."28/12/26, 15:26 - Ana: Llegó un paquete\n29/12/26, 15:26 - Ana: Llegó un paquete\n");
        $this->assertCount(6, array_unique($long));
        $this->assertSame($a, array_slice($long, 1, 3));
        // the same chat exported from an iPhone that saved the contact under another name
        $this->assertSame($a, $ids("[28/12/26, 3:26:01 p. m.] Buzón: Llegó un paquete\n[28/12/26, 3:26:09 p. m.] Buzón: Llegó un paquete\n[28/12/26, 3:26:40 p. m.] Buzón: Llegó otro"));
        $this->assertLessThanOrEqual(64, strlen($a[0]));
    }

    public function test_files_that_are_not_a_chat_or_not_utf8(): void
    {
        $this->assertSame([], Notice::parseExport('', self::TZ));
        $this->assertSame([], Notice::parseExport("hello\nworld", self::TZ));
        $this->assertSame([], Notice::parseExport('45/45/26, 15:26 - Ana: x', self::TZ));
        $this->assertSame([['2026-12-28 15:26:00', 'Llegó']], $this->export("\xFF\xFE".mb_convert_encoding('28/12/26, 15:26 - Ana: Llegó', 'UTF-16LE')));
        $this->assertSame([['2026-12-28 15:26:00', 'Llegó']], $this->export(mb_convert_encoding('28/12/26, 15:26 - Ana: Llegó', 'Windows-1252')));
    }

    public function test_a_long_chat_is_read_quickly(): void
    {
        $txt = '';
        for ($i = 0; $i < 20000; $i++) {
            $txt .= sprintf("28/12/26, %02d:%02d - Ana: Llegó 7700 0012 3455 box 835\n", intdiv($i, 60) % 24, $i % 60);
        }
        $start = microtime(true);
        $messages = Notice::parseExport($txt, self::TZ);
        foreach ($messages as $message) {
            Notice::trackingNumbers($message['text']);
        }
        $this->assertCount(20000, $messages);
        $this->assertLessThan(20, microtime(true) - $start);
    }
}
