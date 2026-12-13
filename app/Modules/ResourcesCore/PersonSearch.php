<?php

namespace App\Modules\ResourcesCore;

use Illuminate\Database\Query\Builder;

final class PersonSearch
{
    public static function apply(Builder $query, string $search, bool $lead = false): void
    {
        $term = trim(preg_replace('/\s+/u', ' ', $search) ?? '');
        if ($term === '') {
            return;
        }

        $email = $lead ? 'email_normalized' : 'contact_email_normalized';
        $name = "concat_ws(' ', first_name, last_name)";
        $reverse = "concat_ws(' ', last_name, first_name)";
        $needle = mb_strtolower(strtr($term, array_combine(mb_str_split('ĄĆĘŁŃÓŚŹŻąćęłńóśźż'), mb_str_split('ACELNOSZZacelnoszz'))));
        $digits = preg_match('/^[+0-9(). -]+$/D', $term) ? preg_replace('/[^0-9]/', '', $term) : null;
        $query->where(static function (Builder $group) use ($name, $reverse, $email, $needle, $digits, $lead): void {
            foreach ([$name, $reverse, $email] as $column) {
                $group->orWhereRaw("strpos(lower(translate($column, 'ĄĆĘŁŃÓŚŹŻąćęłńóśźż', 'ACELNOSZZacelnoszz')), ?) > 0", [$needle]);
            }
            if ($digits !== null && $digits !== '') {
                $phone = $lead ? 'phone_normalized' : "regexp_replace(phone, '[^0-9]', '', 'g')";
                $group->orWhereRaw("strpos($phone, ?) > 0", [$digits]);
            }
        });
    }
}
