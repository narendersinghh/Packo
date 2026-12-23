<?php

namespace App\Connections;

use App\Models\Connection;

/** The company's own enquiry forms. The forms themselves are made on Captured leads, Website form. */
class WebsiteForm extends Provider
{
    public function label(): string
    {
        return 'Website form';
    }

    public function group(): string
    {
        return 'Leads';
    }

    public function about(): string
    {
        return 'Puts an enquiry form on your website. Every enquiry becomes a lead at once.';
    }

    public function fields(): array
    {
        return ['websites' => ['label' => 'Websites that may show the form', 'hint' => 'For example: www.your-website.com. Separate several with commas. The form also has its own page, which works without this.']];
    }

    public function steps(): array
    {
        return ['Write the address of your website below and save.', 'Open Captured leads, then Website forms, to choose the questions.', 'Copy the code from there into your website, or share the link to the form.'];
    }

    public function check(Connection $c): void
    {
        foreach (self::split($c->get('websites', '')) as $site) {
            if (! self::origins($site)) {
                throw new \RuntimeException("\"{$site}\" is not a website address. Write it like www.your-website.com.");
            }
        }
    }

    /** The websites as browsers want them in the framing rule, with and without www. */
    public static function sites(Connection $c): array
    {
        return array_values(array_unique(array_merge(...array_map(self::origins(...), self::split($c->get('websites', ''))) ?: [[]])));
    }

    private static function split(string $text): array
    {
        return array_values(array_filter(preg_split('/[\s,]+/', $text)));
    }

    /** Only a plain host name may enter the security header. */
    private static function origins(string $site): array
    {
        $local = ! app()->isProduction() && preg_match('~^(?:http://)?(localhost(?::\d{2,5})?)/?$~i', $site, $m);
        if ($local) {
            return ["http://{$m[1]}"];
        }
        if (! preg_match('~^(?:https?://)?((?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z]{2,24})(?:/.*)?$~i', $site, $m)) {
            return [];
        }
        $host = preg_replace('/^www\./', '', strtolower($m[1]));

        return ["https://{$host}", "https://www.{$host}"];
    }
}
