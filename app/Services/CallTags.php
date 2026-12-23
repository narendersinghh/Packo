<?php

namespace App\Services;

use App\Models\CallKey;
use App\Models\CallTag;
use App\Models\Lead;
use App\Models\User;
use App\Support\Tenant;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Lets a phone find out which of its numbers are leads, without telling Packo the other numbers and without
 * giving the phone a customer list that it can read. The method is a blind RSA signature:
 *
 *   tag(number) = SHA-256(point(number)^d mod n), and only Packo knows d.
 *
 * The phone multiplies point(number) by a random value first, so Packo signs something that tells it nothing.
 * The phone removes the random value, gets the tag, and looks for it in the list of the leads' tags.
 * docs/CALL_TRACKER.md explains the limits. The app has the same steps in Blind.kt, and both sides are tested
 * against android/app/src/test/resources/vector.properties.
 */
class CallTags
{
    public const BYTES = 256;

    private const CONTEXT = 'packo-call-v1|';

    public static function key(): CallKey
    {
        if ($key = CallKey::first()) {
            return $key;
        }
        $new = openssl_pkey_new(['private_key_bits' => self::BYTES * 8, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (! $new || ! openssl_pkey_export($new, $pem)) {
            throw new \RuntimeException('The key for call matching could not be made: '.openssl_error_string());
        }
        // Two phones may ask at the same moment; the first key stays.
        CallKey::insertOrIgnore(['company_id' => app(Tenant::class)->id(), 'private_key' => Crypt::encryptString($pem),
            'modulus' => bin2hex(openssl_pkey_get_details($new)['rsa']['n']), 'created_at' => now(), 'updated_at' => now()]);

        return CallKey::firstOrFail();
    }

    /** Spreads a 10-digit number over the whole size of the key. The first byte is zero, so it is always below n. */
    public static function point(string $digits): string
    {
        $out = '';
        for ($i = 0; $i < 8; $i++) {
            $out .= hash('sha256', self::CONTEXT.$digits.chr($i), true);
        }

        return "\0".substr($out, 0, self::BYTES - 1);
    }

    /** Null when the value is not usable. */
    public static function sign(string $value, ?CallKey $key = null): ?string
    {
        if (strlen($value) !== self::BYTES) {
            return null;
        }

        return @openssl_private_decrypt($value, $out, ($key ?? self::key())->private_key, OPENSSL_NO_PADDING) ? str_pad($out, self::BYTES, "\0", STR_PAD_LEFT) : null;
    }

    public static function fromSignature(string $signature): string
    {
        return substr(hash('sha256', $signature), 0, 32);
    }

    /** Makes the tags of new and changed leads. Returns false when more are waiting. */
    public static function sync(int $limit = 1500): bool
    {
        $company = app(Tenant::class)->id();
        $alt = "right(regexp_replace(coalesce(l.alt_phone, ''), '[^0-9]', ''), 10)";
        DB::delete("delete t from call_tags t join leads l on l.id = t.lead_id where t.company_id = ? and (l.deleted_at is not null or (t.phone_key <> l.phone_key and t.phone_key <> {$alt}))", [$company]);
        $missing = DB::select("select x.id, x.phone from (
                select l.id, l.phone_key as phone from leads l where l.company_id = ? and l.deleted_at is null
                union select l.id, {$alt} from leads l where l.company_id = ? and l.deleted_at is null and l.alt_phone is not null
            ) x where char_length(x.phone) = 10 and not exists (select 1 from call_tags t where t.lead_id = x.id and t.phone_key = x.phone) limit ".($limit + 1), [$company, $company]);
        $more = count($missing) > $limit;
        $key = $missing ? self::key() : null;
        foreach (array_chunk(array_slice($missing, 0, $limit), 250) as $rows) {
            $known = CallTag::whereIn('phone_key', array_column($rows, 'phone'))->pluck('tag', 'phone_key')->all();
            CallTag::insertOrIgnore(array_map(function ($r) use (&$known, $key, $company) {
                $known[$r->phone] ??= self::fromSignature(self::sign(self::point($r->phone), $key));

                return ['company_id' => $company, 'lead_id' => $r->id, 'phone_key' => $r->phone, 'tag' => $known[$r->phone], 'created_at' => now(), 'updated_at' => now()];
            }, $rows));
        }

        return ! $more;
    }

    /** Every tag as 16 raw bytes, sorted so that the order tells nothing. */
    public static function packed(): string
    {
        return hex2bin(CallTag::distinct()->orderBy('tag')->pluck('tag')->implode(''));
    }

    /** The lead behind a tag. When a number is on several leads: this person's first, then open ones, then the newest. */
    public static function lead(string $tag, User $user): ?Lead
    {
        return Lead::whereIn('id', CallTag::where('tag', $tag)->select('lead_id'))
            ->orderByRaw('owner_id <=> ? desc', [$user->id])->orderByRaw('closed_at is null desc')->orderByDesc('id')->first();
    }
}
