<?php

namespace App\Connections;

use App\Models\Connection;
use App\Models\HookEvent;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

/**
 * One outside service. A class in this folder appears on the Connections page by itself.
 * Its key is the class name in kebab case: MetaLeads is "meta-leads".
 */
abstract class Provider
{
    abstract public function label(): string;

    /** Heading on the Connections page: "WhatsApp", "Leads", "Money", "Email", "AI" or "Other". */
    abstract public function group(): string;

    /** One sentence: what this connection does for the company. */
    abstract public function about(): string;

    /**
     * What the admin fills in: ['name' => ['label' => 'Access token', 'secret' => true, 'required' => true, 'hint' => '...', 'options' => ['a' => 'A']]].
     * Values marked secret are never sent back to the browser.
     */
    abstract public function fields(): array;

    /** Setup steps in plain words, in order. */
    public function steps(): array
    {
        return [];
    }

    /** True when the service calls Packo, so the page shows the address to paste there. */
    public function hasHook(): bool
    {
        return false;
    }

    /** Test the keys with a harmless request. Throw a RuntimeException with a plain message when they do not work. */
    public function check(Connection $c): void {}

    /** Answer to a GET on the hook address, for services that check it first. */
    public function challenge(Request $request, Connection $c): Response
    {
        return response('', 404);
    }

    /** Whether this call truly comes from the service. Compare secrets with hash_equals. */
    public function authentic(Request $request, Connection $c): bool
    {
        return false;
    }

    /** True for services that send their data in the address itself (GET). */
    public function usesGet(): bool
    {
        return false;
    }

    /** What the service wants to hear after a call was saved. */
    public function reply(): Response
    {
        return response('OK');
    }

    /** Split a call into events: [[service's own id or null, payload array], ...]. */
    public function events(Request $request, Connection $c): array
    {
        return [[null, $request->all()]];
    }

    /** Runs in the background, once for each event. Return the lead id when there is one. */
    public function handle(HookEvent $event, Connection $c): ?int
    {
        return null;
    }

    public static function key(): string
    {
        return Str::kebab(class_basename(static::class));
    }

    /** @return array<string, Provider> */
    public static function all(): array
    {
        $all = [];
        foreach (glob(__DIR__.'/*.php') as $file) {
            $class = __NAMESPACE__.'\\'.basename($file, '.php');
            if (is_subclass_of($class, self::class) && ! (new \ReflectionClass($class))->isAbstract()) {
                $all[$class::key()] = new $class;
            }
        }

        return $all;
    }

    public static function find(string $key): self
    {
        $class = __NAMESPACE__.'\\'.Str::studly($key);
        abort_unless(preg_match('/^[a-z0-9-]+$/', $key) && is_subclass_of($class, self::class), 404);

        return new $class;
    }
}
