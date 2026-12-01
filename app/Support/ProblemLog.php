<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\Problem;
use Illuminate\Database\QueryException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Request;
use Throwable;

/**
 * Settings > Problem log. The same problem of the same person is one line with a count.
 * Never stored: form data, SQL values, query strings, tokens. Recording must never break the request itself.
 */
class ProblemLog
{
    public const KEEP_DAYS = 30;

    private static bool $busy = false; // a problem while recording a problem is not recorded

    /** Every exception Laravel logs, also the ones the code catches and report()s */
    public static function exception(Throwable $e): void
    {
        try {
            $request = request();
            $web = $request->route() !== null && ! $request->is('webhooks/*'); // cron has no route
            [$file, $line] = self::place($e);
            $message = self::message($e);

            self::record($web ? 'error' : 'background', self::reason($e), class_basename($e).": $message ($file:$line)",
                $request->route() ? self::page($request) : null, $web ? $request->user()?->id : null,
                $e::class.$file.$line.preg_replace('/\d+/', '#', $message));
        } catch (Throwable) {
            // the normal log file still has it
        }
    }

    /** A form the app said no to (403 / 419 / 422) */
    public static function refused(Request $request, int $code, string $message): void
    {
        // 419 without our own page before it = a bot
        if (! $request->user() && ! str_starts_with((string) $request->headers->get('referer'), url('/'))) {
            return;
        }
        $title = [403 => 'Not allowed, or already done', 419 => 'Page was open too long', 422 => 'Not possible in this state'][$code];
        self::record('refused', $title, trim("$code ".self::clean($message)), self::page($request), $request->user()?->id);
    }

    /** $same: what makes two problems the same one (else the title + page) */
    public static function record(string $kind, string $title, ?string $detail, ?string $page, ?int $userId, ?string $same = null): void
    {
        if (self::$busy) {
            return;
        }
        self::$busy = true;
        try {
            $signature = sha1($kind.'|'.($same ?? $title.'|'.$page));
            $isNew = ! Problem::open()->where('signature', $signature)->exists();
            $problem = Problem::firstOrNew(['fingerprint' => sha1($signature.'|'.$userId)], ['first_at' => now(), 'times' => 0]);
            $problem->fill(['kind' => $kind, 'signature' => $signature, 'title' => mb_substr($title, 0, 200),
                'detail' => $detail ? mb_substr($detail, 0, 600) : null, 'page' => $page ? mb_substr($page, 0, 300) : null,
                'user_id' => $userId, 'times' => $problem->times + 1, 'last_at' => now(), 'solved_at' => null])->save();

            if ($isNew && $kind === 'error') {
                Notify::send(Notify::role(Role::Admin), 'App error', $title.($page ? " on $page" : ''), route('admin.problems.index'), false);
            }
        } catch (Throwable) {
            // database down, table not there yet: the normal log file still has it
        } finally {
            self::$busy = false;
        }
    }

    public static function prune(): int
    {
        return Problem::where('last_at', '<', now()->subDays(self::KEEP_DAYS))->delete();
    }

    /** "POST /tasks/116/contents" */
    public static function page(Request $request): string
    {
        return $request->method().' /'.self::path($request->path());
    }

    /** No query string, no secret links (reset password, onboarding) */
    public static function path(string $path): string
    {
        return implode('/', array_map(fn ($part) => mb_strlen($part) > 24 ? '…' : $part, explode('/', ltrim(strtok($path, '?#') ?: '', '/'))));
    }

    private static function reason(Throwable $e): string
    {
        return match (true) {
            $e instanceof QueryException && (string) $e->getCode() === '23000' => 'Database refused it: linked or duplicate data',
            $e instanceof QueryException => 'Database error',
            $e instanceof ConnectionException => 'Could not reach another service (Meta, Google…)',
            default => 'Something went wrong in the app',
        };
    }

    /** The database message without the SQL: its values can be anything a person typed */
    private static function message(Throwable $e): string
    {
        $query = $e instanceof QueryException;
        $text = self::clean($query ? (string) $e->getPrevious()?->getMessage() : $e->getMessage());

        return $query ? (string) preg_replace("/'.*'/s", "'…'", $text) : $text;
    }

    private static function clean(string $text): string
    {
        $text = preg_replace('~(https?://[^\s?"\']+)\?[^\s"\']*~i', '$1', $text);
        $text = preg_replace('/\b(access_token|token|secret|client_secret|password|api_?key|key|code)\b["\']?\s*[=:]\s*["\']?[^\s"\'&,}]+/i', '$1=…', (string) $text);
        $text = preg_replace('/Bearer\s+\S+/i', 'Bearer …', (string) $text);

        return mb_substr((string) preg_replace('/[A-Za-z0-9_\-]{40,}/', '…', (string) $text), 0, 400);
    }

    /** The first line of our own code in the trace */
    private static function place(Throwable $e): array
    {
        $own = base_path('app').DIRECTORY_SEPARATOR;
        foreach ([['file' => $e->getFile(), 'line' => $e->getLine()], ...$e->getTrace()] as $frame) {
            if (str_starts_with($frame['file'] ?? '', $own)) {
                return [basename($frame['file']), $frame['line'] ?? 0];
            }
        }

        return [basename($e->getFile()), $e->getLine()];
    }
}
