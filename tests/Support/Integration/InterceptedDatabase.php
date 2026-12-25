<?php

namespace BankImport\Tests\Support\Integration;

/** The harness connection, with every query shown to a callback first; the query fails when that returns false. */
final class InterceptedDatabase extends \DoliDBMysqli
{
    /** @var callable(string): bool */
    private $before;

    /** @param callable(string): bool $before */
    public function __construct(\DoliDBMysqli $live, callable $before)
    {
        foreach (get_object_vars($live) as $name => $value) {
            $this->{$name} = $value;
        }
        $this->before = $before;
    }

    public function query($query, $usesavepoint = 0, $type = 'auto', $result_mode = 0)
    {
        return ($this->before)($query) ? parent::query($query, $usesavepoint, $type, $result_mode) : false;
    }
}
