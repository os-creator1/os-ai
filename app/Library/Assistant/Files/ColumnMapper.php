<?php

namespace App\Library\Assistant\Files;

/** Guesses which column holds which contact detail, from the headings alone. */
final class ColumnMapper
{
    public const FIELDS = ['phone', 'first_name', 'last_name', 'full_name', 'email'];

    private const ALIASES = [
        'phone' => ['phone', 'phonenumber', 'mobile', 'mobilenumber', 'mobilephone', 'cell', 'cellphone', 'telephone', 'tel', 'number', 'contactnumber'],
        'first_name' => ['firstname', 'first', 'givenname', 'fname', 'forename'],
        'last_name' => ['lastname', 'last', 'surname', 'familyname', 'lname'],
        'full_name' => ['name', 'fullname', 'contactname', 'customername', 'client', 'clientname', 'customer', 'contact'],
        'email' => ['email', 'emailaddress', 'mail'],
    ];

    /**
     * @param  array<int, string>  $headers
     * @param  array<string, string>  $overrides  field => heading
     * @return array<string, int> field => column index
     */
    public static function map(array $headers, array $overrides = []): array
    {
        $normal = array_map(fn (string $h): string => (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($h)), $headers);
        $mapping = [];

        foreach (self::FIELDS as $field) {
            if (isset($overrides[$field])) {
                $wanted = (string) preg_replace('/[^a-z0-9]/', '', mb_strtolower($overrides[$field]));
                $index = array_search($wanted, $normal, true);

                if ($index !== false) {
                    $mapping[$field] = $index;
                }

                continue;
            }

            foreach (self::ALIASES[$field] as $alias) {
                $index = array_search($alias, $normal, true);

                if ($index !== false && ! in_array($index, $mapping, true)) {
                    $mapping[$field] = $index;

                    break;
                }
            }
        }

        return $mapping;
    }
}
