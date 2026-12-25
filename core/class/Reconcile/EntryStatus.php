<?php

namespace BankImport\Reconcile;

/**
 * The status of a camt entry: text in `Sts` up to version .04, a code in `Sts/Cd` (or `Sts/Prtry`)
 * from .08 on (docs/specs/tryb-uzgadniaj.md §9.4). One reader for the reconcile parser and the import,
 * so that both read a status the same way (rule R7).
 */
final class EntryStatus
{
    /** The only status of an entry that is part of the booked balance. */
    public const BOOKED = 'BOOK';

    /** @return ?string the status, null when the element says nothing */
    public static function of(\DOMElement $status): ?string
    {
        foreach (array('Cd', 'Prtry') as $name) {
            $text = self::childText($status, $name);
            if ($text !== '') {
                return $text;
            }
        }
        $text = $status->getElementsByTagName('*')->length === 0 ? trim($status->textContent) : '';
        return $text === '' ? null : $text;
    }

    /**
     * Whether the bank says that this entry is not booked (yet): pending, for information, in the
     * future. An entry without a status is taken as booked, as statements without one always were; so is one whose `Sts` holds nothing readable, which no schema
     * allows and the reconcile parser refuses.
     *
     * @param \SimpleXMLElement $entry namespace-stripped `Ntry`
     */
    public static function isNotBooked(\SimpleXMLElement $entry): bool
    {
        if (!isset($entry->Sts)) {
            return false;
        }
        return !in_array(self::of(dom_import_simplexml($entry->Sts)), array(null, self::BOOKED), true);
    }

    /** Text of the first child with that name in the namespace of `Sts`. */
    private static function childText(\DOMElement $status, string $name): string
    {
        foreach ($status->childNodes as $node) {
            if ($node instanceof \DOMElement && $node->localName === $name && $node->namespaceURI === $status->namespaceURI) {
                return trim($node->textContent);
            }
        }
        return '';
    }
}
