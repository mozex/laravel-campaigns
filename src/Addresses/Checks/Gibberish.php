<?php

declare(strict_types=1);

namespace Mozex\Campaigns\Addresses\Checks;

use Mozex\Campaigns\Addresses\Address;
use Mozex\Campaigns\Addresses\AddressFinding;
use Mozex\Campaigns\Contracts\AddressCheck;

/**
 * A name typed at random: four neighbouring keyboard letters in a row, six
 * letters with no vowel, six consonants in a row, or one starting with
 * "www". Only ever a warning: more of such names belong to real people than
 * not. "y" counts as a vowel, and a name with letters outside English is
 * left alone, since these are signs of English ones.
 */
class Gibberish implements AddressCheck
{
    protected const ROWS = ['qwertyuiop', 'asdfghjkl', 'zxcvbnm'];

    /**
     * Runs that names and words hold: Ewert, Liberty, Trewin.
     */
    protected const REAL = ['wert', 'erty', 'trew'];

    public function check(Address $address): AddressFinding
    {
        $name = $address->name();

        if (preg_match('/[^\x00-\x7F]/', $name) === 1) {
            return AddressFinding::pass();
        }

        $letters = (string) preg_replace('/[^a-z]+/', '', $name);

        return str_starts_with($name, 'www')
            || (strlen($letters) >= 6 && preg_match('/[aeiouy]/', $letters) !== 1)
            || preg_match('/[bcdfghjklmnpqrstvwxz]{6}/', $name) === 1
            || $this->walksTheKeyboard($name)
            ? AddressFinding::warn('gibberish')
            : AddressFinding::pass();
    }

    protected function walksTheKeyboard(string $name): bool
    {
        foreach (static::ROWS as $row) {
            foreach ([$row, strrev($row)] as $keys) {
                for ($start = 0; $start <= strlen($keys) - 4; $start++) {
                    $run = substr($keys, $start, 4);

                    if (! in_array($run, static::REAL, true) && str_contains($name, $run)) {
                        return true;
                    }
                }
            }
        }

        return false;
    }
}
