<?php

namespace App\Services;

use App\Support\Tenant;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\ViewException;
use Throwable;

/**
 * Keeps errors for the developer. The same error is one row that counts up.
 * Customer details, passwords and private links are taken out before anything is saved.
 */
class Errors
{
    public const KINDS = ['code' => 'Code bug', 'conflict' => 'Code conflict', 'database' => 'Database', 'browser' => 'Browser', 'background' => 'Background'];

    /** Two parts of the program that do not fit together, such as a missing class or column, or an old page with new code. */
    private const CONFLICTS = '/(class|interface|trait|enum) "?[^"]*"? (not found|does not exist)|undefined (method|function|constant|property)|cannot (re)?declare|must be compatible|contains? \d+ abstract method|view \[.*\] not found|route \[.*\] not defined|vite manifest|dynamically imported module|importing a module script failed|base table or view not found|unknown column/i';

    /** Called for every error that Laravel reports. It must never cause an error itself. */
    public static function capture(Throwable $e): void
    {
        try {
            if ($e instanceof \Symfony\Component\Console\Exception\ExceptionInterface) {
                return;
            }
            $view = $e instanceof ViewException ? $e : null;
            while ($e instanceof ViewException && $e->getPrevious()) {
                $e = $e->getPrevious();
            }
            $sql = $e instanceof QueryException ? $e->getSql() : null;
            $message = $e instanceof QueryException ? ($e->getPrevious()?->getMessage() ?? $e->getMessage()) : $e->getMessage();
            $web = ! app()->runningInConsole() || app()->runningUnitTests();
            $request = $web ? request() : null;
            self::save([
                'kind' => preg_match(self::CONFLICTS, $message) || $e instanceof \ParseError ? 'conflict' : ($e instanceof \PDOException ? 'database' : ($web ? 'code' : 'background')),
                'type' => $e::class, 'message' => $message ?: class_basename($e), 'location' => self::location($e),
                'details' => trim(($sql ? "SQL: {$sql}\n" : '').($view ? 'View: '.Str::between($view->getMessage(), '(View: ', ')') : '')) ?: null,
                'trace' => self::trace($e),
                'page' => $request ? $request->method().' /'.ltrim($request->path(), '/') : 'Command: '.implode(' ', array_slice($_SERVER['argv'] ?? [], 1, 1)),
                'browser' => $request?->userAgent(),
            ]);
        } catch (Throwable) {
            // For example, the database is down. Laravel still writes the error to the server's log.
        }
    }

    /** An error in someone's browser, sent by resources/js/errors.ts. */
    public static function fromBrowser(array $data, ?string $browser): void
    {
        $stack = str_replace(url('/').'/', '', $data['stack'] ?? '');
        self::save([
            'kind' => preg_match(self::CONFLICTS, $data['message']) ? 'conflict' : 'browser', 'type' => $data['type'], 'message' => $data['message'],
            'location' => preg_match('~build/assets/([\w.-]+?)-[\w-]{8}\.js:(\d+:\d+)~', $stack, $m) ? "{$m[1]} ({$m[2]})" : null,
            'details' => ! empty($data['parts']) ? 'Screen parts: '.$data['parts'] : null, 'trace' => $stack ?: null, 'page' => $data['page'], 'browser' => $browser,
        ]);
    }

    private static function save(array $row): void
    {
        $row = array_map(fn ($v) => $v === null ? null : self::clean($v), $row);
        foreach (['type' => 190, 'message' => 1000, 'location' => 300, 'details' => 8000, 'trace' => 12000, 'page' => 300, 'browser' => 300] as $key => $max) {
            $row[$key] = $row[$key] === null ? null : mb_substr($row[$key], 0, $max);
        }
        // Line numbers and ids change; the error is still the same one.
        $same = preg_replace('/\d+/', '#', implode('|', [$row['kind'], $row['type'], $row['message'], preg_replace('/[:(]\d.*$/', '', (string) $row['location'])]));
        $row += ['company_id' => app(Tenant::class)->id() ?? 0, 'fingerprint' => sha1($same), 'user_id' => auth()->id(), 'version' => self::version(), 'first_at' => now(), 'last_at' => now()];
        $columns = array_keys($row);
        $latest = array_map(fn ($c) => "{$c} = new.{$c}", ['message', 'location', 'details', 'trace', 'page', 'browser', 'user_id', 'version', 'last_at']);
        DB::insert('INSERT INTO error_logs ('.implode(', ', $columns).') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).') AS new ON DUPLICATE KEY UPDATE '
            .implode(', ', $latest).', times = error_logs.times + 1, came_back = error_logs.came_back OR error_logs.solved_at IS NOT NULL, solved_at = NULL, solved_by = NULL', array_values($row));
        if (random_int(1, 50) === 1) {
            DB::table('error_logs')->where('last_at', '<', now()->subDays(180))->limit(500)->delete();
        }
    }

    /** Take out what the developer does not need and should not see. */
    private static function clean(string $text): string
    {
        $text = str_replace(base_path().'/', '', mb_scrub($text));

        return preg_replace(
            ["/(entry|value:?|for value) '.*?'( for (key|column)|$)/iu", '/[\w.+-]+@[\w-]+\.[\w.-]+/u', '/(?<!\w|\d\.)\+?\d[\d -]{7,}\d(?!\w|\.\d)/', '/(?<![\w\\\\])(?=[A-Za-z]*\d)[A-Za-z0-9]{32,}(?!\w)/', '~(q|reset-password|hooks/[a-z0-9-]+)/[A-Za-z0-9]{20,}~'],
            ["$1 '(hidden)'$2", '(email)', '(number)', '(code)', '$1/(code)'], $text) ?? '';
    }

    /** The last place in our own code, which is where the developer should look first. */
    private static function location(Throwable $e): string
    {
        $places = [['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()];
        foreach ($places as $p) {
            if (isset($p['file']) && str_starts_with($p['file'], base_path()) && ! preg_match('~/(vendor|public|bootstrap/app\.php)|/artisan$|app/Http/Middleware/~', substr($p['file'], strlen(base_path())))) {
                return self::file($p['file']).':'.$p['line'];
            }
        }

        return self::file($e->getFile()).':'.$e->getLine();
    }

    private static function trace(Throwable $e): string
    {
        // Arguments are left out on purpose: they can hold customer details.
        $lines = ['at '.self::file($e->getFile()).':'.$e->getLine()];
        // The framework's own passing-along steps say nothing about the error.
        $steps = array_filter($e->getTrace(), fn ($t) => ! preg_match('~/Illuminate/Pipeline/|/Middleware/|/Middleware\.php~', $t['file'] ?? ''));
        foreach (array_slice($steps, 0, 40) as $t) {
            $lines[] = (isset($t['file']) ? self::file($t['file']).':'.($t['line'] ?? '?') : '(PHP)').'  '.($t['class'] ?? '').($t['type'] ?? '').($t['function'] ?? '').'()';
        }

        return implode("\n", $lines);
    }

    /** Compiled Blade files name the view they came from in their last line. */
    private static function file(string $file): string
    {
        if (str_contains($file, 'framework/views/') && is_file($file) && preg_match('~/\*\*PATH (.*?) ENDPATH\*\*/~', (string) file_get_contents($file), $m)) {
            $file = $m[1];
        }

        return str_replace([(string) realpath(base_path()).'/', base_path().'/'], '', $file);
    }

    private static function version(): string
    {
        $folder = basename((string) realpath(base_path()));

        return preg_match('/^\d{8}-\d{6}$/', $folder) ? $folder : 'development';
    }
}
