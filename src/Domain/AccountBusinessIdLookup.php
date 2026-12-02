<?php

declare(strict_types=1);

namespace Omnichannel\Addons\SocialAutomation\Domain;

use Illuminate\Database\Eloquent\Builder;
use Omnichannel\Addons\SocialAutomation\Models\SaAccount;

/**
 * Resolve SaAccount by business identity without MySQL numeric coercion hazards.
 *
 * UUID strings (including those with a leading digit) match account_uuid only.
 * Pure decimal digit strings may also match numeric primary key id when the
 * business contract accepts numeric IDs. Never OR uuid-looking input against id.
 */
final class AccountBusinessIdLookup
{
    /**
     * True when the input is an all-digit decimal string suitable as numeric id.
     * Rejects UUID prefixes like "5aff51fe-…" (contains hex letters / hyphens).
     */
    public static function isNumericId(string $raw): bool
    {
        $id = trim($raw);

        return $id !== '' && ctype_digit($id);
    }

    /**
     * Apply exact identity match to a SaAccount query builder (grouped OR only when numeric).
     *
     * @param  Builder<SaAccount>  $query
     * @return Builder<SaAccount>
     */
    public static function constrain(Builder $query, string $raw): Builder
    {
        $id = trim($raw);
        if ($id === '') {
            // Force empty result without widening OR scopes.
            return $query->whereRaw('0 = 1');
        }

        return $query->where(function (Builder $inner) use ($id): void {
            $inner->where('account_uuid', $id);
            if (self::isNumericId($id)) {
                $inner->orWhere('id', (int) $id);
            }
        });
    }

    public static function find(string $raw): ?SaAccount
    {
        $id = trim($raw);
        if ($id === '') {
            return null;
        }

        $account = self::constrain(SaAccount::query(), $id)->first();

        return $account instanceof SaAccount ? $account : null;
    }
}
