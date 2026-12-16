<?php

namespace BankImport\Reconcile;

require_once __DIR__ . '/ImmutableProperties.php';
require_once __DIR__ . '/CanonicalDocument.php';

/**
 * Wynik CamtParser::parse(): dokument albo lista błędów. Błąd pliku jest wynikiem,
 * nie wyjątkiem (docs/specs/tryb-uzgadniaj.md §12.2).
 *
 * @property-read ?CanonicalDocument $document null, gdy jest co najmniej jeden błąd
 * @property-read list<array<string, int|string>> $errors rekordy z kluczem `code`
 *                i kontekstem (`path`, `line`, `namespace`); nigdy z treścią pliku
 */
final class CamtParseResult
{
    use ImmutableProperties;

    private ?CanonicalDocument $document;
    /** @var list<array<string, int|string>> */
    private array $errors;

    /** @param list<array<string, int|string>> $errors */
    public function __construct(?CanonicalDocument $document, array $errors)
    {
        $this->document = $document;
        $this->errors = array_values($errors);
    }

    /** @return array{document: ?array<string, mixed>, errors: list<array<string, int|string>>} */
    public function toArray(): array
    {
        return [
            'document' => $this->document === null ? null : $this->document->toArray(),
            'errors'   => $this->errors,
        ];
    }
}
