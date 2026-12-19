<?php

namespace BankImport\Ebics\Tests\Unit;

use BankImport\Ebics\AllowedOrders;
use PHPUnit\Framework\TestCase;

/**
 * Wyłącznie odbiór (docs/specs/odbior-ebics.md §8.4, EB-18, §20 B-10): kod odbiornika (bez
 * komentarzy) używa tylko klas zleceń biblioteki z listy dozwolonej i nie zawiera żadnego śladu
 * wysyłki (metoda `executeUploadOrder`, zlecenia BTU/FUL, klasy „Upload”). To zabezpieczenie po
 * stronie oprogramowania; gwarancją jest potwierdzenie banku W-1.
 */
class AllowedOrdersContractTest extends TestCase
{
    private const ORDERS_NAMESPACE = 'EbicsApi\\Ebics\\Orders\\';
    /** Typy zleceń wysyłkowych EBICS 3.0 (BTU) i 2.5 (FUL), które nie mogą wystąpić nawet jako tekst. */
    private const UPLOAD_ORDER_TYPES = ['BTU', 'FUL'];
    private const UPLOAD_MARKER = '/upload/i';

    /** @return list<string> pliki z kodem odbiornika */
    private static function receiverFiles(): array
    {
        $root = dirname(__DIR__, 2);
        $files = glob($root . '/src/*.php') ?: [];
        $files[] = $root . '/bin/receive';
        return $files;
    }

    /**
     * Klasy zleceń biblioteki i naruszenia w kodzie PHP (tokeny, bez komentarzy).
     *
     * @return array{orders: list<string>, violations: list<string>}
     */
    private static function scan(string $code): array
    {
        $orders = [];
        $violations = [];
        $tokens = token_get_all($code);
        foreach ($tokens as $index => $token) {
            if (!is_array($token) || in_array($token[0], [T_COMMENT, T_DOC_COMMENT, T_INLINE_HTML, T_WHITESPACE], true)) {
                continue;
            }
            $text = $token[0] === T_CONSTANT_ENCAPSED_STRING ? trim($token[1], '\'"') : $token[1];
            if (preg_match(self::UPLOAD_MARKER, $text) === 1 || array_intersect(preg_split('/[^A-Za-z]+/', $text) ?: [], self::UPLOAD_ORDER_TYPES) !== []) {
                $violations[] = $text;
            }
            $name = ltrim($text, '\\');
            if (strpos($name, self::ORDERS_NAMESPACE) === 0) {
                $orders[] = substr($name, strlen(self::ORDERS_NAMESPACE));
            } elseif ($name . '\\' === self::ORDERS_NAMESPACE) {
                // Grupa `use EbicsApi\Ebics\Orders\{A, B}`: nazwy klas są następnymi identyfikatorami.
                for ($next = $index + 1; isset($tokens[$next]) && $tokens[$next] !== '}'; $next++) {
                    if (is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                        $orders[] = $tokens[$next][1];
                    }
                }
            }
        }
        return ['orders' => $orders, 'violations' => $violations];
    }

    public function test_b10_receiver_code_uses_only_allowed_orders_and_nothing_that_uploads(): void
    {
        $orders = [];
        foreach (self::receiverFiles() as $file) {
            $scan = self::scan((string) file_get_contents($file));
            $this->assertSame([], $scan['violations'], basename($file));
            $orders = array_merge($orders, $scan['orders']);
        }

        $this->assertContains('BTD', $orders, 'skaner musi widzieć zlecenie pobrania (test nie jest pusty)');
        $this->assertSame([], array_values(array_diff($orders, AllowedOrders::all())));
    }

    public function test_b10_scanner_detects_planted_violations(): void
    {
        $scan = self::scan('<?php use EbicsApi\\Ebics\\Orders\\{BTD, CCT}; $client->executeUploadOrder($o); $c->setOrderType("BTU");');

        $this->assertSame(['BTD', 'CCT'], $scan['orders']);
        $this->assertNotSame([], array_diff($scan['orders'], AllowedOrders::all()));
        $this->assertSame(['executeUploadOrder', 'BTU'], $scan['violations']);
    }

    public function test_b10_comments_are_not_code(): void
    {
        $scan = self::scan("<?php\n// executeUploadOrder, BTU\n/** EbicsApi\\Ebics\\Orders\\CCT */\n\$x = 1;");

        $this->assertSame(['orders' => [], 'violations' => []], $scan);
    }
}
